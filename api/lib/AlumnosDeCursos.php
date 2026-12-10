<?php

/**
 * Quiénes tienen (o tuvieron) un curso, para el creador: un renglón por cada
 * acceso, con su estado y el avance de la persona. Son datos personales de
 * terceros: sólo los ve quien administra la página del curso.
 */
class AlumnosDeCursos
{
    const ORIGENES = [
        'compra' => 'Compra',
        'gratis' => 'Gratis',
        'regalo' => 'Regalo',
        'manual' => 'Manual',
    ];

    const ESTADOS = [
        'vigente'  => 'Vigente',
        'vencido'  => 'Vencido',
        'revocado' => 'Revocado',
    ];

    const MOTIVOS = [
        'devolucion'  => 'Devolución',
        'contracargo' => 'Contracargo',
        'manual'      => 'Manual',
    ];

    /**
     * @return array[] id, nombre, email, origen, orden (código de la compra),
     *                 otorgado_en, vence_en, revocado_en, motivo, estado,
     *                 completadas, lecciones, evaluaciones (Evaluaciones::estado
     *                 de cada una, con cuestionario_id y titulo), preguntas
     *                 (total, respondidas, acertadas)
     */
    public static function delCurso($db, $cursoId)
    {
        $stmt = $db->prepare('
            SELECT a.id, a.user_id, a.origen, a.otorgado_en, a.vence_en, a.revocado_en, a.motivo_revocacion,
                   (a.revocado_en IS NULL AND (a.vence_en IS NULL OR a.vence_en > NOW())) AS vigente,
                   u.name, u.email, o.codigo
            FROM course_access a
            INNER JOIN users u ON u.id = a.user_id
            LEFT JOIN product_orders o ON o.id = a.product_order_id
            WHERE a.course_id = ?
            ORDER BY a.otorgado_en DESC, a.id DESC
        ');
        $stmt->execute([(int) $cursoId]);
        $filas = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$filas) {
            return [];
        }

        $lecciones = Cursos::cantidadDeLecciones($db, $cursoId);
        $completadas = self::completadasPorAlumno($db, $cursoId);
        $cuestionarios = Evaluaciones::delCurso($db, $cursoId);
        $resultados = $cuestionarios ? Evaluaciones::filasDelCurso($db, $cursoId) : [];

        return array_map(function ($f) use ($lecciones, $completadas, $cuestionarios, $resultados) {
            $userId = (int) $f['user_id'];
            $suyos = isset($resultados[$userId]) ? $resultados[$userId] : [];
            $estado = $f['revocado_en'] !== null ? 'revocado' : ((int) $f['vigente'] === 1 ? 'vigente' : 'vencido');

            return [
                'id'          => (int) $f['id'],
                'user_id'     => $userId,
                'nombre'      => $f['name'],
                'email'       => $f['email'],
                'origen'      => $f['origen'],
                'orden'       => $f['codigo'],
                'otorgado_en' => $f['otorgado_en'],
                'vence_en'    => $f['vence_en'],
                'revocado_en' => $f['revocado_en'],
                'motivo'      => $f['motivo_revocacion'],
                'estado'      => $estado,
                'completadas' => isset($completadas[$userId]) ? $completadas[$userId] : 0,
                'lecciones'   => $lecciones,
                'evaluaciones' => self::evaluaciones($cuestionarios, $suyos),
                'preguntas'    => self::preguntas($cuestionarios, $suyos),
            ];
        }, $filas);
    }

    /**
     * Cómo le fue a un alumno en cada evaluación del curso: aprobada o no,
     * intentos (usados y permitidos), puntajes y si se quedó sin intentos.
     */
    private static function evaluaciones(array $cuestionarios, array $suyos)
    {
        $lista = [];

        foreach ($cuestionarios as $c) {
            if ($c['tipo'] !== 'evaluacion') {
                continue;
            }

            $lista[] = [
                'cuestionario_id' => $c['id'],
                'titulo'          => $c['titulo'] !== null ? $c['titulo'] : $c['leccion_titulo'],
            ] + Evaluaciones::estado($c, isset($suyos[$c['id']]) ? $suyos[$c['id']] : null);
        }

        return $lista;
    }

    /** Las placas de pregunta: cuántas hay, cuántas contestó y cuántas acertó. */
    private static function preguntas(array $cuestionarios, array $suyos)
    {
        $r = ['total' => 0, 'respondidas' => 0, 'acertadas' => 0];

        foreach ($cuestionarios as $c) {
            if ($c['tipo'] !== 'pregunta') {
                continue;
            }

            $r['total']++;

            if (isset($suyos[$c['id']]) && $suyos[$c['id']]['intentos'] > 0) {
                $r['respondidas']++;
                $r['acertadas'] += $suyos[$c['id']]['aprobado'] ? 1 : 0;
            }
        }

        return $r;
    }

    /** El Excel de la lista (Excel::tabla). */
    public static function excel(array $alumnos)
    {
        $filas = array_map(function ($a) {
            return [
                $a['nombre'],
                $a['email'],
                isset(self::ESTADOS[$a['estado']]) ? self::ESTADOS[$a['estado']] : $a['estado'],
                isset(self::ORIGENES[$a['origen']]) ? self::ORIGENES[$a['origen']] : $a['origen'],
                $a['orden'],
                $a['otorgado_en'],
                $a['vence_en'] === null ? 'De por vida' : $a['vence_en'],
                $a['revocado_en'],
                $a['motivo'] === null ? null : (isset(self::MOTIVOS[$a['motivo']]) ? self::MOTIVOS[$a['motivo']] : $a['motivo']),
                $a['completadas'],
                $a['lecciones'],
                self::resumenDeEvaluaciones(isset($a['evaluaciones']) ? $a['evaluaciones'] : []),
            ];
        }, $alumnos);

        return Excel::tabla(
            ['Nombre', 'Email', 'Estado', 'Origen', 'Compra', 'Desde', 'Hasta', 'Revocado', 'Motivo', 'Lecciones completadas', 'Lecciones del curso', 'Evaluaciones'],
            $filas,
            'Alumnos'
        );
    }

    /** "Parcial 1: aprobada (80 %, 2 intentos); Final: sin intentos (40 %, 4 de 4)". */
    private static function resumenDeEvaluaciones(array $evaluaciones)
    {
        return implode('; ', array_map(function ($e) {
            if ($e['aprobado']) {
                $estado = 'aprobada';
            } elseif ($e['bloqueado']) {
                $estado = 'sin intentos';
            } elseif ($e['intentos'] > 0) {
                $estado = 'no aprobada';
            } else {
                return $e['titulo'] . ': sin hacer';
            }

            $intentos = $e['permitidos'] === null ? $e['intentos'] . ' intentos' : $e['intentos'] . ' de ' . $e['permitidos'] . ' intentos';

            return $e['titulo'] . ': ' . $estado . ' (' . $e['mejor_puntaje'] . ' %, ' . $intentos . ')';
        }, $evaluaciones));
    }

    /** user_id => lecciones completadas de este curso. */
    private static function completadasPorAlumno($db, $cursoId)
    {
        $stmt = $db->prepare('
            SELECT p.user_id, COUNT(*) AS completadas
            FROM course_progress p
            INNER JOIN course_lessons l ON l.id = p.lesson_id
            INNER JOIN course_modules m ON m.id = l.module_id
            WHERE m.course_id = ? AND p.completada_en IS NOT NULL
            GROUP BY p.user_id
        ');
        $stmt->execute([(int) $cursoId]);
        $mapa = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $f) {
            $mapa[(int) $f['user_id']] = (int) $f['completadas'];
        }

        return $mapa;
    }
}
