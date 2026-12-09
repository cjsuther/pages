<?php

/**
 * El editor de cursos, para quien administra la página creadora.
 *
 * Acepta el JWT de rezon.ar (el panel) y, desde la fase 3, también el token
 * de cursos: el editor vive en cursos.rezon.ar/admin y entra con el SSO.
 * Con el token de cursos se edita el contenido; devolver una compra (plata
 * ya cobrada) sigue pidiendo la sesión de rezon.ar.
 * Quién puede editar lo dice PageAccess::canManage sobre la página del
 * curso; un curso de otra página responde 404, igual que uno que no existe,
 * para no confirmar qué ids existen.
 *
 * Cualquier página puede crear cursos (decisión de Cristian, 07/12/2026).
 */
class CursosAdminHandler
{
    const NO_ENCONTRADO = 'Curso no encontrado';

    /** La portada es también el afiche del link: mismo tope que un evento. */
    const MAX_BYTES_PORTADA = UploadHandler::MAX_BYTES_EVENTO;

    const MENSAJE_PORTADA_PESADA = 'La portada puede pesar hasta 600 KB. Achicala o guardala como JPG y probá de nuevo.';

    const SOLO_DESDE_REZONAR = 'Las devoluciones se hacen desde el panel de rezon.ar.';

    // ---------------------------------------------------------------- cursos

    /**
     * GET ?page_id=  los cursos de la página
     * GET ?id=       un curso con su temario completo
     * POST           crear {page_id, titulo, precio?, group_id?, descripcion?,
     *                portada_url?, slug?, acceso_dias?, cargos_al_comprador?}
     * PUT ?id=       editar (los mismos campos, todos opcionales)
     */
    public static function cursos($db, Request $req)
    {
        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        if ($req->method === 'GET') {
            if ($req->param('id') !== null) {
                $curso = self::cursoEditable($db, $req, $req->param('id'));

                return $curso === null ? Response::notFound(self::NO_ENCONTRADO) : Response::ok(self::conTemario($db, $curso));
            }

            $pageId = (int) $req->param('page_id');

            if (!$pageId || !PageAccess::canManage($db, $pageId, $req->userId())) {
                return Response::notFound('Página no encontrada');
            }

            return Response::ok(['cursos' => Cursos::deLaPagina($db, $pageId)]);
        }

        if ($req->method === 'POST') {
            return self::crear($db, $req);
        }

        if ($req->method === 'PUT') {
            $curso = self::cursoEditable($db, $req, $req->param('id'));

            if ($curso === null) {
                return Response::notFound(self::NO_ENCONTRADO);
            }

            list($datos, $error) = Cursos::datosDelCurso($req->body, true);

            if ($error !== null) {
                return Response::error(400, $error);
            }

            $error = Cursos::actualizar($db, $curso, $datos);

            if ($error !== null) {
                return Response::error(409, $error);
            }

            return Response::ok(self::conTemario($db, Cursos::porId($db, $curso['id'])));
        }

        return Response::methodNotAllowed();
    }

    private static function crear($db, Request $req)
    {
        $pageId = (int) $req->input('page_id');

        if (!$pageId || !PageAccess::canManage($db, $pageId, $req->userId())) {
            return Response::notFound('Página no encontrada');
        }

        list($datos, $error) = Cursos::datosDelCurso($req->body);

        if ($error !== null) {
            return Response::error(400, $error);
        }

        $resultado = Cursos::crear($db, $pageId, $datos, $req->input('group_id'));

        if (is_string($resultado)) {
            return Response::error(409, $resultado);
        }

        return Response::created(self::conTemario($db, Cursos::porId($db, $resultado)));
    }

    /**
     * POST {id, estado: publicado|borrador|archivado, precio?, group_id?}
     *
     * Publicar pide al menos una lección. Pasar a borrador o archivado saca
     * el curso de la venta; quien ya lo compró sigue entrando.
     */
    public static function publicar($db, Request $req)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        $curso = self::cursoEditable($db, $req, $req->input('id'));

        if ($curso === null) {
            return Response::notFound(self::NO_ENCONTRADO);
        }

        $estado = $req->input('estado', 'publicado');

        if (!in_array($estado, Cursos::ESTADOS, true)) {
            return Response::error(400, 'El estado tiene que ser publicado, borrador o archivado.');
        }

        if ($estado === 'publicado') {
            $precio = null;

            if ($req->has('precio')) {
                $precio = ProductosDigitales::precio($req->input('precio'));

                if ($precio === null) {
                    return Response::error(400, 'El precio tiene que ser un número igual o mayor que 0.');
                }
            }

            $error = Cursos::publicar($db, $curso, $req->input('group_id'), $precio);

            if ($error !== null) {
                return Response::error(409, $error);
            }
        } else {
            Cursos::cambiarEstado($db, $curso['id'], $estado);
        }

        return Response::ok(self::conTemario($db, Cursos::porId($db, $curso['id'])));
    }

    // --------------------------------------------------------------- módulos

    /**
     * POST {course_id, titulo, orden?}   PUT ?id= {titulo?, orden?}   DELETE ?id=
     */
    public static function modulos($db, Request $req)
    {
        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        if ($req->method === 'POST') {
            $curso = self::cursoEditable($db, $req, $req->input('course_id'));

            if ($curso === null) {
                return Response::notFound(self::NO_ENCONTRADO);
            }

            list($datos, $error) = Cursos::datosDelModulo($req->body);

            if ($error !== null) {
                return Response::error(400, $error);
            }

            $id = Cursos::crearModulo($db, $curso['id'], $datos);

            return Response::created(['id' => $id] + self::conTemario($db, $curso));
        }

        if ($req->method !== 'PUT' && $req->method !== 'DELETE') {
            return Response::methodNotAllowed();
        }

        $modulo = Cursos::modulo($db, $req->param('id'));

        if ($modulo === null || !self::puedeEditar($db, $req, $modulo['page_id'])) {
            return Response::notFound('Módulo no encontrado');
        }

        if ($req->method === 'DELETE') {
            Cursos::borrarModulo($db, $modulo['id']);
        } else {
            list($datos, $error) = Cursos::datosDelModulo($req->body, true);

            if ($error !== null) {
                return Response::error(400, $error);
            }

            Cursos::editarModulo($db, $modulo['id'], $datos);
        }

        return Response::ok(self::conTemario($db, Cursos::porId($db, $modulo['course_id'])));
    }

    // ------------------------------------------------------------- lecciones

    /**
     * POST {module_id, titulo, tipo?, contenido?, orden?, vista_previa?,
     *       duracion_seg?, video?: "link pegado" | {proveedor, id, hash?, url?} | null}
     * PUT ?id= {los mismos, opcionales; module_id para moverla de módulo}
     * DELETE ?id=
     *
     * Un video nuevo se verifica por oEmbed al guardar (VideosDeCursos). Si
     * el servicio no contesta, la lección se guarda igual, sin verificar.
     */
    public static function lecciones($db, Request $req, ?HttpClient $http = null)
    {
        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        if ($req->method === 'POST') {
            $modulo = Cursos::modulo($db, $req->input('module_id'));

            if ($modulo === null || !self::puedeEditar($db, $req, $modulo['page_id'])) {
                return Response::notFound('Módulo no encontrado');
            }

            list($datos, $error) = Cursos::datosDeLaLeccion($req->body);

            if ($error !== null) {
                return Response::error(400, $error);
            }

            $id = Cursos::crearLeccion($db, $modulo['id'], $datos);
            self::verificarSiCambio($db, $id, $datos, null, $http);

            return Response::created(['id' => $id] + self::conTemario($db, Cursos::porId($db, $modulo['course_id'])));
        }

        if ($req->method !== 'PUT' && $req->method !== 'DELETE') {
            return Response::methodNotAllowed();
        }

        $leccion = Cursos::leccion($db, $req->param('id'));

        if ($leccion === null || !self::puedeEditar($db, $req, $leccion['page_id'])) {
            return Response::notFound('Lección no encontrada');
        }

        if ($req->method === 'DELETE') {
            Cursos::borrarLeccion($db, $leccion['id']);

            return Response::ok(self::conTemario($db, Cursos::porId($db, $leccion['course_id'])));
        }

        list($datos, $error) = Cursos::datosDeLaLeccion($req->body, $leccion);

        if ($error !== null) {
            return Response::error(400, $error);
        }

        if ($req->has('module_id')) {
            $destino = Cursos::modulo($db, $req->input('module_id'));

            // Sólo a otro módulo del mismo curso.
            if ($destino === null || (int) $destino['course_id'] !== (int) $leccion['course_id']) {
                return Response::error(400, 'Ese módulo no es de este curso.');
            }

            $db->prepare('UPDATE course_lessons SET module_id = ? WHERE id = ?')->execute([(int) $destino['id'], (int) $leccion['id']]);
        }

        if (Cursos::mismoVideo($datos, $leccion)) {
            // El mismo video otra vez: sólo se actualiza el link como se ve.
            $datos = array_diff_key($datos, array_flip([
                'video_titulo', 'video_miniatura', 'video_estado', 'video_verificado_en', 'video_error', 'video_aviso_en',
            ]));
        }

        Cursos::editarLeccion($db, $leccion['id'], $datos);
        self::verificarSiCambio($db, $leccion['id'], $datos, $leccion, $http);

        return Response::ok(self::conTemario($db, Cursos::porId($db, $leccion['course_id'])));
    }

    // ----------------------------------------------------------- devolución

    /**
     * POST {codigo, confirmacion?}: devuelve la compra de un curso (lo que le
     * llegó al creador) y quita el acceso. Sin confirmacion sólo calcula el
     * monto para mostrarlo.
     */
    public static function devolver($db, Request $req, $http = null)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        if (self::conTokenDeCursos($req)) {
            return Response::error(403, self::SOLO_DESDE_REZONAR);
        }

        $codigo = $req->input('codigo');
        $orden = is_string($codigo) ? OrdenesDeProductos::orden($db, $codigo) : null;

        if ($orden === null || empty($orden['pagina_id']) || !self::puedeEditar($db, $req, $orden['pagina_id'])) {
            return Response::notFound('No encontramos esa compra');
        }

        $confirmacion = $req->input('confirmacion');

        if ($confirmacion !== null && !is_numeric($confirmacion)) {
            return Response::error(400, 'La confirmación tiene que ser el monto a devolver.');
        }

        $r = DevolucionesDeCursos::devolver($db, $orden['codigo'], $confirmacion === null ? null : round((float) $confirmacion, 2),
            $req->userId(), $http);
        $status = $r['status'];
        unset($r['status']);

        if (!$r['ok']) {
            return Response::json($status, ['error' => $r['error']] + $r);
        }

        return Response::json($status, $r + ['intentos' => DevolucionesDeCursos::intentos($db, $orden['id'])]);
    }

    // ---------------------------------------------------------------- videos

    /**
     * POST {url}: el link que pegó el creador, normalizado y verificado por
     * oEmbed, sin guardar nada. Es lo que usa el editor para mostrar la
     * vista previa antes de guardar la lección.
     */
    public static function verificarVideo($db, Request $req, ?HttpClient $http = null)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        try {
            $video = Videos::analizar($req->input('url'));
        } catch (VideoInvalido $e) {
            return Response::error(400, $e->getMessage());
        }

        $verificacion = Videos::verificar($video['proveedor'], $video['id'], $video['hash'], $http);
        unset($verificacion['status']);
        $verificacion['mensaje'] = $verificacion['estado'] === 'ok' ? null : Videos::mensaje($verificacion['error']);

        return Response::ok(['video' => $video, 'verificacion' => $verificacion]);
    }

    /**
     * POST {leccion_id, video_id, ok, motivo?, duracion_seg?}: lo que pasó al
     * probar el video en el editor. Es la prueba más confiable (mismo
     * dominio y mismo reproductor que el alumno): con ok la lección queda
     * lista; si no cargó, queda no disponible con el motivo.
     *
     * video_id tiene que ser el de la lección: si el creador cambió el link
     * mientras tanto, la prueba es de otro video y no se anota.
     */
    public static function probarVideo($db, Request $req)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        $leccion = is_numeric($req->input('leccion_id')) ? Cursos::leccion($db, (int) $req->input('leccion_id')) : null;

        if ($leccion === null || !self::puedeEditar($db, $req, $leccion['page_id'])) {
            return Response::notFound('Lección no encontrada');
        }

        if ($leccion['video_id'] === null || (string) $req->input('video_id') !== $leccion['video_id']) {
            return Response::error(409, 'El video de la lección cambió: probalo de nuevo.');
        }

        $ok = $req->input('ok') === true;
        $motivo = $req->input('motivo');
        $duracion = $req->input('duracion_seg');

        if (!$ok && !in_array($motivo, Videos::MOTIVOS_DEL_REPRODUCTOR, true)) {
            $motivo = 'reproductor';
        }

        $duracion = is_numeric($duracion) && (int) $duracion > 0 && (int) $duracion <= 86400 ? (int) $duracion : null;
        VideosDeCursos::resultadoDelEditor($db, $leccion['id'], $ok, $ok ? null : $motivo, $duracion);

        return Response::ok(self::conTemario($db, Cursos::porId($db, $leccion['course_id'])));
    }

    // --------------------------------------------------------------- páginas

    /**
     * GET: las páginas donde la persona puede crear cursos (las suyas y las
     * que administra), con cuántos cursos tiene cada una. Es el punto de
     * partida del editor en cursos.rezon.ar, que no tiene el panel de
     * rezon.ar a mano.
     */
    public static function paginas($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        $stmt = $db->prepare('
            SELECT p.id, p.title, p.url_slug,
                   (SELECT COUNT(*) FROM courses c WHERE c.page_id = p.id AND c.borrado_en IS NULL) AS cursos
            FROM pages p
            WHERE p.user_id = ?
               OR EXISTS (SELECT 1 FROM page_admins pa WHERE pa.page_id = p.id AND pa.user_id = ? AND pa.status = \'accepted\')
            ORDER BY p.title, p.id
        ');
        $stmt->execute([(int) $req->userId(), (int) $req->userId()]);

        return Response::ok(['paginas' => array_map(function ($p) {
            return [
                'id'       => (int) $p['id'],
                'titulo'   => $p['title'],
                'url_slug' => $p['url_slug'],
                'cursos'   => (int) $p['cursos'],
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC))]);
    }

    // ------------------------------------------------------------ materiales

    /**
     * GET ?course_id=                      los materiales del curso
     * POST ?course_id=&leccion_id=         sube uno (campo "archivo", multipart)
     * DELETE ?id=                          borra uno
     *
     * Con tope de tamaño y sin videos (MaterialesDeCursos): los videos van en
     * la cuenta de YouTube o Vimeo del creador.
     */
    public static function materiales($db, Request $req, ?FileStorage $storage = null)
    {
        $storage = $storage === null ? new FileStorage() : $storage;

        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        if ($req->method === 'DELETE') {
            $material = is_numeric($req->param('id')) ? MaterialesDeCursos::porId($db, (int) $req->param('id')) : null;

            if ($material === null || !self::puedeEditar($db, $req, $material['page_id'])) {
                return Response::notFound('Material no encontrado');
            }

            MaterialesDeCursos::borrar($db, $material, $storage);

            return Response::ok(['materiales' => MaterialesDeCursos::delCurso($db, $material['course_id'])]);
        }

        if ($req->method !== 'GET' && $req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        $curso = self::cursoEditable($db, $req, $req->param('course_id'));

        if ($curso === null) {
            return Response::notFound(self::NO_ENCONTRADO);
        }

        if ($req->method === 'GET') {
            return Response::ok(['materiales' => MaterialesDeCursos::delCurso($db, $curso['id'])]);
        }

        $leccionId = $req->param('leccion_id');

        if ($leccionId !== null && $leccionId !== '') {
            $leccion = is_numeric($leccionId) ? Cursos::leccion($db, (int) $leccionId) : null;

            if ($leccion === null || (int) $leccion['course_id'] !== (int) $curso['id']) {
                return Response::error(400, 'Esa lección no es de este curso.');
            }

            $leccionId = (int) $leccion['id'];
        } else {
            $leccionId = null;
        }

        $archivo = isset($req->files['archivo']) ? $req->files['archivo'] : null;
        $error = self::errorDeMaterial($archivo, $req);

        if ($error !== null) {
            return $error;
        }

        $nombre = ProductosDigitales::nombreOriginal(isset($archivo['name']) ? $archivo['name'] : '');

        if (MaterialesDeCursos::esVideo($nombre, isset($archivo['type']) ? $archivo['type'] : null)) {
            return Response::error(415, MaterialesDeCursos::MENSAJE_VIDEO);
        }

        $rechazo = MaterialesDeCursos::motivoParaRechazar($db, $curso['id'], (int) $archivo['size']);

        if ($rechazo !== null) {
            return Response::error(409, $rechazo);
        }

        if (!MaterialesDeCursos::prepararCarpeta($storage)) {
            return Response::serverError('No pudimos preparar el almacenamiento privado');
        }

        $ruta = MaterialesDeCursos::rutaNueva();
        $destino = ProductosDigitales::rutaEnDisco($ruta);

        if (!$storage->moveUploaded($archivo['tmp_name'], $destino)) {
            return Response::serverError('No pudimos guardar el archivo');
        }

        // El tipo que dice el navegador se puede cambiar: se mira también el
        // contenido, ya guardado.
        $tipo = $storage->tipoMime($destino);

        if (MaterialesDeCursos::esVideo($nombre, $tipo)) {
            $storage->borrar($destino);

            return Response::error(415, MaterialesDeCursos::MENSAJE_VIDEO);
        }

        try {
            MaterialesDeCursos::crear($db, $curso['id'], $leccionId, $ruta, $nombre, (int) $archivo['size'],
                $tipo === null ? 'application/octet-stream' : $tipo);
        } catch (Exception $e) {
            $storage->borrar($destino);

            return Response::serverError($e->getMessage());
        }

        return Response::created(['materiales' => MaterialesDeCursos::delCurso($db, $curso['id'])]);
    }

    // --------------------------------------------------------------- alumnos

    /**
     * GET ?course_id=[&formato=excel]: quiénes tienen o tuvieron el curso,
     * con su estado y avance. Con formato=excel baja el Excel.
     */
    public static function alumnos($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        $curso = self::cursoEditable($db, $req, $req->param('course_id'));

        if ($curso === null) {
            return Response::notFound(self::NO_ENCONTRADO);
        }

        $alumnos = AlumnosDeCursos::delCurso($db, $curso['id']);

        if ($req->param('formato') === 'excel') {
            return Response::raw(200, AlumnosDeCursos::excel($alumnos), Excel::cabeceras('alumnos-' . $curso['slug'] . '.xlsx'));
        }

        return Response::ok(['alumnos' => $alumnos]);
    }

    // --------------------------------------------------------------- portada

    /**
     * POST   ?course_id=  con el archivo en "imagen": sube la portada y la deja puesta
     * DELETE ?course_id=  saca la portada
     *
     * La portada se sube sí o sí a rezon.ar (decisión de Cristian,
     * 09/12/2026): no hay campo para pegar un link de otro sitio, y
     * Cursos::datosDelCurso rechaza cualquier dirección que no sea una
     * subida propia. La imagen pasa por la misma validación que el resto de
     * las subidas (UploadHandler) y tiene el tope de un afiche de evento,
     * porque también es la imagen del link en el linktree y la vista previa
     * al compartirlo.
     */
    public static function portada($db, Request $req, ?FileStorage $storage = null)
    {
        if (!self::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        if ($req->method !== 'POST' && $req->method !== 'DELETE') {
            return Response::methodNotAllowed();
        }

        $curso = self::cursoEditable($db, $req, $req->param('course_id'));

        if ($curso === null) {
            return Response::notFound(self::NO_ENCONTRADO);
        }

        if ($req->method === 'DELETE') {
            return self::ponerPortada($db, $curso, null);
        }

        $archivo = isset($req->files['imagen']) ? $req->files['imagen'] : null;
        $error = self::errorDePortada($archivo, $req);

        if ($error !== null) {
            return $error;
        }

        $guardada = UploadHandler::guardarArchivoSubido($archivo, $storage, self::MAX_BYTES_PORTADA);

        if (!$guardada['ok']) {
            return Response::error(400, $guardada['error']);
        }

        return self::ponerPortada($db, $curso, $guardada['url']);
    }

    private static function ponerPortada($db, array $curso, $url)
    {
        $error = Cursos::actualizar($db, $curso, ['portada_url' => $url]);

        if ($error !== null) {
            return Response::error(409, $error);
        }

        return Response::ok(self::conTemario($db, Cursos::porId($db, $curso['id'])));
    }

    /** Qué responder si la portada no llegó bien, o null para seguir. */
    private static function errorDePortada($archivo, Request $req)
    {
        if ($archivo === null) {
            // Con post_max_size PHP descarta el POST entero: llega sin archivo.
            if ((int) $req->header('Content-Length', 0) > 0) {
                return Response::error(413, self::MENSAJE_PORTADA_PESADA);
            }

            return Response::error(400, 'No llegó ninguna imagen');
        }

        $codigo = isset($archivo['error']) ? (int) $archivo['error'] : UPLOAD_ERR_OK;

        if ($codigo === UPLOAD_ERR_INI_SIZE || $codigo === UPLOAD_ERR_FORM_SIZE) {
            return Response::error(413, self::MENSAJE_PORTADA_PESADA);
        }

        if ($codigo === UPLOAD_ERR_NO_FILE) {
            return Response::error(400, 'No llegó ninguna imagen');
        }

        if ($codigo !== UPLOAD_ERR_OK || empty($archivo['tmp_name'])) {
            return Response::error(400, 'La imagen no llegó entera. Probá subirla de nuevo.');
        }

        if (isset($archivo['size']) && (int) $archivo['size'] > self::MAX_BYTES_PORTADA) {
            return Response::error(413, self::MENSAJE_PORTADA_PESADA);
        }

        return null;
    }

    // ------------------------------------------------------------- internos

    /**
     * Si quien llama tiene sesión: el JWT de rezon.ar (ya leído en
     * $req->user) o un token de cursos, que queda en $req->user con
     * 'scope' => 'cursos'.
     */
    private static function conSesion($db, Request $req)
    {
        if ($req->user) {
            return true;
        }

        $usuario = $req->usuarioDeCursos($db);

        if ($usuario === null) {
            return false;
        }

        $req->user = $usuario;

        return true;
    }

    /** Si la sesión es la de cursos.rezon.ar y no la del panel de rezon.ar. */
    private static function conTokenDeCursos(Request $req)
    {
        return isset($req->user['scope']) && $req->user['scope'] === OAuth::SCOPE_CURSOS;
    }

    /** Verifica el video de la lección si cambió en este pedido. */
    private static function verificarSiCambio($db, $leccionId, array $datos, ?array $antes, ?HttpClient $http)
    {
        if (!array_key_exists('video_id', $datos) || ($antes !== null && Cursos::mismoVideo($datos, $antes))) {
            return;
        }

        VideosDeCursos::olvidarReportes($db, $leccionId);

        if ($datos['video_id'] !== null) {
            VideosDeCursos::verificarAlGuardar($db, $leccionId, $datos['video_proveedor'], $datos['video_id'],
                $datos['video_hash'], $http);
        }
    }

    /** Qué responder si el material no sirve, o null si está bien. */
    private static function errorDeMaterial($archivo, Request $req)
    {
        if ($archivo === null) {
            // Con post_max_size PHP descarta el POST entero: llega sin archivo.
            if ((int) $req->header('Content-Length', 0) > 0) {
                return Response::error(413, MaterialesDeCursos::MENSAJE_EXCESO);
            }

            return Response::error(400, 'No llegó ningún archivo');
        }

        $codigo = isset($archivo['error']) ? (int) $archivo['error'] : UPLOAD_ERR_OK;

        if ($codigo === UPLOAD_ERR_INI_SIZE || $codigo === UPLOAD_ERR_FORM_SIZE) {
            return Response::error(413, MaterialesDeCursos::MENSAJE_EXCESO);
        }

        if ($codigo === UPLOAD_ERR_NO_FILE) {
            return Response::error(400, 'No llegó ningún archivo');
        }

        if ($codigo !== UPLOAD_ERR_OK || empty($archivo['tmp_name'])) {
            return Response::error(400, 'El archivo no llegó entero. Probá subirlo de nuevo.');
        }

        $bytes = isset($archivo['size']) ? (int) $archivo['size'] : 0;

        if ($bytes > MaterialesDeCursos::MAX_BYTES) {
            return Response::error(413, MaterialesDeCursos::MENSAJE_EXCESO);
        }

        if ($bytes <= 0) {
            return Response::error(400, 'El archivo está vacío');
        }

        return null;
    }


    private static function puedeEditar($db, Request $req, $pageId)
    {
        return $pageId !== null && PageAccess::canManage($db, (int) $pageId, $req->userId());
    }

    /** El curso si existe y quien llama administra su página; si no, null. */
    private static function cursoEditable($db, Request $req, $id)
    {
        if (!is_numeric($id)) {
            return null;
        }

        $curso = Cursos::porId($db, (int) $id);

        return $curso !== null && self::puedeEditar($db, $req, $curso['page_id']) ? $curso : null;
    }

    private static function conTemario($db, array $curso)
    {
        $modulos = array_map(function ($m) {
            $m['lecciones'] = array_map([Cursos::class, 'leccionParaElCreador'], $m['lecciones']);

            return $m;
        }, Cursos::temario($db, $curso['id']));

        return ['curso' => Cursos::conPrecio($db, $curso['id']), 'modulos' => $modulos];
    }
}
