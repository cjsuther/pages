<?php

/**
 * Cursos: el contenido (curso → módulos → lecciones) y el producto con el que
 * se venden.
 *
 * Un curso pertenece a una página (la creadora) y se vende con una fila de
 * digital_products con tipo = 'curso', uno a uno. El producto se crea junto
 * con el curso, como un link más del grupo "productos" de la página: así el
 * precio vive en un solo lugar (digital_products.precio), el checkout es el de
 * cualquier producto y en el linktree aparece como un producto más. Mientras
 * el curso no está publicado, el producto no está en venta
 * (ProductosDigitales::CONDICION_EN_VENTA lo mira).
 *
 * El video de cada lección vive en la cuenta del creador (YouTube o Vimeo):
 * acá sólo el servicio y el id normalizado (+ el hash de Vimeo y el link como
 * lo pegó). El link pegado lo normaliza Videos::analizar; lo que se guarda se
 * valida siempre contra la forma del servicio, para que nunca llegue al
 * navegador algo con lo que se pueda armar un iframe a otro lado.
 */
class Cursos
{
    const MENSAJE_PORTADA_AJENA = 'La portada tiene que ser una imagen subida a Rezon.ar: no se aceptan links a imágenes de otros sitios.';

    const ESTADOS = ['borrador', 'publicado', 'archivado'];

    const TIPOS_DE_LECCION = ['video', 'texto', 'archivo', 'evaluacion'];

    /** Los servicios de video aceptados y la forma de su id. */
    const PROVEEDORES = [
        'youtube' => '/^[A-Za-z0-9_-]{11}$/',
        'vimeo'   => '/^[0-9]{1,15}$/',
    ];

    const LARGO_TITULO = 200;
    const LARGO_SLUG = 120;
    const LARGO_URL = 500;
    const LARGO_DESCRIPCION = 20000;
    const LARGO_CONTENIDO = 200000;

    /** Diez años: más que eso es "de por vida", que se dice dejándolo vacío. */
    const ACCESO_DIAS_MAXIMO = 3650;

    /** Con qué título se crea el grupo de productos si la página no tiene ninguno. */
    const TITULO_DEL_GRUPO = 'Cursos';

    const ERROR_SIN_PRODUCTO = 'El producto del curso se borró de la página: indicá el precio para volver a ponerlo a la venta.';

    const ERROR_SIN_LECCIONES = 'El curso tiene que tener al menos una lección para publicarse.';

    // ------------------------------------------------------------ validación

    /**
     * Los datos de un curso que vienen del cuerpo, validados.
     *
     * Con $parcial (editar) sólo se miran los campos que llegan; al crear,
     * el título es obligatorio.
     *
     * @return array [datos, error]
     */
    public static function datosDelCurso(array $body, $parcial = false)
    {
        $datos = [];

        if (!$parcial || array_key_exists('titulo', $body)) {
            $titulo = self::textoLimpio(isset($body['titulo']) ? $body['titulo'] : null);

            if ($titulo === '') {
                return [null, 'El título es obligatorio.'];
            }

            if (self::largo($titulo) > self::LARGO_TITULO) {
                return [null, 'El título puede tener hasta ' . self::LARGO_TITULO . ' caracteres.'];
            }

            $datos['titulo'] = $titulo;
        }

        if (array_key_exists('descripcion', $body)) {
            $descripcion = self::textoLimpio($body['descripcion'], false);

            if (self::largo($descripcion) > self::LARGO_DESCRIPCION) {
                return [null, 'La descripción es demasiado larga.'];
            }

            $datos['descripcion'] = $descripcion === '' ? null : $descripcion;
        }

        if (array_key_exists('portada_url', $body)) {
            $portada = self::textoLimpio($body['portada_url']);

            if ($portada !== '' && self::portadaPropia($portada) === null) {
                return [null, self::MENSAJE_PORTADA_AJENA];
            }

            $datos['portada_url'] = $portada === '' ? null : $portada;
        }

        if (array_key_exists('slug', $body) && $body['slug'] !== null && $body['slug'] !== '') {
            $slug = is_string($body['slug']) ? strtolower(trim($body['slug'])) : '';

            if (!self::slugValido($slug)) {
                return [null, 'La dirección del curso sólo puede tener letras minúsculas, números y guiones.'];
            }

            $datos['slug'] = $slug;
        }

        if (array_key_exists('acceso_dias', $body)) {
            $dias = $body['acceso_dias'];

            if ($dias === null || $dias === '') {
                $datos['acceso_dias'] = null;
            } elseif ((is_int($dias) || (is_string($dias) && ctype_digit($dias))) && (int) $dias >= 1
                && (int) $dias <= self::ACCESO_DIAS_MAXIMO) {
                $datos['acceso_dias'] = (int) $dias;
            } else {
                return [null, 'La duración del acceso tiene que ser de 1 a ' . self::ACCESO_DIAS_MAXIMO
                    . ' días, o quedar vacía para que sea de por vida.'];
            }
        }

        if (array_key_exists('cargos_al_comprador', $body)) {
            $datos['cargos_al_comprador'] = self::esVerdadero($body['cargos_al_comprador']) ? 1 : 0;
        }

        if (array_key_exists('permitir_adelantar', $body)) {
            $datos['permitir_adelantar'] = self::esVerdadero($body['permitir_adelantar']) ? 1 : 0;
        }

        if (array_key_exists('precio', $body)) {
            $precio = ProductosDigitales::precio($body['precio']);

            if ($precio === null) {
                return [null, 'El precio tiene que ser un número igual o mayor que 0.'];
            }

            $datos['precio'] = $precio;
        }

        return [$datos, null];
    }

    /** @return array [datos, error] */
    public static function datosDelModulo(array $body, $parcial = false)
    {
        $datos = [];

        if (!$parcial || array_key_exists('titulo', $body)) {
            $titulo = self::textoLimpio(isset($body['titulo']) ? $body['titulo'] : null);

            if ($titulo === '' || self::largo($titulo) > self::LARGO_TITULO) {
                return [null, 'El título del módulo es obligatorio y puede tener hasta ' . self::LARGO_TITULO . ' caracteres.'];
            }

            $datos['titulo'] = $titulo;
        }

        if (array_key_exists('orden', $body)) {
            if (!is_numeric($body['orden'])) {
                return [null, 'El orden tiene que ser un número.'];
            }

            $datos['orden'] = (int) $body['orden'];
        }

        return [$datos, null];
    }

    /**
     * Los datos de una lección. El video llega como el link que pegó el
     * creador ("video": "https://youtu.be/…") o ya separado en servicio + id
     * (+ hash) y el link original.
     *
     * @param array|null $actual la lección que se edita, para validar el tipo
     * @return array [datos, error]
     */
    public static function datosDeLaLeccion(array $body, ?array $actual = null)
    {
        $parcial = $actual !== null;
        $datos = [];

        if (!$parcial || array_key_exists('titulo', $body)) {
            $titulo = self::textoLimpio(isset($body['titulo']) ? $body['titulo'] : null);

            if ($titulo === '' || self::largo($titulo) > self::LARGO_TITULO) {
                return [null, 'El título de la lección es obligatorio y puede tener hasta ' . self::LARGO_TITULO . ' caracteres.'];
            }

            $datos['titulo'] = $titulo;
        }

        if (!$parcial || array_key_exists('tipo', $body)) {
            $tipo = isset($body['tipo']) && $body['tipo'] !== '' ? $body['tipo'] : 'video';

            if (!in_array($tipo, self::TIPOS_DE_LECCION, true)) {
                return [null, 'El tipo de lección tiene que ser video, texto, archivo o evaluación.'];
            }

            $datos['tipo'] = $tipo;
        }

        if (array_key_exists('contenido', $body)) {
            $contenido = self::textoLimpio($body['contenido'], false);

            if (self::largo($contenido) > self::LARGO_CONTENIDO) {
                return [null, 'El texto de la lección es demasiado largo.'];
            }

            $datos['contenido'] = $contenido === '' ? null : $contenido;
        }

        if (array_key_exists('orden', $body)) {
            if (!is_numeric($body['orden'])) {
                return [null, 'El orden tiene que ser un número.'];
            }

            $datos['orden'] = (int) $body['orden'];
        }

        if (array_key_exists('vista_previa', $body)) {
            $datos['vista_previa'] = self::esVerdadero($body['vista_previa']) ? 1 : 0;
        }

        if (array_key_exists('duracion_seg', $body)) {
            $duracion = $body['duracion_seg'];

            if ($duracion === null || $duracion === '') {
                $datos['duracion_seg'] = null;
            } elseif (is_numeric($duracion) && (int) $duracion >= 0 && (int) $duracion <= 86400) {
                $datos['duracion_seg'] = (int) $duracion;
            } else {
                return [null, 'La duración tiene que ser de 0 a 86400 segundos.'];
            }
        }

        if (array_key_exists('video', $body)) {
            list($video, $error) = self::video($body['video']);

            if ($error !== null) {
                return [null, $error];
            }

            $datos += $video;
        }

        return [$datos, null];
    }

    /**
     * El video de una lección: null lo quita; si no, proveedor e id
     * obligatorios y con la forma de su servicio.
     *
     * @return array [columnas, error]
     */
    public static function video($valor)
    {
        $vacio = [
            'video_proveedor' => null, 'video_id' => null, 'video_hash' => null, 'video_url' => null,
            'video_titulo' => null, 'video_miniatura' => null,
            'video_estado' => null, 'video_verificado_en' => null, 'video_error' => null, 'video_aviso_en' => null,
        ];

        if ($valor === null || $valor === '') {
            return [$vacio, null];
        }

        // El link tal como lo pegó el creador.
        if (is_string($valor)) {
            try {
                $video = Videos::analizar($valor);
            } catch (VideoInvalido $e) {
                return [null, $e->getMessage()];
            }

            $valor = $video;
        }

        if (!is_array($valor)) {
            return [null, 'El video tiene que tener proveedor e id.'];
        }

        $proveedor = isset($valor['proveedor']) && is_string($valor['proveedor']) ? strtolower(trim($valor['proveedor'])) : '';
        $id = isset($valor['id']) && (is_string($valor['id']) || is_int($valor['id'])) ? trim((string) $valor['id']) : '';

        if (!isset(self::PROVEEDORES[$proveedor])) {
            return [null, 'El video tiene que ser de YouTube o Vimeo.'];
        }

        if (preg_match(self::PROVEEDORES[$proveedor], $id) !== 1) {
            return [null, 'El id del video no es válido.'];
        }

        $hash = isset($valor['hash']) && is_string($valor['hash']) ? trim($valor['hash']) : '';

        if ($hash !== '' && ($proveedor !== 'vimeo' || preg_match('/^[A-Za-z0-9]{1,64}$/', $hash) !== 1)) {
            return [null, 'El hash del video no es válido.'];
        }

        $url = isset($valor['url']) && is_string($valor['url']) ? trim($valor['url']) : '';

        if ($url !== '' && !self::esUrlSegura($url)) {
            return [null, 'El link del video tiene que ser https://.'];
        }

        return [[
            'video_proveedor' => $proveedor,
            'video_id'        => $id,
            'video_hash'      => $hash === '' ? null : $hash,
            'video_url'       => $url === '' ? null : $url,
            'video_titulo'    => null,
            'video_miniatura' => null,
            // Cambió el video: hay que volver a comprobarlo
            // (VideosDeCursos::verificarAlGuardar, el editor o el cron).
            'video_estado'        => 'sin_verificar',
            'video_verificado_en' => null,
            'video_error'         => null,
            'video_aviso_en'      => null,
        ], null];
    }

    /**
     * Si los datos validados traen el mismo video que ya tiene la lección
     * (mismo servicio, id y hash): volver a guardar el link no tiene que
     * borrar su verificación.
     */
    public static function mismoVideo(array $datos, array $leccion)
    {
        return array_key_exists('video_id', $datos) && $datos['video_id'] !== null
            && $datos['video_proveedor'] === $leccion['video_proveedor']
            && $datos['video_id'] === $leccion['video_id']
            && $datos['video_hash'] === $leccion['video_hash'];
    }

    public static function slugValido($slug)
    {
        return is_string($slug) && strlen($slug) <= self::LARGO_SLUG
            && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1;
    }

    /** "Guitarra para empezar!" → "guitarra-para-empezar". */
    public static function slugDe($texto)
    {
        $texto = (string) $texto;

        if (function_exists('iconv')) {
            $ascii = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $texto);
            $texto = $ascii === false ? $texto : $ascii;
        }

        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($texto)), '-');
        $slug = substr($slug, 0, 100);

        return trim($slug, '-') === '' ? 'curso' : trim($slug, '-');
    }

    // ----------------------------------------------------------------- base

    /** Un curso por id (sin los borrados), o null. */
    public static function porId($db, $id)
    {
        $stmt = $db->prepare('SELECT * FROM courses WHERE id = ? AND borrado_en IS NULL');
        $stmt->execute([(int) $id]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    /** Un curso por su dirección (sin los borrados), o null. */
    public static function porSlug($db, $slug)
    {
        if (!self::slugValido($slug)) {
            return null;
        }

        $stmt = $db->prepare('SELECT * FROM courses WHERE slug = ? AND borrado_en IS NULL');
        $stmt->execute([$slug]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    /** El curso que se vende con ese producto, o null. */
    public static function delProducto($db, $productoId)
    {
        $stmt = $db->prepare('SELECT * FROM courses WHERE product_id = ? AND borrado_en IS NULL');
        $stmt->execute([(int) $productoId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    /** Los cursos de una página, con su precio, para el creador. */
    public static function deLaPagina($db, $pageId)
    {
        $stmt = $db->prepare('
            SELECT c.*, dp.precio, dp.link_id, dp.oculto
            FROM courses c
            LEFT JOIN digital_products dp ON dp.id = c.product_id
            WHERE c.page_id = ? AND c.borrado_en IS NULL
            ORDER BY c.id DESC
        ');
        $stmt->execute([(int) $pageId]);

        return array_map([self::class, 'paraElCreador'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Un curso con su precio, para el creador. */
    public static function conPrecio($db, $id)
    {
        $stmt = $db->prepare('
            SELECT c.*, dp.precio, dp.link_id, dp.oculto
            FROM courses c
            LEFT JOIN digital_products dp ON dp.id = c.product_id
            WHERE c.id = ? AND c.borrado_en IS NULL
        ');
        $stmt->execute([(int) $id]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : self::paraElCreador($fila);
    }

    private static function paraElCreador(array $fila)
    {
        return [
            'id'                  => (int) $fila['id'],
            'page_id'             => $fila['page_id'] === null ? null : (int) $fila['page_id'],
            'product_id'          => $fila['product_id'] === null ? null : (int) $fila['product_id'],
            'link_id'             => isset($fila['link_id']) && $fila['link_id'] !== null ? (int) $fila['link_id'] : null,
            'slug'                => $fila['slug'],
            'titulo'              => $fila['titulo'],
            'descripcion'         => $fila['descripcion'],
            'portada_url'         => self::portadaPropia($fila['portada_url']),
            'estado'              => $fila['estado'],
            'precio'              => isset($fila['precio']) && $fila['precio'] !== null ? round((float) $fila['precio'], 2) : null,
            'acceso_dias'         => $fila['acceso_dias'] === null ? null : (int) $fila['acceso_dias'],
            'cargos_al_comprador' => !empty($fila['cargos_al_comprador']),
            'permitir_adelantar'  => !empty($fila['permitir_adelantar']),
            'url'                 => self::url($fila['slug']),
            'publicado_en'        => $fila['publicado_en'],
        ];
    }

    /** Dónde lo ve el alumno. */
    public static function url($slug)
    {
        $base = defined('CURSOS_URL') ? CURSOS_URL : OAuth::RECURSO_CURSOS;

        return rtrim($base, '/') . '/c/' . $slug;
    }

    /** Dónde lo edita el creador. */
    public static function urlDelEditor($id)
    {
        $base = defined('CURSOS_URL') ? CURSOS_URL : OAuth::RECURSO_CURSOS;

        return rtrim($base, '/') . '/admin/cursos/' . (int) $id;
    }

    // --------------------------------------------------------- crear/editar

    /**
     * Crea el curso (borrador) y su producto, en una transacción.
     *
     * El producto es un link del grupo "productos" que se indique (tiene que
     * ser de la página) o, si no se indica, del primero de la página; si la
     * página no tiene ninguno, se crea uno. Devuelve el id del curso, o un
     * mensaje de error (string) si el grupo no sirve.
     *
     * @return int|string
     */
    public static function crear($db, $pageId, array $datos, $grupoId = null)
    {
        $db->beginTransaction();

        try {
            $grupo = self::grupoDeProductos($db, $pageId, $grupoId);

            if (is_string($grupo)) {
                $db->rollBack();

                return $grupo;
            }

            $productoId = self::crearProducto($db, $grupo, $datos);
            $slug = self::slugLibre($db, isset($datos['slug']) ? $datos['slug'] : self::slugDe($datos['titulo']),
                isset($datos['slug']));

            if ($slug === null) {
                $db->rollBack();

                return 'Ya hay un curso con esa dirección. Probá con otra.';
            }

            $stmt = $db->prepare('
                INSERT INTO courses (page_id, product_id, slug, titulo, descripcion, portada_url, acceso_dias, cargos_al_comprador)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $stmt->execute([
                (int) $pageId,
                $productoId,
                $slug,
                $datos['titulo'],
                isset($datos['descripcion']) ? $datos['descripcion'] : null,
                isset($datos['portada_url']) ? $datos['portada_url'] : null,
                isset($datos['acceso_dias']) ? $datos['acceso_dias'] : null,
                isset($datos['cargos_al_comprador']) ? $datos['cargos_al_comprador'] : 0,
            ]);
            $id = (int) $db->lastInsertId();

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }

        return $id;
    }

    /**
     * Edita un curso. El título, la portada y el precio van también al
     * producto (al link del linktree). Si el producto se había borrado, lo
     * que es del producto se ignora: se recrea al publicar.
     *
     * @return string|null error
     */
    public static function actualizar($db, array $curso, array $datos)
    {
        $columnas = [];
        $valores = [];

        foreach (['titulo', 'descripcion', 'portada_url', 'acceso_dias', 'cargos_al_comprador', 'permitir_adelantar', 'slug'] as $campo) {
            if (array_key_exists($campo, $datos)) {
                $columnas[] = $campo . ' = ?';
                $valores[] = $datos[$campo];
            }
        }

        if (isset($datos['slug']) && $datos['slug'] !== $curso['slug'] && self::slugOcupado($db, $datos['slug'], (int) $curso['id'])) {
            return 'Ya hay un curso con esa dirección. Probá con otra.';
        }

        $db->beginTransaction();

        try {
            if ($columnas) {
                $valores[] = (int) $curso['id'];
                $stmt = $db->prepare('UPDATE courses SET ' . implode(', ', $columnas) . ' WHERE id = ?');
                $stmt->execute($valores);
            }

            $linkId = self::linkDelProducto($db, $curso['product_id']);

            if ($linkId !== null) {
                if (array_key_exists('titulo', $datos)) {
                    $db->prepare('UPDATE links SET text = ? WHERE id = ?')->execute([$datos['titulo'], $linkId]);
                }

                if (array_key_exists('portada_url', $datos)) {
                    $db->prepare('UPDATE links SET image_url = ? WHERE id = ?')->execute([$datos['portada_url'], $linkId]);
                }

                if (array_key_exists('precio', $datos)) {
                    ProductosDigitales::guardarPrecio($db, $linkId, $datos['precio']);
                }

                ProductosDigitales::actualizarFoto($db, $linkId);
            }

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }

        return null;
    }

    /**
     * Publica un curso: tiene que tener al menos una lección. Si su producto
     * se borró (se borró el link en el editor de la página), se crea otro.
     *
     * @return string|null error
     */
    public static function publicar($db, array $curso, $grupoId = null, $precio = null)
    {
        if (self::cantidadDeLecciones($db, (int) $curso['id']) === 0) {
            return self::ERROR_SIN_LECCIONES;
        }

        $db->beginTransaction();

        try {
            if (self::linkDelProducto($db, $curso['product_id']) === null) {
                // Sin precio no se recrea: un curso pago no puede quedar
                // gratis porque alguien borró el link en el editor.
                if ($precio === null) {
                    $db->rollBack();

                    return self::ERROR_SIN_PRODUCTO;
                }

                $grupo = self::grupoDeProductos($db, (int) $curso['page_id'], $grupoId);

                if (is_string($grupo)) {
                    $db->rollBack();

                    return $grupo;
                }

                $productoId = self::crearProducto($db, $grupo, [
                    'titulo'      => $curso['titulo'],
                    'portada_url' => self::portadaPropia($curso['portada_url']),
                    'precio'      => $precio,
                ]);

                $db->prepare('UPDATE courses SET product_id = ? WHERE id = ?')->execute([$productoId, (int) $curso['id']]);
            }

            $db->prepare("
                UPDATE courses SET estado = 'publicado', publicado_en = COALESCE(publicado_en, NOW()) WHERE id = ?
            ")->execute([(int) $curso['id']]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }

        return null;
    }

    /**
     * Saca un curso de la venta (vuelve a borrador o queda archivado). Quien
     * ya lo compró sigue entrando: el acceso no depende del estado.
     */
    public static function cambiarEstado($db, $cursoId, $estado)
    {
        $db->prepare('UPDATE courses SET estado = ? WHERE id = ?')->execute([$estado, (int) $cursoId]);
    }

    /** El link vivo del producto del curso, o null si se borró. */
    private static function linkDelProducto($db, $productoId)
    {
        if ($productoId === null) {
            return null;
        }

        $stmt = $db->prepare('SELECT link_id FROM digital_products WHERE id = ? AND borrado_en IS NULL');
        $stmt->execute([(int) $productoId]);
        $linkId = $stmt->fetchColumn();

        return $linkId === false || $linkId === null ? null : (int) $linkId;
    }

    /**
     * El grupo "productos" donde va el link del curso.
     *
     * @return int|string id del grupo, o el error
     */
    private static function grupoDeProductos($db, $pageId, $grupoId)
    {
        if ($grupoId !== null && $grupoId !== '' && $grupoId !== 0) {
            $stmt = $db->prepare("SELECT id FROM link_groups WHERE id = ? AND page_id = ? AND type = 'productos'");
            $stmt->execute([(int) $grupoId, (int) $pageId]);
            $id = $stmt->fetchColumn();

            return $id === false ? 'Ese grupo no es un grupo de productos de la página.' : (int) $id;
        }

        $stmt = $db->prepare("SELECT id FROM link_groups WHERE page_id = ? AND type = 'productos' ORDER BY position, id LIMIT 1");
        $stmt->execute([(int) $pageId]);
        $id = $stmt->fetchColumn();

        if ($id !== false) {
            return (int) $id;
        }

        $stmt = $db->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM link_groups WHERE page_id = ?');
        $stmt->execute([(int) $pageId]);
        $posicion = (int) $stmt->fetchColumn();

        $stmt = $db->prepare("INSERT INTO link_groups (page_id, title, type, position) VALUES (?, ?, 'productos', ?)");
        $stmt->execute([(int) $pageId, self::TITULO_DEL_GRUPO, $posicion]);

        return (int) $db->lastInsertId();
    }

    /** El link y su fila de producto, tipo curso. Devuelve el id del producto. */
    private static function crearProducto($db, $grupoId, array $datos)
    {
        $stmt = $db->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM links WHERE group_id = ?');
        $stmt->execute([(int) $grupoId]);
        $posicion = (int) $stmt->fetchColumn();

        $stmt = $db->prepare('INSERT INTO links (group_id, url, text, image_url, position) VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([
            (int) $grupoId,
            '',
            $datos['titulo'],
            isset($datos['portada_url']) ? $datos['portada_url'] : null,
            $posicion,
        ]);
        $linkId = (int) $db->lastInsertId();

        ProductosDigitales::guardarPrecio($db, $linkId, isset($datos['precio']) ? $datos['precio'] : 0.0);
        $db->prepare("UPDATE digital_products SET tipo = 'curso' WHERE link_id = ?")->execute([$linkId]);
        ProductosDigitales::actualizarFoto($db, $linkId);

        $stmt = $db->prepare('SELECT id FROM digital_products WHERE link_id = ?');
        $stmt->execute([$linkId]);

        return (int) $stmt->fetchColumn();
    }

    /** Un slug que no use otro curso, o null si se pidió uno ocupado. */
    private static function slugLibre($db, $base, $exacto)
    {
        if (!self::slugOcupado($db, $base)) {
            return $base;
        }

        if ($exacto) {
            return null;
        }

        for ($i = 0; $i < 20; $i++) {
            $candidato = substr($base, 0, 100) . '-' . bin2hex(random_bytes(3));

            if (!self::slugOcupado($db, $candidato)) {
                return $candidato;
            }
        }

        throw new RuntimeException('No se encontró una dirección libre para el curso');
    }

    private static function slugOcupado($db, $slug, $salvo = 0)
    {
        $stmt = $db->prepare('SELECT 1 FROM courses WHERE slug = ? AND id <> ?');
        $stmt->execute([$slug, (int) $salvo]);

        return $stmt->fetchColumn() !== false;
    }

    // ---------------------------------------------------- módulos y lecciones

    public static function cantidadDeLecciones($db, $cursoId)
    {
        $stmt = $db->prepare('
            SELECT COUNT(*) FROM course_lessons l INNER JOIN course_modules m ON m.id = l.module_id WHERE m.course_id = ?
        ');
        $stmt->execute([(int) $cursoId]);

        return (int) $stmt->fetchColumn();
    }

    /** Un módulo con el curso al que pertenece (page_id incluido), o null. */
    public static function modulo($db, $moduloId)
    {
        $stmt = $db->prepare('
            SELECT m.*, c.page_id
            FROM course_modules m
            INNER JOIN courses c ON c.id = m.course_id AND c.borrado_en IS NULL
            WHERE m.id = ?
        ');
        $stmt->execute([(int) $moduloId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    /** Una lección con su curso (course_id, page_id, estado del curso), o null. */
    public static function leccion($db, $leccionId)
    {
        $stmt = $db->prepare('
            SELECT l.*, m.course_id, c.page_id, c.estado AS curso_estado, c.slug AS curso_slug,
                   c.permitir_adelantar AS curso_permitir_adelantar
            FROM course_lessons l
            INNER JOIN course_modules m ON m.id = l.module_id
            INNER JOIN courses c ON c.id = m.course_id AND c.borrado_en IS NULL
            WHERE l.id = ?
        ');
        $stmt->execute([(int) $leccionId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    public static function crearModulo($db, $cursoId, array $datos)
    {
        $orden = isset($datos['orden']) ? $datos['orden'] : self::siguienteOrden($db, 'course_modules', 'course_id', $cursoId);
        $stmt = $db->prepare('INSERT INTO course_modules (course_id, titulo, orden) VALUES (?, ?, ?)');
        $stmt->execute([(int) $cursoId, $datos['titulo'], $orden]);

        return (int) $db->lastInsertId();
    }

    public static function editarModulo($db, $moduloId, array $datos)
    {
        self::actualizarFila($db, 'course_modules', $moduloId, $datos, ['titulo', 'orden']);
    }

    public static function borrarModulo($db, $moduloId)
    {
        $db->prepare('DELETE FROM course_modules WHERE id = ?')->execute([(int) $moduloId]);
    }

    public static function crearLeccion($db, $moduloId, array $datos)
    {
        $datos += ['tipo' => 'video', 'contenido' => null, 'vista_previa' => 0, 'duracion_seg' => null];

        if (!isset($datos['orden'])) {
            $datos['orden'] = self::siguienteOrden($db, 'course_lessons', 'module_id', $moduloId);
        }

        $columnas = ['module_id'];
        $valores = [(int) $moduloId];

        foreach (self::COLUMNAS_DE_LECCION as $columna) {
            if (array_key_exists($columna, $datos)) {
                $columnas[] = $columna;
                $valores[] = $datos[$columna];
            }
        }

        $stmt = $db->prepare('INSERT INTO course_lessons (' . implode(', ', $columnas) . ') VALUES ('
            . implode(', ', array_fill(0, count($columnas), '?')) . ')');
        $stmt->execute($valores);

        return (int) $db->lastInsertId();
    }

    const COLUMNAS_DE_LECCION = [
        'titulo', 'tipo', 'contenido', 'orden', 'vista_previa', 'duracion_seg',
        'video_proveedor', 'video_id', 'video_hash', 'video_url', 'video_titulo', 'video_miniatura',
        'video_estado', 'video_verificado_en', 'video_error', 'video_aviso_en',
    ];

    public static function editarLeccion($db, $leccionId, array $datos)
    {
        self::actualizarFila($db, 'course_lessons', $leccionId, $datos, self::COLUMNAS_DE_LECCION);
    }

    public static function borrarLeccion($db, $leccionId)
    {
        $db->prepare('DELETE FROM course_lessons WHERE id = ?')->execute([(int) $leccionId]);
    }

    /**
     * El temario: módulos con sus lecciones, en orden.
     *
     * Con $completo (el creador, o un alumno con acceso a una lección) cada
     * lección trae su contenido; si no, sólo lo que se ve en el índice. El
     * video y el texto de una lección los da Cursos::contenidoDeLeccion.
     */
    public static function temario($db, $cursoId)
    {
        $stmt = $db->prepare('SELECT id, titulo, orden FROM course_modules WHERE course_id = ? ORDER BY orden, id');
        $stmt->execute([(int) $cursoId]);
        $modulos = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $modulos[(int) $m['id']] = [
                'id'        => (int) $m['id'],
                'titulo'    => $m['titulo'],
                'orden'     => (int) $m['orden'],
                'lecciones' => [],
            ];
        }

        if (!$modulos) {
            return [];
        }

        $stmt = $db->prepare('
            SELECT l.*
            FROM course_lessons l
            INNER JOIN course_modules m ON m.id = l.module_id
            WHERE m.course_id = ?
            ORDER BY l.orden, l.id
        ');
        $stmt->execute([(int) $cursoId]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $l) {
            $modulos[(int) $l['module_id']]['lecciones'][] = $l;
        }

        return array_values($modulos);
    }

    /** Lo que ve cualquiera en el índice de una lección: nunca el video ni el texto. */
    public static function leccionEnElIndice(array $l)
    {
        return [
            'id'           => (int) $l['id'],
            'titulo'       => $l['titulo'],
            'tipo'         => $l['tipo'],
            'orden'        => (int) $l['orden'],
            'vista_previa' => !empty($l['vista_previa']),
            'duracion_seg' => $l['duracion_seg'] === null ? null : (int) $l['duracion_seg'],
        ];
    }

    /** La lección entera: para el creador, o para un alumno que puede verla. */
    public static function leccionCompleta(array $l)
    {
        return self::leccionEnElIndice($l) + [
            'contenido' => $l['contenido'],
            'video'     => $l['video_proveedor'] === null ? null : [
                'proveedor' => $l['video_proveedor'],
                'id'        => $l['video_id'],
                'hash'      => $l['video_hash'],
                'estado'    => $l['video_estado'],
            ],
        ];
    }

    /** Lo mismo, más lo que sólo ve el creador (el link original y su estado). */
    public static function leccionParaElCreador(array $l)
    {
        $leccion = self::leccionCompleta($l);

        if ($leccion['video'] !== null) {
            $leccion['video'] += [
                'url'           => $l['video_url'],
                'titulo'        => isset($l['video_titulo']) ? $l['video_titulo'] : null,
                'miniatura'     => isset($l['video_miniatura']) ? $l['video_miniatura'] : null,
                'verificado_en' => $l['video_verificado_en'],
                'error'         => $l['video_error'],
                'mensaje'       => $l['video_estado'] === 'ok' ? null : Videos::mensaje($l['video_error']),
            ];
        }

        return $leccion;
    }

    // ---------------------------------------------------------------- internos

    private static function siguienteOrden($db, $tabla, $columna, $id)
    {
        $stmt = $db->prepare('SELECT COALESCE(MAX(orden), -1) + 1 FROM ' . $tabla . ' WHERE ' . $columna . ' = ?');
        $stmt->execute([(int) $id]);

        return (int) $stmt->fetchColumn();
    }

    /** UPDATE de las columnas permitidas que vengan en $datos. */
    private static function actualizarFila($db, $tabla, $id, array $datos, array $permitidas)
    {
        $columnas = [];
        $valores = [];

        foreach ($permitidas as $columna) {
            if (array_key_exists($columna, $datos)) {
                $columnas[] = $columna . ' = ?';
                $valores[] = $datos[$columna];
            }
        }

        if (!$columnas) {
            return;
        }

        $valores[] = (int) $id;
        $db->prepare('UPDATE ' . $tabla . ' SET ' . implode(', ', $columnas) . ' WHERE id = ?')->execute($valores);
    }

    /** Texto del cuerpo; lo que no es texto cuenta como vacío. Sin caracteres de control. */
    private static function textoLimpio($valor, $unaLinea = true)
    {
        if (!is_string($valor) && !is_int($valor) && !is_float($valor)) {
            return '';
        }

        $texto = (string) $valor;
        $texto = $unaLinea
            ? preg_replace('/[\x00-\x1F\x7F]/u', ' ', $texto)
            : preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $texto);

        return trim((string) $texto);
    }

    private static function largo($texto)
    {
        return function_exists('mb_strlen') ? mb_strlen($texto, 'UTF-8') : strlen($texto);
    }

    /**
     * La portada si es una imagen subida a rezon.ar, o null.
     *
     * Decisión de Cristian (09/12/2026): no se aceptan links a imágenes de
     * otros sitios; la portada se sube sí o sí (CursosAdminHandler::portada).
     * Así la CSP de cursos.rezon.ar puede dejar img-src sólo en rezon.ar, y
     * un sitio ajeno no se entera de quién mira el curso ni puede cambiar la
     * imagen después. Sólo vale una dirección con la forma exacta que deja
     * UploadHandler: UPLOAD_URL/uploads/<nombre>.<jpg|png|gif|webp>.
     *
     * Se usa al guardar y también al mostrar, para que un valor viejo que no
     * cumple no llegue nunca a un <img>.
     */
    public static function portadaPropia($url)
    {
        if (!is_string($url) || $url === '' || strlen($url) > self::LARGO_URL) {
            return null;
        }

        $base = rtrim(UPLOAD_URL, '/') . '/uploads/';

        if (strncmp($url, $base, strlen($base)) !== 0) {
            return null;
        }

        return preg_match('/^[A-Za-z0-9_-]+\.(jpg|png|gif|webp)$/D', substr($url, strlen($base))) === 1 ? $url : null;
    }

    /** Sólo https y sin nada raro: es un src de una imagen o un dato para el creador. */
    private static function esUrlSegura($url)
    {
        return strlen($url) <= self::LARGO_URL
            && preg_match('#^https://[^\s<>"\']+$#i', $url) === 1
            && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private static function esVerdadero($valor)
    {
        return $valor === true || $valor === 1 || $valor === '1' || $valor === 'true';
    }
}
