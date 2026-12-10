<?php

/**
 * Preguntas sobre el video y evaluaciones de los cursos
 * (docs/ANALISIS-CURSOS.md §6.9).
 *
 * Un cuestionario (course_quizzes) es:
 *   - una placa sobre el video de una lección, en un segundo o al final
 *     (segundo NULL): tipo 'pregunta' (una pregunta; se contesta y se sigue,
 *     acierte o no) o 'evaluacion' (obligatoria: hay que aprobarla);
 *   - la evaluación de una lección de tipo 'evaluacion' (una sola por
 *     lección, segundo NULL).
 *
 * Una evaluación tiene varias preguntas, un porcentaje mínimo para aprobar y
 * una cantidad de intentos (por defecto, ilimitados hasta aprobar),
 * más los intentos extra que habilite el creador. Mientras el alumno no
 * apruebe una evaluación, las lecciones que siguen quedan bloqueadas y la
 * lección donde está no se completa (Evaluaciones::bloqueo).
 *
 * Todo se corrige acá, en el servidor: la respuesta correcta y la
 * explicación no salen hacia el alumno antes de que conteste
 * (Evaluaciones::paraElAlumno las saca), y después sólo las de las preguntas
 * que el creador marcó para mostrar (Evaluaciones::devolucion).
 */
class Evaluaciones
{
    const TIPOS = ['pregunta', 'evaluacion'];

    /**
     * Los tipos de pregunta. Para sumar uno: su validación en datosDeLaPregunta,
     * su corrección en esCorrecta y su formulario en el editor. La columna es
     * VARCHAR: no hace falta migrar.
     */
    const TIPOS_DE_PREGUNTA = [
        'opcion_multiple' => 'Opción múltiple',
        'verdadero_falso' => 'Verdadero o falso',
    ];

    const MINIMO_POR_DEFECTO = 70;
    /** Tope de intentos configurables; sin cantidad, son ilimitados. */
    const INTENTOS_MAXIMOS = 100;

    const MAX_PREGUNTAS = 50;
    const MIN_OPCIONES = 2;
    const MAX_OPCIONES = 8;
    const LARGO_ENUNCIADO = 1000;
    const LARGO_OPCION = 300;
    const LARGO_EXPLICACION = 2000;
    const LARGO_TITULO = 200;

    /** Intentos extra que el creador puede habilitar de una vez. */
    const MAX_EXTRA_POR_VEZ = 10;

    // ================================================================ validar

    /**
     * Los datos de un cuestionario, validados contra la lección donde va.
     *
     * @param array $leccion la lección (tipo, duracion_seg)
     * @return array [datos, error]: datos = tipo, segundo, titulo,
     *               minimo_aprobacion, reintentos, preguntas[]
     */
    public static function datosDelCuestionario(array $body, array $leccion)
    {
        $tipoDeLeccion = isset($leccion['tipo']) ? $leccion['tipo'] : null;

        if ($tipoDeLeccion !== 'video' && $tipoDeLeccion !== 'evaluacion') {
            return [null, 'Sólo las lecciones de video y las evaluaciones llevan preguntas.'];
        }

        $tipo = isset($body['tipo']) && $body['tipo'] !== '' ? $body['tipo'] : 'pregunta';

        if (!in_array($tipo, self::TIPOS, true)) {
            return [null, 'El tipo tiene que ser pregunta o evaluacion.'];
        }

        if ($tipoDeLeccion === 'evaluacion') {
            $tipo = 'evaluacion';
        }

        $segundo = null;

        if ($tipoDeLeccion === 'video' && isset($body['segundo']) && $body['segundo'] !== '') {
            if (!is_numeric($body['segundo']) || (int) $body['segundo'] < 0 || (int) $body['segundo'] > ProgresoDeCursos::SEGUNDOS_MAXIMOS) {
                return [null, 'El momento de la placa tiene que ser un segundo del video (o "al final").'];
            }

            $segundo = (int) $body['segundo'];
            $duracion = isset($leccion['duracion_seg']) ? (int) $leccion['duracion_seg'] : 0;

            if ($duracion > 0 && $segundo >= $duracion) {
                return [null, 'Ese momento está después del final del video: elegí uno antes o "al final".'];
            }
        }

        $titulo = self::texto(isset($body['titulo']) ? $body['titulo'] : null);

        if (self::largo($titulo) > self::LARGO_TITULO) {
            return [null, 'El título puede tener hasta ' . self::LARGO_TITULO . ' caracteres.'];
        }

        $minimo = self::MINIMO_POR_DEFECTO;

        if (isset($body['minimo_aprobacion']) && $body['minimo_aprobacion'] !== '') {
            $m = $body['minimo_aprobacion'];

            if (!is_numeric($m) || (int) $m != $m || (int) $m < 0 || (int) $m > 100) {
                return [null, 'El mínimo para aprobar tiene que ser un porcentaje de 0 a 100.'];
            }

            $minimo = (int) $m;
        }

        // Intentos: los que ponga el creador (el total, contando el primero);
        // sin cantidad, ilimitados hasta aprobar (decisión de Cristian,
        // 10/12/2026). Se guarda como reintentos = intentos - 1 (NULL =
        // ilimitados). Se acepta también reintentos, la forma anterior.
        $reintentos = null;

        if (array_key_exists('intentos', $body)) {
            $n = $body['intentos'];

            if ($n === null || $n === '' || $n === 'ilimitados') {
                $reintentos = null;
            } elseif (is_numeric($n) && (int) $n == $n && (int) $n >= 1 && (int) $n <= self::INTENTOS_MAXIMOS) {
                $reintentos = (int) $n - 1;
            } else {
                return [null, 'La cantidad de intentos tiene que ser de 1 a ' . self::INTENTOS_MAXIMOS . ', o quedar vacía para que sean ilimitados.'];
            }
        } elseif (array_key_exists('reintentos', $body)) {
            $r = $body['reintentos'];

            if ($r === null || $r === '' || $r === 'ilimitados') {
                $reintentos = null;
            } elseif (is_numeric($r) && (int) $r == $r && (int) $r >= 0 && (int) $r < self::INTENTOS_MAXIMOS) {
                $reintentos = (int) $r;
            } else {
                return [null, 'Los reintentos tienen que ser de 0 a ' . (self::INTENTOS_MAXIMOS - 1) . ', o ilimitados.'];
            }
        }

        $lista = isset($body['preguntas']) && is_array($body['preguntas']) ? array_values($body['preguntas']) : [];

        if (!$lista) {
            return [null, 'Agregá al menos una pregunta.'];
        }

        if ($tipo === 'pregunta' && count($lista) !== 1) {
            return [null, 'Una placa de pregunta lleva una sola pregunta: para varias, usá una evaluación.'];
        }

        if (count($lista) > self::MAX_PREGUNTAS) {
            return [null, 'Una evaluación puede tener hasta ' . self::MAX_PREGUNTAS . ' preguntas.'];
        }

        $preguntas = [];

        foreach ($lista as $i => $p) {
            list($pregunta, $error) = self::datosDeLaPregunta(is_array($p) ? $p : []);

            if ($error !== null) {
                return [null, count($lista) > 1 ? 'Pregunta ' . ($i + 1) . ': ' . $error : $error];
            }

            $preguntas[] = $pregunta;
        }

        return [[
            'tipo'              => $tipo,
            'segundo'           => $segundo,
            'titulo'            => $titulo === '' ? null : $titulo,
            'minimo_aprobacion' => $minimo,
            'reintentos'        => $reintentos,
            'preguntas'         => $preguntas,
        ], null];
    }

    /**
     * Una pregunta: tipo, enunciado, opciones (las de opción múltiple),
     * correcta (el índice de la opción, o true/false), explicación opcional y
     * mostrar_correcta (si el alumno ve el detalle al terminar; por defecto, sí).
     *
     * @return array [pregunta, error]
     */
    public static function datosDeLaPregunta(array $p)
    {
        $tipo = isset($p['tipo']) ? $p['tipo'] : null;

        if (!is_string($tipo) || !isset(self::TIPOS_DE_PREGUNTA[$tipo])) {
            return [null, 'el tipo de pregunta tiene que ser opción múltiple o verdadero o falso.'];
        }

        $enunciado = self::texto(isset($p['enunciado']) ? $p['enunciado'] : null, false);

        if ($enunciado === '' || self::largo($enunciado) > self::LARGO_ENUNCIADO) {
            return [null, 'la pregunta es obligatoria y puede tener hasta ' . self::LARGO_ENUNCIADO . ' caracteres.'];
        }

        $explicacion = self::texto(isset($p['explicacion']) ? $p['explicacion'] : null, false);

        if (self::largo($explicacion) > self::LARGO_EXPLICACION) {
            return [null, 'la explicación puede tener hasta ' . self::LARGO_EXPLICACION . ' caracteres.'];
        }

        $correcta = array_key_exists('correcta', $p) ? $p['correcta'] : null;
        $opciones = null;

        if ($tipo === 'opcion_multiple') {
            $crudas = isset($p['opciones']) && is_array($p['opciones']) ? array_values($p['opciones']) : [];
            $opciones = [];

            foreach ($crudas as $o) {
                $o = self::texto($o);

                if ($o === '') {
                    return [null, 'hay una opción vacía.'];
                }

                if (self::largo($o) > self::LARGO_OPCION) {
                    return [null, 'cada opción puede tener hasta ' . self::LARGO_OPCION . ' caracteres.'];
                }

                $opciones[] = $o;
            }

            if (count($opciones) < self::MIN_OPCIONES || count($opciones) > self::MAX_OPCIONES) {
                return [null, 'tiene que tener de ' . self::MIN_OPCIONES . ' a ' . self::MAX_OPCIONES . ' opciones.'];
            }

            if (!self::esEntero($correcta) || (int) $correcta < 0 || (int) $correcta >= count($opciones)) {
                return [null, 'marcá cuál es la opción correcta.'];
            }

            $correcta = (int) $correcta;
        } else {
            $correcta = self::booleano($correcta);

            if ($correcta === null) {
                return [null, 'marcá si es verdadero o falso.'];
            }
        }

        // Si al terminar el intento el alumno ve si acertó, cuál era la
        // correcta y la explicación. Sin el dato, sí.
        $mostrar = true;

        if (array_key_exists('mostrar_correcta', $p)) {
            $mostrar = self::booleano($p['mostrar_correcta']);

            if ($mostrar === null) {
                return [null, 'indicá si se muestra la respuesta correcta.'];
            }
        }

        return [[
            'tipo'             => $tipo,
            'enunciado'        => $enunciado,
            'opciones'         => $opciones,
            'correcta'         => $correcta,
            'explicacion'      => $explicacion === '' ? null : $explicacion,
            'mostrar_correcta' => $mostrar,
        ], null];
    }

    // ============================================================== corregir

    /**
     * Si una respuesta es la correcta: true / false, o null si la respuesta
     * no tiene la forma que pide la pregunta (no se puede corregir).
     */
    public static function esCorrecta(array $pregunta, $respuesta)
    {
        if ($pregunta['tipo'] === 'opcion_multiple') {
            $cantidad = is_array($pregunta['opciones']) ? count($pregunta['opciones']) : 0;

            if (!self::esEntero($respuesta) || (int) $respuesta < 0 || (int) $respuesta >= $cantidad) {
                return null;
            }

            return (int) $respuesta === (int) $pregunta['correcta'];
        }

        if ($pregunta['tipo'] === 'verdadero_falso') {
            $valor = self::booleano($respuesta);

            return $valor === null ? null : $valor === (bool) $pregunta['correcta'];
        }

        return null;
    }

    /** La respuesta como se guarda en el intento (la forma normalizada). */
    private static function normalizada(array $pregunta, $respuesta)
    {
        return $pregunta['tipo'] === 'opcion_multiple' ? (int) $respuesta : self::booleano($respuesta);
    }

    /**
     * Corrige un intento completo.
     *
     * @param array $cuestionario con 'preguntas' (completas, con la correcta)
     * @param mixed $respuestas   pregunta_id => respuesta
     * @return array [resultado, error]: resultado = correctas, total, puntaje,
     *               aprobado, respuestas[{pregunta_id, respuesta, correcta}]
     */
    public static function corregir(array $cuestionario, $respuestas)
    {
        if (!is_array($respuestas)) {
            return [null, 'Faltan las respuestas.'];
        }

        $detalle = [];
        $correctas = 0;

        foreach ($cuestionario['preguntas'] as $p) {
            $clave = (string) $p['id'];
            $respuesta = array_key_exists($clave, $respuestas) ? $respuestas[$clave]
                : (array_key_exists((int) $p['id'], $respuestas) ? $respuestas[(int) $p['id']] : null);
            $bien = $respuesta === null ? null : self::esCorrecta($p, $respuesta);

            if ($bien === null) {
                return [null, 'Contestá todas las preguntas.'];
            }

            $correctas += $bien ? 1 : 0;
            $detalle[] = ['pregunta_id' => (int) $p['id'], 'respuesta' => self::normalizada($p, $respuesta), 'correcta' => $bien];
        }

        $total = count($cuestionario['preguntas']);
        $puntaje = $total > 0 ? (int) floor(100 * $correctas / $total + 1e-9) : 0;
        $aprobado = $cuestionario['tipo'] === 'evaluacion'
            ? $puntaje >= (int) $cuestionario['minimo_aprobacion']
            : $correctas === $total;

        return [[
            'correctas'  => $correctas,
            'total'      => $total,
            'puntaje'    => $puntaje,
            'aprobado'   => $aprobado,
            'respuestas' => $detalle,
        ], null];
    }

    // ================================================================ estado

    /**
     * Cómo está un alumno en un cuestionario.
     *
     * @param array      $cuestionario tipo, reintentos
     * @param array|null $fila         lo que dice la base: intentos, aprobado,
     *                                 mejor_puntaje, ultimo_puntaje, extra
     */
    public static function estado(array $cuestionario, ?array $fila)
    {
        $usados = $fila === null ? 0 : (int) $fila['intentos'];
        $extra = $fila === null || !isset($fila['extra']) ? 0 : (int) $fila['extra'];
        $aprobado = $fila !== null && !empty($fila['aprobado']);
        $esEvaluacion = $cuestionario['tipo'] === 'evaluacion';

        if ($esEvaluacion) {
            $permitidos = $cuestionario['reintentos'] === null ? null : 1 + (int) $cuestionario['reintentos'] + $extra;
        } else {
            // Una placa de pregunta se contesta una vez.
            $permitidos = 1;
        }

        $resuelto = $esEvaluacion ? $aprobado : $usados > 0;

        return [
            'intentos'       => $usados,
            'permitidos'     => $permitidos,
            'restantes'      => $permitidos === null ? null : max(0, $permitidos - $usados),
            'aprobado'       => $aprobado,
            'resuelto'       => $resuelto,
            'bloqueado'      => $esEvaluacion && !$aprobado && $permitidos !== null && $usados >= $permitidos,
            'mejor_puntaje'  => $fila === null || $fila['mejor_puntaje'] === null ? null : (int) $fila['mejor_puntaje'],
            'ultimo_puntaje' => $fila === null || $fila['ultimo_puntaje'] === null ? null : (int) $fila['ultimo_puntaje'],
        ];
    }

    /**
     * quiz_id => fila (intentos, aprobado, mejor_puntaje, ultimo_puntaje,
     * extra) de un alumno en los cuestionarios de un curso.
     */
    public static function filasDelAlumno($db, $userId, $cursoId)
    {
        $porAlumno = self::filasDelCurso($db, $cursoId, $userId);

        return isset($porAlumno[(int) $userId]) ? $porAlumno[(int) $userId] : [];
    }

    /**
     * user_id => quiz_id => fila, de todos los alumnos del curso (o de uno).
     */
    public static function filasDelCurso($db, $cursoId, $userId = null)
    {
        $filtro = $userId === null ? '' : ' AND a.user_id = ?';
        $params = $userId === null ? [(int) $cursoId] : [(int) $cursoId, (int) $userId];

        $stmt = $db->prepare('
            SELECT a.quiz_id, a.user_id, COUNT(*) AS intentos, MAX(a.aprobado) AS aprobado,
                   MAX(a.puntaje) AS mejor_puntaje,
                   SUBSTRING_INDEX(GROUP_CONCAT(a.puntaje ORDER BY a.numero DESC), \',\', 1) AS ultimo_puntaje
            FROM course_quiz_attempts a
            INNER JOIN course_quizzes q ON q.id = a.quiz_id
            INNER JOIN course_lessons l ON l.id = q.lesson_id
            INNER JOIN course_modules m ON m.id = l.module_id
            WHERE m.course_id = ?' . $filtro . '
            GROUP BY a.quiz_id, a.user_id
        ');
        $stmt->execute($params);
        $mapa = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $mapa[(int) $f['user_id']][(int) $f['quiz_id']] = [
                'intentos'       => (int) $f['intentos'],
                'aprobado'       => (int) $f['aprobado'] === 1,
                'mejor_puntaje'  => $f['mejor_puntaje'],
                'ultimo_puntaje' => $f['ultimo_puntaje'],
                'extra'          => 0,
            ];
        }

        $stmt = $db->prepare('
            SELECT e.quiz_id, e.user_id, e.extra
            FROM course_quiz_extra_attempts e
            INNER JOIN course_quizzes q ON q.id = e.quiz_id
            INNER JOIN course_lessons l ON l.id = q.lesson_id
            INNER JOIN course_modules m ON m.id = l.module_id
            WHERE m.course_id = ?' . str_replace('a.user_id', 'e.user_id', $filtro) . '
        ');
        $stmt->execute($params);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $u = (int) $f['user_id'];
            $q = (int) $f['quiz_id'];

            if (!isset($mapa[$u][$q])) {
                $mapa[$u][$q] = ['intentos' => 0, 'aprobado' => false, 'mejor_puntaje' => null, 'ultimo_puntaje' => null, 'extra' => 0];
            }

            $mapa[$u][$q]['extra'] = (int) $f['extra'];
        }

        return $mapa;
    }

    // =============================================================== bloqueo

    /**
     * Hasta dónde puede avanzar un alumno en un curso.
     *
     * Recorre las lecciones en el orden del temario: la primera que tiene una
     * evaluación sin aprobar es el "tope"; las que vienen después quedan
     * bloqueadas. Las placas de pregunta no bloquean otras lecciones (sólo
     * que se complete la suya).
     *
     * @return array tope (lesson_id o null), bloqueadas (lesson_id => true),
     *               evaluacion (lo que falta aprobar: titulo, leccion_id) o null
     */
    public static function bloqueo($db, $userId, $cursoId)
    {
        $cuestionarios = self::delCurso($db, $cursoId);
        $sinBloqueo = ['tope' => null, 'bloqueadas' => [], 'evaluacion' => null];

        $evaluaciones = array_filter($cuestionarios, function ($c) {
            return $c['tipo'] === 'evaluacion';
        });

        if (!$evaluaciones) {
            return $sinBloqueo;
        }

        $filas = self::filasDelAlumno($db, $userId, $cursoId);
        $tope = null;
        $pendiente = null;

        foreach ($evaluaciones as $c) {
            $fila = isset($filas[$c['id']]) ? $filas[$c['id']] : null;

            if (!self::estado($c, $fila)['aprobado']) {
                $tope = $c['lesson_id'];
                $pendiente = $c;
                break;
            }
        }

        if ($tope === null) {
            return $sinBloqueo;
        }

        $bloqueadas = [];
        $despues = false;

        foreach (self::leccionesEnOrden($db, $cursoId) as $l) {
            if ($despues) {
                $bloqueadas[(int) $l['id']] = true;
            } elseif ((int) $l['id'] === $tope) {
                $despues = true;
            }
        }

        return [
            'tope'       => $tope,
            'bloqueadas' => $bloqueadas,
            'evaluacion' => [
                'leccion_id' => $tope,
                'titulo'     => $pendiente['titulo'] !== null ? $pendiente['titulo'] : $pendiente['leccion_titulo'],
            ],
        ];
    }

    /** El mensaje para un alumno que quiere entrar a una lección bloqueada. */
    public static function mensajeDeBloqueo(array $bloqueo)
    {
        return 'Para seguir, primero aprobá «' . $bloqueo['evaluacion']['titulo'] . '».';
    }

    /**
     * Lo que falta resolver en una lección para completarla: los cuestionarios
     * sin contestar (preguntas) o sin aprobar (evaluaciones).
     *
     * @param array $cuestionarios los de la lección (Evaluaciones::deLaLeccion)
     * @param array $filas         quiz_id => fila del alumno
     */
    public static function pendientes(array $cuestionarios, array $filas)
    {
        return array_values(array_filter($cuestionarios, function ($c) use ($filas) {
            return !self::estado($c, isset($filas[$c['id']]) ? $filas[$c['id']] : null)['resuelto'];
        }));
    }

    /**
     * Hasta qué segundo puede llegar el progreso: el de la primera placa
     * pendiente con un momento fijo. Adelantar el video más allá no cuenta
     * (el reproductor también lo vuelve atrás). null = sin límite.
     */
    public static function segundoMaximo(array $pendientes)
    {
        $max = null;

        foreach ($pendientes as $c) {
            if ($c['segundo'] !== null && ($max === null || (int) $c['segundo'] < $max)) {
                $max = (int) $c['segundo'];
            }
        }

        return $max;
    }

    // ================================================================ leer

    /**
     * Lo que contestó un alumno en cada pregunta y evaluación de un curso,
     * para el creador: por cuestionario (en el orden del temario), cada
     * intento con su fecha, puntaje y si aprobó, y por pregunta lo que
     * eligió, cuál era la correcta y si acertó.
     *
     * Cada pregunta sale de la foto guardada en el intento; los intentos de
     * antes de la foto se cruzan con las preguntas de ahora, y si la pregunta
     * ya no está (se editó el cuestionario), queda sin enunciado y con
     * 'modificada' => true.
     *
     * @return array[] cuestionario_id, tipo, titulo, leccion_id,
     *                 leccion_titulo, segundo, estado, intentos[]
     */
    public static function respuestasDelAlumno($db, $cursoId, $userId)
    {
        $cuestionarios = self::delCurso($db, $cursoId);

        if (!$cuestionarios) {
            return [];
        }

        $preguntas = self::preguntasDe($db, array_column($cuestionarios, 'id'));
        $filas = self::filasDelAlumno($db, $userId, $cursoId);

        $stmt = $db->prepare('
            SELECT a.quiz_id, a.numero, a.respuestas, a.correctas, a.total, a.puntaje, a.aprobado, a.creado_en
            FROM course_quiz_attempts a
            INNER JOIN course_quizzes q ON q.id = a.quiz_id
            INNER JOIN course_lessons l ON l.id = q.lesson_id
            INNER JOIN course_modules m ON m.id = l.module_id
            WHERE m.course_id = ? AND a.user_id = ?
            ORDER BY a.quiz_id, a.numero
        ');
        $stmt->execute([(int) $cursoId, (int) $userId]);
        $intentos = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $intentos[(int) $f['quiz_id']][] = $f;
        }

        return array_map(function ($c) use ($preguntas, $filas, $intentos) {
            $actuales = [];

            foreach (isset($preguntas[$c['id']]) ? $preguntas[$c['id']] : [] as $p) {
                $actuales[$p['id']] = $p;
            }

            return [
                'cuestionario_id' => $c['id'],
                'tipo'            => $c['tipo'],
                'titulo'          => $c['titulo'],
                'leccion_id'      => $c['lesson_id'],
                'leccion_titulo'  => $c['leccion_titulo'],
                'segundo'         => $c['segundo'],
                'estado'          => self::estado($c, isset($filas[$c['id']]) ? $filas[$c['id']] : null),
                'intentos'        => array_map(function ($f) use ($actuales) {
                    return self::intentoParaElCreador($f, $actuales);
                }, isset($intentos[$c['id']]) ? $intentos[$c['id']] : []),
            ];
        }, $cuestionarios);
    }

    /** Un intento guardado, con el detalle de cada pregunta (respuestasDelAlumno). */
    private static function intentoParaElCreador(array $f, array $actuales)
    {
        $guardadas = json_decode($f['respuestas'], true);
        $detalle = [];

        foreach (is_array($guardadas) ? $guardadas : [] as $r) {
            if (!is_array($r) || !isset($r['pregunta_id'])) {
                continue;
            }

            $id = (int) $r['pregunta_id'];
            $foto = array_key_exists('enunciado', $r);
            $actual = isset($actuales[$id]) ? $actuales[$id] : null;
            $fuente = $foto ? $r : $actual;

            $detalle[] = [
                'pregunta_id'        => $id,
                'tipo'               => $fuente === null ? null : $fuente['tipo'],
                'enunciado'          => $fuente === null ? null : $fuente['enunciado'],
                'opciones'           => $fuente === null ? null : $fuente['opciones'],
                'respuesta'          => array_key_exists('respuesta', $r) ? $r['respuesta'] : null,
                'respuesta_correcta' => $foto ? $r['respuesta_correcta'] : ($actual === null ? null : $actual['correcta']),
                'acerto'             => !empty($r['correcta']),
                // Sin foto y sin la pregunta de ahora: se editó el cuestionario después.
                'modificada'         => $fuente === null,
            ];
        }

        return [
            'numero'     => (int) $f['numero'],
            'fecha'      => $f['creado_en'],
            'correctas'  => (int) $f['correctas'],
            'total'      => (int) $f['total'],
            'puntaje'    => (int) $f['puntaje'],
            'aprobado'   => (int) $f['aprobado'] === 1,
            'respuestas' => $detalle,
        ];
    }


    /**
     * Los cuestionarios de un curso, sin preguntas, en el orden del temario
     * (y dentro de una lección, por segundo; los del final, al final). Los de
     * una lección que pasó a ser de texto no cuentan (quedan guardados por si
     * vuelve a ser de video).
     */
    public static function delCurso($db, $cursoId)
    {
        $stmt = $db->prepare('
            SELECT q.*, l.titulo AS leccion_titulo
            FROM course_quizzes q
            INNER JOIN course_lessons l ON l.id = q.lesson_id
            INNER JOIN course_modules m ON m.id = l.module_id
            WHERE m.course_id = ? AND l.tipo IN (\'video\', \'evaluacion\')
            ORDER BY m.orden, m.id, l.orden, l.id, q.segundo IS NULL, q.segundo, q.id
        ');
        $stmt->execute([(int) $cursoId]);

        return array_map([self::class, 'fila'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** Los cuestionarios de una lección con sus preguntas completas. */
    public static function deLaLeccion($db, $leccionId)
    {
        $stmt = $db->prepare('
            SELECT q.*, l.titulo AS leccion_titulo
            FROM course_quizzes q
            INNER JOIN course_lessons l ON l.id = q.lesson_id
            WHERE q.lesson_id = ? AND l.tipo IN (\'video\', \'evaluacion\')
            ORDER BY q.segundo IS NULL, q.segundo, q.id
        ');
        $stmt->execute([(int) $leccionId]);
        $cuestionarios = array_map([self::class, 'fila'], $stmt->fetchAll(PDO::FETCH_ASSOC));

        if (!$cuestionarios) {
            return [];
        }

        $ids = array_column($cuestionarios, 'id');
        $preguntas = self::preguntasDe($db, $ids);

        return array_map(function ($c) use ($preguntas) {
            $c['preguntas'] = isset($preguntas[$c['id']]) ? $preguntas[$c['id']] : [];

            return $c;
        }, $cuestionarios);
    }

    /** Un cuestionario con sus preguntas y la lección y el curso donde está, o null. */
    public static function porId($db, $id)
    {
        if (!is_numeric($id)) {
            return null;
        }

        $stmt = $db->prepare('
            SELECT q.*, l.titulo AS leccion_titulo, l.tipo AS leccion_tipo, l.duracion_seg,
                   l.vista_previa, m.course_id, c.page_id, c.estado AS curso_estado
            FROM course_quizzes q
            INNER JOIN course_lessons l ON l.id = q.lesson_id
            INNER JOIN course_modules m ON m.id = l.module_id
            INNER JOIN courses c ON c.id = m.course_id AND c.borrado_en IS NULL
            WHERE q.id = ?
        ');
        $stmt->execute([(int) $id]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false) {
            return null;
        }

        $c = self::fila($fila) + [
            'leccion_tipo'  => $fila['leccion_tipo'],
            'duracion_seg'  => $fila['duracion_seg'],
            'vista_previa'  => $fila['vista_previa'],
            'course_id'     => (int) $fila['course_id'],
            'page_id'       => $fila['page_id'] === null ? null : (int) $fila['page_id'],
            'curso_estado'  => $fila['curso_estado'],
        ];
        $preguntas = self::preguntasDe($db, [$c['id']]);
        $c['preguntas'] = isset($preguntas[$c['id']]) ? $preguntas[$c['id']] : [];

        return $c;
    }

    /** quiz_id => preguntas (con la correcta), en orden. */
    private static function preguntasDe($db, array $ids)
    {
        if (!$ids) {
            return [];
        }

        $stmt = $db->prepare('SELECT * FROM course_questions WHERE quiz_id IN ('
            . implode(', ', array_fill(0, count($ids), '?')) . ') ORDER BY orden, id');
        $stmt->execute(array_map('intval', $ids));
        $mapa = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $opciones = $p['opciones'] === null ? null : json_decode($p['opciones'], true);
            $correcta = json_decode($p['correcta'], true);

            $mapa[(int) $p['quiz_id']][] = [
                'id'          => (int) $p['id'],
                'tipo'        => $p['tipo'],
                'enunciado'   => $p['enunciado'],
                'opciones'    => is_array($opciones) ? $opciones : null,
                'correcta'    => $correcta,
                'explicacion' => $p['explicacion'],
                'mostrar_correcta' => (int) $p['mostrar_correcta'] === 1,
            ];
        }

        return $mapa;
    }

    /** Las lecciones del curso en el orden del temario (id, titulo). */
    private static function leccionesEnOrden($db, $cursoId)
    {
        $stmt = $db->prepare('
            SELECT l.id, l.titulo
            FROM course_lessons l
            INNER JOIN course_modules m ON m.id = l.module_id
            WHERE m.course_id = ?
            ORDER BY m.orden, m.id, l.orden, l.id
        ');
        $stmt->execute([(int) $cursoId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function fila(array $f)
    {
        return [
            'id'                => (int) $f['id'],
            'lesson_id'         => (int) $f['lesson_id'],
            'leccion_titulo'    => isset($f['leccion_titulo']) ? $f['leccion_titulo'] : null,
            'tipo'              => $f['tipo'],
            'segundo'           => $f['segundo'] === null ? null : (int) $f['segundo'],
            'titulo'            => $f['titulo'],
            'minimo_aprobacion' => (int) $f['minimo_aprobacion'],
            'reintentos'        => $f['reintentos'] === null ? null : (int) $f['reintentos'],
        ];
    }

    // ============================================================== mostrar

    /**
     * Lo que ve el alumno de un cuestionario: las preguntas sin la correcta
     * ni la explicación, y su estado.
     */
    public static function paraElAlumno(array $c, ?array $fila)
    {
        return [
            'id'                => $c['id'],
            'tipo'              => $c['tipo'],
            'segundo'           => $c['segundo'],
            'titulo'            => $c['titulo'],
            'minimo_aprobacion' => $c['minimo_aprobacion'],
            'reintentos'        => $c['reintentos'],
            // Intentos en total (null = ilimitados), como los configura el creador.
            'intentos'          => $c['reintentos'] === null ? null : $c['reintentos'] + 1,
            'preguntas'         => array_map(function ($p) {
                return [
                    'id'        => $p['id'],
                    'tipo'      => $p['tipo'],
                    'enunciado' => $p['enunciado'],
                    'opciones'  => $p['opciones'],
                ];
            }, $c['preguntas']),
            'estado'            => self::estado($c, $fila),
        ];
    }

    /** Lo que ve el creador en el editor: todo. */
    public static function paraElCreador(array $c)
    {
        return [
            'id'                => $c['id'],
            'lesson_id'         => $c['lesson_id'],
            'tipo'              => $c['tipo'],
            'segundo'           => $c['segundo'],
            'titulo'            => $c['titulo'],
            'minimo_aprobacion' => $c['minimo_aprobacion'],
            'reintentos'        => $c['reintentos'],
            // Intentos en total (null = ilimitados), como los configura el creador.
            'intentos'          => $c['reintentos'] === null ? null : $c['reintentos'] + 1,
            'preguntas'         => $c['preguntas'],
        ];
    }

    /**
     * La corrección que se le muestra al alumno: el puntaje, y el detalle
     * (si acertó, la respuesta correcta y la explicación) sólo de las
     * preguntas que el creador marcó con "mostrar la respuesta correcta". El
     * resto sólo cuenta para el puntaje (decisión de Cristian, 10/12/2026: la
     * opción es por pregunta, no por curso ni por evaluación).
     */
    public static function devolucion(array $c, array $resultado)
    {
        $porId = [];

        foreach ($c['preguntas'] as $p) {
            $porId[$p['id']] = $p;
        }

        $detalle = [];

        foreach ($resultado['respuestas'] as $r) {
            $p = $porId[$r['pregunta_id']];

            if (empty($p['mostrar_correcta'])) {
                continue;
            }

            $detalle[] = [
                'pregunta_id'        => $r['pregunta_id'],
                'correcta'           => $r['correcta'],
                'respuesta_correcta' => $p['correcta'],
                'explicacion'        => $p['explicacion'],
            ];
        }

        return [
            'correctas' => $resultado['correctas'],
            'total'     => $resultado['total'],
            'puntaje'   => $resultado['puntaje'],
            'aprobado'  => $resultado['aprobado'],
            'minimo'    => $c['tipo'] === 'evaluacion' ? $c['minimo_aprobacion'] : null,
            'detalle'   => $detalle,
        ];
    }

    // ============================================================= escribir

    /** Crea un cuestionario con sus preguntas. Devuelve el id. */
    public static function crear($db, $leccionId, array $datos)
    {
        $db->beginTransaction();

        try {
            $stmt = $db->prepare('
                INSERT INTO course_quizzes (lesson_id, tipo, segundo, titulo, minimo_aprobacion, reintentos)
                VALUES (?, ?, ?, ?, ?, ?)
            ');
            $stmt->execute([(int) $leccionId, $datos['tipo'], $datos['segundo'], $datos['titulo'],
                $datos['minimo_aprobacion'], $datos['reintentos']]);
            $id = (int) $db->lastInsertId();
            self::guardarPreguntas($db, $id, $datos['preguntas']);
            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }

        return $id;
    }

    /**
     * Reemplaza un cuestionario (datos y preguntas). Los intentos ya hechos
     * quedan como fueron: guardan sus propias respuestas.
     */
    public static function reemplazar($db, $id, array $datos)
    {
        $db->beginTransaction();

        try {
            $db->prepare('
                UPDATE course_quizzes SET tipo = ?, segundo = ?, titulo = ?, minimo_aprobacion = ?, reintentos = ?
                WHERE id = ?
            ')->execute([$datos['tipo'], $datos['segundo'], $datos['titulo'], $datos['minimo_aprobacion'],
                $datos['reintentos'], (int) $id]);
            $db->prepare('DELETE FROM course_questions WHERE quiz_id = ?')->execute([(int) $id]);
            self::guardarPreguntas($db, $id, $datos['preguntas']);
            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public static function borrar($db, $id)
    {
        $db->prepare('DELETE FROM course_quizzes WHERE id = ?')->execute([(int) $id]);
    }

    private static function guardarPreguntas($db, $quizId, array $preguntas)
    {
        $stmt = $db->prepare('
            INSERT INTO course_questions (quiz_id, orden, tipo, enunciado, opciones, correcta, explicacion, mostrar_correcta)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');

        foreach ($preguntas as $i => $p) {
            $stmt->execute([
                (int) $quizId, $i, $p['tipo'], $p['enunciado'],
                $p['opciones'] === null ? null : json_encode($p['opciones'], JSON_UNESCAPED_UNICODE),
                json_encode($p['correcta']),
                $p['explicacion'],
                $p['mostrar_correcta'] ? 1 : 0,
            ]);
        }
    }

    /**
     * Lo más que se guarda en course_quiz_attempts.respuestas (TEXT: 64 KB)
     * con la foto de las preguntas. Una evaluación de 50 preguntas largas
     * puede pasarse: entonces se guarda sin la foto, como antes.
     */
    const BYTES_MAXIMOS_DEL_INTENTO = 60000;

    /**
     * Las respuestas de un intento como se guardan: lo que contestó
     * (pregunta_id, respuesta, correcta) y una foto de cada pregunta tal como
     * era (tipo, enunciado, opciones y la respuesta correcta). Al editar un
     * cuestionario las preguntas se reemplazan (con otros ids), y sin la foto
     * el creador ya no podría ver qué se le preguntó al alumno.
     *
     * @param array $cuestionario con 'preguntas' (completas)
     * @param array $respuestas   las de Evaluaciones::corregir
     * @return string JSON
     */
    public static function respuestasParaGuardar(array $cuestionario, array $respuestas)
    {
        $simple = json_encode($respuestas, JSON_UNESCAPED_UNICODE);
        $porId = [];

        foreach (isset($cuestionario['preguntas']) ? $cuestionario['preguntas'] : [] as $p) {
            $porId[(int) $p['id']] = $p;
        }

        $conFoto = array_map(function ($r) use ($porId) {
            $p = isset($porId[(int) $r['pregunta_id']]) ? $porId[(int) $r['pregunta_id']] : null;

            return $p === null ? $r : $r + [
                'tipo'               => $p['tipo'],
                'enunciado'          => $p['enunciado'],
                'opciones'           => $p['opciones'],
                'respuesta_correcta' => $p['correcta'],
            ];
        }, $respuestas);
        $json = json_encode($conFoto, JSON_UNESCAPED_UNICODE);

        return $json !== false && strlen($json) <= self::BYTES_MAXIMOS_DEL_INTENTO ? $json : $simple;
    }

    /**
     * Anota un intento con el número que sigue. Si dos pedidos llegan a la
     * vez, el UNIQUE (quiz, alumno, número) deja pasar uno solo: el otro
     * devuelve false.
     *
     * Con el cuestionario, guarda también la foto de las preguntas
     * (respuestasParaGuardar).
     */
    public static function anotarIntento($db, $quizId, $userId, $numero, array $resultado, ?array $cuestionario = null)
    {
        $respuestas = $cuestionario === null
            ? json_encode($resultado['respuestas'], JSON_UNESCAPED_UNICODE)
            : self::respuestasParaGuardar($cuestionario, $resultado['respuestas']);

        try {
            $db->prepare('
                INSERT INTO course_quiz_attempts (quiz_id, user_id, numero, respuestas, correctas, total, puntaje, aprobado)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ')->execute([
                (int) $quizId, (int) $userId, (int) $numero,
                $respuestas,
                $resultado['correctas'], $resultado['total'], $resultado['puntaje'], $resultado['aprobado'] ? 1 : 0,
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /** Suma intentos extra a un alumno en una evaluación. */
    public static function habilitarIntentos($db, $quizId, $userId, $cantidad, $otorgadoPor)
    {
        $db->prepare('
            INSERT INTO course_quiz_extra_attempts (quiz_id, user_id, extra, otorgado_por)
            VALUES (?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE extra = extra + VALUES(extra), otorgado_por = VALUES(otorgado_por)
        ')->execute([(int) $quizId, (int) $userId, (int) $cantidad, $otorgadoPor === null ? null : (int) $otorgadoPor]);
    }

    // ============================================================= internos

    private static function texto($valor, $unaLinea = true)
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

    private static function esEntero($valor)
    {
        return is_int($valor) || (is_string($valor) && preg_match('/^[0-9]{1,3}$/D', $valor) === 1);
    }

    /** true / false, o null si no es ninguno de los dos. */
    private static function booleano($valor)
    {
        if ($valor === true || $valor === 1 || $valor === '1' || $valor === 'true') {
            return true;
        }

        if ($valor === false || $valor === 0 || $valor === '0' || $valor === 'false') {
            return false;
        }

        return null;
    }
}
