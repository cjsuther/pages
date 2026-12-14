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
 * Mientras el curso no está publicado eso es una vista previa
 * (self::esVistaPrevia): no deja progreso ni intentos aunque también tenga
 * acceso, y no se le muestra el que hubiera dejado antes.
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

        $progreso = self::esVistaPrevia($curso['estado'], $esCreador) ? [] : ProgresoDeCursos::delCurso($db, $userId, $curso['id']);
        $bloqueo = self::bloqueo($db, $userId, $curso['id'], $acceso, $esCreador);
        $modulos = array_map(function ($m) use ($progreso, $bloqueo) {
            $m['lecciones'] = array_map(function ($l) use ($progreso, $bloqueo) {
                $id = (int) $l['id'];

                return Cursos::leccionEnElIndice($l) + [
                    'segundos_vistos' => isset($progreso[$id]) ? $progreso[$id]['segundos_vistos'] : 0,
                    'completada'      => isset($progreso[$id]) && $progreso[$id]['completada'],
                    // Una vista previa se sigue viendo (es pública), aunque no deja progreso.
                    'bloqueada'       => isset($bloqueo['bloqueadas'][$id]) && empty($l['vista_previa']),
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
            // La evaluación que hay que aprobar para seguir (leccion_id, titulo), o null.
            'bloqueo'    => $bloqueo['evaluacion'],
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

        $id = (int) $leccion['id'];
        $bloqueo = self::bloqueo($db, $userId, $leccion['course_id'], $acceso, $esCreador);

        if (isset($bloqueo['bloqueadas'][$id]) && empty($leccion['vista_previa'])) {
            return self::bloqueada($bloqueo);
        }

        $vistaPrevia = self::esVistaPrevia($leccion['curso_estado'], $esCreador);
        $progreso = $vistaPrevia ? [] : ProgresoDeCursos::delCurso($db, $userId, $leccion['course_id']);

        // Los materiales no son de vista previa: sólo con el curso.
        $materiales = $acceso !== null || $esCreador ? self::materiales($db, $leccion['course_id'], $id) : [];

        // Las preguntas, sin las respuestas: sólo para quien puede contestarlas
        // (con el curso) o probarlas (el creador). Una vista previa no las trae.
        $cuestionarios = [];

        if ($acceso !== null || $esCreador) {
            $filas = $acceso !== null && !$vistaPrevia ? Evaluaciones::filasDelAlumno($db, $userId, $leccion['course_id']) : [];
            $cuestionarios = array_map(function ($c) use ($filas) {
                return Evaluaciones::paraElAlumno($c, isset($filas[$c['id']]) ? $filas[$c['id']] : null);
            }, Evaluaciones::deLaLeccion($db, $id));
        }

        return Response::ok(['leccion' => Cursos::leccionCompleta($leccion) + [
            'segundos_vistos' => isset($progreso[$id]) ? $progreso[$id]['segundos_vistos'] : 0,
            'completada'      => isset($progreso[$id]) && $progreso[$id]['completada'],
            'materiales'      => $materiales,
            'curso_slug'      => $leccion['curso_slug'],
            'cuestionarios'   => $cuestionarios,
            // Si es la lección con la evaluación que falta aprobar para seguir.
            'es_tope'         => $bloqueo['tope'] === $id,
            // Si el curso deja saltar hacia adelante en el video (si no, el reproductor no lo deja).
            'permitir_adelantar' => !empty($leccion['curso_permitir_adelantar']),
        ]]);
    }

    /**
     * POST {leccion_id, segundos?, completada?}: anota el avance. Sólo con el
     * acceso vigente: una vista previa no deja progreso. Tampoco la del
     * creador en un curso sin publicar, aunque tenga acceso: responde
     * guardado: false sin anotar nada.
     *
     * Un video llegado al 95 % de su duración (la que guardó el editor) queda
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

        $acceso = AccesosACursos::vigente($db, $userId, $leccion['course_id']);

        if ($acceso === null) {
            return Response::error(403, self::SIN_ACCESO);
        }

        $esCreador = self::esCreador($db, ['page_id' => $leccion['page_id']], $userId);

        if (self::esVistaPrevia($leccion['curso_estado'], $esCreador)) {
            return Response::ok(['guardado' => false, 'completada' => false, 'pendientes' => 0, 'avance' => null]);
        }

        $bloqueo = self::bloqueo($db, $userId, $leccion['course_id'], $acceso, false);

        if (isset($bloqueo['bloqueadas'][(int) $leccion['id']])) {
            return self::bloqueada($bloqueo);
        }

        $segundos = (int) $segundos;
        $completada = $req->input('completada') === true || $req->input('completada') === 1 || $req->input('completada') === '1';

        if (!$completada && $leccion['tipo'] === 'video') {
            $completada = ProgresoDeCursos::llegoAlFinal($segundos, $leccion['duracion_seg']);
        }

        // Con preguntas sin contestar o evaluaciones sin aprobar la lección no
        // se completa, y adelantar el video más allá de una placa pendiente no
        // cuenta como visto.
        $pendientes = Evaluaciones::pendientes(Evaluaciones::deLaLeccion($db, $leccion['id']),
            Evaluaciones::filasDelAlumno($db, $userId, $leccion['course_id']));
        $tope = Evaluaciones::segundoMaximo($pendientes);

        if ($tope !== null && $segundos > $tope) {
            $segundos = $tope;
        }

        if ($pendientes) {
            $completada = false;
        }

        ProgresoDeCursos::marcar($db, $userId, $leccion['id'], $segundos, $completada);
        $completada = $completada || self::yaCompletada($db, $userId, $leccion);

        return Response::ok([
            'guardado'   => true,
            'completada' => $completada,
            'pendientes' => count($pendientes),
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

        $acceso = AccesosACursos::vigente($db, $userId, $material['course_id']);
        $esCreador = self::esCreador($db, $curso, $userId);

        if ($acceso === null && !$esCreador) {
            return Response::error(403, 'Para bajar este material tenés que tener el curso.');
        }

        if (isset($material['lesson_id'])) {
            $bloqueo = self::bloqueo($db, $userId, $material['course_id'], $acceso, $esCreador);

            if (isset($bloqueo['bloqueadas'][(int) $material['lesson_id']])) {
                return self::bloqueada($bloqueo);
            }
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
            // ?comprar=1 abre la compra al llegar: quien tocó "Comprar" en
            // cursos.rezon.ar sigue directo al pago, sin volver a tocarlo.
            'url'    => rtrim(FRONTEND_URL, '/') . '/producto/' . (int) $fila['link_id'] . '?comprar=1',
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

    /**
     * Hasta dónde puede avanzar la persona (Evaluaciones::bloqueo). Quien
     * administra la página y quien no tiene el curso no tienen bloqueos: el
     * primero prueba todo, el segundo sólo ve las vistas previas.
     */
    private static function bloqueo($db, $userId, $cursoId, $acceso, $esCreador)
    {
        if ($acceso === null || $esCreador) {
            return ['tope' => null, 'bloqueadas' => [], 'evaluacion' => null];
        }

        return Evaluaciones::bloqueo($db, $userId, $cursoId);
    }

    /** 403 de una lección a la que no se llega sin aprobar una evaluación anterior. */
    private static function bloqueada(array $bloqueo)
    {
        return Response::json(403, [
            'error'   => Evaluaciones::mensajeDeBloqueo($bloqueo),
            'bloqueo' => $bloqueo['evaluacion'],
        ]);
    }

    /** Si la lección ya estaba completada de antes (una completada no se descompleta). */
    private static function yaCompletada($db, $userId, array $leccion)
    {
        $progreso = ProgresoDeCursos::delCurso($db, $userId, $leccion['course_id']);
        $id = (int) $leccion['id'];

        return isset($progreso[$id]) && $progreso[$id]['completada'];
    }

    /**
     * Si quien administra la página está mirando un curso sin publicar: es
     * una vista previa, no cursa (no deja progreso ni intentos).
     */
    public static function esVistaPrevia($estadoDelCurso, $esCreador)
    {
        return $esCreador && $estadoDelCurso !== 'publicado';
    }

    private static function esCreador($db, array $curso, $userId)
    {
        return $curso['page_id'] !== null && PageAccess::canManage($db, (int) $curso['page_id'], $userId);
    }
}
