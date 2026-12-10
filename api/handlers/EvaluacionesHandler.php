<?php

/**
 * Preguntas sobre el video y evaluaciones (Evaluaciones): el alumno contesta
 * y el creador las arma y le habilita intentos a quien se quedó sin.
 *
 * El alumno entra sólo con el token de cursos; el creador, como en el resto
 * del editor (CursosAdminHandler::conSesion), con el JWT de rezon.ar o el
 * token de cursos. Un cuestionario de otra página responde 404, igual que
 * uno que no existe.
 */
class EvaluacionesHandler
{
    const NO_ENCONTRADO = 'Pregunta no encontrada';

    // ================================================================ alumno

    /**
     * POST {cuestionario_id, respuestas: {pregunta_id: respuesta}}: corrige
     * y, si quien contesta tiene el curso, anota el intento.
     *
     * Quien administra la página sin tener el curso puede probar sus
     * preguntas: se corrigen pero no se guardan. Con el curso sin publicar
     * tampoco se guardan aunque tenga acceso (CursosHandler::esVistaPrevia).
     */
    public static function responder($db, Request $req)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        $usuario = $req->usuarioDeCursos($db);

        if ($usuario === null) {
            return Response::unauthorized();
        }

        $userId = (int) $usuario['user_id'];
        $c = Evaluaciones::porId($db, $req->input('cuestionario_id'));

        if ($c === null || !in_array($c['leccion_tipo'], ['video', 'evaluacion'], true)) {
            return Response::notFound(self::NO_ENCONTRADO);
        }

        $acceso = AccesosACursos::vigente($db, $userId, $c['course_id']);
        $esCreador = $c['page_id'] !== null && PageAccess::canManage($db, $c['page_id'], $userId);

        if ($acceso === null && !$esCreador) {
            return $c['curso_estado'] === 'publicado'
                ? Response::error(403, CursosHandler::SIN_ACCESO)
                : Response::notFound(self::NO_ENCONTRADO);
        }

        $guardar = $acceso !== null && !CursosHandler::esVistaPrevia($c['curso_estado'], $esCreador);
        $fila = null;

        if ($guardar) {
            $bloqueo = Evaluaciones::bloqueo($db, $userId, $c['course_id']);

            if (isset($bloqueo['bloqueadas'][$c['lesson_id']])) {
                return Response::json(403, ['error' => Evaluaciones::mensajeDeBloqueo($bloqueo), 'bloqueo' => $bloqueo['evaluacion']]);
            }

            $filas = Evaluaciones::filasDelAlumno($db, $userId, $c['course_id']);
            $fila = isset($filas[$c['id']]) ? $filas[$c['id']] : null;
            $estado = Evaluaciones::estado($c, $fila);

            if ($estado['resuelto']) {
                $mensaje = $c['tipo'] === 'pregunta' ? 'Ya contestaste esta pregunta.' : 'Ya aprobaste esta evaluación.';

                return Response::json(409, ['error' => $mensaje, 'estado' => $estado]);
            }

            if ($estado['restantes'] === 0) {
                return Response::json(403, [
                    'error'  => 'Usaste todos tus intentos. Si querés volver a intentarlo, escribile a quien dicta el curso.',
                    'estado' => $estado,
                ]);
            }
        }

        list($resultado, $error) = Evaluaciones::corregir($c, $req->input('respuestas'));

        if ($error !== null) {
            return Response::error(400, $error);
        }

        $completada = false;

        if ($guardar) {
            $numero = ($fila === null ? 0 : $fila['intentos']) + 1;

            if (!Evaluaciones::anotarIntento($db, $c['id'], $userId, $numero, $resultado, $c)) {
                return Response::error(409, 'Ese intento ya se anotó. Recargá la página.');
            }

            $filas = Evaluaciones::filasDelAlumno($db, $userId, $c['course_id']);
            $fila = isset($filas[$c['id']]) ? $filas[$c['id']] : null;
            $completada = self::completarSiCorresponde($db, $userId, $c, $filas);
        }

        return Response::ok(Evaluaciones::devolucion($c, $resultado) + [
            'guardado'           => $guardar,
            'estado'             => Evaluaciones::estado($c, $fila),
            'leccion_completada' => $completada,
        ]);
    }

    /**
     * Con lo último que contestó, si la lección ya no tiene nada pendiente:
     * una evaluación se completa al aprobarla; un video, si además ya se vio
     * hasta el final (el reproductor lo vuelve a pedir si no).
     */
    private static function completarSiCorresponde($db, $userId, array $c, array $filas)
    {
        if (Evaluaciones::pendientes(Evaluaciones::deLaLeccion($db, $c['lesson_id']), $filas)) {
            return false;
        }

        $progreso = ProgresoDeCursos::delCurso($db, $userId, $c['course_id']);
        $actual = isset($progreso[$c['lesson_id']]) ? $progreso[$c['lesson_id']] : null;

        if ($actual !== null && $actual['completada']) {
            return true;
        }

        $segundos = $actual === null ? 0 : $actual['segundos_vistos'];

        if ($c['leccion_tipo'] !== 'evaluacion' && !ProgresoDeCursos::llegoAlFinal($segundos, $c['duracion_seg'])) {
            return false;
        }

        ProgresoDeCursos::marcar($db, $userId, $c['lesson_id'], $segundos, true);

        return true;
    }

    // =============================================================== creador

    /**
     * GET ?leccion_id=                los cuestionarios de una lección
     * POST {leccion_id, tipo, segundo, titulo?, minimo_aprobacion?,
     *       reintentos?, preguntas: [{tipo, enunciado, opciones?, correcta, explicacion?}]}
     * PUT ?id= {lo mismo}             reemplaza el cuestionario entero
     * DELETE ?id=
     *
     * Responden con los cuestionarios de la lección, como el GET.
     */
    public static function cuestionarios($db, Request $req)
    {
        if (!CursosAdminHandler::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        if ($req->method === 'GET' || $req->method === 'POST') {
            $id = $req->method === 'GET' ? $req->param('leccion_id') : $req->input('leccion_id');
            $leccion = is_numeric($id) ? Cursos::leccion($db, (int) $id) : null;

            if ($leccion === null || !self::puedeEditar($db, $req, $leccion['page_id'])) {
                return Response::notFound('Lección no encontrada');
            }

            if ($req->method === 'GET') {
                return Response::ok(self::deLaLeccion($db, $leccion['id']));
            }

            list($datos, $error) = Evaluaciones::datosDelCuestionario($req->body, $leccion);

            if ($error !== null) {
                return Response::error(400, $error);
            }

            if ($leccion['tipo'] === 'evaluacion' && Evaluaciones::deLaLeccion($db, $leccion['id'])) {
                return Response::error(409, 'Esta evaluación ya tiene sus preguntas: editalas.');
            }

            $nuevo = Evaluaciones::crear($db, $leccion['id'], $datos);

            return Response::created(['id' => $nuevo] + self::deLaLeccion($db, $leccion['id']));
        }

        if ($req->method !== 'PUT' && $req->method !== 'DELETE') {
            return Response::methodNotAllowed();
        }

        $c = Evaluaciones::porId($db, $req->param('id'));

        if ($c === null || !self::puedeEditar($db, $req, $c['page_id'])) {
            return Response::notFound(self::NO_ENCONTRADO);
        }

        if ($req->method === 'DELETE') {
            Evaluaciones::borrar($db, $c['id']);

            return Response::ok(self::deLaLeccion($db, $c['lesson_id']));
        }

        list($datos, $error) = Evaluaciones::datosDelCuestionario($req->body, [
            'tipo' => $c['leccion_tipo'], 'duracion_seg' => $c['duracion_seg'],
        ]);

        if ($error !== null) {
            return Response::error(400, $error);
        }

        Evaluaciones::reemplazar($db, $c['id'], $datos);

        return Response::ok(self::deLaLeccion($db, $c['lesson_id']));
    }

    /**
     * GET ?cuestionario_id=&user_id=   los intentos de un alumno, con sus respuestas
     * POST {cuestionario_id, user_id, cantidad?}  le habilita más intentos (1 por defecto)
     */
    public static function intentos($db, Request $req)
    {
        if (!CursosAdminHandler::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        if ($req->method !== 'GET' && $req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        $leer = $req->method === 'GET' ? [$req, 'param'] : [$req, 'input'];
        $c = Evaluaciones::porId($db, call_user_func($leer, 'cuestionario_id'));

        if ($c === null || !self::puedeEditar($db, $req, $c['page_id'])) {
            return Response::notFound(self::NO_ENCONTRADO);
        }

        $alumnoId = call_user_func($leer, 'user_id');

        if (!is_numeric($alumnoId) || !self::esAlumno($db, $c['course_id'], (int) $alumnoId)) {
            return Response::notFound('Alumno no encontrado');
        }

        $alumnoId = (int) $alumnoId;

        if ($req->method === 'GET') {
            return Response::ok(['intentos' => self::intentosDe($db, $c['id'], $alumnoId)]);
        }

        if ($c['tipo'] !== 'evaluacion') {
            return Response::error(400, 'Sólo las evaluaciones tienen intentos.');
        }

        if ($c['reintentos'] === null) {
            return Response::error(400, 'Esta evaluación ya tiene reintentos ilimitados.');
        }

        $cantidad = $req->input('cantidad', 1);

        if (!is_numeric($cantidad) || (int) $cantidad != $cantidad || (int) $cantidad < 1 || (int) $cantidad > Evaluaciones::MAX_EXTRA_POR_VEZ) {
            return Response::error(400, 'La cantidad tiene que ser de 1 a ' . Evaluaciones::MAX_EXTRA_POR_VEZ . '.');
        }

        Evaluaciones::habilitarIntentos($db, $c['id'], $alumnoId, (int) $cantidad, $req->userId());
        $filas = Evaluaciones::filasDelAlumno($db, $alumnoId, $c['course_id']);

        return Response::ok(['estado' => Evaluaciones::estado($c, isset($filas[$c['id']]) ? $filas[$c['id']] : null)]);
    }

    /**
     * GET ?course_id=&user_id=: lo que contestó un alumno en todas las
     * preguntas y evaluaciones del curso, intento por intento y pregunta por
     * pregunta (Evaluaciones::respuestasDelAlumno). Sólo quien administra la
     * página del curso, y de alguien que tiene o tuvo el curso.
     */
    public static function respuestas($db, Request $req)
    {
        if (!CursosAdminHandler::conSesion($db, $req)) {
            return Response::unauthorized();
        }

        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $cursoId = $req->param('course_id');
        $curso = is_numeric($cursoId) ? Cursos::porId($db, (int) $cursoId) : null;

        if ($curso === null || !self::puedeEditar($db, $req, $curso['page_id'])) {
            return Response::notFound('Curso no encontrado');
        }

        $alumnoId = $req->param('user_id');

        if (!is_numeric($alumnoId) || !self::esAlumno($db, $curso['id'], (int) $alumnoId)) {
            return Response::notFound('Alumno no encontrado');
        }

        return Response::ok([
            'cuestionarios' => Evaluaciones::respuestasDelAlumno($db, (int) $curso['id'], (int) $alumnoId),
        ]);
    }

    // ============================================================= internos

    private static function deLaLeccion($db, $leccionId)
    {
        return [
            'cuestionarios' => array_map([Evaluaciones::class, 'paraElCreador'], Evaluaciones::deLaLeccion($db, $leccionId)),
        ];
    }

    private static function puedeEditar($db, Request $req, $pageId)
    {
        return $pageId !== null && PageAccess::canManage($db, (int) $pageId, $req->userId());
    }

    /** Si la persona tiene o tuvo el curso (cualquier acceso, aunque esté vencido). */
    private static function esAlumno($db, $cursoId, $userId)
    {
        $stmt = $db->prepare('SELECT 1 FROM course_access WHERE course_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute([(int) $cursoId, (int) $userId]);

        return $stmt->fetchColumn() !== false;
    }

    private static function intentosDe($db, $quizId, $userId)
    {
        $stmt = $db->prepare('
            SELECT numero, respuestas, correctas, total, puntaje, aprobado, creado_en
            FROM course_quiz_attempts
            WHERE quiz_id = ? AND user_id = ?
            ORDER BY numero
        ');
        $stmt->execute([(int) $quizId, (int) $userId]);

        return array_map(function ($f) {
            $respuestas = json_decode($f['respuestas'], true);

            return [
                'numero'     => (int) $f['numero'],
                'correctas'  => (int) $f['correctas'],
                'total'      => (int) $f['total'],
                'puntaje'    => (int) $f['puntaje'],
                'aprobado'   => (int) $f['aprobado'] === 1,
                'creado_en'  => $f['creado_en'],
                'respuestas' => is_array($respuestas) ? $respuestas : [],
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
