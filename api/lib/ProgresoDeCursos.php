<?php

/**
 * El avance de cada alumno, lección por lección.
 *
 * Lo informa el navegador (el reproductor dice por dónde va), así que sirve
 * para reanudar y para la barra de avance, no como prueba de que alguien vio
 * algo. Se guarda la posición máxima: volver atrás para repasar no borra lo
 * visto, y una lección completada no se "descompleta".
 */
class ProgresoDeCursos
{
    /** Un día: ninguna lección dura más (Cursos::datosDeLaLeccion pone el mismo tope). */
    const SEGUNDOS_MAXIMOS = 86400;

    /** Un video cuenta como visto al llegar a esta parte de su duración (docs/ANALISIS-CURSOS.md §6.3). */
    const PARTE_PARA_COMPLETAR = 0.95;

    /** Si una posición ya alcanza para dar el video por visto. Sin duración conocida, no. */
    public static function llegoAlFinal($segundos, $duracion)
    {
        return $duracion !== null && (int) $duracion > 0 && (int) $segundos >= (int) $duracion * self::PARTE_PARA_COMPLETAR;
    }

    /**
     * Anota el avance. Idempotente: repetir el mismo pedido no cambia nada.
     */
    public static function marcar($db, $userId, $leccionId, $segundos, $completada)
    {
        $segundos = max(0, min(self::SEGUNDOS_MAXIMOS, (int) $segundos));

        $stmt = $db->prepare('
            INSERT INTO course_progress (user_id, lesson_id, segundos_vistos, completada_en)
            VALUES (?, ?, ?, ' . ($completada ? 'NOW()' : 'NULL') . ')
            ON DUPLICATE KEY UPDATE
                segundos_vistos = GREATEST(segundos_vistos, VALUES(segundos_vistos)),
                completada_en = COALESCE(completada_en, VALUES(completada_en))
        ');
        $stmt->execute([(int) $userId, (int) $leccionId, $segundos]);
    }

    /** lesson_id => [segundos_vistos, completada] de una persona en un curso. */
    public static function delCurso($db, $userId, $cursoId)
    {
        $stmt = $db->prepare('
            SELECT p.lesson_id, p.segundos_vistos, p.completada_en
            FROM course_progress p
            INNER JOIN course_lessons l ON l.id = p.lesson_id
            INNER JOIN course_modules m ON m.id = l.module_id
            WHERE p.user_id = ? AND m.course_id = ?
        ');
        $stmt->execute([(int) $userId, (int) $cursoId]);
        $progreso = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $progreso[(int) $fila['lesson_id']] = [
                'segundos_vistos' => (int) $fila['segundos_vistos'],
                'completada'      => $fila['completada_en'] !== null,
            ];
        }

        return $progreso;
    }

    /** Cuántas lecciones tiene el curso y cuántas completó la persona. */
    public static function avance($db, $userId, $cursoId)
    {
        $stmt = $db->prepare('
            SELECT COUNT(l.id) AS lecciones, COUNT(p.completada_en) AS completadas
            FROM course_lessons l
            INNER JOIN course_modules m ON m.id = l.module_id
            LEFT JOIN course_progress p ON p.lesson_id = l.id AND p.user_id = ?
            WHERE m.course_id = ?
        ');
        $stmt->execute([(int) $userId, (int) $cursoId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'lecciones'   => $fila === false ? 0 : (int) $fila['lecciones'],
            'completadas' => $fila === false ? 0 : (int) $fila['completadas'],
        ];
    }
}
