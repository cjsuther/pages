<?php

/**
 * Cómo viene la venta de un evento, para compartirle a alguien de afuera.
 *
 * Es la pantalla que abre el link con clave: sirve para que el artista, el
 * socio o quien produce vean cómo se está vendiendo sin darles una cuenta ni
 * acceso a la página.
 *
 * Lo que sale de acá son números y lugares ocupados, nunca quiénes compraron.
 * Los datos de contacto son de terceros y no tienen por qué viajar en un link
 * que se reenvía por WhatsApp: para verlos hay que administrar la página.
 */
class VentasCompartidas
{
    /** Días de ritmo de venta que se muestran. Un mes explica cómo viene. */
    const DIAS_DE_RITMO = 30;

    /**
     * El estado de venta del evento.
     *
     * @return array{venta: array|null, plano: array|null, ocupados: string[], ritmo: array}
     */
    public static function estado($db, $linkId)
    {
        $config = Entradas::configDelEvento($db, $linkId);

        if ($config === null) {
            // El evento existe —la clave lo encontró— pero no vende entradas
            // por acá. No es un error: es un link que todavía no tiene nada
            // que mostrar.
            return ['venta' => null, 'plano' => null, 'ocupados' => [], 'ritmo' => []];
        }

        $plano = $config['plano'];
        $totales = self::totales($db, $linkId);
        $capacidad = (int) $config['capacidad'];

        return [
            'venta' => [
                'activo'      => (bool) $config['activo'],
                'capacidad'   => $capacidad,
                'vendidas'    => $totales['vendidas'],
                'reservadas'  => $totales['reservadas'],
                'disponibles' => max(0, $capacidad - $totales['vendidas'] - $totales['reservadas'] - $totales['invitados']),
                // Ocupan lugar pero no son ventas: no suman a lo vendido ni a lo recaudado.
                'invitados'   => $totales['invitados'],
                'recaudado'   => $totales['recaudado'],
                'precio'      => (float) $config['precio'],
                'moneda'      => $config['moneda'],
                'compras'     => $totales['compras'],
                'ingresadas'  => $totales['ingresadas'],
                // Cuántas se vendieron de cada tipo, o null si vende a un solo precio.
                'tipos'       => $config['tipos'] === null ? null : self::vendidasPorTipo($db, $linkId, $config['tipos']),
            ],
            'plano'    => $plano,
            'ocupados' => $plano === null ? [] : Entradas::lugaresOcupados($db, $linkId),
            'ritmo'    => self::ritmo($db, $linkId),
        ];
    }

    /**
     * Lo vendido y lo reservado.
     *
     * Las reservas vencidas no cuentan, igual que en el cupo: si contaran, el
     * link mostraría un show más vendido de lo que está.
     */
    private static function totales($db, $linkId)
    {
        $stmt = $db->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN estado = 'pagada' AND origen = 'venta' THEN cantidad END), 0)   AS vendidas,
                COALESCE(SUM(CASE WHEN estado = 'pagada' AND origen = 'venta' THEN total END), 0)      AS recaudado,
                COALESCE(SUM(CASE WHEN estado = 'pagada' THEN ingresadas END), 0) AS ingresadas,
                COALESCE(SUM(CASE WHEN estado = 'reservada' AND reserva_vence_en > NOW()
                                  THEN cantidad END), 0)                          AS reservadas,
                COALESCE(SUM(estado = 'pagada' AND origen = 'venta'), 0)          AS compras,
                COALESCE(SUM(CASE WHEN estado = 'pagada' AND origen = 'invitacion' THEN cantidad END), 0) AS invitados
            FROM ticket_orders
            WHERE link_id = ?
        ");
        $stmt->execute([(int) $linkId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return [
            'vendidas'   => (int) $fila['vendidas'],
            'reservadas' => (int) $fila['reservadas'],
            'ingresadas' => (int) $fila['ingresadas'],
            'compras'    => (int) $fila['compras'],
            'recaudado'  => round((float) $fila['recaudado'], 2),
            'invitados'  => isset($fila['invitados']) ? (int) $fila['invitados'] : 0,
        ];
    }

    /**
     * Lo pagado de cada tipo, en el orden en que los cargó quien vende. Se
     * cuenta como el cupo: una promo 2x1 vendida es una, aunque entren dos.
     *
     * Lo vendido antes de que el evento tuviera tipos va al primero, que es
     * el precio que tenía: si no, la suma de los tipos no daba el total.
     *
     * @return array<array{nombre: string, precio: float, cupo: int|null, vendidas: int}>
     */
    private static function vendidasPorTipo($db, $linkId, array $tipos)
    {
        $stmt = $db->prepare("
            SELECT i.tipo, COALESCE(SUM(CEIL(i.cantidad / i.personas)), 0) AS vendidas
            FROM ticket_order_items i
            INNER JOIN ticket_orders o ON o.id = i.order_id
            WHERE o.link_id = ? AND o.estado = 'pagada' AND o.origen = 'venta'
            GROUP BY i.tipo
        ");
        $stmt->execute([(int) $linkId]);

        $porTipo = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $porTipo[(string) $fila['tipo']] = (int) $fila['vendidas'];
        }

        $stmt = $db->prepare("
            SELECT COALESCE(SUM(o.cantidad), 0)
            FROM ticket_orders o
            WHERE o.link_id = ? AND o.estado = 'pagada' AND o.origen = 'venta'
              AND NOT EXISTS (SELECT 1 FROM ticket_order_items i WHERE i.order_id = o.id)
        ");
        $stmt->execute([(int) $linkId]);
        $sinTipo = (int) $stmt->fetchColumn();

        if ($sinTipo > 0) {
            $primero = (string) $tipos[0]['id'];
            $porTipo[$primero] = (isset($porTipo[$primero]) ? $porTipo[$primero] : 0) + $sinTipo;
        }

        return array_map(function ($tipo) use ($porTipo) {
            return [
                'nombre'   => $tipo['nombre'],
                'precio'   => (float) $tipo['precio'],
                'personas' => TiposDeEntrada::personas($tipo),
                'cupo'     => $tipo['cupo'] === null ? null : (int) $tipo['cupo'],
                'vendidas' => isset($porTipo[$tipo['id']]) ? $porTipo[$tipo['id']] : 0,
            ];
        }, $tipos);
    }

    /**
     * Cuántas entradas se vendieron cada día del último mes.
     *
     * Es lo que responde la pregunta que se hace quien mira el link: no
     * cuántas van, sino si se está moviendo o se frenó.
     *
     * Vienen los treinta días, también los que no vendieron nada. Antes salían
     * sólo los días con ventas, y tres días sueltos se dibujaban pegados como
     * si fueran seguidos: un show que vendió el 1, el 12 y el 27 se veía igual
     * que uno que vendió tres días corridos.
     *
     * @return array<array{dia: string, vendidas: int}>
     */
    private static function ritmo($db, $linkId)
    {
        // Los días son los de Argentina, no los del servidor: con CURDATE() y
        // DATE(pagada_en), lo vendido entre las 21 y la medianoche quedaba
        // anotado al día siguiente (y no aparecía en la columna de hoy). Se
        // agrupa por hora en la base y cada hora se asigna a su día acá.
        $hoy = Fechas::hoy();
        $primerDia = Fechas::sumarDias($hoy, -(self::DIAS_DE_RITMO - 1));

        $stmt = $db->prepare("
            SELECT DATE_FORMAT(pagada_en, '%Y-%m-%d %H:00:00') AS hora, SUM(cantidad) AS vendidas
            FROM ticket_orders
            WHERE link_id = ? AND estado = 'pagada' AND origen = 'venta' AND pagada_en IS NOT NULL
              AND pagada_en >= ?
            GROUP BY hora
        ");
        $stmt->execute([(int) $linkId, Fechas::inicioDelDia($primerDia)]);

        $porDia = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $dia = Fechas::diaDe($fila['hora']);
            $porDia[$dia] = (isset($porDia[$dia]) ? $porDia[$dia] : 0) + (int) $fila['vendidas'];
        }

        $dias = [];

        for ($i = 0; $i < self::DIAS_DE_RITMO; $i++) {
            $dia = Fechas::sumarDias($primerDia, $i);
            $dias[] = ['dia' => $dia, 'vendidas' => isset($porDia[$dia]) ? $porDia[$dia] : 0];
        }

        return $dias;
    }
}
