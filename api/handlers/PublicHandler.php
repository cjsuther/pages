<?php

/**
 * Endpoints públicos (sin sesión): la página pública, eventos, buscador,
 * listados recientes y seguidores.
 *
 * Extraído de api/public/*.php. Ninguna respuesta lleva datos personales de
 * quien organiza o sigue una página: pasan todas por publica().
 */
class PublicHandler
{
    const MIN_LONGITUD_BUSQUEDA = 2;
    const LIMITE_PAGINAS_RECIENTES = 12;
    const LIMITE_EVENTOS_RECIENTES = 30;
    const LIMITE_RESULTADOS_BUSQUEDA = 10;
    const DIAS_RANGO_EVENTOS = 30;

    /**
     * Los grupos que se muestran en la página pública.
     *
     * Es una lista de los que sí, y no de los que no, para que un tipo nuevo
     * no se publique solo: las plantillas dibujan como links todo lo que no
     * reconocen.
     */
    const TIPOS_PUBLICOS = ['links', 'galeria', 'eventos', 'productos'];

    /**
     * Lo único que sale de un producto en la página pública. Es una lista de
     * lo que sí: la ruta del archivo en disco no puede salir nunca, tampoco
     * si mañana se agrega una columna a links o a digital_products.
     */
    const CAMPOS_DE_PRODUCTO = ['id', 'group_id', 'text', 'description', 'image_url', 'position', 'precio', 'archivo_nombre', 'archivo_bytes', 'tipo'];

    /**
     * Lo que sale de la página junto a un producto con link propio: con qué
     * nombre y a dónde volver, y sus colores. También es una lista de lo que
     * sí, por lo mismo que la de arriba.
     */
    const CAMPOS_DE_PAGINA_DEL_PRODUCTO = [
        'page_title', 'page_slug', 'page_image',
        'primary_color', 'secondary_color', 'card_color', 'title_color',
        'background_color', 'text_color', 'template', 'background_image',
    ];

    // ------------------------------------------------------------------- page

    /** Página pública completa, tal como la consume el frontend y el index.php de OG tags. */
    public static function page($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $slug = trim((string) $req->param('slug'));
        // Una página se pide por su slug o por el dominio propio con el que la
        // visitaron. Es la misma página: cambia por dónde entraron.
        $dominio = Dominio::normalizar($req->param('dominio'));

        if ($slug === '' && $dominio === null) {
            return Response::error(400, 'Slug is required');
        }

        try {
            if ($dominio !== null) {
                $stmt = $db->prepare('SELECT * FROM pages WHERE dominio = ?');
                $stmt->execute([$dominio]);
            } else {
                $stmt = $db->prepare('SELECT * FROM pages WHERE url_slug = ?');
                $stmt->execute([$slug]);
            }
            $page = $stmt->fetch();

            if (!$page) {
                return Response::notFound('Page not found');
            }

            $stmt = $db->prepare('SELECT * FROM link_groups WHERE page_id = ? ORDER BY position, id');
            $stmt->execute([$page['id']]);
            $groups = array_values(array_filter($stmt->fetchAll(), function ($group) {
                return in_array($group['type'], self::TIPOS_PUBLICOS, true);
            }));

            foreach ($groups as &$group) {
                if ($group['type'] == 'eventos') {
                    $group['links'] = self::eventosVigentes($db, $group['id']);
                    $group['collaborated_events'] = self::eventosColaborados($db, $group['id']);
                } elseif ($group['type'] == 'productos') {
                    $group['links'] = self::productosEnVenta($db, $group['id']);
                } else {
                    $stmt = $db->prepare("
                        SELECT *, (event_date IS NOT NULL AND event_date < ?) as event_due
                        FROM links WHERE group_id = ? ORDER BY position, id
                    ");
                    $stmt->execute([Fechas::hoy(), $group['id']]);
                    $group['links'] = $stmt->fetchAll();
                }
            }
            unset($group);

            $page['groups'] = $groups;
            $page['socials'] = Redes::deLaPagina($db, $page['id']);

            $stmt = $db->prepare('SELECT COUNT(*) as count FROM page_followers WHERE page_id = ?');
            $stmt->execute([$page['id']]);
            $fila = $stmt->fetch();
            $page['follower_count'] = (int) (isset($fila['count']) ? $fila['count'] : 0);

            return self::publica(['page' => $page]);

        } catch (Exception $e) {
            return Response::serverError($e->getMessage());
        }
    }

    /**
     * Los productos de un grupo que se pueden comprar: ni ocultos, ni
     * borrados, ni sin archivo (ProductosDigitales::CONDICION_EN_VENTA).
     */
    private static function productosEnVenta($db, $groupId)
    {
        $productos = [];

        foreach (ProductosDigitales::publicosDelGrupo($db, $groupId) as $fila) {
            $productos[] = self::productoPublico($fila);
        }

        return $productos;
    }

    /** Una fila de producto reducida a CAMPOS_DE_PRODUCTO, con los tipos que espera el frontend. */
    private static function productoPublico(array $fila)
    {
        $producto = [];

        foreach (self::CAMPOS_DE_PRODUCTO as $campo) {
            $producto[$campo] = isset($fila[$campo]) ? $fila[$campo] : null;
        }

        $producto['id'] = (int) $producto['id'];
        $producto['precio'] = round((float) $producto['precio'], 2);
        $producto['archivo_bytes'] = $producto['archivo_bytes'] === null ? null : (int) $producto['archivo_bytes'];
        $producto['tipo'] = ProductosFisicos::esFisico($fila) ? 'fisico' : (OrdenesDeProductos::esCurso($fila) ? 'curso' : 'digital');

        if ($producto['tipo'] === 'fisico') {
            $producto += self::loDeUnFisico($fila);
        }

        return $producto;
    }

    /**
     * Lo que sale de un físico (#42): las formas de entrega, las características para
     * elegir y qué está agotado. Las cantidades de stock no salen: a quien
     * compra le alcanza con saber si hay o no.
     */
    private static function loDeUnFisico(array $fila)
    {
        $agotadas = [];

        foreach (isset($fila['variantes']) ? $fila['variantes'] : [] as $v) {
            if ($v['stock'] !== null && (int) $v['stock'] <= 0) {
                $agotadas[] = $v['clave'];
            }
        }

        return [
            'costo_envio' => round((float) (isset($fila['costo_envio']) ? $fila['costo_envio'] : 0), 2),
            'zona_envio' => isset($fila['zona_envio']) ? $fila['zona_envio'] : null,
            // Cómo se puede recibir (#53) y, si se retira, dónde: es un dato de
            // quien vende, público como la ubicación de un evento.
            'formas_entrega' => ProductosFisicos::formasDeEntrega($fila),
            'retiro' => ProductosFisicos::retiro($fila),
            'caracteristicas' => isset($fila['caracteristicas']) ? $fila['caracteristicas'] : [],
            'agotadas' => $agotadas,
            'agotado' => !empty($fila['agotado']),
        ];
    }

    /** La página pública sólo muestra eventos futuros. */
    private static function eventosVigentes($db, $groupId)
    {
        // >= y no >: un evento de hoy a las 20:30 todavía no pasó. Con > la
        // página se vaciaba el mismo día del show.
        $hoy = Fechas::hoy();

        $stmt = $db->prepare("
            SELECT *, (event_date IS NOT NULL AND event_date < ?) as event_due
            FROM links
            WHERE group_id = ? AND event_date >= ?
            ORDER BY event_date, id
        ");
        $stmt->execute([$hoy, $groupId, $hoy]);

        return self::completarEventos($db, $stmt->fetchAll());
    }

    private static function eventosColaborados($db, $groupId)
    {
        $stmt = $db->prepare("
            SELECT l.*, 1 as is_collaborated, ec.id as collaboration_id,
                rp.id as source_page_id, rp.title as source_page_title,
                rp.url_slug as source_page_slug, rp.profile_image as source_page_image,
                -- El pixel de la página dueña del evento: las entradas las
                -- vende ella, así que la compra se mide en su cuenta y no en
                -- la de la página que lo está mostrando.
                rp.meta_pixel_id as source_page_pixel,
                (l.event_date IS NOT NULL AND l.event_date < ?) as event_due
            FROM event_collaborations ec
            JOIN links l ON ec.link_id = l.id
            JOIN pages rp ON ec.requester_page_id = rp.id
            WHERE ec.collaborator_group_id = ? AND ec.status = 'accepted'
                AND (l.event_date IS NULL OR l.event_date >= ?)
            ORDER BY l.event_date, l.id
        ");
        $hoy = Fechas::hoy();
        $stmt->execute([$hoy, $groupId, $hoy]);

        return self::completarEventos($db, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Lo que hay que agregarle a un evento recién salido de la base para que
     * la página lo pueda dibujar entero.
     *
     * Es un solo lugar a propósito. Antes cada consulta lo armaba por su
     * cuenta y la de eventos colaborados se olvidaba de la disponibilidad: el
     * mismo show ofrecía el botón de reservar en la página que lo organiza y
     * no en la que colabora. Una consulta nueva que pase por acá no se lo
     * puede olvidar, y el evento sale igual venga de donde venga.
     */
    private static function completarEvento($db, array $evento)
    {
        // Quiénes lo hacen entre varios. La ficha los muestra bajo el título.
        $evento['collaborators'] = self::colaboradoresDe($db, $evento['id']);

        // Si vende entradas, la ficha ofrece la compra interna en lugar del
        // link que tenga cargado.
        $evento['entradas'] = Entradas::disponibilidad($db, $evento['id']);

        // "Gratis" o "Desde $X": de la venta si vende acá, si no del precio
        // que se cargó. Sale de la disponibilidad, sin otra consulta.
        $evento['precio_referencia'] = PrecioDeReferencia::deEvento($evento, $evento['entradas']);

        return $evento;
    }

    /** completarEvento() sobre una lista. */
    private static function completarEventos($db, array $eventos)
    {
        foreach ($eventos as $i => $evento) {
            $eventos[$i] = self::completarEvento($db, $evento);
        }

        return $eventos;
    }

    private static function colaboradoresDe($db, $linkId)
    {
        $stmt = $db->prepare('
            SELECT p.id as page_id, p.title as page_title, p.url_slug as page_slug, p.profile_image as page_image
            FROM event_collaborations ec
            JOIN pages p ON ec.collaborator_page_id = p.id
            WHERE ec.link_id = ? AND ec.status = "accepted"
        ');
        $stmt->execute([$linkId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    // ------------------------------------------------------------------ event

    public static function event($db, Request $req)
    {
        $eventId = (int) $req->param('id');

        if (!$eventId) {
            return Response::error(400, 'ID de evento requerido');
        }

        $stmt = $db->prepare('
            SELECT
                l.id,
                l.text,
                l.description,
                l.image_url,
                l.url,
                l.url_text,
                l.event_date,
                l.event_time,
                l.event_address,
                l.event_latitude,
                l.event_longitude,
                l.event_maps_url,
                l.precio_desde,
                p.id as page_id,
                p.title as page_title,
                p.url_slug as page_slug,
                p.profile_image as page_image,
                -- Los colores de la página: el detalle de un evento se ve
                -- aparte pero es de esa página, no de Rezonar. Sin esto se
                -- dibujaba blanco con el verde nuestro, y quien llegaba por un
                -- enlace directo no reconocía de quién era la fecha.
                p.primary_color,
                p.secondary_color,
                p.card_color,
                p.title_color,
                p.background_color,
                p.text_color,
                p.template,
                p.background_image,
                -- El pixel de la página: el detalle de un evento es una
                -- pantalla suya, y quien anuncia el show necesita medirla.
                p.meta_pixel_id
            FROM links l
            JOIN link_groups lg ON l.group_id = lg.id
            JOIN pages p ON lg.page_id = p.id
            WHERE l.id = ? AND lg.type = \'eventos\'
        ');
        $stmt->execute([$eventId]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$event) {
            return Response::notFound('Evento no encontrado');
        }

        return self::publica(['event' => self::completarEvento($db, $event)]);
    }

    // --------------------------------------------------------------- producto

    /**
     * Un producto digital por el id de su link, para /producto/:id: el link
     * que el organizador comparte por WhatsApp o redes.
     *
     * Sólo si está en venta (ProductosDigitales::CONDICION_EN_VENTA). Uno que
     * no existe, oculto, borrado o sin archivo da el mismo 404 con el mismo
     * mensaje: desde afuera no se distingue cuál de todos es.
     */
    public static function producto($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $id = (int) $req->param('id');

        if ($id <= 0) {
            return Response::error(400, 'ID de producto requerido');
        }

        $stmt = $db->prepare('
            SELECT l.*, ' . ProductosDigitales::COLUMNAS_PUBLICAS . ',
                p.title as page_title,
                p.url_slug as page_slug,
                p.profile_image as page_image,
                p.primary_color,
                p.secondary_color,
                p.card_color,
                p.title_color,
                p.background_color,
                p.text_color,
                p.template,
                p.background_image
            FROM links l
            INNER JOIN digital_products dp ON dp.link_id = l.id
            INNER JOIN link_groups lg ON lg.id = l.group_id
            INNER JOIN pages p ON p.id = lg.page_id
            WHERE l.id = ? AND lg.type = \'productos\' AND ' . ProductosDigitales::CONDICION_EN_VENTA . '
        ');
        $stmt->execute([$id]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$fila) {
            return Response::notFound(ProductosDigitales::MENSAJE_NO_DISPONIBLE);
        }

        $producto = self::productoPublico(ProductosFisicos::completar($db, [$fila])[0]);

        foreach (self::CAMPOS_DE_PAGINA_DEL_PRODUCTO as $campo) {
            $producto[$campo] = isset($fila[$campo]) ? $fila[$campo] : null;
        }

        return self::publica(['producto' => $producto]);
    }

    // ----------------------------------------------------------------- events

    /** Eventos en un rango de fechas; por defecto los próximos 30 días. */
    public static function events($db, Request $req)
    {
        list($inicioPorDefecto, $finPorDefecto) = self::rangoPorDefecto();

        $start = $req->param('start', $inicioPorDefecto);
        $end = $req->param('end', $finPorDefecto);

        $stmt = $db->prepare('
          SELECT
            l.id,
            l.text as title,
            l.description,
            l.event_date,
            l.event_time,
            l.event_address as location,
            ' . PrecioDeReferencia::COLUMNA . ',
            p.url_slug as slug,
            p.title as page_title
          FROM links l
          JOIN link_groups lg ON l.group_id = lg.id
          JOIN pages p ON lg.page_id = p.id
          ' . PrecioDeReferencia::JOIN . '
          WHERE lg.type = "eventos"
          AND l.event_date IS NOT NULL
          AND l.event_date BETWEEN ? AND ?
          ORDER BY l.event_date ASC, l.event_time ASC
        ');
        $stmt->execute([$start, $end]);

        return self::publica(['events' => PrecioDeReferencia::completar($stmt->fetchAll())]);
    }

    /**
     * Fechas ISO de inicio y fin del rango por defecto: desde hoy en
     * Argentina. Con la fecha del servidor (UTC), después de las 21 el rango
     * arrancaba mañana y los shows de esa noche no salían.
     *
     * @param string|null $hoy Y-m-d, para los tests
     * @return array{0: string, 1: string}
     */
    public static function rangoPorDefecto($hoy = null)
    {
        $hoy = $hoy === null ? Fechas::hoy() : $hoy;

        return [$hoy, Fechas::sumarDias($hoy, self::DIAS_RANGO_EVENTOS)];
    }

    // -------------------------------------------------------------- followers

    public static function followers($db, Request $req)
    {
        $pageId = (int) $req->param('page_id');

        if (!$pageId) {
            return Response::error(400, 'ID de página requerido');
        }

        $stmt = $db->prepare('SELECT id FROM pages WHERE id = ?');
        $stmt->execute([$pageId]);

        if (!$stmt->fetch()) {
            return Response::notFound('Página no encontrada');
        }

        // Quién sigue a una página se ve por su página pública, si tiene;
        // si no, sólo que alguien la sigue. El mail de cada seguidor salía
        // acá para cualquiera que tuviera el id de la página.
        $stmt = $db->prepare('
            SELECT
                (SELECT title FROM pages WHERE user_id = u.id ORDER BY id ASC LIMIT 1) as page_title,
                (SELECT url_slug FROM pages WHERE user_id = u.id ORDER BY id ASC LIMIT 1) as page_slug,
                pf.created_at as followed_at
            FROM page_followers pf
            JOIN users u ON pf.user_id = u.id
            WHERE pf.page_id = ?
            ORDER BY pf.created_at DESC
        ');
        $stmt->execute([$pageId]);

        return self::publica(['followers' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    // ---------------------------------------------------------- recent-pages

    public static function recentPages($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        try {
            $stmt = $db->prepare('
                SELECT p.*,
                       (SELECT COUNT(*) FROM page_followers pf WHERE pf.page_id = p.id) as follower_count
                FROM pages p
                ORDER BY p.created_at DESC
                LIMIT ' . self::LIMITE_PAGINAS_RECIENTES . '
            ');
            $stmt->execute();

            return self::publica(['pages' => $stmt->fetchAll()]);

        } catch (Exception $e) {
            return Response::serverError($e->getMessage());
        }
    }

    // --------------------------------------------------------- recent-events

    /**
     * Los próximos eventos de toda la plataforma.
     *
     * ?precio=gratis|hasta:25000 filtra en la consulta y no después: la lista
     * viene recortada a LIMITE_EVENTOS_RECIENTES, y filtrar lo que llegó
     * dejaría afuera los gratis que no entraron en el recorte.
     */
    public static function recentEvents($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $precio = PrecioDeReferencia::filtro($req->param('precio'));

        if (!$precio['ok']) {
            return Response::error(400, PrecioDeReferencia::ERROR_FILTRO);
        }

        list($porPrecio, $params) = PrecioDeReferencia::condicion($precio['filtro']);

        try {
            $stmt = $db->prepare("
                SELECT l.*, lg.page_id, p.url_slug as page_slug, p.title as page_title,
                       p.profile_image as page_image,
                       " . PrecioDeReferencia::COLUMNA . ", " . PrecioDeReferencia::VENDE . "
                FROM links l
                JOIN link_groups lg ON l.group_id = lg.id
                JOIN pages p ON lg.page_id = p.id
                " . PrecioDeReferencia::JOIN . "
                WHERE lg.type = 'eventos'
                  AND l.event_date IS NOT NULL
                  AND l.event_date >= '" . Fechas::hoy() . "'
                  " . ($porPrecio === '' ? '' : 'AND ' . $porPrecio) . "
                ORDER BY l.event_date ASC, l.event_time ASC
                LIMIT " . self::LIMITE_EVENTOS_RECIENTES . "
            ");
            $stmt->execute($params);

            // Con la disponibilidad, la tarjeta ofrece la compra sin pasar
            // por la ficha del evento.
            $eventos = Entradas::enListado($db, PrecioDeReferencia::completar($stmt->fetchAll()));

            return self::publica(['events' => $eventos]);

        } catch (Exception $e) {
            return Response::serverError($e->getMessage());
        }
    }

    // ----------------------------------------------------------------- search

    /** Busca páginas y eventos futuros; devuelve ambos tipos en una sola lista. */
    public static function search($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $query = trim((string) $req->param('q', ''));

        // Con menos de dos caracteres el LIKE devolvería casi todo el catálogo.
        if (strlen($query) < self::MIN_LONGITUD_BUSQUEDA) {
            return Response::ok(['results' => []]);
        }

        try {
            $termino = '%' . $query . '%';
            $results = [];

            $stmt = $db->prepare('
                SELECT p.id, p.title, p.description, p.url_slug as slug, p.profile_image,
                       (SELECT COUNT(*) FROM page_followers pf WHERE pf.page_id = p.id) as follower_count
                FROM pages p
                WHERE p.title LIKE ? OR p.description LIKE ?
                ORDER BY p.created_at DESC
                LIMIT ' . self::LIMITE_RESULTADOS_BUSQUEDA . '
            ');
            $stmt->execute([$termino, $termino]);

            foreach ($stmt->fetchAll() as $page) {
                $page['type'] = 'page';
                $results[] = $page;
            }

            $stmt = $db->prepare("
                SELECT l.id, l.text as title, l.description, l.image_url, l.event_date as item_date,
                       l.event_time, l.event_address, l.url, l.url_text, p.url_slug as slug,
                       " . PrecioDeReferencia::COLUMNA . ", " . PrecioDeReferencia::VENDE . "
                FROM links l
                JOIN link_groups lg ON l.group_id = lg.id
                JOIN pages p ON lg.page_id = p.id
                " . PrecioDeReferencia::JOIN . "
                WHERE lg.type = 'eventos'
                  AND l.event_date >= '" . Fechas::hoy() . "'
                  AND (l.text LIKE ? OR l.description LIKE ? OR l.event_address LIKE ?)
                ORDER BY l.event_date ASC
                LIMIT " . self::LIMITE_RESULTADOS_BUSQUEDA . "
            ");
            $stmt->execute([$termino, $termino, $termino]);

            foreach (Entradas::enListado($db, PrecioDeReferencia::completar($stmt->fetchAll())) as $event) {
                $event['type'] = 'event';
                $results[] = $event;
            }

            return self::publica(['results' => $results]);

        } catch (Exception $e) {
            return Response::serverError($e->getMessage());
        }
    }

    /**
     * Un 200 de endpoint público: sin mails, teléfonos ni ids de usuarios,
     * aunque una consulta con p.* o SELECT * los haya traído
     * (DatosPersonales).
     */
    private static function publica(array $cuerpo)
    {
        return Response::ok(DatosPersonales::quitar($cuerpo));
    }

    // ----------------------------------------------------------------- costos

    /**
     * Lo que se descuenta de cada entrada vendida, para quien todavía no tiene
     * cuenta. Quien está pensando si vender por acá tiene que poder hacer la
     * cuenta antes de registrarse, no después. Sale de la misma configuración
     * que se usa al cobrar, así que el número publicado es el que se aplica.
     */
    public static function costos($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        return Response::ok([
            'comision'    => Comision::porcentaje(),
            'mercadopago' => Comision::mercadoPago(),
            // Las tasas con las que se le suman las comisiones a quien compra
            // cuando el organizador lo elige, o null si la función está
            // apagada. Sólo informativo: la página de precios repite con
            // ellas la cuenta del checkout (utils/cargos.js) para el ejemplo.
            'cargos'      => CargosAlComprador::tasas(),
        ]);
    }
}
