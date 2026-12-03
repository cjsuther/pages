<?php

/**
 * Duplicar un evento: una copia en la misma página y el mismo grupo, con todo
 * lo que lo describe y su configuración de entradas tal cual.
 *
 * El uso típico es repetir un show: se duplica, se le pone la fecha nueva y
 * listo. Por eso la copia sale SIN FECHA. No hay estado de borrador en los
 * eventos, y un evento sin fecha ya queda afuera de todo lo público —la
 * página (event_date >= hoy), el feed, la home, el calendario y los avisos a
 * seguidores, que piden event_date >= hoy—, mientras que el editor lo muestra
 * arriba de todo y no deja guardarlo sin fecha. Copiar la fecha del original
 * habría publicado al instante un "Copia de …" en la página y, con un
 * original futuro, el cron le habría avisado a los seguidores.
 *
 * Qué se copia y qué no está escrito abajo, tabla por tabla y columna por
 * columna. El test de integración recorre el esquema real: si aparece una
 * tabla con link_id o una columna nueva en links o event_ticketing que no
 * esté en esta lista, falla, para que alguien decida si es configuración o
 * dato operativo antes de que la copia se lo saltee (o lo arrastre) callada.
 */
class DuplicarEvento
{
    const PREFIJO = 'Copia de ';

    /** Largo de links.text. */
    const LARGO_DEL_TITULO = 255;

    /** Columnas de links que pasan tal cual a la copia. */
    const COLUMNAS_COPIADAS = [
        'group_id', 'url', 'url_text', 'embed_url', 'text', 'image_url', 'description',
        'event_time', 'event_address', 'event_latitude', 'event_longitude', 'event_maps_url',
        'precio_desde', 'position',
    ];

    /** Columnas de links que no se copian, y por qué. */
    const COLUMNAS_NO_COPIADAS = [
        'id' => 'la pone la base',
        'created_at' => 'la pone la base',
        'updated_at' => 'la pone la base',
        'event_date' => 'queda vacía: sin fecha el evento no se publica hasta que se guarde con una',
        'origen' => 'la copia la hace una persona, no un importador',
        'origen_id' => 'con el id del original, el importador pisaría la copia en su próxima corrida',
        'campos_editados' => 'marca del importador, que no toca a la copia',
    ];

    /** Columnas de event_ticketing que pasan tal cual: toda la configuración de venta. */
    const VENTA_COPIADA = [
        'activo', 'capacidad', 'precio', 'moneda', 'max_por_compra', 'max_invitados',
        'cargos_al_comprador', 'tipos', 'plano',
    ];

    const VENTA_NO_COPIADA = [
        'id' => 'la pone la base',
        'link_id' => 'es el de la copia',
        'created_at' => 'la pone la base',
        'updated_at' => 'la pone la base',
    ];

    /**
     * Cada tabla que cuelga de un evento por link_id, y qué se hace con ella.
     *
     * Los tipos de entrada (con sus promos y cupos) y el plano (con sus
     * sectores y lugares) no tienen tabla: son JSON dentro de event_ticketing.
     */
    const TABLAS = [
        'event_ticketing' => 'se copia: es la configuración de venta',
        'event_access_links' => 'se generan claves nuevas: las del original no abren la copia',
        'event_door_access' => 'no: tabla vieja de la puerta, reemplazada por event_access_links',
        'ticket_orders' => 'no: compras, reservas e invitados emitidos',
        'ticket_order_lugares' => 'no: lugares ocupados',
        'event_records' => 'no: registro de clientes, se crea con la primera compra',
        'event_collaborations' => 'no: cada colaboración se pide y se acepta de nuevo',
        'notifications' => 'no: avisos ya enviados',
        'image_uploads' => 'no: links para subir un afiche, de un solo uso',
        'digital_products' => 'no: es de los productos, no de los eventos',
    ];

    /**
     * Crea la copia y devuelve su id. Todo o nada: corre en una transacción.
     *
     * @return int|null null si el link no existe o no es un evento
     */
    public static function duplicar($db, $linkId)
    {
        $original = self::evento($db, $linkId);

        if ($original === null) {
            return null;
        }

        $db->beginTransaction();

        try {
            $nuevoId = self::copiarLink($db, $original);
            self::copiarVenta($db, $linkId, $nuevoId);
            self::clavesNuevas($db, $linkId, $nuevoId);

            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();

            throw $e;
        }

        return $nuevoId;
    }

    /** "Copia de <título>", sin pasarse del largo de la columna. */
    public static function titulo($titulo)
    {
        return mb_substr(self::PREFIJO . (string) $titulo, 0, self::LARGO_DEL_TITULO);
    }

    /** La fila del evento, o null si el link no existe o no está en un grupo de eventos. */
    private static function evento($db, $linkId)
    {
        $stmt = $db->prepare('
            SELECT l.*
            FROM links l
            INNER JOIN link_groups lg ON lg.id = l.group_id
            WHERE l.id = ? AND lg.type = "eventos"
        ');
        $stmt->execute([(int) $linkId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    private static function copiarLink($db, array $original)
    {
        $columnas = self::COLUMNAS_COPIADAS;
        $valores = [];

        foreach ($columnas as $columna) {
            $valores[] = array_key_exists($columna, $original) ? $original[$columna] : null;
        }

        $valores[array_search('text', $columnas, true)] = self::titulo($original['text']);

        // Los nombres salen de la constante de arriba, nunca de la petición.
        $stmt = $db->prepare(
            'INSERT INTO links (' . implode(', ', $columnas) . ', event_date) VALUES ('
            . implode(', ', array_fill(0, count($columnas), '?')) . ', NULL)'
        );
        $stmt->execute($valores);

        return (int) $db->lastInsertId();
    }

    /** INSERT … SELECT: la configuración no pasa por PHP, así que llega byte por byte. */
    private static function copiarVenta($db, $origenId, $destinoId)
    {
        $columnas = implode(', ', self::VENTA_COPIADA);

        $stmt = $db->prepare(
            'INSERT INTO event_ticketing (link_id, ' . $columnas . ')
             SELECT ?, ' . $columnas . ' FROM event_ticketing WHERE link_id = ?'
        );
        $stmt->execute([(int) $destinoId, (int) $origenId]);
    }

    /**
     * Si el original tenía link de puerta o de venta, la copia tiene el suyo,
     * con otra clave: quien tiene el del show anterior no entra a este.
     */
    private static function clavesNuevas($db, $origenId, $destinoId)
    {
        $stmt = $db->prepare('SELECT tipo FROM event_access_links WHERE link_id = ? ORDER BY tipo');
        $stmt->execute([(int) $origenId]);

        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $tipo) {
            ClaveDeEvento::generar($db, $destinoId, $tipo);
        }
    }
}
