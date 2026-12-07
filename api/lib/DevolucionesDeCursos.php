<?php

/**
 * Devolver la compra de un curso desde Rezon.ar, y quitar el acceso.
 *
 * Las mismas reglas de plata que Devoluciones (entradas), en chico:
 *
 *  - Se devuelve lo que le llegó al creador: el neto que informa Mercado Pago
 *    menos lo ya devuelto. Lo que se quedaron Mercado Pago y Rezon.ar no. Con
 *    cargos al comprador, eso es en la práctica el precio del curso.
 *  - Siempre la compra completa: un curso no se devuelve por partes.
 *  - Con el token OAuth del vendedor, como reembolso de Mercado Pago.
 *  - El intento se anota ANTES de llamar a Mercado Pago, con la orden
 *    bloqueada y su clave de idempotencia. Mientras haya uno pendiente o
 *    incierto no se puede pedir otro.
 *  - Quien pide confirma el monto que vio; si cambió, se le muestra el nuevo.
 *  - Si no sabemos cómo terminó (timeout, 5xx), queda 'incierta' y la
 *    conciliación de cursos pagados (resolver()) lo decide con lo que informa
 *    Mercado Pago del pago. Nunca se reintenta solo.
 *  - Detrás de DEVOLUCIONES_HABILITADAS, como las de entradas.
 *
 * Al aprobarse, el acceso al curso se revoca en la misma transacción que
 * marca el intento aprobado.
 */
class DevolucionesDeCursos
{
    /** Una 'pendiente' más vieja que esto es un proceso que se murió en el medio. */
    const MINUTOS_PENDIENTE = Devoluciones::MINUTOS_PENDIENTE;

    /** Una 'incierta' que Mercado Pago no refleja después de esto no se hizo. */
    const MINUTOS_PARA_DESCARTAR = Devoluciones::MINUTOS_PARA_DESCARTAR;

    const MOTIVOS = [
        'apagadas'         => 'Las devoluciones no están habilitadas en la plataforma.',
        'no_es_curso'      => 'Esa compra no es de un curso.',
        'sin_costo'        => 'La compra no tuvo costo: no hay nada para devolver.',
        'no_pagada'        => 'La compra no está pagada: no hay nada para devolver.',
        'sin_pago'         => 'La compra no tiene un pago de Mercado Pago asociado.',
        'vieja'            => 'El pago tiene más de 180 días: Mercado Pago ya no permite devolverlo.',
        'sin_credenciales' => 'La página no tiene una cuenta de Mercado Pago conectada.',
        'consulta_fallida' => 'No pudimos consultar el pago en Mercado Pago. Probá de nuevo en unos minutos.',
        'ya_devuelta'      => 'Mercado Pago dice que este pago ya se devolvió o tiene un contracargo: el acceso quedó revocado.',
        'pago_no_aprobado' => 'Mercado Pago dice que el pago no está aprobado: no se puede devolver.',
        'sin_neto'         => 'Mercado Pago no informó cuánto le llegó a la cuenta por esta compra: no se puede calcular la devolución.',
        'nada'             => 'Ya se devolvió todo lo que llegó a la cuenta por esta compra.',
        'en_curso'         => 'Ya hay una devolución en curso para esta compra. Esperá a que termine.',
    ];

    /**
     * Pide la devolución de una compra de un curso.
     *
     * Sin $confirmacion sólo calcula (lo que la pantalla muestra antes de
     * confirmar) y no anota nada.
     *
     * @param float|null $confirmacion el monto que vio quien la pide
     * @return array{ok: bool, status: int, error?: string, ...}
     */
    public static function devolver($db, $codigo, $confirmacion, $userId, $http = null)
    {
        if (!Devoluciones::habilitadas()) {
            return self::mal(403, 'apagadas');
        }

        $orden = OrdenesDeProductos::orden($db, $codigo);

        if ($orden === null) {
            return ['ok' => false, 'status' => 404, 'error' => 'No encontramos esa compra'];
        }

        $bloqueo = self::bloqueoSinMercadoPago($orden);

        if ($bloqueo !== null) {
            return self::mal(409, $bloqueo);
        }

        $token = Cobros::tokenDe($db, (int) $orden['pagina_id'], $http);

        if ($token === null) {
            return self::mal(409, 'sin_credenciales');
        }

        $mp = new MercadoPago($token, $http);
        $pago = $mp->consultarPago($orden['mp_payment_id']);

        if (!$pago['ok']) {
            return self::mal(502, 'consulta_fallida');
        }

        // Ya devuelta o con contracargo por fuera: se anota y se revoca, que
        // es lo que hubiera hecho el aviso.
        if (isset(OrdenesDeProductos::REVERSOS[$pago['estado']])) {
            OrdenesDeProductos::registrarPagoPosterior($db, $orden['codigo'], $orden['mp_payment_id'], $pago);

            return self::mal(409, 'ya_devuelta');
        }

        if ($pago['estado'] !== 'approved') {
            return self::mal(409, 'pago_no_aprobado');
        }

        if ($pago['neto'] === null) {
            return self::mal(409, 'sin_neto');
        }

        $neto = (float) $pago['neto'];
        $ordenId = (int) $orden['id'];

        $db->beginTransaction();

        try {
            $stmt = $db->prepare('SELECT id, estado, devuelto FROM product_orders WHERE id = ? FOR UPDATE');
            $stmt->execute([$ordenId]);
            $actual = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($actual === false || $actual['estado'] !== 'pagada') {
                $db->rollBack();

                return self::mal(409, 'no_pagada');
            }

            if (self::hayEnCurso($db, $ordenId)) {
                $db->rollBack();

                return self::mal(409, 'en_curso');
            }

            $devuelto = max((float) $actual['devuelto'], self::aprobado($db, $ordenId), (float) $pago['devuelto']);
            $monto = Devoluciones::devolvible($neto, $devuelto);

            if ($monto <= 0) {
                $db->rollBack();

                return self::mal(409, 'nada');
            }

            $calculo = ['monto' => $monto, 'neto' => round($neto, 2), 'devuelto' => round($devuelto, 2)];

            if ($confirmacion === null) {
                $db->rollBack();

                return ['ok' => true, 'status' => 200, 'simulada' => true] + $calculo;
            }

            if (abs((float) $confirmacion - $monto) > 0.005) {
                $db->rollBack();

                return [
                    'ok'     => false,
                    'status' => 409,
                    'error'  => 'El monto a devolver cambió: ahora es ' . CorreoProductos::pesos($monto) . '. Revisalo y confirmá de nuevo.',
                    'monto'  => $monto,
                ];
            }

            $clave = 'rz-dev-curso-' . $ordenId . '-' . bin2hex(random_bytes(12));

            $ins = $db->prepare("
                INSERT INTO product_order_refunds (order_id, user_id, monto, estado, mp_payment_id, idempotency_key)
                VALUES (?, ?, ?, 'pendiente', ?, ?)
            ");
            $ins->execute([$ordenId, $userId === null ? null : (int) $userId, $monto, (string) $orden['mp_payment_id'], $clave]);
            $devolucionId = (int) $db->lastInsertId();

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }

        // Fuera de la transacción: la llamada puede tardar, y el intento ya
        // quedó anotado (bloquea uno nuevo).
        $respuesta = $mp->devolver($orden['mp_payment_id'], $monto, $clave);

        if ($respuesta['resultado'] === 'aprobada') {
            $revocados = self::aprobar($db, $devolucionId, $respuesta['id']);

            return ['ok' => true, 'status' => 200, 'estado' => 'aprobada', 'monto' => $monto, 'accesos_revocados' => $revocados];
        }

        if ($respuesta['resultado'] === 'rechazada') {
            $motivo = Devoluciones::motivoDeMercadoPago($respuesta['status_http'], $respuesta['error_codigo'], $respuesta['error_mensaje']);
            self::rechazar($db, $devolucionId, $motivo, $respuesta['status_http']);

            return ['ok' => false, 'status' => 409, 'estado' => 'rechazada', 'error' => $motivo];
        }

        $upd = $db->prepare("
            UPDATE product_order_refunds
            SET estado = 'incierta', mp_status_http = ?, mp_refund_id = COALESCE(?, mp_refund_id)
            WHERE id = ? AND estado = 'pendiente'
        ");
        $upd->execute([$respuesta['status_http'], $respuesta['id'], $devolucionId]);

        return [
            'ok'      => true,
            'status'  => 202,
            'estado'  => 'incierta',
            'monto'   => $monto,
            'mensaje' => 'Mercado Pago no confirmó la devolución todavía. La estamos verificando: no la pidas de nuevo.',
        ];
    }

    /**
     * Resuelve los intentos sin terminar de una orden con lo que informa
     * Mercado Pago del pago. Lo llama la conciliación de cursos pagados.
     *
     * Si Mercado Pago ya tiene devuelto al menos lo aprobado antes más el
     * intento, el intento se hizo. Si pasó el tiempo de gracia y no, no se
     * hizo. Nunca vuelve a pedir el reembolso.
     *
     * @return array{aprobadas: int, rechazadas: int}
     */
    public static function resolver($db, $ordenId, array $pago)
    {
        $resumen = ['aprobadas' => 0, 'rechazadas' => 0];

        $stmt = $db->prepare("
            SELECT id, monto, estado, created_at,
                   TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS minutos
            FROM product_order_refunds
            WHERE order_id = ? AND estado IN ('pendiente', 'incierta')
            ORDER BY id
        ");
        $stmt->execute([(int) $ordenId]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $intento) {
            $minutos = (int) $intento['minutos'];

            // Una pendiente recién creada es otro pedido que todavía está
            // hablando con Mercado Pago: no se toca.
            if ($intento['estado'] === 'pendiente' && $minutos < self::MINUTOS_PENDIENTE) {
                continue;
            }

            $esperado = self::aprobado($db, $ordenId) + (float) $intento['monto'];

            if ((float) $pago['devuelto'] + 0.005 >= $esperado) {
                self::aprobar($db, (int) $intento['id'], null);
                $resumen['aprobadas']++;
            } elseif ($minutos >= self::MINUTOS_PARA_DESCARTAR) {
                self::rechazar($db, (int) $intento['id'], 'Mercado Pago no registró la devolución.', null);
                $resumen['rechazadas']++;
            }
        }

        return $resumen;
    }

    /** Los intentos de una orden, del más nuevo al más viejo. */
    public static function intentos($db, $ordenId)
    {
        $stmt = $db->prepare('
            SELECT id, monto, estado, mp_refund_id, motivo_rechazo, created_at, resuelta_en
            FROM product_order_refunds WHERE order_id = ? ORDER BY id DESC
        ');
        $stmt->execute([(int) $ordenId]);

        return array_map(function ($f) {
            $f['id'] = (int) $f['id'];
            $f['monto'] = (float) $f['monto'];

            return $f;
        }, $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ------------------------------------------------------------- internos

    /**
     * Marca el intento aprobado, suma lo devuelto a la orden y revoca el
     * acceso, todo junto. Si otro proceso ya lo aprobó, no hace nada.
     *
     * @return int accesos revocados
     */
    private static function aprobar($db, $devolucionId, $refundId)
    {
        $db->beginTransaction();

        try {
            $stmt = $db->prepare('SELECT order_id, monto FROM product_order_refunds WHERE id = ? FOR UPDATE');
            $stmt->execute([(int) $devolucionId]);
            $fila = $stmt->fetch(PDO::FETCH_ASSOC);

            $upd = $db->prepare("
                UPDATE product_order_refunds
                SET estado = 'aprobada', resuelta_en = NOW(), mp_refund_id = COALESCE(?, mp_refund_id)
                WHERE id = ? AND estado IN ('pendiente', 'incierta')
            ");
            $upd->execute([$refundId, (int) $devolucionId]);
            $revocados = 0;

            if ($upd->rowCount() > 0) {
                $db->prepare('UPDATE product_orders SET devuelto = devuelto + ? WHERE id = ?')
                    ->execute([round((float) $fila['monto'], 2), (int) $fila['order_id']]);
                $revocados = AccesosACursos::revocarPorOrden($db, (int) $fila['order_id'], 'devolucion');
            }

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }

        return $revocados;
    }

    private static function rechazar($db, $devolucionId, $motivo, $statusHttp)
    {
        $upd = $db->prepare("
            UPDATE product_order_refunds
            SET estado = 'rechazada', resuelta_en = NOW(), motivo_rechazo = ?, mp_status_http = COALESCE(?, mp_status_http)
            WHERE id = ? AND estado IN ('pendiente', 'incierta')
        ");
        $upd->execute([mb_substr((string) $motivo, 0, 255), $statusHttp, (int) $devolucionId]);
    }

    /** Lo que se sabe sin preguntarle a Mercado Pago. */
    private static function bloqueoSinMercadoPago(array $orden)
    {
        if (!OrdenesDeProductos::esCurso($orden)) {
            return 'no_es_curso';
        }

        if ($orden['estado'] !== 'pagada') {
            return 'no_pagada';
        }

        if ((float) $orden['total'] <= 0) {
            return 'sin_costo';
        }

        if (empty($orden['mp_payment_id'])) {
            return 'sin_pago';
        }

        if (empty($orden['pagada_en']) || strtotime($orden['pagada_en']) < time() - Devoluciones::DIAS_MAXIMOS * 86400) {
            return 'vieja';
        }

        if (empty($orden['pagina_id'])) {
            return 'sin_credenciales';
        }

        return null;
    }

    private static function hayEnCurso($db, $ordenId)
    {
        $stmt = $db->prepare("SELECT 1 FROM product_order_refunds WHERE order_id = ? AND estado IN ('pendiente', 'incierta') LIMIT 1");
        $stmt->execute([(int) $ordenId]);

        return $stmt->fetchColumn() !== false;
    }

    /** Lo ya devuelto por intentos aprobados. */
    private static function aprobado($db, $ordenId)
    {
        $stmt = $db->prepare("SELECT COALESCE(SUM(monto), 0) FROM product_order_refunds WHERE order_id = ? AND estado = 'aprobada'");
        $stmt->execute([(int) $ordenId]);

        return round((float) $stmt->fetchColumn(), 2);
    }

    private static function mal($status, $motivo)
    {
        return ['ok' => false, 'status' => $status, 'error' => self::MOTIVOS[$motivo], 'motivo' => $motivo];
    }
}
