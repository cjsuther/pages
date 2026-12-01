<?php

/**
 * Venta y reserva de entradas de un evento.
 *
 * La regla que ordena todo: el cupo se toma al crear la orden, no al pagarla.
 * Una orden 'reservada' ocupa lugar hasta que vence, así que dos personas que
 * compran a la vez las últimas entradas no pueden llevarse las mismas.
 *
 * Las reservas vencidas no necesitan que nadie las limpie: la consulta de
 * disponibilidad las ignora por fecha. Un proceso de limpieza sería una
 * segunda fuente de verdad que puede atrasarse, y el cupo quedaría mal
 * justamente mientras ese proceso no corre.
 */
class Entradas
{
    /**
     * Eventos por página del listado de eventos con entradas.
     *
     * Antes había un tope fijo de 200 sin forma de pedir los siguientes: una
     * página con muchos shows vendidos perdía los más viejos sin enterarse.
     * Ahora se pagina y la pantalla tiene "Ver más" hasta el último.
     */
    const EVENTOS_POR_PAGINA = 50;
    const MAX_EVENTOS_POR_PAGINA = 100;

    /** Minutos que se sostiene el cupo mientras la persona paga. */
    const MINUTOS_DE_RESERVA = 15;

    /** Hasta cuántos días atrás se revisa una reserva sin pago registrado. */
    const DIAS_A_CONCILIAR = 60;

    /** Tope por corrida, para que una acumulación no estire el cron sin fin. */
    const LIMITE_A_CONCILIAR = 200;

    const MAX_POR_COMPRA = 50;

    /**
     * Configuración de venta de un evento, o null si no tiene.
     *
     * El plano y los tipos vuelven ya decodificados: null si el evento vende
     * sin lugares asignados, o a un solo precio.
     */
    public static function configDelEvento($db, $linkId)
    {
        $stmt = $db->prepare('SELECT * FROM event_ticketing WHERE link_id = ?');
        $stmt->execute([(int) $linkId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : self::decodificada($fila);
    }

    /**
     * Guarda la configuración de venta de un evento.
     *
     * El plano es opcional y se distingue "no vino" de "vino vacío": quien no
     * lo manda —el asistente, que sólo sabe de precio y cupo— no lo toca, y
     * quien manda null lo saca. Si no, cambiar el precio por otro camino
     * borraría el plano sin que nadie lo pidiera.
     *
     * Con plano, la capacidad es la cantidad de lugares del plano, y lo que
     * venga en 'capacidad' no se usa.
     *
     * Los tipos de entrada siguen la misma regla que el plano: si no vienen se
     * quedan los que estaban. Con tipos, el precio del evento es el de
     * referencia que sale de ellos, y lo que venga en 'precio' no se usa.
     *
     * La llave de las comisiones a cargo de quien compra sigue la misma regla
     * —si no viene, queda como estaba—, con una diferencia para los eventos
     * que todavía no tienen configuración: esos arrancan con la llave
     * prendida si la función global lo está (ver porDefecto()). Un evento que
     * ya vendía —el que estaba configurado antes de que existiera la llave—
     * nunca cambia de precio solo: su fila sólo cambia si el organizador
     * manda el valor.
     *
     * @param array $datos ['activo', 'capacidad', 'precio', 'moneda', 'max_por_compra', 'plano'?, 'tipos'?, 'cargos_al_comprador'?]
     * @return array{ok: bool, error: string|null}
     */
    public static function guardarConfig($db, $linkId, array $datos)
    {
        $explicita = array_key_exists('cargos_al_comprador', $datos);

        $guardada = array_key_exists('plano', $datos) && array_key_exists('tipos', $datos) && $explicita
            ? null
            : self::configDelEvento($db, $linkId);

        if ($explicita) {
            $cargosAlComprador = !empty($datos['cargos_al_comprador']);
        } elseif ($guardada !== null) {
            $cargosAlComprador = !empty($guardada['cargos_al_comprador']);
        } else {
            $cargosAlComprador = CargosAlComprador::porDefecto();
        }

        $plano = array_key_exists('plano', $datos)
            ? $datos['plano']
            : ($guardada === null ? null : $guardada['plano']);

        $tipos = TiposDeEntrada::normalizar(array_key_exists('tipos', $datos)
            ? $datos['tipos']
            : ($guardada === null ? null : $guardada['tipos']));

        if (!$tipos['ok']) {
            return ['ok' => false, 'error' => $tipos['error']];
        }

        $tipos = $tipos['tipos'];

        if ($tipos !== null) {
            $datos['precio'] = TiposDeEntrada::precioDeReferencia($tipos);
        }

        if ($plano !== null) {
            $normalizado = Plano::normalizar($plano);

            if (!$normalizado['ok']) {
                return ['ok' => false, 'error' => $normalizado['error']];
            }

            $plano = $normalizado['plano'];
            $datos['capacidad'] = count(Plano::lugares($plano));
        }

        $capacidad = isset($datos['capacidad']) ? (int) $datos['capacidad'] : 0;
        $precio = isset($datos['precio']) ? round((float) $datos['precio'], 2) : 0.0;
        $maxPorCompra = isset($datos['max_por_compra']) ? (int) $datos['max_por_compra'] : 10;
        $activo = !empty($datos['activo']) ? 1 : 0;
        $moneda = isset($datos['moneda']) ? strtoupper(substr($datos['moneda'], 0, 3)) : 'ARS';

        if ($capacidad < 1) {
            return ['ok' => false, 'error' => 'La capacidad tiene que ser al menos 1'];
        }

        if ($precio < 0) {
            return ['ok' => false, 'error' => 'El precio no puede ser negativo'];
        }

        if ($maxPorCompra < 1 || $maxPorCompra > self::MAX_POR_COMPRA) {
            return ['ok' => false, 'error' => 'El máximo por compra tiene que estar entre 1 y ' . self::MAX_POR_COMPRA];
        }

        // Bajar la capacidad por debajo de lo ya vendido dejaría el evento
        // sobrevendido de entrada, sin que nadie hiciera nada mal.
        $ocupadas = self::ocupadas($db, $linkId);

        if ($capacidad < $ocupadas) {
            return ['ok' => false, 'error' => "Ya hay $ocupadas entradas tomadas: la capacidad no puede ser menor"];
        }

        if ($plano !== null && $ocupadas > 0) {
            $problema = self::problemaConLoVendido($db, $linkId, $plano, $ocupadas);

            if ($problema !== null) {
                return ['ok' => false, 'error' => $problema];
            }
        }

        // Lo mismo con el cupo de cada tipo: no puede quedar por debajo de lo
        // que ese tipo ya vendió.
        if ($tipos !== null && $ocupadas > 0) {
            $porTipo = self::ocupadasPorTipo($db, $linkId);

            foreach ($tipos as $tipo) {
                $tomadas = isset($porTipo[$tipo['id']]) ? $porTipo[$tipo['id']] : 0;

                if ($tipo['cupo'] !== null && $tipo['cupo'] < $tomadas) {
                    return ['ok' => false, 'error' => "Ya hay $tomadas entradas \"{$tipo['nombre']}\" tomadas: su cupo no puede ser menor"];
                }
            }
        }

        // Sacar el plano con lugares vendidos dejaría esas entradas con un
        // lugar que ya nadie más respeta: el siguiente compraría sin elegir y
        // podría terminar en la misma butaca.
        if ($plano === null && $ocupadas > 0 && self::lugaresOcupados($db, $linkId) !== []) {
            return ['ok' => false, 'error' => 'Ya hay lugares vendidos o reservados: el plano no se puede sacar'];
        }

        // Sin valor explícito, una fila que ya existe se queda con su llave
        // aunque la lectura de arriba no la haya visto (otra pestaña que la
        // creó recién): el valor por defecto es sólo para el INSERT. Así el
        // ON DUPLICATE KEY UPDATE nunca prende la llave de un evento que ya
        // estaba a la venta.
        $actualizarCargos = $explicita
            ? 'cargos_al_comprador = VALUES(cargos_al_comprador)'
            : 'cargos_al_comprador = cargos_al_comprador';

        $stmt = $db->prepare('
            INSERT INTO event_ticketing (link_id, activo, capacidad, precio, moneda, max_por_compra, plano, tipos, cargos_al_comprador)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                activo = VALUES(activo),
                capacidad = VALUES(capacidad),
                precio = VALUES(precio),
                moneda = VALUES(moneda),
                max_por_compra = VALUES(max_por_compra),
                plano = VALUES(plano),
                tipos = VALUES(tipos),
                ' . $actualizarCargos . '
        ');
        $stmt->execute([
            (int) $linkId, $activo, $capacidad, $precio, $moneda, $maxPorCompra,
            $plano === null ? null : json_encode($plano, JSON_UNESCAPED_UNICODE),
            $tipos === null ? null : json_encode($tipos, JSON_UNESCAPED_UNICODE),
            $cargosAlComprador ? 1 : 0,
        ]);

        return ['ok' => true, 'error' => null];
    }

    public static function borrarConfig($db, $linkId)
    {
        $stmt = $db->prepare('DELETE FROM event_ticketing WHERE link_id = ?');
        $stmt->execute([(int) $linkId]);
    }

    /**
     * Entradas que ya no están disponibles: pagadas más reservas vigentes.
     *
     * Las reservas vencidas quedan fuera por la comparación de fecha, así que
     * el cupo se libera solo al pasar el tiempo.
     */
    public static function ocupadas($db, $linkId)
    {
        $stmt = $db->prepare("
            SELECT COALESCE(SUM(cantidad), 0)
            FROM ticket_orders
            WHERE link_id = ?
              AND (estado = 'pagada'
                   OR (estado = 'reservada' AND reserva_vence_en > NOW()))
        ");
        $stmt->execute([(int) $linkId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Entradas tomadas de cada tipo, con la misma regla que ocupadas().
     *
     * Se cuentan como el cupo del tipo: en promos. Tres personas en una 2x1
     * son dos promos.
     *
     * Sólo cuentan las compras con renglones por tipo: las que se hicieron
     * cuando el evento vendía a un solo precio no son de ningún tipo, y
     * siguen contando para la capacidad del evento.
     *
     * @return array<string, int> id de tipo => entradas
     */
    public static function ocupadasPorTipo($db, $linkId)
    {
        $stmt = $db->prepare("
            SELECT i.tipo, COALESCE(SUM(CEIL(i.cantidad / i.personas)), 0) AS cantidad
            FROM ticket_order_items i
            INNER JOIN ticket_orders o ON o.id = i.order_id
            WHERE o.link_id = ?
              AND (o.estado = 'pagada'
                   OR (o.estado = 'reservada' AND o.reserva_vence_en > NOW()))
            GROUP BY i.tipo
        ");
        $stmt->execute([(int) $linkId]);

        $porTipo = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $porTipo[(string) $fila['tipo']] = (int) $fila['cantidad'];
        }

        return $porTipo;
    }

    /**
     * Lugares del plano que ya no están disponibles.
     *
     * Misma regla que ocupadas(): cuentan las pagadas y las reservas vigentes.
     * No hay un índice único que impida vender dos veces el mismo lugar —el
     * lugar se libera por vencimiento, que ningún índice puede ver—; lo que
     * lo impide es que las compras de un evento se hacen de a una, con la fila
     * de su configuración bloqueada.
     *
     * @return string[]
     */
    public static function lugaresOcupados($db, $linkId)
    {
        $stmt = $db->prepare("
            SELECT tl.lugar
            FROM ticket_order_lugares tl
            INNER JOIN ticket_orders o ON o.id = tl.order_id
            WHERE tl.link_id = ?
              AND (o.estado = 'pagada'
                   OR (o.estado = 'reservada' AND o.reserva_vence_en > NOW()))
        ");
        $stmt->execute([(int) $linkId]);

        return array_values(array_unique(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    /** Los lugares de una orden, en el orden en que se eligieron. */
    public static function lugaresDeLaOrden($db, $ordenId)
    {
        $stmt = $db->prepare('SELECT lugar FROM ticket_order_lugares WHERE order_id = ? ORDER BY id');
        $stmt->execute([(int) $ordenId]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Qué tipos se llevó una orden. Vacío si el evento vendía a un solo precio.
     *
     * @return array<array{tipo: string, nombre: string, precio: float, personas: int, cantidad: int}>
     */
    public static function itemsDeLaOrden($db, $ordenId)
    {
        $stmt = $db->prepare('
            SELECT tipo, nombre, precio_unitario, personas, cantidad
            FROM ticket_order_items
            WHERE order_id = ?
            ORDER BY id
        ');
        $stmt->execute([(int) $ordenId]);

        return array_map([self::class, 'item'], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<int, array[]> Los tipos de cada orden del evento, por id de orden. */
    public static function itemsPorOrden($db, $linkId)
    {
        $stmt = $db->prepare('
            SELECT i.order_id, i.tipo, i.nombre, i.precio_unitario, i.personas, i.cantidad
            FROM ticket_order_items i
            INNER JOIN ticket_orders o ON o.id = i.order_id
            WHERE o.link_id = ?
            ORDER BY i.id
        ');
        $stmt->execute([(int) $linkId]);

        $porOrden = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $porOrden[(int) $fila['order_id']][] = self::item($fila);
        }

        return $porOrden;
    }

    /** @return array<int, array[]> Los tipos de cada orden de un registro, por id de orden. */
    private static function itemsPorOrdenDelRegistro($db, $recordId)
    {
        $stmt = $db->prepare('
            SELECT i.order_id, i.tipo, i.nombre, i.precio_unitario, i.personas, i.cantidad
            FROM ticket_order_items i
            INNER JOIN ticket_orders o ON o.id = i.order_id
            WHERE o.record_id = ?
            ORDER BY i.id
        ');
        $stmt->execute([(int) $recordId]);

        $porOrden = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $porOrden[(int) $fila['order_id']][] = self::item($fila);
        }

        return $porOrden;
    }

    /**
     * Estado de venta de un evento, tal como lo ve el público.
     *
     * @return array|null null si el evento no vende entradas
     */
    public static function disponibilidad($db, $linkId)
    {
        $config = self::configDelEvento($db, $linkId);

        if ($config === null || !$config['activo']) {
            return null;
        }

        $ocupadas = self::ocupadas($db, $linkId);
        $capacidad = (int) $config['capacidad'];
        $disponibles = max(0, $capacidad - $ocupadas);
        $precio = (float) $config['precio'];
        $plano = $config['plano'];
        $tipos = $config['tipos'];

        return [
            'activo'         => true,
            // Sin precio no hay cobro: es una reserva y se confirma en el acto.
            'es_gratis'      => $precio <= 0,
            'precio'         => $precio,
            'moneda'         => $config['moneda'],
            'capacidad'      => $capacidad,
            'disponibles'    => $disponibles,
            'agotado'        => $disponibles < 1,
            'max_por_compra' => min((int) $config['max_por_compra'], $disponibles),
            // Con plano, el comprador elige dónde sentarse: necesita ver el
            // plano y qué lugares ya no están. Nunca quién los tiene.
            'plano'          => $plano,
            'ocupados'       => $plano === null ? [] : self::lugaresOcupados($db, $linkId),
            // Con tipos, cada uno dice cuántas le quedan: lo que le queda al
            // evento, o menos si su cupo se termina antes.
            'tipos'          => $tipos === null
                ? null
                : self::tiposConDisponibles($tipos, self::ocupadasPorTipo($db, $linkId), $disponibles),
            // Si quien compra paga las comisiones, con qué tasas: la pantalla
            // repite la cuenta para mostrar el desglose mientras se elige.
            // null = el precio es el total, como siempre.
            'cargos'         => self::tasasDeCargos($db, $linkId, $config),
        ];
    }

    /**
     * La disponibilidad de cada evento de un listado, en `entradas`.
     *
     * Es la misma que trae la página pública y el detalle, para que la
     * tarjeta ofrezca la compra con las mismas reglas que la ficha. Sólo se
     * pregunta por los que tienen la marca `vende_entradas`
     * (PrecioDeReferencia::VENDE); el resto sale con `entradas` en null. La
     * marca no viaja en la respuesta.
     *
     * @param array[] $eventos filas con `id` y `vende_entradas`
     * @return array[]
     */
    public static function enListado($db, array $eventos)
    {
        foreach ($eventos as $i => $evento) {
            $vende = !empty($evento['vende_entradas']);
            unset($eventos[$i]['vende_entradas']);

            $eventos[$i]['entradas'] = $vende ? self::disponibilidad($db, $evento['id']) : null;
        }

        return $eventos;
    }

    /**
     * Las tasas con las que se le suman las comisiones a quien compra en este
     * evento, o null si las absorbe el organizador.
     */
    public static function tasasDeCargos($db, $linkId, array $config)
    {
        // Sin la función global ni la llave del evento no hace falta preguntar
        // nada más: es el caso de todos los eventos hasta que se encienda.
        if (empty($config['cargos_al_comprador']) || !CargosAlComprador::disponible()) {
            return null;
        }

        return CargosAlComprador::tasasDelEvento($config, Cobros::eventoAdmiteSplit($db, $linkId));
    }

    /**
     * Crea una orden tomando el cupo de forma atómica.
     *
     * El bloqueo sobre la fila de configuración del evento serializa las
     * compras del mismo evento: entre contar lo ocupado y tomar el lugar no se
     * puede colar nadie. Sin eso, dos pedidos simultáneos leen ambos "queda 1"
     * y ambos venden.
     *
     * En un evento con plano no se pide una cantidad sino lugares: la cantidad
     * es cuántos se eligieron, y cada uno se verifica libre dentro del mismo
     * bloqueo que el cupo.
     *
     * En un evento con tipos de entrada, sin plano se pide cuántas de cada
     * tipo —'tipos' => ['general' => 2, 'jubilados' => 1]— y la cantidad es la
     * suma. Con plano el tipo lo pone la zona de cada lugar elegido. El cupo de
     * cada tipo se verifica dentro del mismo bloqueo.
     *
     * Si el evento suma las comisiones a quien compra, el total es el precio
     * de las entradas más esos cargos (ver CargosAlComprador), y los dos
     * montos quedan congelados en la orden. El precio unitario y los
     * renglones por tipo siguen diciendo lo que vale cada entrada.
     *
     * @param array $datos ['nombre', 'email', 'telefono', 'cantidad', 'lugares'?, 'tipos'?, 'admite_split'?]
     * @return array{ok: bool, error: string|null, orden: array|null, ocupados?: string[]}
     */
    public static function crearOrden($db, $linkId, array $datos)
    {
        $lugares = null;

        if (isset($datos['lugares'])) {
            if (!is_array($datos['lugares'])) {
                return ['ok' => false, 'error' => 'Los lugares no tienen el formato esperado', 'orden' => null];
            }

            $lugares = array_values(array_unique(array_map('strval', $datos['lugares'])));
            $datos['cantidad'] = count($lugares);
        }

        $pedidoPorTipo = null;

        if ($lugares === null && isset($datos['tipos'])) {
            $pedidoPorTipo = self::pedidoPorTipo($datos['tipos']);

            if ($pedidoPorTipo === null) {
                return ['ok' => false, 'error' => 'Los tipos de entrada no tienen el formato esperado', 'orden' => null];
            }

            $datos['cantidad'] = array_sum($pedidoPorTipo);
        }

        $problema = self::validarComprador($datos);

        if ($problema !== null) {
            return ['ok' => false, 'error' => $problema, 'orden' => null];
        }

        $cantidad = (int) $datos['cantidad'];

        $db->beginTransaction();

        try {
            // FOR UPDATE: el resto de las compras de este evento esperan acá.
            $stmt = $db->prepare('SELECT * FROM event_ticketing WHERE link_id = ? FOR UPDATE');
            $stmt->execute([(int) $linkId]);
            $config = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($config === false || !$config['activo']) {
                $db->rollBack();
                return ['ok' => false, 'error' => 'Este evento no vende entradas', 'orden' => null];
            }

            $config = self::decodificada($config);

            // Sin plano, una promo pedida a medias se completa: el grupo entra
            // entero. Va antes del máximo y de la capacidad, que cuentan
            // personas. Con plano no: ahí cada lugar lo elige quien compra.
            if ($config['plano'] === null && $config['tipos'] !== null) {
                if ($pedidoPorTipo === null && count($config['tipos']) === 1) {
                    $pedidoPorTipo = [(string) $config['tipos'][0]['id'] => $cantidad];
                }

                if ($pedidoPorTipo !== null) {
                    $pedidoPorTipo = TiposDeEntrada::completarGrupos($pedidoPorTipo, $config['tipos']);
                    $cantidad = array_sum($pedidoPorTipo);
                }
            }

            $problemaDeLugares = self::problemaConLosLugares($db, $linkId, $config['plano'], $lugares);

            if ($problemaDeLugares !== null) {
                $db->rollBack();
                return ['ok' => false, 'orden' => null] + $problemaDeLugares;
            }

            if ($cantidad > (int) $config['max_por_compra']) {
                $db->rollBack();
                return ['ok' => false, 'error' => 'El máximo por compra es ' . (int) $config['max_por_compra'], 'orden' => null];
            }

            $disponibles = (int) $config['capacidad'] - self::ocupadas($db, $linkId);

            if ($cantidad > $disponibles) {
                $db->rollBack();

                return [
                    'ok' => false,
                    'orden' => null,
                    'error' => $disponibles < 1
                        ? 'Se agotaron las entradas'
                        : "Sólo quedan $disponibles entradas",
                ];
            }

            $items = null;

            if ($config['tipos'] !== null) {
                $items = self::itemsDelPedido($db, $linkId, $config, $lugares, $pedidoPorTipo, $cantidad);

                if (is_string($items)) {
                    $db->rollBack();
                    return ['ok' => false, 'error' => $items, 'orden' => null];
                }
            }

            if ($items === null) {
                $precio = (float) $config['precio'];
                $total = round($precio * $cantidad, 2);
            } else {
                $total = round(array_sum(array_map([TiposDeEntrada::class, 'subtotal'], $items)), 2);
                // Con un solo tipo de una persona es su precio. Con varios, o
                // con una promo, la columna dice lo que salió cada entrada en
                // promedio: el detalle de verdad está en los renglones.
                $precio = count($items) === 1 && $items[0]['personas'] === 1 ? $items[0]['precio'] : round($total / $cantidad, 2);
            }

            // Lo que decide si hay cobro es el total, no el precio del evento:
            // una compra sólo de entradas en 0 —"Invitado"— no tiene nada que
            // pagar aunque el resto de los tipos cobre.
            $esGratis = $total <= 0;

            // Las comisiones van sobre lo que suma la compra (ya con promos),
            // en una sola cuenta: así el redondeo es uno y no uno por entrada.
            // Una compra gratis no suma nada: calcular() devuelve ceros.
            $tasas = CargosAlComprador::tasasDelEvento($config, !empty($datos['admite_split']));
            $cargos = $esGratis ? null : ($tasas === null ? null : CargosAlComprador::calcular($total, $tasas));
            $precioEntradas = $total;

            if ($cargos !== null) {
                $total = $cargos['total'];
            }
            $codigo = self::codigoLibre($db);

            // La compra se ata también al registro del evento, que es lo que
            // queda si el evento se borra: sin él, quien compró se perdería.
            $recordId = Clientes::registrarEvento($db, $linkId);

            // Una reserva sin cobro se confirma en el acto: no hay pago que
            // esperar, así que dejarla vencer perdería la reserva sin motivo.
            $insert = $db->prepare('
                INSERT INTO ticket_orders
                    (codigo, link_id, record_id, nombre, email, telefono, cantidad,
                     precio_unitario, total, cargo_mercadopago, cargo_plataforma,
                     moneda, estado, reserva_vence_en, pagada_en)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ');
            $insert->execute([
                $codigo,
                (int) $linkId,
                $recordId,
                trim($datos['nombre']),
                trim($datos['email']),
                // Opcional: la columna no acepta null, así que se guarda vacío.
                isset($datos['telefono']) ? trim($datos['telefono']) : '',
                $cantidad,
                $precio,
                $total,
                $cargos === null ? 0 : $cargos['mercadopago'],
                $cargos === null ? 0 : $cargos['plataforma'],
                $config['moneda'],
                $esGratis ? 'pagada' : 'reservada',
                $esGratis ? null : date('Y-m-d H:i:s', time() + self::MINUTOS_DE_RESERVA * 60),
                $esGratis ? date('Y-m-d H:i:s') : null,
            ]);

            $ordenId = (int) $db->lastInsertId();

            if ($config['plano'] !== null) {
                $conLugar = $db->prepare('INSERT INTO ticket_order_lugares (order_id, link_id, lugar) VALUES (?, ?, ?)');

                foreach ($lugares as $lugar) {
                    $conLugar->execute([$ordenId, (int) $linkId, $lugar]);
                }
            }

            if ($items !== null) {
                $conTipo = $db->prepare('
                    INSERT INTO ticket_order_items (order_id, tipo, nombre, precio_unitario, personas, cantidad)
                    VALUES (?, ?, ?, ?, ?, ?)
                ');

                foreach ($items as $item) {
                    $conTipo->execute([$ordenId, $item['tipo'], $item['nombre'], $item['precio'], $item['personas'], $item['cantidad']]);
                }
            }

            $db->commit();

            return [
                'ok' => true,
                'error' => null,
                'orden' => [
                    'id'        => $ordenId,
                    'codigo'    => $codigo,
                    'cantidad'  => $cantidad,
                    'precio'    => $precio,
                    // Lo que se cobra. Con cargos, precio de las entradas + cargos.
                    'total'     => $total,
                    'precio_entradas' => $precioEntradas,
                    // null si quien compra no paga comisiones.
                    'cargos'    => $cargos === null ? null : [
                        'mercadopago' => $cargos['mercadopago'],
                        'plataforma'  => $cargos['plataforma'],
                    ],
                    'moneda'    => $config['moneda'],
                    'estado'    => $esGratis ? 'pagada' : 'reservada',
                    'es_gratis' => $esGratis,
                    'lugares'   => $config['plano'] === null ? [] : $lugares,
                    'items'     => $items === null ? [] : $items,
                ],
            ];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }
    }

    /** Congela la comisión con la que se creó el cobro. */
    public static function guardarComision($db, $ordenId, $comision, $porcentaje)
    {
        $stmt = $db->prepare('UPDATE ticket_orders SET comision = ?, comision_porcentaje = ? WHERE id = ?');
        $stmt->execute([round((float) $comision, 2), round((float) $porcentaje, 2), (int) $ordenId]);
    }

    /** Guarda la preferencia de Mercado Pago asociada a la orden. */
    public static function guardarPreferencia($db, $ordenId, $preferenciaId)
    {
        $stmt = $db->prepare('UPDATE ticket_orders SET mp_preference_id = ? WHERE id = ?');
        $stmt->execute([$preferenciaId, (int) $ordenId]);
    }

    /**
     * Acredita un pago sobre su orden.
     *
     * Mercado Pago reintenta los avisos y no garantiza mandarlos una sola vez,
     * así que esto tiene que poder ejecutarse muchas veces con el mismo pago y
     * dar siempre el mismo resultado. La condición sobre el estado en el UPDATE
     * es lo que lo garantiza, junto al índice único sobre mp_payment_id.
     *
     * @return array{acreditada: bool, motivo: string}
     */
    /**
     * Órdenes que quedaron reservadas y sin pago registrado.
     *
     * Son las candidatas a que se les haya perdido el aviso. Se miran desde las
     * más nuevas y con una ventana de días: una reserva de hace medio año que
     * nunca se pagó no se va a pagar, y preguntarle a Mercado Pago por cada una
     * para siempre sería gastar llamadas en nada.
     *
     * Las gratis quedan afuera: nacen pagadas y nunca pasan por Mercado Pago.
     *
     * @return string[] Códigos de orden.
     */
    public static function sinConciliar($db, $dias = self::DIAS_A_CONCILIAR, $limite = self::LIMITE_A_CONCILIAR)
    {
        $stmt = $db->prepare("
            SELECT codigo
            FROM ticket_orders
            WHERE estado = 'reservada'
              AND mp_payment_id IS NULL
              AND total > 0
              AND link_id IS NOT NULL
              AND created_at >= (NOW() - INTERVAL ? DAY)
            ORDER BY created_at DESC
            LIMIT " . (int) $limite . "
        ");
        $stmt->execute([(int) $dias]);

        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Ventas ya pagadas a las que les falta el desglose de comisiones.
     *
     * Son las anteriores a que se guardara la comisión de plataforma por
     * separado. Sin esto quedarían sin el dato para siempre, que es justo el
     * que dice si el split se aplicó o si Mercado Pago lo ignoró en silencio.
     *
     * @return array<array{codigo: string, mp_payment_id: string}>
     */
    public static function pagadasSinDesglose($db, $limite = self::LIMITE_A_CONCILIAR)
    {
        $stmt = $db->prepare("
            SELECT codigo, mp_payment_id
            FROM ticket_orders
            WHERE estado = 'pagada'
              AND mp_payment_id IS NOT NULL
              AND mp_comision_cobrada IS NULL
              AND total > 0
              AND link_id IS NOT NULL
            ORDER BY created_at DESC
            LIMIT " . (int) $limite . "
        ");
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Completa los números de una venta ya pagada, sin tocar su estado.
     *
     * Existe para las ventas anteriores a una columna nueva: acreditarPago sólo
     * escribe cuando la orden pasa de reservada a pagada, así que una venta vieja
     * se queda sin el dato para siempre. Acá sólo se rellenan los campos
     * informativos que estén vacíos —nunca se pisa lo que ya se sabía— y el
     * estado no se mira: esto no acredita ni desacredita nada.
     *
     * @return bool Si escribió algo.
     */
    public static function completarDetalleDePago($db, $codigo, array $detalle)
    {
        $campos = [
            'mp_neto'             => isset($detalle['neto']) ? $detalle['neto'] : null,
            'mp_comisiones'       => isset($detalle['comisiones']) ? $detalle['comisiones'] : null,
            'mp_comision_cobrada' => isset($detalle['comision_plataforma']) ? $detalle['comision_plataforma'] : null,
            'acreditacion_en'     => self::fechaDeAcreditacion($detalle),
        ];

        $sets = [];
        $valores = [];

        foreach ($campos as $campo => $valor) {
            if ($valor === null) {
                continue;
            }

            // Sólo si está vacío: lo que Mercado Pago dijo el día de la venta
            // manda sobre lo que diga hoy.
            $sets[] = "$campo = COALESCE($campo, ?)";
            $valores[] = $valor;
        }

        if ($sets === []) {
            return false;
        }

        $valores[] = $codigo;
        $stmt = $db->prepare('UPDATE ticket_orders SET ' . implode(', ', $sets) . " WHERE codigo = ? AND estado = 'pagada'");
        $stmt->execute($valores);

        return $stmt->rowCount() > 0;
    }

    public static function acreditarPago($db, $codigo, $pagoId, $estadoMp, array $detalle = [])
    {
        $stmt = $db->prepare('SELECT * FROM ticket_orders WHERE codigo = ?');
        $stmt->execute([$codigo]);
        $orden = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($orden === false) {
            return ['acreditada' => false, 'motivo' => 'orden inexistente'];
        }

        if ($orden['estado'] === 'pagada') {
            return ['acreditada' => false, 'motivo' => 'ya estaba pagada'];
        }

        if ($estadoMp === 'approved') {
            // Sólo pasa de reservada a pagada. Si venció mientras tanto, se
            // acredita igual: la persona pagó, y dejarla afuera por 30 segundos
            // de demora sería peor que exceder el cupo por una orden.
            // El neto y la fecha de acreditación los dice Mercado Pago y se
            // guardan tal cual. Si no vinieron —un aviso viejo, una respuesta
            // incompleta— se dejan como estaban en vez de escribir un null que
            // borraría lo que ya se sabía.
            $upd = $db->prepare("
                UPDATE ticket_orders
                SET estado = 'pagada', mp_payment_id = ?, pagada_en = NOW(),
                    mp_neto = COALESCE(?, mp_neto),
                    mp_comisiones = COALESCE(?, mp_comisiones),
                    mp_comision_cobrada = COALESCE(?, mp_comision_cobrada),
                    acreditacion_en = COALESCE(?, acreditacion_en)
                WHERE codigo = ? AND estado IN ('reservada', 'vencida')
            ");
            $upd->execute([
                $pagoId,
                isset($detalle['neto']) ? $detalle['neto'] : null,
                isset($detalle['comisiones']) ? $detalle['comisiones'] : null,
                isset($detalle['comision_plataforma']) ? $detalle['comision_plataforma'] : null,
                self::fechaDeAcreditacion($detalle),
                $codigo,
            ]);

            return $upd->rowCount() > 0
                ? ['acreditada' => true, 'motivo' => 'pago acreditado']
                : ['acreditada' => false, 'motivo' => 'la orden no estaba en un estado acreditable'];
        }

        if (in_array($estadoMp, ['rejected', 'cancelled'], true)) {
            $upd = $db->prepare("
                UPDATE ticket_orders
                SET estado = 'rechazada', mp_payment_id = ?
                WHERE codigo = ? AND estado = 'reservada'
            ");
            $upd->execute([$pagoId, $codigo]);

            return ['acreditada' => false, 'motivo' => 'pago rechazado'];
        }

        // in_process, pending: se deja la reserva viva y se espera otro aviso.
        return ['acreditada' => false, 'motivo' => 'pago todavía en curso'];
    }

    /**
     * La fecha de acreditación, en el formato de la columna.
     *
     * Mercado Pago la manda como instante ISO con zona ("2026-09-16T10:00:00.000-04:00").
     * Guardar eso tal cual en un TIMESTAMP deja una fecha corrida o directamente
     * inválida, así que se convierte.
     */
    public static function fechaDeAcreditacion(array $detalle)
    {
        if (empty($detalle['acreditacion']) || !is_string($detalle['acreditacion'])) {
            return null;
        }

        $momento = date_create($detalle['acreditacion']);

        if ($momento === false) {
            return null;
        }

        // Mercado Pago la manda con su zona (-04:00). Se guarda en la del
        // servidor, como pagada_en: sin convertir, quedaba cuatro horas antes.
        $momento->setTimezone(new DateTimeZone(date_default_timezone_get()));

        return $momento->format('Y-m-d H:i:s');
    }

    /**
     * Cancela una compra y devuelve los lugares al cupo.
     *
     * No hace falta tocar ningún contador: `ocupadas()` sólo suma las pagadas y
     * las reservas vigentes, así que pasar a 'cancelada' libera los lugares
     * sola. La orden queda en la base con su estado nuevo, que es lo que
     * permite después explicar por qué el evento tiene lugar otra vez.
     *
     * Se cancela desde reservada o pagada. Una orden ya cancelada devuelve
     * false sin tocar nada: cancelar dos veces no puede liberar el doble.
     *
     * @return array{cancelada: bool, motivo: string}
     */
    public static function cancelar($db, $codigo)
    {
        $stmt = $db->prepare('SELECT estado, cantidad FROM ticket_orders WHERE codigo = ?');
        $stmt->execute([$codigo]);
        $orden = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($orden === false) {
            return ['cancelada' => false, 'motivo' => 'orden inexistente'];
        }

        if ($orden['estado'] === 'cancelada') {
            return ['cancelada' => false, 'motivo' => 'ya estaba cancelada'];
        }

        // La condición sobre el estado va en el UPDATE y no sólo en el if: dos
        // pedidos simultáneos leerían lo mismo, y el segundo no debe pisar.
        $upd = $db->prepare("
            UPDATE ticket_orders
            SET estado = 'cancelada', cancelada_en = NOW()
            WHERE codigo = ? AND estado IN ('reservada', 'pagada', 'vencida')
        ");
        $upd->execute([$codigo]);

        if ($upd->rowCount() === 0) {
            return ['cancelada' => false, 'motivo' => 'la orden no estaba en un estado cancelable'];
        }

        return ['cancelada' => true, 'motivo' => 'compra cancelada'];
    }

    /** Una orden por su código público, con los datos del evento. */
    public static function orden($db, $codigo)
    {
        $stmt = $db->prepare('
            SELECT o.*, l.text AS evento, l.event_date, l.event_time, l.event_address,
                   l.image_url AS evento_imagen,
                   p.title AS pagina, p.url_slug, p.email_contacto, p.meta_pixel_id
            FROM ticket_orders o
            INNER JOIN links l ON l.id = o.link_id
            INNER JOIN link_groups lg ON lg.id = l.group_id
            INNER JOIN pages p ON p.id = lg.page_id
            WHERE o.codigo = ?
        ');
        $stmt->execute([$codigo]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false) {
            return null;
        }

        $fila['lugares'] = self::lugaresDeLaOrden($db, $fila['id']);
        $fila['items'] = self::itemsDeLaOrden($db, $fila['id']);

        return $fila;
    }

    /**
     * orden(), y si el evento de la compra se borró, ordenConRegistro().
     *
     * Para lo que tiene que seguir andando con el evento borrado: devolver la
     * plata y avisarle a quien compró. Una compra de un evento vivo sale de
     * orden(), igual que siempre.
     */
    public static function ordenVivaOEliminada($db, $codigo)
    {
        $orden = self::orden($db, $codigo);

        if ($orden !== null) {
            return $orden;
        }

        $orden = self::ordenConRegistro($db, $codigo);

        return $orden !== null && $orden['evento_eliminado'] ? $orden : null;
    }

    /**
     * Una orden por su código, también si su evento se borró.
     *
     * orden() la exige vivo, y está bien que así sea para vender, mandar la
     * entrada o modificarla. Pero una compra de un evento borrado sigue
     * siendo un pago en Mercado Pago que se puede tener que devolver: para
     * eso el nombre, la fecha y la página salen del registro.
     *
     * Trae page_id (de quién es la cuenta que cobró) y evento_eliminado.
     */
    public static function ordenConRegistro($db, $codigo)
    {
        $stmt = $db->prepare('
            SELECT o.*,
                   COALESCE(l.text, r.titulo) AS evento,
                   CASE WHEN l.id IS NULL THEN r.event_date ELSE l.event_date END AS event_date,
                   CASE WHEN l.id IS NULL THEN r.event_time ELSE l.event_time END AS event_time,
                   CASE WHEN l.id IS NULL THEN r.event_address ELSE l.event_address END AS event_address,
                   l.image_url AS evento_imagen,
                   p.id AS page_id, p.title AS pagina, p.url_slug, p.email_contacto, p.meta_pixel_id,
                   (l.id IS NULL) AS evento_eliminado
            FROM ticket_orders o
            LEFT JOIN links l ON l.id = o.link_id
            LEFT JOIN link_groups lg ON lg.id = l.group_id
            LEFT JOIN event_records r ON r.id = o.record_id
            INNER JOIN pages p ON p.id = COALESCE(lg.page_id, r.page_id)
            WHERE o.codigo = ?
        ');
        $stmt->execute([$codigo]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false) {
            return null;
        }

        $fila['evento_eliminado'] = !empty($fila['evento_eliminado']);
        $fila['lugares'] = self::lugaresDeLaOrden($db, $fila['id']);
        $fila['items'] = self::itemsDeLaOrden($db, $fila['id']);

        return $fila;
    }

    /**
     * Ventas de un evento, para el dueño.
     *
     * Las reservas vencidas se muestran como tales aunque en la base sigan
     * figurando 'reservada': no hay proceso que las marque, y mostrarlas como
     * vigentes daría una idea equivocada de cuánto se vendió.
     */
    public static function ventasDelEvento($db, $linkId)
    {
        return self::ventas($db, 'link_id', (int) $linkId);
    }

    /**
     * Ventas de un evento borrado, por su registro (event_records).
     *
     * Las compras de un evento borrado quedan con link_id null y atadas al
     * registro, y con ellas sus lugares y sus tipos. Los totales salen de la
     * misma cuenta que las de un evento vivo: sin eso el listado y el detalle
     * dirían cosas distintas según el evento exista o no. Lo único que falta
     * es la configuración de entradas, que se borró con el evento.
     */
    public static function ventasDelRegistro($db, $recordId)
    {
        return self::ventas($db, 'record_id', (int) $recordId);
    }

    /**
     * El registro de un evento: título, fecha y lugar como estaban la última
     * vez que se guardaron, y link_id null si el evento se borró.
     *
     * @return array|null
     */
    public static function registro($db, $recordId)
    {
        $stmt = $db->prepare('
            SELECT id, link_id, page_id, titulo, event_date, event_time, event_address
            FROM event_records WHERE id = ?
        ');
        $stmt->execute([(int) $recordId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    /** @param string $columna link_id o record_id: nunca entrada del usuario */
    private static function ventas($db, $columna, $id)
    {
        $porRegistro = $columna === 'record_id';
        $stmt = $db->prepare("
            SELECT id, codigo, origen, nombre, email, telefono, cantidad, ingresadas, ingreso_en,
                   precio_unitario, total, cargo_mercadopago, cargo_plataforma,
                   comision, comision_porcentaje,
                   moneda, estado, reserva_vence_en,
                   mp_payment_id, pagada_en, created_at,
                   mp_neto, mp_comisiones, mp_comision_cobrada, acreditacion_en, modificada_en,
                   devuelto, devuelta_en, devolucion_error, devolucion_error_en,
                   (estado = 'reservada' AND reserva_vence_en <= NOW()) AS vencida
            FROM ticket_orders
            WHERE " . ($porRegistro ? 'record_id' : 'link_id') . " = ?
            ORDER BY created_at DESC
        ");
        $stmt->execute([$id]);
        $ordenes = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $lugaresPorOrden = $porRegistro ? self::lugaresPorOrdenDelRegistro($db, $id) : self::lugaresPorOrden($db, $id);
        $itemsPorOrden = $porRegistro ? self::itemsPorOrdenDelRegistro($db, $id) : self::itemsPorOrden($db, $id);
        $conflictos = self::lugaresVendidosDosVeces($ordenes, $lugaresPorOrden);
        // Lo pagado de cada tipo. El nombre es el de la última compra: si el
        // tipo se renombró, se lee como se llama ahora.
        $porTipo = [];
        // Lo pagado sin renglones por tipo: compras de cuando el evento vendía
        // a un solo precio. Se suman al primer tipo después del recorrido.
        $sinTipo = ['personas' => 0, 'recaudado' => 0.0];

        $vendidas = 0;
        $ingresadas = 0;
        $recaudado = 0.0;
        // Lo que se les sumó a quienes compraron por las comisiones. Está
        // dentro de lo recaudado, pero no es del organizador.
        $cargos = 0.0;
        $comisiones = 0.0;
        // Lo que Mercado Pago dice que cobró de comisión de plataforma. Se
        // acumula aparte de $comisiones —que es lo que pedimos— porque la
        // diferencia entre las dos es el dato: si pedimos y no se cobró, el
        // split no está funcionando y la venta se hizo igual.
        $comisionCobrada = 0.0;
        $comisionSinDato = 0;
        // Lo que de verdad entra a la cuenta: se acumula del neto que informa
        // Mercado Pago, no de una resta nuestra. Cuando una venta todavía no
        // tiene ese dato se usa la estimación vieja para no dejar un hueco, y
        // $sinDato avisa que el total no está cerrado.
        $netoReal = 0.0;
        $reservadas = 0;
        // Los invitados ocupan lugar pero no son ventas: se cuentan aparte y
        // no tocan ni lo vendido ni la plata.
        $invitados = 0;
        $invitadosIngresados = 0;
        $porAcreditar = 0.0;
        $acreditado = 0.0;
        // Lo que el organizador ya les devolvió a quienes compraron. Sale de
        // lo que le quedaba: se resta del neto y de lo acreditado.
        $devueltoTotal = 0.0;
        $proxima = null;
        $sinDato = 0;
        $ahora = date('Y-m-d H:i:s');

        foreach ($ordenes as &$orden) {
            if ($orden['vencida']) {
                $orden['estado'] = 'vencida';
            }
            unset($orden['vencida']);

            $orden['lugares'] = isset($lugaresPorOrden[$orden['id']]) ? $lugaresPorOrden[$orden['id']] : [];
            $orden['items'] = isset($itemsPorOrden[$orden['id']]) ? $itemsPorOrden[$orden['id']] : [];
            $orden['lugares_en_conflicto'] = $orden['estado'] === 'pagada'
                ? array_values(array_intersect($orden['lugares'], $conflictos))
                : [];

            $orden['invitado'] = isset($orden['origen']) && $orden['origen'] === 'invitacion';

            if ($orden['invitado']) {
                if ($orden['estado'] === 'pagada') {
                    $invitados += (int) $orden['cantidad'];
                    $invitadosIngresados += (int) $orden['ingresadas'];
                }

                continue;
            }

            $devueltoOrden = isset($orden['devuelto']) ? (float) $orden['devuelto'] : 0.0;
            $orden['devuelto'] = $devueltoOrden;

            // Una compra devuelta entera queda cancelada, pero la plata pasó:
            // lo que se quedaron Mercado Pago y Rezonar se cobró igual. Se
            // sigue contando en lo recaudado, con lo devuelto restado del neto.
            $cuentaLaPlata = $orden['estado'] === 'pagada'
                || ($orden['estado'] === 'cancelada' && $devueltoOrden > 0);

            if ($cuentaLaPlata) {
                $devueltoTotal += $devueltoOrden;
            }

            if ($orden['estado'] === 'pagada') {
                $vendidas += (int) $orden['cantidad'];
                $ingresadas += isset($orden['ingresadas']) ? (int) $orden['ingresadas'] : 0;

                // Por tipo va lo que valían las entradas, sin los cargos: si
                // no, una compra con cargos parecería modificada y el desglose
                // le repartiría a cada tipo comisiones que no son suyas.
                $precioEntradas = CargosAlComprador::precioDeLaOrden($orden);
                $cobradoPorItem = self::cobradoPorItem($orden['items'], $precioEntradas);

                foreach ($orden['items'] as $i => $item) {
                    if (!isset($porTipo[$item['tipo']])) {
                        $porTipo[$item['tipo']] = [
                            'tipo' => $item['tipo'], 'nombre' => $item['nombre'], 'personas_por_unidad' => $item['personas'],
                            'vendidas' => 0, 'personas' => 0, 'recaudado' => 0.0,
                        ];
                    }

                    // vendidas va en promos, como el cupo; personas, en gente.
                    $porTipo[$item['tipo']]['vendidas'] += TiposDeEntrada::unidades($item['cantidad'], $item['personas']);
                    $porTipo[$item['tipo']]['personas'] += $item['cantidad'];
                    $porTipo[$item['tipo']]['recaudado'] = round($porTipo[$item['tipo']]['recaudado'] + $cobradoPorItem[$i], 2);
                }

                if ($orden['items'] === []) {
                    $sinTipo['personas'] += (int) $orden['cantidad'];
                    $sinTipo['recaudado'] += $precioEntradas;
                }
            } elseif ($orden['estado'] === 'reservada') {
                $reservadas += (int) $orden['cantidad'];
            }

            if ($cuentaLaPlata) {
                $recaudado += (float) $orden['total'];
                $cargos += CargosAlComprador::deLaOrden($orden);
                $comisiones += (float) $orden['comision'];

                // null es "no lo sabemos" —una venta anterior a que se guardara
                // el desglose— y no es lo mismo que un cero, que sí sería una
                // respuesta: Mercado Pago no cobró nada.
                $cobrada = isset($orden['mp_comision_cobrada']) ? $orden['mp_comision_cobrada'] : null;

                // Lo cobrado sale de Mercado Pago. Cuando todavía no lo sabemos
                // se usa lo que pedimos —no hay evidencia de que no se haya
                // cobrado— y $comisionSinDato avisa que el número no está
                // confirmado.
                if ($cobrada === null) {
                    $comisionSinDato++;
                    $comisionCobrada += (float) $orden['comision'];
                } else {
                    $comisionCobrada += (float) $cobrada;
                }

                // Sin el dato de Mercado Pago no se suma nada: es preferible
                // avisar que faltan ventas por contar a mostrar un total que
                // parezca completo y no lo esté.
                $neto = isset($orden['mp_neto']) ? $orden['mp_neto'] : null;
                $cuando = isset($orden['acreditacion_en']) ? $orden['acreditacion_en'] : null;

                // Sin dato de Mercado Pago se cae a la estimación de antes
                // —total menos nuestra comisión—, que se queda corta en la de
                // Mercado Pago pero es mejor que no contar la venta. Si quien
                // compró pagó la de Mercado Pago, también se resta: la
                // estimación es el precio de las entradas.
                $netoReal += $neto === null
                    ? (float) $orden['total'] - (float) $orden['comision'] - (float) (isset($orden['cargo_mercadopago']) ? $orden['cargo_mercadopago'] : 0)
                    : (float) $neto;

                if ($neto === null) {
                    $sinDato++;
                } elseif ($cuando !== null && $cuando > $ahora) {
                    $porAcreditar += (float) $neto - $devueltoOrden;

                    if ($proxima === null || $cuando < $proxima) {
                        $proxima = $cuando;
                    }
                } else {
                    $acreditado += (float) $neto - $devueltoOrden;
                }
            }
        }
        unset($orden);

        // Un evento borrado ya no tiene tipos configurados: lo vendido sin
        // renglón por tipo queda fuera del desglose, como en un evento que
        // vende a un solo precio.
        if (!$porRegistro) {
            $porTipo = self::conLoVendidoSinTipo($db, $id, $porTipo, $sinTipo);
        }

        return [
            'ordenes' => $ordenes,
            'resumen' => [
                'vendidas'   => $vendidas,
                // Cuántas de las vendidas ya pasaron por la puerta.
                'ingresadas' => $ingresadas,
                'reservadas' => $reservadas,
                // Lugares de invitados vigentes: ocupan capacidad, no son ventas.
                'invitados'  => $invitados,
                'invitados_ingresados' => $invitadosIngresados,
                // Lo que pagaron quienes compraron, con los cargos incluidos.
                'recaudado'  => round($recaudado, 2),
                // De eso, cuánto fueron comisiones sumadas al precio (0 si el
                // evento nunca las sumó) y cuánto el precio de las entradas.
                'cargos_al_comprador' => round($cargos, 2),
                'precio_entradas'     => round($recaudado - $cargos, 2),
                // Lo que pedimos que se nos descuente. Sólo sirve para
                // compararlo contra lo cobrado: si no coinciden, el
                // marketplace_fee se está mandando y Mercado Pago lo ignora.
                'comision'   => round($comisiones, 2),
                // Lo que Mercado Pago efectivamente cobró. Es el que va en el
                // desglose de la pantalla: mostrar lo pedido ahí sería mostrar
                // una intención donde va un hecho.
                'comision_cobrada'  => round($comisionCobrada, 2),
                'comision_sin_dato' => $comisionSinDato,
                // La de Mercado Pago es lo que falta para que la cuenta cierre:
                // de lo recaudado salió lo nuestro, salió lo suyo, y lo que
                // queda es el neto que él mismo informa. Se despeja en vez de
                // leerse porque su campo de comisiones no es consistente entre
                // endpoints —el detalle de un pago incluye la comisión de
                // plataforma en el desglose y la búsqueda no—, y despejando la
                // resta de la pantalla cierra siempre.
                'comision_mercadopago' => round($recaudado - $netoReal - $comisionCobrada, 2),
                // Lo que efectivamente entra a la cuenta. Antes era
                // recaudado - nuestra comisión, que ignoraba la de Mercado
                // Pago: prometía varios miles de más en una venta chica.
                'neto'       => round($netoReal - $devueltoTotal, 2),
                // Lo que se les devolvió a quienes compraron (ya restado de
                // neto, acreditado y por acreditar).
                'devuelto'   => round($devueltoTotal, 2),
                // Y lo que dice Mercado Pago, que además descuenta su propia
                // comisión: es la plata que efectivamente entra a la cuenta.
                'acreditado'    => round($acreditado, 2),
                'por_acreditar' => round($porAcreditar, 2),
                'proxima_acreditacion' => $proxima,
                'ventas_sin_dato' => $sinDato,
                // Lugares con más de una compra pagada. Pasa sólo si alguien
                // pagó después de que su reserva venciera y otro ya había
                // tomado el lugar: el pago se acredita igual, y quien organiza
                // tiene que enterarse para reubicar a uno de los dos.
                'lugares_en_conflicto' => $conflictos,
                // Vacío si el evento vende a un solo precio.
                'por_tipo' => array_values($porTipo),
            ],
        ];
    }

    /**
     * Eventos de una página que venden o vendieron entradas.
     *
     * Es el índice para llegar a las ventas sin pasar por el evento: quien
     * administra la página muchas veces sabe el nombre del show o la fecha,
     * pero no en qué grupo de contenido quedó cargado.
     *
     * Aparece un evento si tiene entradas configuradas o si alguna vez tuvo
     * una compra. Lo segundo no es redundante: si el dueño apaga las entradas
     * de un show que ya vendió, las ventas hechas tienen que seguir estando.
     *
     * Los totales son los mismos que muestra el panel de un evento —pagadas
     * suman, reservadas vencidas no— para que el listado y el detalle no se
     * contradigan.
     *
     * @param array $filtros texto (nombre del evento), desde y hasta (fechas ISO)
     */
    /**
     * Estados del filtro de la lista de eventos con entradas.
     *
     * 'eliminados' son los eventos borrados que vendieron: el evento ya no
     * existe, pero sus compras sí (ver migration_clientes.sql). 'todos' los
     * incluye: si no, la suma de lo vendido de una página tendría agujeros.
     * Próximos y pasados son sólo eventos vivos.
     */
    const ESTADOS_EVENTOS = ['vigentes', 'vencidos', 'eliminados', 'todos'];
    const ESTADO_POR_DEFECTO = 'vigentes';

    public static function eventosConEntradas($db, $pageId, array $filtros = [])
    {
        list($sql, $params, $orden) = self::consultaDeEventos($pageId, $filtros);

        $limite = isset($filtros['limite']) ? (int) $filtros['limite'] : self::EVENTOS_POR_PAGINA;
        $limite = max(1, min(self::MAX_EVENTOS_POR_PAGINA, $limite));
        $offset = isset($filtros['offset']) ? max(0, (int) $filtros['offset']) : 0;

        $stmt = $db->prepare($sql . '
            ORDER BY ' . $orden . '
            LIMIT ' . $limite . ' OFFSET ' . $offset . '
        ');
        $stmt->execute($params);

        $eventos = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($eventos as $i => $evento) {
            $eliminado = !empty($evento['eliminado']);

            // Un evento borrado no tiene id de link: se lo nombra por su
            // registro. Uno vivo, como siempre.
            $eventos[$i]['id'] = $eliminado || !isset($evento['id']) ? null : (int) $evento['id'];
            $eventos[$i]['record_id'] = $eliminado ? (int) $evento['record_id'] : null;
            $eventos[$i]['eliminado'] = $eliminado;
            $eventos[$i]['activo'] = !empty($evento['activo']);
            $eventos[$i]['capacidad'] = (int) $evento['capacidad'];
            $eventos[$i]['ordenes'] = (int) $evento['ordenes'];
            $eventos[$i]['vendidas'] = (int) $evento['vendidas'];
            $eventos[$i]['reservadas'] = (int) $evento['reservadas'];
            $eventos[$i]['recaudado'] = round((float) $evento['recaudado'], 2);
            $eventos[$i]['invitados'] = isset($evento['invitados']) ? (int) $evento['invitados'] : 0;
        }

        return $eventos;
    }

    /**
     * Cuántos eventos cumplen los mismos filtros que eventosConEntradas, sin
     * paginar: para decir "50 de 312" y saber si hay más.
     */
    public static function contarEventosConEntradas($db, $pageId, array $filtros = [])
    {
        list($sql, $params) = self::consultaDeEventos($pageId, $filtros);

        $stmt = $db->prepare('SELECT COUNT(*) AS total FROM (' . $sql . ') contados');
        $stmt->execute($params);

        return (int) $stmt->fetchColumn();
    }

    /**
     * La consulta del listado según el estado, sin ORDER BY ni LIMIT.
     *
     * Próximos y pasados leen sólo los eventos vivos; eliminados, sólo los
     * registros de los borrados; todos, las dos cosas juntas, ordenadas y
     * paginadas como una sola lista.
     *
     * @return array [sql, params, orden]
     */
    private static function consultaDeEventos($pageId, array $filtros)
    {
        $estado = isset($filtros['estado']) && in_array($filtros['estado'], self::ESTADOS_EVENTOS, true)
            ? $filtros['estado']
            : self::ESTADO_POR_DEFECTO;

        if ($estado === 'eliminados') {
            list($sql, $params) = self::eventosEliminados($pageId, $filtros);

            return [$sql, $params, 'r.event_date DESC, r.event_time DESC, r.id DESC'];
        }

        list($vivos, $paramsVivos) = self::eventosVivos($pageId, $filtros, $estado);

        if ($estado !== 'todos') {
            // Lo que viene se lee del más cercano al más lejano: el show de
            // esta semana tiene que estar en la primera tanda. Lo que ya pasó,
            // del más reciente al más viejo. Los sin fecha van al final de los
            // próximos, donde no tapan a los que sí tienen.
            $orden = $estado === 'vigentes'
                ? 'l.event_date IS NULL, l.event_date ASC, l.event_time ASC, l.id ASC'
                : 'l.event_date DESC, l.event_time DESC, l.id DESC';

            return [$vivos, $paramsVivos, $orden];
        }

        list($eliminados, $paramsEliminados) = self::eventosEliminados($pageId, $filtros);

        // Del más reciente al más viejo, vivos y borrados mezclados por fecha.
        // A igual fecha, el vivo primero.
        return [
            'SELECT * FROM (' . $vivos . ' UNION ALL ' . $eliminados . ') e',
            array_merge($paramsVivos, $paramsEliminados),
            'e.event_date DESC, e.event_time DESC, e.eliminado ASC, COALESCE(e.id, e.record_id) DESC',
        ];
    }

    /**
     * Cuánto vendió cada evento. Los mismos totales que el panel de un
     * evento: pagadas suman, reservadas vencidas no.
     */
    private static function sumasDeVentas()
    {
        return '
                       COUNT(*) AS ordenes,
                       SUM(CASE WHEN o.estado = \'pagada\' AND o.origen = \'venta\' THEN o.cantidad END) AS vendidas,
                       SUM(CASE WHEN o.estado = \'reservada\'
                            AND (o.reserva_vence_en IS NULL OR o.reserva_vence_en > NOW())
                            THEN o.cantidad END) AS reservadas,
                       -- Una devuelta entera queda cancelada pero se cobró: cuenta,
                       -- como en el panel de ventas.
                       SUM(CASE WHEN (o.estado = \'pagada\' OR (o.estado = \'cancelada\' AND o.devuelto > 0))
                                 AND o.origen = \'venta\' THEN o.total END) AS recaudado,
                       SUM(CASE WHEN o.estado = \'pagada\' AND o.origen = \'invitacion\' THEN o.cantidad END) AS invitados';
    }

    /** Las columnas de los totales, iguales en las dos ramas del listado. */
    const COLUMNAS_DE_TOTALES = '
                   COALESCE(v.ordenes, 0)    AS ordenes,
                   COALESCE(v.vendidas, 0)   AS vendidas,
                   COALESCE(v.reservadas, 0) AS reservadas,
                   COALESCE(v.recaudado, 0)  AS recaudado,
                   COALESCE(v.invitados, 0)  AS invitados';

    /**
     * Los eventos vivos de la página con su configuración de entradas y el
     * resumen de sus ventas.
     *
     * Las ventas se resumen aparte y se pegan por link_id. Agrupar en la
     * consulta de afuera obligaría a listar cada columna del evento en el
     * GROUP BY o a depender de que el servidor no tenga ONLY_FULL_GROUP_BY,
     * que es una condición del entorno y no algo que podamos garantizar.
     *
     * El resumen se calcula sólo sobre las órdenes de los eventos de esta
     * página (usa idx_evento_estado): agrupar ticket_orders entero cada vez
     * que alguien pide una tanda sería recorrer las ventas de todo el sitio.
     *
     * @return array [sql, params]
     */
    private static function eventosVivos($pageId, array $filtros, $estado)
    {
        $sql = '
            SELECT l.id, NULL AS record_id, 0 AS eliminado,
                   l.text, l.event_date, l.event_time, l.event_address,
                   et.activo, et.capacidad, et.precio, et.moneda,' . self::COLUMNAS_DE_TOTALES . '
            FROM links l
            JOIN link_groups lg ON l.group_id = lg.id
            LEFT JOIN event_ticketing et ON et.link_id = l.id
            LEFT JOIN (
                SELECT o.link_id,' . self::sumasDeVentas() . '
                FROM ticket_orders o
                JOIN links lo ON lo.id = o.link_id
                JOIN link_groups lgo ON lgo.id = lo.group_id
                WHERE lgo.page_id = ?
                GROUP BY o.link_id
            ) v ON v.link_id = l.id';

        // Aparece si tiene entradas configuradas o si alguna vez tuvo una
        // compra: apagar las entradas de un show vendido no puede esconder lo
        // ya vendido.
        $where = [
            'lg.page_id = ?',
            "lg.type = 'eventos'",
            '(et.id IS NOT NULL OR v.link_id IS NOT NULL)',
        ];
        // El primero es el de la subconsulta de ventas, que va antes en el SQL.
        $params = [(int) $pageId, (int) $pageId];

        self::filtrosComunes($filtros, 'l.text', 'l.event_date', $where, $params);

        // Vencido o no, según la fecha de Argentina (ver Fechas). Por defecto
        // se muestran los que todavía no pasaron: la lista se usa para mirar
        // cómo va la venta de lo que viene.
        //
        // Un evento sin fecha no está vencido: no hay contra qué compararlo, y
        // esconderlo lo dejaría fuera de las dos listas.
        if ($estado === 'vigentes') {
            $where[] = '(l.event_date IS NULL OR l.event_date >= ?)';
            $params[] = Fechas::hoy();
        } elseif ($estado === 'vencidos') {
            $where[] = 'l.event_date < ?';
            $params[] = Fechas::hoy();
        }

        return [$sql . ' WHERE ' . implode(' AND ', $where), $params];
    }

    /**
     * Los eventos borrados que vendieron, para una página.
     *
     * El evento ya no existe: título y fecha salen de su registro, y qué
     * páginas lo ven sale de event_record_pages —la organizadora y las
     * colaboradoras de cuando se borró—, el mismo criterio que Clientes.
     *
     * Sólo los que tuvieron alguna compra: un evento borrado sin compras no
     * tiene nada que mostrar, y su configuración de entradas se fue con él.
     *
     * @return array [sql, params]
     */
    private static function eventosEliminados($pageId, array $filtros)
    {
        $sql = '
            SELECT NULL AS id, r.id AS record_id, 1 AS eliminado,
                   r.titulo AS text, r.event_date, r.event_time, r.event_address,
                   0 AS activo, 0 AS capacidad, NULL AS precio, NULL AS moneda,' . self::COLUMNAS_DE_TOTALES . '
            FROM event_records r
            JOIN event_record_pages rp ON rp.record_id = r.id AND rp.page_id = ?
            JOIN (
                SELECT o.record_id,' . self::sumasDeVentas() . '
                FROM ticket_orders o
                JOIN event_records ro ON ro.id = o.record_id AND ro.link_id IS NULL
                JOIN event_record_pages rpo ON rpo.record_id = ro.id AND rpo.page_id = ?
                GROUP BY o.record_id
            ) v ON v.record_id = r.id';

        $where = ['r.link_id IS NULL'];
        $params = [(int) $pageId, (int) $pageId];

        self::filtrosComunes($filtros, 'r.titulo', 'r.event_date', $where, $params);

        return [$sql . ' WHERE ' . implode(' AND ', $where), $params];
    }

    /**
     * Texto, fechas y "sólo con ventas": iguales para vivos y borrados.
     *
     * @param string $titulo y $fecha columnas fijas del código, nunca entrada del usuario
     */
    private static function filtrosComunes(array $filtros, $titulo, $fecha, array &$where, array &$params)
    {
        $texto = isset($filtros['texto']) ? trim((string) $filtros['texto']) : '';

        if ($texto !== '') {
            $where[] = "$titulo LIKE ?";
            // Escapamos los comodines: quien busca "100%" busca eso y no
            // cualquier cosa que empiece con 100.
            $params[] = '%' . addcslashes($texto, '%_\\') . '%';
        }

        foreach (['desde' => '>=', 'hasta' => '<='] as $clave => $comparador) {
            $valor = isset($filtros[$clave]) ? trim((string) $filtros[$clave]) : '';

            if (self::esFechaIso($valor)) {
                $where[] = "$fecha $comparador ?";
                $params[] = $valor;
            }
        }

        // Sólo los que vendieron algo: una entrada pagada o plata cobrada
        // (una compra devuelta entera ya no tiene entradas, pero se cobró y
        // hay que poder llegar a su devolución).
        if (!empty($filtros['con_ventas'])) {
            $where[] = '(COALESCE(v.vendidas, 0) > 0 OR COALESCE(v.recaudado, 0) > 0)';
        }
    }

    /** Tope de planos para copiar: los de los shows más recientes alcanzan. */
    const LIMITE_PLANOS = 50;

    /**
     * Planos de los otros eventos de una página, para copiar uno.
     *
     * Un lugar arma su plano una vez y lo usa en cada show: volver a dibujarlo
     * fila por fila en cada evento es tedioso y termina en planos que no
     * coinciden entre sí. Se copia sólo la forma, nunca lo vendido.
     *
     * Van primero los más recientes, que son los que más probablemente
     * tengan el plano vigente del lugar.
     *
     * @return array<array{id: int, text: string, event_date: string|null, lugares: int, plano: array}>
     */
    public static function planosDeLaPagina($db, $pageId, $exceptoLinkId = 0)
    {
        $stmt = $db->prepare('
            SELECT l.id, l.text, l.event_date, et.plano
            FROM links l
            JOIN link_groups lg ON l.group_id = lg.id
            JOIN event_ticketing et ON et.link_id = l.id
            WHERE lg.page_id = ?
              AND l.id <> ?
              AND et.plano IS NOT NULL
            ORDER BY l.event_date DESC, l.id DESC
            LIMIT ' . self::LIMITE_PLANOS . '
        ');
        $stmt->execute([(int) $pageId, (int) $exceptoLinkId]);

        $planos = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $plano = json_decode((string) $fila['plano'], true);

            // Un plano que no se puede leer no se ofrece: copiarlo daría un
            // plano roto que recién falla al guardar.
            if (!is_array($plano) || !Plano::normalizar($plano)['ok']) {
                continue;
            }

            $planos[] = [
                'id'         => (int) $fila['id'],
                'text'       => $fila['text'],
                'event_date' => $fila['event_date'],
                'lugares'    => count(Plano::lugares($plano)),
                'plano'      => $plano,
            ];
        }

        return $planos;
    }

    /** Una fecha del filtro sirve sólo si es una fecha. */
    private static function esFechaIso($fecha)
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $fecha);
    }

    // ------------------------------------------------------------ internos

    /** La fila de event_ticketing con el plano y los tipos ya decodificados. */
    public static function decodificada(array $config)
    {
        $plano = isset($config['plano']) && $config['plano'] !== '' ? json_decode($config['plano'], true) : null;
        $config['plano'] = is_array($plano) ? $plano : null;
        $config['tipos'] = TiposDeEntrada::decodificar(isset($config['tipos']) ? $config['tipos'] : null);
        $config['cargos_al_comprador'] = !empty($config['cargos_al_comprador']);

        return $config;
    }

    /**
     * Suma al primer tipo lo que se vendió antes de que el evento tuviera
     * tipos. Al pasar a varios precios, el que había queda primero como
     * "General": esas compras son de ese precio. Sin esto el desglose no
     * cerraba con el total: dos entradas vendidas a precio único no
     * aparecían en ningún tipo.
     */
    private static function conLoVendidoSinTipo($db, $linkId, array $porTipo, array $sinTipo)
    {
        if ($sinTipo['personas'] === 0) {
            return $porTipo;
        }

        $config = self::configDelEvento($db, $linkId);

        if ($config === null || $config['tipos'] === null) {
            return $porTipo;
        }

        $primero = $config['tipos'][0];
        $id = (string) $primero['id'];

        if (!isset($porTipo[$id])) {
            $porTipo[$id] = [
                'tipo' => $id, 'nombre' => $primero['nombre'], 'personas_por_unidad' => TiposDeEntrada::personas($primero),
                'vendidas' => 0, 'personas' => 0, 'recaudado' => 0.0,
            ];
        }

        $porTipo[$id]['vendidas'] += $sinTipo['personas'];
        $porTipo[$id]['personas'] += $sinTipo['personas'];
        $porTipo[$id]['recaudado'] = round($porTipo[$id]['recaudado'] + $sinTipo['recaudado'], 2);

        return $porTipo;
    }

    /**
     * Cuánto de lo cobrado le toca a cada renglón de una compra.
     *
     * En una compra sin modificar es el subtotal de cada renglón, que suma el
     * total. Una compra modificada no se vuelve a cobrar: el total sigue
     * siendo lo que se pagó y los renglones ya no suman eso. Ahí el total se
     * reparte en proporción a lo que valdría cada renglón, para que el
     * desglose por tipo siga cerrando con lo recaudado. Lo que sobra del
     * redondeo va al último.
     *
     * @return float[] por índice de renglón
     */
    public static function cobradoPorItem(array $items, $total)
    {
        $subtotales = array_map([TiposDeEntrada::class, 'subtotal'], $items);
        $suma = round(array_sum($subtotales), 2);
        $total = round((float) $total, 2);

        if ($items === [] || abs($suma - $total) < 0.005) {
            return $subtotales;
        }

        $cobrado = [];

        foreach ($subtotales as $i => $subtotal) {
            // Si todo lo que quedó es sin cargo, lo cobrado va al primero.
            $cobrado[$i] = $suma > 0 ? round($total * $subtotal / $suma, 2) : ($i === 0 ? $total : 0.0);
        }

        $ultimo = count($cobrado) - 1;
        $cobrado[$ultimo] = round($cobrado[$ultimo] + $total - array_sum($cobrado), 2);

        return $cobrado;
    }

    /** Un renglón de ticket_order_items, con sus tipos. */
    private static function item(array $fila)
    {
        return [
            'tipo'     => (string) $fila['tipo'],
            'nombre'   => (string) $fila['nombre'],
            'precio'   => (float) $fila['precio_unitario'],
            'personas' => isset($fila['personas']) ? (int) $fila['personas'] : 1,
            'cantidad' => (int) $fila['cantidad'],
        ];
    }

    /** Los tipos como los ve el público: cuántas quedan de cada uno. */
    private static function tiposConDisponibles(array $tipos, array $ocupadasPorTipo, $disponibles)
    {
        return array_map(function ($tipo) use ($ocupadasPorTipo, $disponibles) {
            $quedan = $disponibles;
            $personas = TiposDeEntrada::personas($tipo);

            // El cupo va en promos y lo que se elige son personas.
            if ($tipo['cupo'] !== null) {
                $tomadas = isset($ocupadasPorTipo[$tipo['id']]) ? $ocupadasPorTipo[$tipo['id']] : 0;
                $quedan = min($quedan, max(0, (int) $tipo['cupo'] - $tomadas) * $personas);
            }

            return [
                'id'          => (string) $tipo['id'],
                'nombre'      => $tipo['nombre'],
                'precio'      => (float) $tipo['precio'],
                'personas'    => $personas,
                'disponibles' => $quedan,
                'agotado'     => $quedan < 1,
            ];
        }, $tipos);
    }

    /**
     * Lo que pidió el comprador, limpio: id de tipo => cantidad, sin ceros.
     *
     * @return array<string, int>|null null si no tiene la forma esperada.
     */
    public static function pedidoPorTipo($crudo)
    {
        if (!is_array($crudo)) {
            return null;
        }

        $pedido = [];

        foreach ($crudo as $id => $cantidad) {
            if (!preg_match(TiposDeEntrada::PATRON_ID, (string) $id) || !is_numeric($cantidad) || (int) $cantidad < 0) {
                return null;
            }

            if ((int) $cantidad > 0) {
                $pedido[(string) $id] = (int) $cantidad;
            }
        }

        return $pedido;
    }

    /**
     * Los renglones de la compra en un evento con tipos, o por qué no se puede.
     *
     * Con plano, el tipo de cada lugar lo dice su zona y lo que haya mandado
     * el comprador no se mira: elegir "Jubilados" para una butaca de la
     * platea VIP sería pagar menos por el mismo lugar.
     *
     * Sin plano y sin decir de qué tipo —una pantalla vieja, que sólo manda la
     * cantidad— se acepta sólo si hay un tipo: con varios no hay forma de saber
     * cuál quería.
     *
     * @return array|string
     */
    public static function itemsDelPedido($db, $linkId, array $config, $lugares, $pedidoPorTipo, $cantidad)
    {
        $tipos = $config['tipos'];
        $porId = TiposDeEntrada::porId($tipos);

        if ($config['plano'] !== null) {
            $tipoDe = TiposDeEntrada::tiposPorLugar($config['plano'], $tipos);
            $pedido = [];

            foreach ($lugares as $lugar) {
                $pedido[$tipoDe[$lugar]] = (isset($pedido[$tipoDe[$lugar]]) ? $pedido[$tipoDe[$lugar]] : 0) + 1;
            }
        } elseif ($pedidoPorTipo === null) {
            if (count($tipos) > 1) {
                return 'Elegí qué entradas querés';
            }

            $pedido = [(string) $tipos[0]['id'] => $cantidad];
        } else {
            $pedido = $pedidoPorTipo;

            foreach (array_keys($pedido) as $id) {
                if (!isset($porId[$id])) {
                    return 'Uno de los tipos de entrada ya no existe. Volvé a cargar la página.';
                }
            }
        }

        $ocupadas = self::ocupadasPorTipo($db, $linkId);
        $items = [];

        // En el orden en que los cargó quien vende, que es como se leen en el
        // mail y en las ventas.
        foreach ($tipos as $tipo) {
            $id = (string) $tipo['id'];

            if (!isset($pedido[$id])) {
                continue;
            }

            $personas = TiposDeEntrada::personas($tipo);

            // El cupo va en promos: tres personas en una 2x1 toman dos.
            if ($tipo['cupo'] !== null) {
                $quedan = (int) $tipo['cupo'] - (isset($ocupadas[$id]) ? $ocupadas[$id] : 0);

                if (TiposDeEntrada::unidades($pedido[$id], $personas) > $quedan) {
                    if ($quedan < 1) {
                        return "Se agotaron las entradas \"{$tipo['nombre']}\"";
                    }

                    return $personas === 1
                        ? "Sólo quedan $quedan entradas \"{$tipo['nombre']}\""
                        : 'Sólo quedan ' . ($quedan * $personas) . " lugares en \"{$tipo['nombre']}\"";
                }
            }

            $items[] = [
                'tipo'     => $id,
                'nombre'   => $tipo['nombre'],
                'precio'   => round((float) $tipo['precio'], 2),
                'personas' => $personas,
                'cantidad' => $pedido[$id],
            ];
        }

        return $items;
    }

    /**
     * Por qué el plano nuevo no puede reemplazar al anterior, o null.
     *
     * Un lugar vendido no puede desaparecer del plano: la persona llega con
     * "Fila C, butaca 4" y esa butaca tiene que existir. Y un evento que ya
     * vendió entradas sin lugar no puede pasar a un plano, porque esa gente
     * no tiene dónde sentarse.
     */
    private static function problemaConLoVendido($db, $linkId, array $plano, $ocupadas)
    {
        $tomados = self::lugaresOcupados($db, $linkId);
        $sinLugar = $ocupadas - count($tomados);

        if ($sinLugar > 0) {
            return "Ya hay $sinLugar entradas vendidas sin lugar asignado: el evento no puede pasar a un plano";
        }

        $perdidos = array_values(array_diff($tomados, Plano::lugares($plano)));

        if ($perdidos !== []) {
            return 'Estos lugares ya están vendidos o reservados y no se pueden sacar del plano: '
                . Plano::resumir(array_slice($perdidos, 0, 10));
        }

        return null;
    }

    /**
     * Por qué no se pueden tomar estos lugares, o null.
     *
     * @return array{error: string, ocupados?: string[]}|null
     */
    public static function problemaConLosLugares($db, $linkId, $plano, $lugares)
    {
        if ($plano === null) {
            return $lugares === null || $lugares === []
                ? null
                : ['error' => 'Este evento no tiene lugares numerados'];
        }

        if ($lugares === null || $lugares === []) {
            return ['error' => 'Elegí tus lugares en el plano'];
        }

        $inexistentes = array_diff($lugares, Plano::lugares($plano));

        if ($inexistentes !== []) {
            return ['error' => 'Ese lugar no existe en el plano. Volvé a cargar la página.'];
        }

        $ocupados = self::lugaresOcupados($db, $linkId);
        $tomados = array_values(array_intersect($lugares, $ocupados));

        if ($tomados !== []) {
            // Se devuelven los ocupados para que el plano del comprador se
            // actualice sin recargar: si no, vuelve a elegir sobre una foto vieja.
            return [
                'error' => (count($tomados) === 1 ? 'Alguien acaba de tomar ' : 'Alguien acaba de tomar estos lugares: ')
                    . Plano::resumir($tomados) . '. Elegí otro.',
                'ocupados' => $ocupados,
            ];
        }

        return null;
    }

    /** @return array<int, string[]> Lugares de cada orden del evento, por id de orden. */
    private static function lugaresPorOrden($db, $linkId)
    {
        $stmt = $db->prepare('SELECT order_id, lugar FROM ticket_order_lugares WHERE link_id = ? ORDER BY id');
        $stmt->execute([(int) $linkId]);

        $porOrden = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $porOrden[(int) $fila['order_id']][] = (string) $fila['lugar'];
        }

        return $porOrden;
    }

    /**
     * Los lugares de las órdenes de un registro. Se buscan por la orden: al
     * borrarse el evento, el link_id de cada lugar pasó a null.
     *
     * @return array<int, string[]>
     */
    private static function lugaresPorOrdenDelRegistro($db, $recordId)
    {
        $stmt = $db->prepare('
            SELECT tol.order_id, tol.lugar
            FROM ticket_order_lugares tol
            INNER JOIN ticket_orders o ON o.id = tol.order_id
            WHERE o.record_id = ?
            ORDER BY tol.id
        ');
        $stmt->execute([(int) $recordId]);

        $porOrden = [];

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $fila) {
            $porOrden[(int) $fila['order_id']][] = (string) $fila['lugar'];
        }

        return $porOrden;
    }

    /** @return string[] Lugares que figuran en más de una orden pagada. */
    private static function lugaresVendidosDosVeces(array $ordenes, array $lugaresPorOrden)
    {
        $veces = [];

        foreach ($ordenes as $orden) {
            if ($orden['estado'] !== 'pagada' || !isset($lugaresPorOrden[$orden['id']])) {
                continue;
            }

            foreach ($lugaresPorOrden[$orden['id']] as $lugar) {
                $veces[$lugar] = isset($veces[$lugar]) ? $veces[$lugar] + 1 : 1;
            }
        }

        return array_keys(array_filter($veces, function ($n) { return $n > 1; }));
    }

    /**
     * Qué tiene de malo lo que cargó el comprador, o null si está bien.
     *
     * Pública porque los productos digitales piden lo mismo: nombre, email y
     * teléfono opcional (con cantidad 1, que es lo que vale una compra suya).
     */
    public static function validarComprador(array $datos)
    {
        $nombre = isset($datos['nombre']) ? trim($datos['nombre']) : '';
        $email = isset($datos['email']) ? trim($datos['email']) : '';
        $telefono = isset($datos['telefono']) ? trim($datos['telefono']) : '';
        $cantidad = isset($datos['cantidad']) ? (int) $datos['cantidad'] : 0;

        if ($nombre === '') {
            return 'Falta el nombre y apellido';
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return 'El email no es válido';
        }

        // El teléfono es opcional: la entrada llega por mail y ahí termina el
        // circuito, así que exigirlo sólo espantaba compras. Pero si lo dejan,
        // tiene que servir para llamar. Sólo se exige que haya dígitos
        // suficientes: los formatos varían demasiado como para rechazar por
        // forma.
        if ($telefono !== '' && strlen(preg_replace('/\D/', '', $telefono)) < 6) {
            return 'El teléfono no es válido';
        }

        if ($cantidad < 1) {
            return 'Hay que pedir al menos una entrada';
        }

        return null;
    }

    /**
     * Código público aleatorio, verificando que no exista.
     *
     * Lo usan también las órdenes de productos: el mismo formato en las dos
     * tablas, y un código no se repite entre ellas —una entrada y un producto
     * nunca comparten código—, así que se verifica contra las dos sea cual
     * sea la tabla. $tabla queda por compatibilidad y se valida contra una
     * lista cerrada.
     */
    public static function codigoLibre($db, $tabla = 'ticket_orders')
    {
        if (!in_array($tabla, ['ticket_orders', 'product_orders'], true)) {
            throw new InvalidArgumentException('Tabla de órdenes desconocida');
        }

        $stmt = $db->prepare('
            SELECT 1 FROM ticket_orders WHERE codigo = ?
            UNION ALL
            SELECT 1 FROM product_orders WHERE codigo = ?
        ');

        for ($intento = 0; $intento < 5; $intento++) {
            $codigo = strtoupper(bin2hex(random_bytes(6)));
            $stmt->execute([$codigo, $codigo]);

            if ($stmt->fetchColumn() === false) {
                return $codigo;
            }
        }

        throw new RuntimeException('No se pudo generar un código de orden');
    }
}
