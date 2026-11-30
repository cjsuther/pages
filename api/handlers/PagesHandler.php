<?php

/**
 * Páginas: listado y alta (index), lectura/edición/borrado (detail).
 *
 * Extraído de api/pages/index.php y api/pages/detail.php sin cambios de
 * comportamiento.
 */
class PagesHandler
{
    /**
     * Slugs que no pueden usarse porque chocan con rutas del frontend o de la API.
     * Público para que el frontend y los tests compartan una única fuente.
     */
    public static $reservedSlugs = [
        'login', 'register', 'dashboard', 'page', 'api', 'admin', 'auth',
        'public', 'pages', 'groups', 'links', 'user', 'users', 'config',
        'settings', 'logout', 'profile', 'account', 'artistas',
        'asistentes', 'precios',
        // Pantallas del comprador de productos digitales (#18).
        'descarga', 'compra',
        // El link para compartir un producto, /producto/:id (#27).
        'producto',
        // La baja de los mails a clientes, /baja-de-mails?t= (#37).
        'baja-de-mails',
    ];

    private static $defaults = [
        'description' => '',
        'primary_color' => '#3B82F6',
        'secondary_color' => '#1E40AF',
        'background_color' => '#FFFFFF',
        'text_color' => '#000000',
    ];

    /** 'nullable' replica array_key_exists(): permite vaciar el campo. */
    private static $updatableFields = [
        'title' => ['nullable' => false],
        'description' => ['nullable' => false],
        'primary_color' => ['nullable' => false],
        // Nullable los tres: vaciarlos es volver al valor derivado —botones con
        // el acento, tarjeta calculada del fondo, títulos con el color del
        // texto—, que es lo que hacían antes de ser configurables.
        'secondary_color' => ['nullable' => true],
        'card_color' => ['nullable' => true],
        'title_color' => ['nullable' => true],
        'background_color' => ['nullable' => false],
        'text_color' => ['nullable' => false],
        'profile_image' => ['nullable' => true],
        'background_image' => ['nullable' => true],
        'template' => ['nullable' => false],
        // Nullable: vaciarlo es la forma de dejar de publicar un contacto.
        'email_contacto' => ['nullable' => true],
    ];

    // ------------------------------------------------------------------ index

    public static function index($db, Request $req)
    {
        if ($req->method === 'GET') {
            return self::listar($db, $req);
        }

        if ($req->method === 'POST') {
            return self::crear($db, $req);
        }

        return Response::methodNotAllowed();
    }

    /** Páginas propias más aquellas donde el usuario es administrador aceptado. */
    /** Páginas por tanda. Con muchas importadas, traerlas todas no escala. */
    const POR_PAGINA = 12;
    const MAX_POR_PAGINA = 50;

    private static function listar($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        try {
            $usuario = $req->userId();
            $busqueda = trim((string) $req->param('q', ''));
            $porPagina = self::acotar((int) $req->param('por_pagina', self::POR_PAGINA), 1, self::MAX_POR_PAGINA);
            $pagina = max(1, (int) $req->param('pagina', 1));

            // Quién ve qué: el dueño y los administradores aceptados. Quien
            // administra la plataforma ve todas, porque si no las ve no puede
            // entrar a arreglarlas: tendría el permiso pero no el camino.
            $esPlataforma = Plataforma::esAdmin($db, $usuario);

            if ($esPlataforma) {
                $acceso = '1 = 1';
                $params = [];
            } else {
                $acceso = 'p.user_id = ?
                           OR EXISTS (
                               SELECT 1 FROM page_admins pa
                               WHERE pa.page_id = p.id AND pa.user_id = ? AND pa.status = "accepted"
                           )';
                $params = [$usuario, $usuario];
            }

            $filtro = '';

            if ($busqueda !== '') {
                // Por título y por slug: uno busca por lo que ve o por la URL
                // que recuerda.
                $filtro = ' AND (p.title LIKE ? OR p.url_slug LIKE ?)';
                $comodin = '%' . $busqueda . '%';
                $params[] = $comodin;
                $params[] = $comodin;
            }

            $conteo = $db->prepare("SELECT COUNT(*) FROM pages p WHERE ($acceso)$filtro");
            $conteo->execute($params);
            $total = (int) $conteo->fetchColumn();

            $paginas = (int) ceil($total / $porPagina);

            // Pedir la página 9 de 3 devolvería vacío y parecería que no hay
            // nada; se acota a la última con resultados.
            if ($paginas > 0 && $pagina > $paginas) {
                $pagina = $paginas;
            }

            $offset = ($pagina - 1) * $porPagina;

            // is_admin sale de la consulta y no se deduce de is_owner: para la
            // plataforma las dos son falsas en una página ajena, y la interfaz
            // necesita distinguir "sos admin de esto" de "entrás por soporte"
            // para no ofrecerle dejar de administrar algo que nunca administró.
            // owner_name/owner_email dicen de quién es cada página: con páginas
            // compartidas o vistas por soporte, el título solo no alcanza.
            $stmt = $db->prepare("
                SELECT p.*,
                       (p.user_id = ?) AS is_owner,
                       EXISTS (
                           SELECT 1 FROM page_admins pa
                           WHERE pa.page_id = p.id AND pa.user_id = ? AND pa.status = 'accepted'
                       ) AS is_admin,
                       u.name AS owner_name,
                       u.email AS owner_email
                FROM pages p
                LEFT JOIN users u ON u.id = p.user_id
                WHERE ($acceso)$filtro
                ORDER BY p.created_at DESC
                LIMIT $porPagina OFFSET $offset
            ");
            $stmt->execute(array_merge([$usuario, $usuario], $params));

            $paginasDeLaTanda = $stmt->fetchAll();

            foreach ($paginasDeLaTanda as $i => $pagina_) {
                $paginasDeLaTanda[$i]['is_owner'] = !empty($pagina_['is_owner']);
                $paginasDeLaTanda[$i]['is_admin'] = !empty($pagina_['is_admin']);
            }

            return Response::ok([
                'pages' => $paginasDeLaTanda,
                'es_plataforma' => $esPlataforma,
                'paginacion' => [
                    'pagina'      => $pagina,
                    'por_pagina'  => $porPagina,
                    'total'       => $total,
                    'paginas'     => $paginas,
                    'busqueda'    => $busqueda,
                ],
            ]);

        } catch (Exception $e) {
            return Response::serverError($e->getMessage());
        }
    }

    private static function acotar($valor, $minimo, $maximo)
    {
        return max($minimo, min($maximo, $valor));
    }

    private static function crear($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        if ($req->missing(['title', 'url_slug'])) {
            return Response::error(400, 'Title and URL slug are required');
        }

        $urlSlug = self::normalizarSlug($req->input('url_slug'));

        if ($urlSlug === '') {
            return Response::error(400, 'Invalid URL slug');
        }

        if (self::esReservado($urlSlug)) {
            return Response::error(400, 'This URL is reserved and cannot be used');
        }

        try {
            $stmt = $db->prepare('SELECT id FROM pages WHERE url_slug = ?');
            $stmt->execute([$urlSlug]);

            if ($stmt->fetch()) {
                return Response::error(400, 'URL slug already exists');
            }

            $stmt = $db->prepare('INSERT INTO pages (user_id, title, description, url_slug, primary_color, secondary_color, background_color, text_color, profile_image, background_image) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([
                $req->userId(),
                $req->input('title'),
                $req->input('description', self::$defaults['description']),
                $urlSlug,
                $req->input('primary_color', self::$defaults['primary_color']),
                $req->input('secondary_color', self::$defaults['secondary_color']),
                $req->input('background_color', self::$defaults['background_color']),
                $req->input('text_color', self::$defaults['text_color']),
                $req->input('profile_image'),
                $req->input('background_image'),
            ]);

            $pageId = $db->lastInsertId();

            $stmt = $db->prepare('SELECT * FROM pages WHERE id = ?');
            $stmt->execute([$pageId]);

            return Response::created(['page' => $stmt->fetch()]);

        } catch (Exception $e) {
            return Response::serverError($e->getMessage());
        }
    }

    // ----------------------------------------------------------------- detail

    public static function detail($db, Request $req, ?FileStorage $storage = null)
    {
        $pageId = (int) $req->param('id');

        if (!$pageId) {
            return Response::error(400, 'Page ID is required');
        }

        if ($req->method === 'GET') {
            return self::ver($db, $req, $pageId);
        }

        if ($req->method === 'PUT') {
            return self::update($db, $req, $pageId);
        }

        if ($req->method === 'DELETE') {
            return self::destroy($db, $req, $pageId, $storage === null ? new FileStorage() : $storage);
        }

        return Response::methodNotAllowed();
    }

    /** Página completa con sus grupos, links y colaboraciones, para el editor. */
    private static function ver($db, Request $req, $pageId)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        try {
            if (!PageAccess::canManage($db, $pageId, $req->userId())) {
                return Response::notFound('Page not found');
            }

            $stmt = $db->prepare('SELECT * FROM pages WHERE id = ?');
            $stmt->execute([$pageId]);
            $page = $stmt->fetch();

            $stmt = $db->prepare('SELECT * FROM link_groups WHERE page_id = ? ORDER BY position, id');
            $stmt->execute([$pageId]);
            $groups = $stmt->fetchAll();

            foreach ($groups as &$group) {
                if ($group['type'] == 'eventos') {
                    $group['links'] = self::linksDeEvento($db, $group['id']);
                    $group['collaborated_events'] = self::eventosColaborados($db, $group['id']);
                } elseif ($group['type'] == 'productos') {
                    $group['links'] = ProductosDigitales::delGrupo($db, $group['id']);
                } else {
                    // Pasado es antes de hoy en Argentina: CURDATE() es el día
                    // del servidor (UTC), que a las 21 ya es mañana.
                    $stmt = $db->prepare("SELECT *, (event_date <> '0000-00-00' AND event_date < ?) as event_due FROM links WHERE group_id = ? ORDER BY position, id");
                    $stmt->execute([Fechas::hoy(), $group['id']]);
                    $group['links'] = $stmt->fetchAll();
                }
            }
            unset($group);

            if (is_array($page)) {
                $page['groups'] = $groups;
                $page['socials'] = Redes::deLaPagina($db, $pageId);
            }

            // El editor necesita saberlo para habilitar el campo de usuario:
            // cambiar la dirección es una operación de soporte, no del dueño.
            return Response::ok([
                'page' => $page,
                'es_plataforma' => Plataforma::esAdmin($db, $req->userId()),
            ]);

        } catch (Exception $e) {
            return Response::serverError($e->getMessage());
        }
    }

    private static function linksDeEvento($db, $groupId)
    {
        $stmt = $db->prepare("SELECT *, (event_date <> '0000-00-00' AND event_date < ?) as event_due FROM links WHERE group_id = ? ORDER BY event_date, id");
        $stmt->execute([Fechas::hoy(), $groupId]);
        $links = $stmt->fetchAll();

        foreach ($links as &$link) {
            $collabStmt = $db->prepare('
                SELECT ec.id, ec.status, ec.collaborator_page_id,
                    p.title as page_title, p.url_slug as page_slug, p.profile_image as page_image
                FROM event_collaborations ec
                JOIN pages p ON ec.collaborator_page_id = p.id
                WHERE ec.link_id = ?
                ORDER BY ec.created_at
            ');
            $collabStmt->execute([$link['id']]);
            $link['collaborations'] = $collabStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        unset($link);

        return $links;
    }

    /** Eventos de otras páginas que este grupo aceptó colaborar. */
    private static function eventosColaborados($db, $groupId)
    {
        $stmt = $db->prepare("
            SELECT l.*, ec.id as collaboration_id, ec.requester_page_id,
                rp.title as source_page_title, rp.url_slug as source_page_slug, rp.profile_image as source_page_image,
                (l.event_date <> '0000-00-00' AND l.event_date < ?) as event_due
            FROM event_collaborations ec
            JOIN links l ON ec.link_id = l.id
            JOIN pages rp ON ec.requester_page_id = rp.id
            WHERE ec.collaborator_group_id = ? AND ec.status = 'accepted'
            ORDER BY l.event_date, l.id
        ");
        $stmt->execute([Fechas::hoy(), $groupId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function update($db, Request $req, $pageId)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        try {
            if (!PageAccess::canManage($db, $pageId, $req->userId())) {
                return Response::notFound('Page not found');
            }

            $fields = [];
            $values = [];

            // El dominio propio no entra en la lista genérica: se normaliza
            // —lo que se guarda tiene que ser idéntico al Host de la visita— y
            // no puede estar tomado por otra página.
            if (array_key_exists('dominio', $req->body)) {
                $error = self::asignarDominio($db, $req->body['dominio'], $pageId, $fields, $values);

                if ($error !== null) {
                    return $error;
                }
            }

            // El usuario (url_slug) tampoco entra en la lista genérica: cambiarlo
            // rompe todo lo que apunte a la dirección anterior —el link en la bio
            // de Instagram, los QR ya impresos, lo que alguien haya compartido—,
            // así que sólo lo mueve quien administra la plataforma.
            $usuarioSinCambios = false;

            if (array_key_exists('url_slug', $req->body)) {
                $error = self::asignarSlug($db, $req->body['url_slug'], $pageId, $req, $fields, $values, $usuarioSinCambios);

                if ($error !== null) {
                    return $error;
                }
            }

            foreach (self::$updatableFields as $campo => $opciones) {
                if ($opciones['nullable']) {
                    if (!array_key_exists($campo, $req->body)) {
                        continue;
                    }
                    $valor = $req->body[$campo];
                    $fields[] = $campo . ' = ?';
                    $values[] = ($valor === '' || $valor === null) ? null : $valor;
                    continue;
                }

                if (!$req->has($campo)) {
                    continue;
                }
                $fields[] = $campo . ' = ?';
                $values[] = $req->body[$campo];
            }

            // El pixel no entra en la lista genérica: un identificador mal
            // copiado no mide nada y no hay forma de darse cuenta mirando la
            // página, así que se revisa la forma al guardarlo.
            if (array_key_exists('meta_pixel_id', $req->body)) {
                $error = self::asignarPixel($req->body['meta_pixel_id'], $fields, $values);

                if ($error !== null) {
                    return $error;
                }
            }

            // Las redes se sincronizan aparte: no son columnas de `pages`.
            $tieneRedes = is_array($req->input('socials'));

            // Mandar el usuario que ya está guardado es pedir que quede como
            // está: se responde que sí, no "no mandaste nada".
            if (empty($fields) && !$tieneRedes && !$usuarioSinCambios) {
                return Response::error(400, 'No fields to update');
            }

            if (!empty($fields)) {
                $values[] = $pageId;
                $stmt = $db->prepare('UPDATE pages SET ' . implode(', ', $fields) . ' WHERE id = ?');
                $stmt->execute($values);
            }

            if ($tieneRedes) {
                Redes::reemplazar($db, $pageId, $req->input('socials'));
            }

            $stmt = $db->prepare('SELECT * FROM pages WHERE id = ?');
            $stmt->execute([$pageId]);
            $page = $stmt->fetch();

            if (is_array($page)) {
                $page['socials'] = Redes::deLaPagina($db, $pageId);
            }

            return Response::ok(['page' => $page]);

        } catch (Exception $e) {
            return Response::serverError($e->getMessage());
        }
    }

    /** Borrar es exclusivo del dueño: un administrador aceptado no puede. */
    private static function destroy($db, Request $req, $pageId, FileStorage $storage)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        try {
            $db->beginTransaction();

            try {
                // Sus productos: los que tienen órdenes se quedan, con su
                // archivo si alguien puede descargarlo; el resto se va. Se
                // preparan antes porque el DELETE se lleva los links.
                $archivos = ProductosDigitales::soltar($db, 'pagina', $pageId);

                $stmt = $db->prepare('DELETE FROM pages WHERE id = ? AND user_id = ?');
                $stmt->execute([$pageId, $req->userId()]);

                // No era suya (o no existe): se deshace lo de los productos.
                if ($stmt->rowCount() === 0) {
                    $db->rollBack();

                    return Response::notFound('Page not found');
                }

                $db->commit();
            } catch (Exception $e) {
                $db->rollBack();

                throw $e;
            }

            ProductosDigitales::borrarArchivos($archivos, $storage);

            return Response::ok(['message' => 'Page deleted successfully']);

        } catch (Exception $e) {
            return Response::serverError($e->getMessage());
        }
    }

    // ------------------------------------------------------------- utilidades

    /** Deja sólo minúsculas, dígitos y guiones. */
    /**
     * Valida el pixel de Meta y lo suma a la actualización.
     *
     * Es el identificador del pixel, no el fragmento de código: quien lo copia
     * de Meta a veces trae el script entero, así que se aceptan sólo dígitos y
     * se explica qué se espera.
     */
    private static function asignarPixel($valor, array &$fields, array &$values)
    {
        $pixel = trim((string) $valor);

        // Vaciarlo es la forma de dejar de medir con Meta.
        if ($pixel === '') {
            $fields[] = 'meta_pixel_id = ?';
            $values[] = null;

            return null;
        }

        if (!preg_match('/^[0-9]{10,20}$/', $pixel)) {
            return Response::error(400, 'El pixel de Meta es un número de 15 o 16 dígitos. Copialo del administrador de eventos de Meta.');
        }

        $fields[] = 'meta_pixel_id = ?';
        $values[] = $pixel;

        return null;
    }

    /**
     * Valida el dominio propio y lo suma a la actualización.
     *
     * @return Response|null Un error para devolver, o null si está todo bien.
     */
    /**
     * Cambia la dirección pública de una página.
     *
     * Mandar el mismo valor que ya tiene no es un cambio y no se toca nada: el
     * editor guarda al salir del campo, así que cualquiera que abra la pantalla
     * y haga clic afuera manda su propio slug sin querer cambiarlo. Sin esto,
     * al dueño le aparecería un error por no haber hecho nada.
     */
    private static function asignarSlug($db, $valor, $pageId, Request $req, array &$fields, array &$values, &$sinCambios)
    {
        $slug = self::normalizarSlug($valor);

        $stmt = $db->prepare('SELECT url_slug FROM pages WHERE id = ?');
        $stmt->execute([$pageId]);
        $actual = (string) $stmt->fetchColumn();

        if ($slug === $actual) {
            $sinCambios = true;

            return null;
        }

        if (!Plataforma::esAdmin($db, $req->userId())) {
            return Response::error(403, 'La dirección de la página no se puede cambiar desde acá. Escribinos y la movemos nosotros.');
        }

        if ($slug === '') {
            return Response::error(400, 'El usuario sólo puede tener letras, números y guiones');
        }

        if (self::esReservado($slug)) {
            return Response::error(400, 'Ese usuario está reservado y no se puede usar');
        }

        $stmt = $db->prepare('SELECT id FROM pages WHERE url_slug = ? AND id <> ?');
        $stmt->execute([$slug, $pageId]);

        if ($stmt->fetch()) {
            return Response::error(400, 'Ese usuario ya está tomado por otra página');
        }

        $fields[] = 'url_slug = ?';
        $values[] = $slug;

        return null;
    }

    private static function asignarDominio($db, $valor, $pageId, array &$fields, array &$values)
    {
        // Vaciarlo es la forma de dejar de usar un dominio propio.
        if ($valor === null || trim((string) $valor) === '') {
            $fields[] = 'dominio = ?';
            $values[] = null;

            return null;
        }

        $dominio = Dominio::normalizar($valor);

        if ($dominio === null) {
            return Response::error(400, 'Ese dominio no se entiende. Escribilo como maxipeque.com');
        }

        if (Dominio::esPropio($dominio)) {
            return Response::error(400, 'Ese dominio es de Rezonar y no se puede usar como dominio propio');
        }

        // El índice único de la base ya lo impediría, pero ahí el error sale
        // como una falla de base de datos y no dice qué pasó.
        $stmt = $db->prepare('SELECT id FROM pages WHERE dominio = ? AND id <> ?');
        $stmt->execute([$dominio, $pageId]);

        if ($stmt->fetch()) {
            return Response::error(400, 'Ese dominio ya está asignado a otra página');
        }

        $fields[] = 'dominio = ?';
        $values[] = $dominio;

        return null;
    }

    public static function normalizarSlug($slug)
    {
        return preg_replace('/[^a-z0-9-]/', '', strtolower((string) $slug));
    }

    public static function esReservado($slug)
    {
        return in_array($slug, self::$reservedSlugs, true);
    }
}
