<?php

/**
 * El estado de los videos de las lecciones: verificarlos, anotar lo que
 * informa un reproductor y avisarle al creador cuando uno deja de verse
 * (docs/ANALISIS-CURSOS.md §6.4–6.5).
 *
 * Estados (course_lessons.video_estado):
 *   sin_verificar  todavía no se sabe (o el servicio no contestó).
 *   ok             se vio en un reproductor real o el oEmbed lo encontró.
 *   no_disponible  confirmado roto: lo dijo un reproductor (el del editor o
 *                  el de un alumno) o el oEmbed contestó algo que no deja
 *                  dudas (Videos::verificar decide qué).
 *
 * Al pasar a no_disponible se le manda un mail al creador, como mucho uno por
 * lección y por día (video_aviso_en). Cuando el video vuelve a verse, la
 * lección vuelve a ok sola y el aviso se rearma.
 */
class VideosDeCursos
{
    /** Horas entre dos revisiones del mismo video por el cron. */
    const HORAS_ENTRE_REVISIONES = 20;

    /** Lecciones por corrida del cron, para no castigar el hosting ni los servicios. */
    const POR_CORRIDA = 100;

    /** Un alumno puede avisar de la misma lección una vez por día. */
    const HORAS_ENTRE_REPORTES = 24;

    /** Un aviso al creador por lección y por día. */
    const HORAS_ENTRE_AVISOS = 24;

    /**
     * Verifica por oEmbed el video recién guardado y anota el resultado.
     * Nunca falla: si el servicio no contesta, la lección queda sin verificar.
     *
     * @return array el resultado de Videos::verificar
     */
    public static function verificarAlGuardar($db, $leccionId, $proveedor, $id, $hash, ?HttpClient $http = null)
    {
        $resultado = Videos::verificar($proveedor, $id, $hash, $http);
        self::anotar($db, $leccionId, $resultado);

        return $resultado;
    }

    /**
     * Anota un resultado de oEmbed. Título, miniatura y duración sólo se
     * completan si vinieron (la duración, si la lección no tenía).
     */
    public static function anotar($db, $leccionId, array $resultado)
    {
        $db->prepare('
            UPDATE course_lessons
            SET video_estado = ?, video_error = ?, video_verificado_en = NOW(),
                video_titulo = COALESCE(?, video_titulo),
                video_miniatura = COALESCE(?, video_miniatura),
                duracion_seg = COALESCE(duracion_seg, ?),
                video_aviso_en = IF(? = \'ok\', NULL, video_aviso_en)
            WHERE id = ?
        ')->execute([
            $resultado['estado'],
            $resultado['error'],
            isset($resultado['titulo']) ? $resultado['titulo'] : null,
            isset($resultado['miniatura']) ? $resultado['miniatura'] : null,
            isset($resultado['duracion_seg']) ? $resultado['duracion_seg'] : null,
            $resultado['estado'],
            (int) $leccionId,
        ]);
    }

    /**
     * Lo que vio el creador al probar el video en el editor: es la prueba
     * más confiable (mismo dominio y mismo reproductor que el alumno).
     *
     * @param bool        $ok
     * @param string|null $motivo   una de Videos::MOTIVOS_DEL_REPRODUCTOR si no cargó
     * @param int|null    $duracion lo que informó el reproductor, en segundos
     */
    public static function resultadoDelEditor($db, $leccionId, $ok, $motivo = null, $duracion = null)
    {
        if ($ok) {
            $db->prepare('
                UPDATE course_lessons
                SET video_estado = \'ok\', video_error = NULL, video_verificado_en = NOW(), video_aviso_en = NULL,
                    duracion_seg = COALESCE(?, duracion_seg)
                WHERE id = ?
            ')->execute([$duracion, (int) $leccionId]);

            return;
        }

        // El creador lo está viendo: no hace falta mandarle un mail.
        $db->prepare('
            UPDATE course_lessons
            SET video_estado = \'no_disponible\', video_error = ?, video_verificado_en = NOW()
            WHERE id = ?
        ')->execute([$motivo, (int) $leccionId]);
    }

    /**
     * Un alumno avisa que el video de una lección no carga.
     *
     * La lección pasa a no_disponible y se le avisa al creador (si no se le
     * avisó en el día). Un mismo alumno sólo puede avisar una vez por lección
     * y por día: más avisos no cambian nada y no llegan al creador.
     *
     * @param array $leccion como la devuelve Cursos::leccion
     * @return bool true si el aviso se tomó (false: ya había avisado hoy)
     */
    public static function reportar($db, array $leccion, $userId, $motivo, $mailer = null)
    {
        $stmt = $db->prepare('
            SELECT 1 FROM course_video_reports
            WHERE lesson_id = ? AND user_id = ? AND reportado_en > NOW() - INTERVAL ' . self::HORAS_ENTRE_REPORTES . ' HOUR
        ');
        $stmt->execute([(int) $leccion['id'], (int) $userId]);

        if ($stmt->fetchColumn() !== false) {
            return false;
        }

        $db->prepare('
            INSERT INTO course_video_reports (lesson_id, user_id, motivo) VALUES (?, ?, ?)
            ON DUPLICATE KEY UPDATE motivo = VALUES(motivo), reportado_en = NOW()
        ')->execute([(int) $leccion['id'], (int) $userId, $motivo]);

        $db->prepare('
            UPDATE course_lessons SET video_estado = \'no_disponible\', video_error = ? WHERE id = ?
        ')->execute([$motivo, (int) $leccion['id']]);

        $leccion['video_error'] = $motivo;
        self::avisar($db, (int) $leccion['page_id'], [$leccion], $mailer);

        return true;
    }

    /** Cambió el video de una lección: los avisos viejos ya no cuentan. */
    public static function olvidarReportes($db, $leccionId)
    {
        $db->prepare('DELETE FROM course_video_reports WHERE lesson_id = ?')->execute([(int) $leccionId]);
    }

    /**
     * La revisión diaria (api/cursos/revisar-videos.php): oEmbed de las
     * lecciones con video de los cursos que tienen alumnos (publicados o
     * archivados), de la revisada hace más tiempo a la más reciente, en
     * tandas de $limite.
     *
     * - Si el servicio lo encuentra: ok (también si estaba roto: se arregló).
     * - Si contesta que no existe o es privado: no_disponible y aviso.
     * - Si no se puede saber (no contestó, o Vimeo restringido a un dominio):
     *   no cambia el estado; queda anotado el motivo si no estaba verificado.
     *
     * @return array{revisadas: int, ok: int, rotas: int, sin_respuesta: int, avisos: int}
     */
    public static function revisar($db, $limite = self::POR_CORRIDA, ?HttpClient $http = null, $mailer = null, $pausa = 0)
    {
        $stmt = $db->prepare('
            SELECT l.id, l.titulo, l.video_proveedor, l.video_id, l.video_hash, l.video_estado, l.video_error,
                   l.video_aviso_en, m.course_id, c.page_id, c.titulo AS curso_titulo
            FROM course_lessons l
            INNER JOIN course_modules m ON m.id = l.module_id
            INNER JOIN courses c ON c.id = m.course_id AND c.borrado_en IS NULL AND c.estado IN (\'publicado\', \'archivado\')
            WHERE l.tipo = \'video\' AND l.video_proveedor IS NOT NULL
              AND (l.video_verificado_en IS NULL OR l.video_verificado_en < NOW() - INTERVAL ' . self::HORAS_ENTRE_REVISIONES . ' HOUR)
            ORDER BY l.video_verificado_en IS NOT NULL, l.video_verificado_en, l.id
            LIMIT ' . max(1, (int) $limite) . '
        ');
        $stmt->execute();
        $resumen = ['revisadas' => 0, 'ok' => 0, 'rotas' => 0, 'sin_respuesta' => 0, 'avisos' => 0];
        $rotasPorPagina = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $leccion) {
            if ($resumen['revisadas'] > 0 && $pausa > 0) {
                usleep((int) $pausa);
            }

            $resumen['revisadas']++;
            $resultado = Videos::verificar($leccion['video_proveedor'], $leccion['video_id'], $leccion['video_hash'], $http);

            if ($resultado['estado'] === 'ok') {
                self::anotar($db, $leccion['id'], $resultado);
                $resumen['ok']++;
                continue;
            }

            if ($resultado['estado'] === 'no_disponible') {
                self::anotar($db, $leccion['id'], $resultado);
                $resumen['rotas']++;

                if ($leccion['video_estado'] !== 'no_disponible' && $leccion['page_id'] !== null) {
                    $leccion['video_error'] = $resultado['error'];
                    $rotasPorPagina[(int) $leccion['page_id']][] = $leccion;
                }

                continue;
            }

            $resumen['sin_respuesta']++;
            $db->prepare('
                UPDATE course_lessons
                SET video_verificado_en = NOW(),
                    video_error = IF(video_estado IS NULL OR video_estado = \'sin_verificar\', ?, video_error)
                WHERE id = ?
            ')->execute([$resultado['error'], (int) $leccion['id']]);
        }

        foreach ($rotasPorPagina as $pageId => $lecciones) {
            $resumen['avisos'] += self::avisar($db, $pageId, $lecciones, $mailer) ? 1 : 0;
        }

        return $resumen;
    }

    /**
     * Le manda al creador un mail con las lecciones que no se ven, salvo las
     * que ya le avisamos en el día, y anota el aviso. Si el mail no sale, no
     * se anota: el próximo aviso lo vuelve a intentar.
     *
     * @param array $lecciones con id, titulo, course_id, curso_titulo (o se busca), video_error, video_aviso_en
     * @return bool si salió un mail
     */
    public static function avisar($db, $pageId, array $lecciones, $mailer = null)
    {
        $ids = array_map(function ($l) { return (int) $l['id']; }, $lecciones);

        if (!$ids) {
            return false;
        }

        // Lo que dice la base, no lo que trae quien llama: el aviso pudo salir
        // recién por otro camino.
        $stmt = $db->prepare('
            SELECT l.id, l.titulo, l.video_error, m.course_id, c.titulo AS curso_titulo
            FROM course_lessons l
            INNER JOIN course_modules m ON m.id = l.module_id
            INNER JOIN courses c ON c.id = m.course_id
            WHERE l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')
              AND (l.video_aviso_en IS NULL OR l.video_aviso_en < NOW() - INTERVAL ' . self::HORAS_ENTRE_AVISOS . ' HOUR)
            ORDER BY c.id, m.orden, l.orden, l.id
        ');
        $stmt->execute($ids);
        $pendientes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        if (!$pendientes) {
            return false;
        }

        $destino = self::destinatario($db, $pageId);

        if ($destino === null) {
            return false;
        }

        $resultado = CorreoCursos::leccionesRotas($destino, $pendientes, $mailer);

        if (empty($resultado['ok'])) {
            return false;
        }

        $enviadas = array_map(function ($l) { return (int) $l['id']; }, $pendientes);
        $db->prepare('UPDATE course_lessons SET video_aviso_en = NOW() WHERE id IN ('
            . implode(',', array_fill(0, count($enviadas), '?')) . ')')->execute($enviadas);

        return true;
    }

    /**
     * A quién se le avisa: el email de contacto de la página o, si no tiene,
     * el de su dueña. Null si no hay ninguno válido.
     *
     * @return array{email: string, nombre: string, pagina: string}|null
     */
    public static function destinatario($db, $pageId)
    {
        $stmt = $db->prepare('
            SELECT p.title, p.email_contacto, u.email, u.name
            FROM pages p
            INNER JOIN users u ON u.id = p.user_id
            WHERE p.id = ?
        ');
        $stmt->execute([(int) $pageId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false) {
            return null;
        }

        foreach ([$fila['email_contacto'], $fila['email']] as $email) {
            $email = trim((string) $email);

            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return [
                    'email'  => $email,
                    'nombre' => (string) ($fila['name'] !== null && $fila['name'] !== '' ? $fila['name'] : $fila['title']),
                    'pagina' => (string) $fila['title'],
                ];
            }
        }

        return null;
    }
}
