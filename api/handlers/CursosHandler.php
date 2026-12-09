<?php

/**
 * La API de cursos.rezon.ar para el alumno: mis cursos, el temario de un
 * curso, una lección y el progreso.
 *
 * Sólo acepta el token OAuth emitido para cursos (Request::usuarioDeCursos):
 * ni el JWT de rezon.ar ni un token del MCP. Todo lo que se ve de una
 * lección (el video, el texto) pasa por el acceso vigente
 * (AccesosACursos::vigente): sin acceso, sólo las lecciones de vista previa.
 *
 * Quien administra la página del curso lo ve entero aunque no lo haya
 * comprado, también en borrador: es como prueba lo que va a ver el alumno.
 */
class CursosHandler
{
    const NO_ENCONTRADO = 'Curso no encontrado';

    const SIN_ACCESO = 'Para ver esta lección tenés que tener el curso.';

    /** GET: los cursos que la persona puede ver ahora. */
    public static function misCursos($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $usuario = $req->usuarioDeCursos($db);

        if ($usuario === null) {
            return Response::unauthorized();
        }

        return Response::ok(['cursos' => AccesosACursos::misCursos($db, (int) $usuario['user_id'])]);
    }

    /**
     * GET ?slug=: el curso, su temario (sin videos ni textos), el acceso
     * (null si no lo tiene) y el progreso de cada lección.
     *
     * Con acceso (o administrando) trae además los materiales del curso que
     * no son de una lección; sin acceso, dónde comprarlo (si está a la venta).
     *
     * Un curso que no está publicado sólo lo ve quien lo tiene o quien lo
     * administra; para el resto no existe.
     */
    public static function curso($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $usuario = $req->usuarioDeCursos($db);

        if ($usuario === null) {
            return Response::unauthorized();
        }

        $userId = (int) $usuario['user_id'];
        $curso = Cursos::porSlug($db, $req->param('slug'));

        if ($curso === null) {
            return Response::notFound(self::NO_ENCONTRADO);
        }

        $acceso = AccesosACursos::vigente($db, $userId, $curso['id']);
        $esCreador = self::esCreador($db, $curso, $userId);

        if ($curso['estado'] !== 'publicado' && $acceso === null && !$esCreador) {
            return Response::notFound(self::NO_ENCONTRADO);
        }

        $progreso = ProgresoDeCursos::delCurso($db, $userId, $curso['id']);
        $modulos = array_map(function ($m) use ($progreso) {
            $m['lecciones'] = array_map(function ($l) use ($progreso) {
                $id = (int) $l['id'];

                return Cursos::leccionEnElIndice($l) + [
                    'segundos_vistos' => isset($progreso[$id]) ? $progreso[$id]['segundos_vistos'] : 0,
                    'completada'      => isset($progreso[$id]) && $progreso[$id]['completada'],
                ];
            }, $m['lecciones']);

            return $m;
        }, Cursos::temario($db, $curso['id']));

        $puedeVerTodo = $acceso !== null || $esCreador;
        $materiales = $puedeVerTodo ? self::materiales($db, $curso['id'], null) : [];

        return Response::ok([
            'curso' => [
                'id'          => (int) $curso['id'],
                'slug'        => $curso['slug'],
                'titulo'      => $curso['titulo'],
                'descripcion' => $curso['descripcion'],
                'portada_url' => Cursos::portadaPropia($curso['portada_url']),
                'estado'      => $curso['estado'],
                'acceso_dias' => $curso['acceso_dias'] === null ? null : (int) $curso['acceso_dias'],
            ],
            'acceso'     => $acceso,
            'creador'    => $esCreador,
            'modulos'    => $modulos,
            'materiales' => $materiales,
            'compra'     => $acceso === null && $curso['estado'] === 'publicado' ? self::compra($db, $curso['id']) : null,
        ]);
    }

    /**
     * GET ?id=: una lección entera (video, texto), si la persona la puede
     * ver: con acceso vigente, siendo de vista previa (en un curso
     * publicado), o administrando la página. Si no, 403.
     */
    public static function leccion($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $usuario = $req->usuarioDeCursos($db);

        if ($usuario === null) {
            return Response::unauthorized();
        }

        $userId = (int) $usuario['user_id'];
        $leccion = is_numeric($req->param('id')) ? Cursos::leccion($db, (int) $req->param('id')) : null;

        if ($leccion === null) {
            return Response::notFound('Lección no encontrada');
        }

        $curso = ['id' => $leccion['course_id'], 'page_id' => $leccion['page_id']];
        $acceso = AccesosACursos::vigente($db, $userId, $leccion['course_id']);
        $esCreador = self::esCreador($db, $curso, $userId);
        $publicado = $leccion['curso_estado'] === 'publicado';

        if ($acceso === null && !$esCreador) {
            if (!$publicado) {
                return Response::notFound('Lección no encontrada');
            }

            if (empty($leccion['vista_previa'])) {
                return Response::error(403, self::SIN_ACCESO);
            }
        }

        $progreso = ProgresoDeCursos::delCurso($db, $userId, $leccion['course_id']);
        $id = (int) $leccion['id'];

        // Los materiales no son de vista previa: sólo con el curso.
        $materiales = $acceso !== null || $esCreador ? self::materiales($db, $leccion['course_id'], $id) : [];

        return Response::ok(['leccion' => Cursos::leccionCompleta($leccion) + [
            'segundos_vistos' => isset($progreso[$id]) ? $progreso[$id]['segundos_vistos'] : 0,
            'completada'      => isset($progreso[$id]) && $progreso[$id]['completada'],
            'materiales'      => $materiales,
            'curso_slug'      => $leccion['curso_slug'],
        ]]);
    }

    /**
     * POST {leccion_id, segundos?, completada?}: anota el avance. Sólo con el
     * acceso vigente: una vista previa no deja progreso.
     *
     * Un video llegado al 90 % de su duración (la que guardó el editor) queda
     * completado aunque el navegador no lo diga: el reproductor también lo
     * marca, con la duración que informa el servicio.
     */
    public static function progreso($db, Request $req)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        $usuario = $req->usuarioDeCursos($db);

        if ($usuario === null) {
            return Response::unauthorized();
        }

        $userId = (int) $usuario['user_id'];
        $leccionId = $req->input('leccion_id');
        $segundos = $req->input('segundos', 0);

        if (!is_numeric($leccionId) || !is_numeric($segundos) || (int) $segundos < 0) {
            return Response::error(400, 'leccion_id y segundos tienen que ser números.');
        }

        $leccion = Cursos::leccion($db, (int) $leccionId);

        if ($leccion === null) {
            return Response::notFound('Lección no encontrada');
        }

        if (AccesosACursos::vigente($db, $userId, $leccion['course_id']) === null) {
            return Response::error(403, self::SIN_ACCESO);
        }

        $completada = $req->input('completada') === true || $req->input('completada') === 1 || $req->input('completada') === '1';

        if (!$completada && $leccion['tipo'] === 'video') {
            $completada = ProgresoDeCursos::llegoAlFinal((int) $segundos, $leccion['duracion_seg']);
        }

        ProgresoDeCursos::marcar($db, $userId, $leccion['id'], (int) $segundos, $completada);

        return Response::ok([
            'completada' => $completada,
            'avance'     => ProgresoDeCursos::avance($db, $userId, $leccion['course_id']),
        ]);
    }

    const VIDEO_NO_DISPONIBLE = 'Este video no está disponible por ahora; ya le avisamos al creador.';

    /**
     * POST {leccion_id, video_id?, motivo?}: el reproductor avisa que el
     * video de una lección no carga (docs/ANALISIS-CURSOS.md §6.5).
     *
     * Sólo quien puede ver la lección, y una vez por persona, lección y día
     * (VideosDeCursos::reportar): no sirve para llenarle la casilla al
     * creador. Si llega video_id y no es el de la lección (la página quedó
     * abierta con el video viejo), no se anota nada.
     */
    public static function videoRoto($db, Request $req, $mailer = null)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        $usuario = $req->usuarioDeCursos($db);

        if ($usuario === null) {
            return Response::unauthorized();
        }

        $userId = (int) $usuario['user_id'];
        $leccion = is_numeric($req->input('leccion_id')) ? Cursos::leccion($db, (int) $req->input('leccion_id')) : null;

        if ($leccion === null || !self::puedeVer($db, $leccion, $userId)) {
            return Response::notFound('Lección no encontrada');
        }

        if ($leccion['video_id'] === null) {
            return Response::error(400, 'Esa lección no tiene video.');
        }

        $videoId = $req->input('video_id');

        if ($videoId !== null && (string) $videoId !== $leccion['video_id']) {
            return Response::ok(['avisado' => false, 'mensaje' => 'El video de esta lección cambió: recargá la página.']);
        }

        $motivo = $req->input('motivo');
        $motivo = in_array($motivo, Videos::MOTIVOS_DEL_REPRODUCTOR, true) ? $motivo : 'reproductor';
        $avisado = VideosDeCursos::reportar($db, $leccion, $userId, $motivo, $mailer);

        return Response::ok(['avisado' => $avisado, 'mensaje' => self::VIDEO_NO_DISPONIBLE]);
    }

    /**
     * GET ?id=: baja un material del curso. Sólo con el acceso vigente o
     * administrando la página: los materiales no son de vista previa.
     *
     * Siempre como adjunto binario: lo que subió el creador nunca se abre
     * como página de nuestro dominio.
     */
    public static function material($db, Request $req, ?FileStorage $storage = null)
    {
        $storage = $storage === null ? new FileStorage() : $storage;

        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $usuario = $req->usuarioDeCursos($db);

        if ($usuario === null) {
            return Response::unauthorized();
        }

        $userId = (int) $usuario['user_id'];
        $material = is_numeric($req->param('id')) ? MaterialesDeCursos::porId($db, (int) $req->param('id')) : null;

        if ($material === null) {
            return Response::notFound('Material no encontrado');
        }

        $curso = ['id' => $material['course_id'], 'page_id' => $material['page_id']];

        if (AccesosACursos::vigente($db, $userId, $material['course_id']) === null && !self::esCreador($db, $curso, $userId)) {
            return Response::error(403, 'Para bajar este material tenés que tener el curso.');
        }

        $enDisco = MaterialesDeCursos::rutaValida($material['archivo_ruta'])
            ? ProductosDigitales::rutaEnDisco($material['archivo_ruta']) : null;
        $bytes = $enDisco === null ? null : $storage->bytes($enDisco);

        if ($bytes === null) {
            return Response::notFound('El archivo no está disponible en este momento.');
        }

        return Response::archivo(200, $enDisco, [
            'Content-Type'           => 'application/octet-stream',
            'Content-Disposition'    => "attachment; filename*=UTF-8''" . rawurlencode(ProductosDigitales::nombreOriginal($material['archivo_nombre'])),
            'Content-Length'         => (string) $bytes,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ]);
    }

    /** Los materiales de una lección, o los del curso que no son de ninguna (null). */
    private static function materiales($db, $cursoId, $leccionId)
    {
        return array_values(array_filter(MaterialesDeCursos::delCurso($db, $cursoId), function ($m) use ($leccionId) {
            return $m['leccion_id'] === $leccionId;
        }));
    }

    /**
     * Dónde se compra el curso en rezon.ar (la página del producto) y a
     * cuánto, o null si el producto no está a la venta (oculto o borrado).
     */
    private static function compra($db, $cursoId)
    {
        $stmt = $db->prepare('
            SELECT dp.link_id, dp.precio
            FROM courses c
            INNER JOIN digital_products dp ON dp.id = c.product_id
            WHERE c.id = ? AND ' . ProductosDigitales::CONDICION_EN_VENTA . '
        ');
        $stmt->execute([(int) $cursoId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false) {
            return null;
        }

        return [
            'precio' => round((float) $fila['precio'], 2),
            'url'    => rtrim(FRONTEND_URL, '/') . '/producto/' . (int) $fila['link_id'],
        ];
    }

    /** Si la persona puede ver una lección: con acceso, siendo vista previa de un curso publicado, o administrando. */
    private static function puedeVer($db, array $leccion, $userId)
    {
        if (AccesosACursos::vigente($db, $userId, $leccion['course_id']) !== null) {
            return true;
        }

        if (self::esCreador($db, ['page_id' => $leccion['page_id']], $userId)) {
            return true;
        }

        return $leccion['curso_estado'] === 'publicado' && !empty($leccion['vista_previa']);
    }

    private static function esCreador($db, array $curso, $userId)
    {
        return $curso['page_id'] !== null && PageAccess::canManage($db, (int) $curso['page_id'], $userId);
    }
}
