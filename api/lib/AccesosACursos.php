<?php

/**
 * Quién puede ver cada curso.
 *
 * Una fila de course_access por cada vez que alguien recibe un curso: al
 * acreditarse una compra, al pedir uno gratis, o a mano. Nunca se borra: al
 * devolverse la compra o llegar un contracargo se revoca (revocado_en).
 *
 * Acceso vigente = sin revocar y sin vencer. Una persona puede tener varias
 * filas del mismo curso (una compra devuelta y otra nueva): la vigencia se
 * calcula sobre todas.
 *
 * El acceso es de una cuenta (user_id), nunca "del usuario con ese email":
 * Rezon no verifica emails, y cualquiera podría registrarse con el de otra
 * persona y quedarse con su curso.
 */
class AccesosACursos
{
    /** Sobre el alias a de course_access. */
    const VIGENTE = 'a.revocado_en IS NULL AND (a.vence_en IS NULL OR a.vence_en > NOW())';

    const MOTIVOS = ['devolucion', 'contracargo', 'manual'];

    /**
     * Da el acceso que corresponde a una orden de un curso, con el vencimiento
     * del curso (acceso_dias desde ahora, o de por vida).
     *
     * Va dentro de la transacción que marca la orden pagada. Idempotente: el
     * UNIQUE por orden hace que repetirlo no cree otra fila. Una orden sin
     * cuenta o de un producto que no es un curso no hace nada.
     *
     * @param string $origen 'compra' o 'gratis'
     * @return bool true si se creó el acceso ahora
     */
    public static function otorgarPorOrden($db, $ordenId, $origen = 'compra')
    {
        $stmt = $db->prepare("
            SELECT o.user_id, c.id AS course_id, c.acceso_dias
            FROM product_orders o
            INNER JOIN digital_products dp ON dp.id = o.product_id AND dp.tipo = 'curso'
            INNER JOIN courses c ON c.product_id = dp.id
            WHERE o.id = ? AND o.estado = 'pagada'
        ");
        $stmt->execute([(int) $ordenId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false || $fila['user_id'] === null) {
            return false;
        }

        $dias = $fila['acceso_dias'] === null ? null : (int) $fila['acceso_dias'];

        // INSERT IGNORE no: se tragaría también un error de clave foránea.
        $ins = $db->prepare('
            INSERT INTO course_access (course_id, user_id, origen, product_order_id, vence_en)
            VALUES (?, ?, ?, ?, ' . ($dias === null ? 'NULL' : 'NOW() + INTERVAL ? DAY') . ')
            ON DUPLICATE KEY UPDATE id = id
        ');
        $valores = [(int) $fila['course_id'], (int) $fila['user_id'], $origen, (int) $ordenId];

        if ($dias !== null) {
            $valores[] = $dias;
        }

        $ins->execute($valores);

        // ON DUPLICATE KEY sin cambios devuelve 0 filas; un alta nueva, 1.
        return $ins->rowCount() === 1;
    }

    /**
     * Revoca el acceso que dio una orden. Idempotente: uno ya revocado no se
     * toca (queda el primer motivo y la primera fecha).
     *
     * @return int cuántos accesos se revocaron ahora
     */
    public static function revocarPorOrden($db, $ordenId, $motivo)
    {
        if (!in_array($motivo, self::MOTIVOS, true)) {
            throw new InvalidArgumentException('Motivo de revocación desconocido');
        }

        $stmt = $db->prepare('
            UPDATE course_access SET revocado_en = NOW(), motivo_revocacion = ?
            WHERE product_order_id = ? AND revocado_en IS NULL
        ');
        $stmt->execute([$motivo, (int) $ordenId]);

        return $stmt->rowCount();
    }

    /**
     * El acceso vigente de una persona a un curso, o null: hasta cuándo
     * (null = de por vida) y desde cuándo.
     *
     * @return array{vence_en: string|null, otorgado_en: string}|null
     */
    public static function vigente($db, $userId, $cursoId)
    {
        if ($userId === null) {
            return null;
        }

        $stmt = $db->prepare('
            SELECT COUNT(*) AS cuantos,
                   SUM(a.vence_en IS NULL) AS de_por_vida,
                   MAX(a.vence_en) AS vence_en,
                   MIN(a.otorgado_en) AS otorgado_en
            FROM course_access a
            WHERE a.user_id = ? AND a.course_id = ? AND ' . self::VIGENTE . '
        ');
        $stmt->execute([(int) $userId, (int) $cursoId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false || (int) $fila['cuantos'] === 0) {
            return null;
        }

        return [
            'vence_en'    => (int) $fila['de_por_vida'] > 0 ? null : $fila['vence_en'],
            'otorgado_en' => $fila['otorgado_en'],
        ];
    }

    /**
     * Los cursos que una persona puede ver ahora, con hasta cuándo y su
     * avance. Los borrados no; los archivados sí (los compró).
     */
    public static function misCursos($db, $userId)
    {
        $stmt = $db->prepare('
            SELECT c.id, c.slug, c.titulo, c.descripcion, c.portada_url, c.estado,
                   p.title AS pagina, p.url_slug,
                   SUM(a.vence_en IS NULL) AS de_por_vida, MAX(a.vence_en) AS vence_en
            FROM course_access a
            INNER JOIN courses c ON c.id = a.course_id AND c.borrado_en IS NULL
            LEFT JOIN pages p ON p.id = c.page_id
            WHERE a.user_id = ? AND ' . self::VIGENTE . '
            GROUP BY c.id, c.slug, c.titulo, c.descripcion, c.portada_url, c.estado, p.title, p.url_slug
            ORDER BY MAX(a.otorgado_en) DESC
        ');
        $stmt->execute([(int) $userId]);
        $cursos = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $avance = ProgresoDeCursos::avance($db, $userId, (int) $fila['id']);

            $cursos[] = [
                'id'          => (int) $fila['id'],
                'slug'        => $fila['slug'],
                'titulo'      => $fila['titulo'],
                'descripcion' => $fila['descripcion'],
                'portada_url' => Cursos::portadaPropia($fila['portada_url']),
                'pagina'      => $fila['pagina'],
                'url_slug'    => $fila['url_slug'],
                'vence_en'    => (int) $fila['de_por_vida'] > 0 ? null : $fila['vence_en'],
                'lecciones'   => $avance['lecciones'],
                'completadas' => $avance['completadas'],
            ];
        }

        return $cursos;
    }
}
