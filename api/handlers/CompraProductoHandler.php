<?php

/**
 * Parte pública de los productos: comprar, recibir el aviso de pago,
 * consultar una orden y descargar. Nada de esto requiere sesión.
 *
 * El cobro es el de las entradas: las mismas credenciales (Cobros), la misma
 * comisión (Comision) y la misma preferencia (MercadoPago). Lo que no se
 * comparte es la orden: vive en product_orders.
 *
 * Un físico (#43) se compra por el mismo camino, con cantidad, opciones,
 * dirección y horarios (PedidosFisicos), y sin nada que descargar.
 *
 * Un curso también (comprarCurso), con tres diferencias: hay que estar
 * logueado (el acceso es de la cuenta, no del email), la comisión es la de
 * cursos (Comision::porcentajeDeCursos) y el creador puede elegir que las
 * comisiones las pague quien compra (CargosAlComprador).
 */
class CompraProductoHandler
{
    const MENSAJE_LINK_INVALIDO = 'Este link de descarga no es válido.';

    const MENSAJE_CURSO_SIN_SESION = 'Para comprar un curso tenés que iniciar sesión en Rezon.ar.';

    const MENSAJE_YA_TENES_EL_CURSO = 'Ya tenés este curso: entrá desde cursos.rezon.ar.';

    /** Los largos de las columnas de product_orders. */
    const LARGOS = ['nombre' => 150, 'email' => 255, 'telefono' => 50];

    // ---------------------------------------------------------------- comprar

    /**
     * Crea la orden. Si el producto es pago devuelve a dónde mandar al
     * comprador, y el token para que la pantalla de vuelta pueda ofrecer la
     * descarga sin ponerlo en ninguna URL.
     *
     * Un producto gratis no pasa por Mercado Pago: queda pagado y el link sale
     * por mail. No se devuelve el token: lo que se pide a cambio es el email, y
     * entregarlo en pantalla haría que cualquier dirección inventada sirviera.
     */
    public static function comprar($db, Request $req, $http = null, $mailer = null)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        $linkId = (int) $req->input('link_id');

        if (!$linkId) {
            return Response::error(400, 'link_id requerido');
        }

        $comprador = [
            'nombre'   => self::texto($req->input('nombre')),
            'email'    => self::texto($req->input('email')),
            'telefono' => self::texto($req->input('telefono')),
        ];

        // Antes que nada: un campo más largo que su columna sería un 500.
        $problema = self::problemaDeLargo($comprador);

        if ($problema !== null) {
            return Response::error(400, $problema);
        }

        $producto = OrdenesDeProductos::productoEnVenta($db, $linkId);

        if ($producto === null) {
            return ProductosDigitales::fueBorrado($db, $linkId)
                ? Response::error(409, ProductosDigitales::MENSAJE_NO_DISPONIBLE)
                : Response::notFound('El producto no existe');
        }

        // Oculto: no acepta pedidos nuevos. Lo ya pedido sigue su curso.
        if (!ProductosDigitales::aceptaPedidos($producto)) {
            return Response::error(409, ProductosDigitales::MENSAJE_NO_DISPONIBLE);
        }

        if (OrdenesDeProductos::esCurso($producto)) {
            return self::comprarCurso($db, $req, $producto, $comprador, $http, $mailer);
        }

        // Lo mismo que se le pide a quien compra una entrada.
        $problema = Entradas::validarComprador($comprador + ['cantidad' => 1]);

        if ($problema !== null) {
            return Response::error(400, $problema);
        }

        $productoId = (int) $producto['producto_id'];
        $pedido = null;

        if (ProductosFisicos::esFisico($producto)) {
            list($pedido, $status, $problema) = self::pedidoFisico($db, $producto, $comprador, $req);

            if ($problema !== null) {
                return Response::error($status, $problema);
            }

            // Precio × cantidad + envío: es lo que se cobra y sobre lo que se
            // calcula la comisión, porque Mercado Pago hace el split sobre el
            // total de la preferencia.
            $total = PedidosFisicos::total($pedido['precio_unitario'], $pedido['cantidad'], $pedido['costo_envio']);
        } else {
            $total = round((float) $producto['precio'], 2);
        }

        if ($total <= 0) {
            return $pedido === null
                ? self::pedirGratis($db, $productoId, $comprador, $req->ip(), $mailer)
                : self::pedirFisicoGratis($db, $productoId, $comprador, $pedido, $req->ip(), $mailer);
        }

        $tokenMp = Cobros::tokenDelEvento($db, $linkId, $http);

        if ($tokenMp === null) {
            return Response::error(503, 'Este producto no se puede cobrar en este momento. Probá más tarde.');
        }

        $orden = OrdenesDeProductos::crear($db, $productoId, $comprador, $total, $req->ip(), $pedido);

        // La misma regla que en las entradas: la comisión sólo se manda si la
        // página conectó por OAuth, porque con una credencial pegada a mano
        // Mercado Pago la ignora en silencio.
        $comision = Cobros::eventoAdmiteSplit($db, $linkId) ? Comision::sobre($total) : 0.0;

        $preferencia = (new MercadoPago($tokenMp, $http))->crearPreferencia([
            'titulo'     => $producto['text'],
            'cantidad'   => 1,
            'precio'     => $total,
            'items'      => $pedido === null ? null : self::itemsDelPedido($pedido),
            'moneda'     => 'ARS',
            'referencia' => $orden['codigo'],
            'urlRetorno' => self::urlDeRetorno($orden['codigo']),
            'urlAviso'   => self::urlDeAviso($orden['codigo']),
            'comision'   => $comision,
            'comprador'  => [
                'nombre'   => $comprador['nombre'],
                'email'    => $comprador['email'],
                'telefono' => $comprador['telefono'],
            ],
        ]);

        if (!$preferencia['ok']) {
            OrdenesDeProductos::cancelar($db, $orden['codigo']);

            return Response::error(502, 'No se pudo iniciar el pago: ' . $preferencia['error']);
        }

        OrdenesDeProductos::guardarPreferencia($db, $orden['id'], $preferencia['id']);
        OrdenesDeProductos::guardarComision($db, $orden['id'], $comision, $comision > 0 ? Comision::porcentaje() : 0);

        $respuesta = [
            'success' => true,
            'codigo'  => $orden['codigo'],
            'estado'  => 'pendiente',
            'url'     => $preferencia['url'],
            'total'   => $total,
        ];

        // Un físico no tiene nada que descargar: su token no sale nunca.
        if ($pedido === null) {
            $respuesta['token'] = $orden['token'];
        }

        return Response::created($respuesta);
    }

    /**
     * La compra de un curso.
     *
     * Hace falta la sesión de rezon.ar (el JWT, no el token de cursos): el
     * acceso se le da a esa cuenta, y el email del mail sale de la cuenta, no
     * del formulario. Quien ya tiene el curso vigente no lo vuelve a pagar.
     *
     * El precio del producto es lo que recibe el creador si eligió que las
     * comisiones las pague quien compra (cargos_al_comprador): ahí el total
     * es precio + Mercado Pago + Rezon.ar, con la cuenta de entradas
     * (CargosAlComprador) y el porcentaje de cursos. Si no, se cobra el
     * precio y la comisión de cursos sale de ahí.
     *
     * Un curso gratis no pasa por Mercado Pago: la orden nace pagada y el
     * acceso se da en la misma transacción.
     */
    private static function comprarCurso($db, Request $req, array $producto, array $comprador, $http, $mailer)
    {
        $userId = $req->userId();

        if ($userId === null) {
            return Response::error(401, self::MENSAJE_CURSO_SIN_SESION);
        }

        $stmt = $db->prepare('SELECT id, email, name FROM users WHERE id = ?');
        $stmt->execute([(int) $userId]);
        $cuenta = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($cuenta === false) {
            return Response::error(401, self::MENSAJE_CURSO_SIN_SESION);
        }

        $curso = Cursos::delProducto($db, (int) $producto['producto_id']);

        if ($curso === null || $curso['estado'] !== 'publicado') {
            return Response::error(409, ProductosDigitales::MENSAJE_NO_DISPONIBLE);
        }

        if (AccesosACursos::vigente($db, (int) $userId, (int) $curso['id']) !== null) {
            return Response::error(409, self::MENSAJE_YA_TENES_EL_CURSO);
        }

        $nombre = trim($comprador['nombre']) !== '' ? $comprador['nombre'] : (string) $cuenta['name'];
        $comprador = [
            'nombre'   => mb_substr(trim($nombre), 0, self::LARGOS['nombre']),
            'email'    => (string) $cuenta['email'],
            'telefono' => $comprador['telefono'],
        ];

        $problema = Entradas::validarComprador($comprador + ['cantidad' => 1]);

        if ($problema !== null) {
            return Response::error(400, $problema);
        }

        $linkId = (int) $producto['id'];
        $productoId = (int) $producto['producto_id'];
        $precio = round((float) $producto['precio'], 2);
        $extra = ['user_id' => (int) $userId];

        if ($precio <= 0) {
            return self::pedirCursoGratis($db, $productoId, $comprador, $extra, $req->ip(), $curso, $mailer);
        }

        $tokenMp = Cobros::tokenDelEvento($db, $linkId, $http);

        if ($tokenMp === null) {
            return Response::error(503, 'Este curso no se puede cobrar en este momento. Probá más tarde.');
        }

        // La comisión sólo se manda si la página conectó por OAuth (como en
        // entradas y productos). Si la paga quien compra, es exactamente lo
        // que se le sumó (y ya vale 0 sin split).
        $admiteSplit = Cobros::eventoAdmiteSplit($db, $linkId);
        $porcentaje = Comision::porcentajeDeCursos();
        $tasas = empty($curso['cargos_al_comprador']) ? null : CargosAlComprador::tasasDeCurso($admiteSplit);
        $cargos = $tasas === null ? null : CargosAlComprador::calcular($precio, $tasas);

        if ($cargos !== null) {
            $total = $cargos['total'];
            $comision = $cargos['plataforma'];
            $extra['cargo_mercadopago'] = $cargos['mercadopago'];
            $extra['cargo_plataforma'] = $cargos['plataforma'];
        } else {
            $total = $precio;
            $comision = $admiteSplit ? Comision::sobre($precio, $porcentaje) : 0.0;
        }

        $items = [['titulo' => $producto['text'], 'cantidad' => 1, 'precio' => $precio]];

        if ($cargos !== null && $cargos['mercadopago'] > 0) {
            $items[] = ['titulo' => CheckoutHandler::CARGO_MERCADOPAGO, 'cantidad' => 1, 'precio' => $cargos['mercadopago']];
        }

        if ($cargos !== null && $cargos['plataforma'] > 0) {
            $items[] = ['titulo' => CheckoutHandler::CARGO_PLATAFORMA, 'cantidad' => 1, 'precio' => $cargos['plataforma']];
        }

        // Lo que ve quien compra en Mercado Pago tiene que ser al centavo lo
        // que se va a comparar con el pago al acreditarlo.
        $suma = 0;

        foreach ($items as $item) {
            $suma += (int) round((float) $item['precio'] * 100);
        }

        if ($suma !== (int) round($total * 100)) {
            return Response::serverError('No se pudo armar el cobro');
        }

        $orden = OrdenesDeProductos::crear($db, $productoId, $comprador, $total, $req->ip(), null, $extra);

        $preferencia = (new MercadoPago($tokenMp, $http))->crearPreferencia([
            'titulo'     => $producto['text'],
            'cantidad'   => 1,
            'precio'     => $total,
            'items'      => $items,
            'moneda'     => 'ARS',
            'referencia' => $orden['codigo'],
            'urlRetorno' => self::urlDeRetorno($orden['codigo']),
            'urlAviso'   => self::urlDeAviso($orden['codigo']),
            'comision'   => $comision,
            'comprador'  => $comprador,
        ]);

        if (!$preferencia['ok']) {
            OrdenesDeProductos::cancelar($db, $orden['codigo']);

            return Response::error(502, 'No se pudo iniciar el pago: ' . $preferencia['error']);
        }

        OrdenesDeProductos::guardarPreferencia($db, $orden['id'], $preferencia['id']);
        OrdenesDeProductos::guardarComision($db, $orden['id'], $comision, $comision > 0 ? $porcentaje : 0);

        // Sin token: un curso no se descarga, se entra con la cuenta.
        return Response::created([
            'success'  => true,
            'codigo'   => $orden['codigo'],
            'estado'   => 'pendiente',
            'url'      => $preferencia['url'],
            'total'    => $total,
            'desglose' => $cargos === null ? null : [
                'precio'      => $cargos['precio'],
                'mercadopago' => $cargos['mercadopago'],
                'plataforma'  => $cargos['plataforma'],
            ],
        ]);
    }

    /**
     * Un curso gratis: la orden nace pagada y el acceso se da en la misma
     * transacción. Cuenta para el límite de pedidos gratis por hora.
     */
    private static function pedirCursoGratis($db, $productoId, array $comprador, array $extra, $ip, array $curso, $mailer)
    {
        if (OrdenesDeProductos::superaLimiteGratis($db, $comprador['email'], $ip)) {
            return Response::error(429, OrdenesDeProductos::MENSAJE_DEMASIADOS_PEDIDOS);
        }

        $db->beginTransaction();

        try {
            $orden = OrdenesDeProductos::crear($db, $productoId, $comprador, 0, $ip, null, $extra);
            AccesosACursos::otorgarPorOrden($db, $orden['id'], 'gratis');
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }

            throw $e;
        }

        self::mandarLink($db, $orden['codigo'], $mailer);

        return Response::created([
            'success'   => true,
            'codigo'    => $orden['codigo'],
            'estado'    => 'pagada',
            'url'       => null,
            'curso_url' => Cursos::url($curso['slug']),
        ]);
    }


    /**
     * Valida lo propio de la compra de un físico y arma la foto del pedido.
     *
     * Primero lo que está mal en el formulario (400), después lo que no se
     * puede vender (409): agotado, o menos stock que la cantidad pedida. Las
     * cantidades de stock no se dicen: a quien compra le alcanza con saber si
     * hay o no. El stock se descuenta recién al acreditar el pago.
     *
     * @return array [pedido, null, null] o [null, status, mensaje]
     */
    private static function pedidoFisico($db, array $producto, array $comprador, Request $req)
    {
        $problema = PedidosFisicos::problemaDeTelefono($comprador['telefono']);

        if ($problema !== null) {
            return [null, 400, $problema];
        }

        $cantidad = PedidosFisicos::cantidad($req->input('cantidad', 1));

        if ($cantidad === null) {
            return [null, 400, 'La cantidad tiene que ser de 1 a ' . PedidosFisicos::CANTIDAD_MAXIMA];
        }

        $caracteristicas = isset($producto['caracteristicas']) ? $producto['caracteristicas'] : [];
        list($opciones, $problema) = PedidosFisicos::opciones($caracteristicas, $req->input('opciones'));

        if ($problema !== null) {
            return [null, 400, $problema];
        }

        // La forma tiene que ser una de las que habilitó quien vende (#53).
        list($forma, $problema) = PedidosFisicos::forma($producto, $req->input('forma_entrega'));

        if ($problema !== null) {
            return [null, 400, $problema];
        }

        // La dirección y los horarios son del envío: al retirar o coordinar
        // no se piden y, si llegan, no se guardan.
        $envio = null;
        $horarios = null;

        if ($forma === 'envio') {
            list($envio, $problema) = PedidosFisicos::envio($req->input('envio'));

            if ($problema !== null) {
                return [null, 400, $problema];
            }

            list($horarios, $problema) = PedidosFisicos::horarios($req->input('horarios'));

            if ($problema !== null) {
                return [null, 400, $problema];
            }
        }

        if (!empty($producto['agotado'])) {
            return [null, 409, PedidosFisicos::MENSAJE_AGOTADO];
        }

        $stock = PedidosFisicos::stockDisponible($producto, $opciones['ids']);

        if ($stock !== null && $stock < $cantidad) {
            return [null, 409, $stock <= 0 ? 'Esa combinación está agotada. Probá con otra opción.' : PedidosFisicos::MENSAJE_SIN_STOCK];
        }

        return [[
            'titulo'          => $producto['text'],
            'opcion_ids'      => $opciones['ids'],
            'opciones_texto'  => $opciones['texto'],
            'variante_id'     => self::varianteId($db, (int) $producto['producto_id'], $opciones['ids']),
            'cantidad'        => $cantidad,
            'precio_unitario' => round((float) $producto['precio'], 2),
            'costo_envio'     => PedidosFisicos::costoDeEnvio($producto, $forma),
            'forma_entrega'   => $forma,
            'envio'           => $envio,
            'horarios'        => $horarios,
            // La foto del punto de retiro: si después cambia, el pedido no.
            'retiro'          => $forma === 'retiro' ? ProductosFisicos::retiro($producto) : null,
        ], null, null];
    }

    /** La fila de stock de la combinación, si tiene. Queda en el pedido sólo como dato. */
    private static function varianteId($db, $productoId, array $opcionIds)
    {
        if (empty($opcionIds)) {
            return null;
        }

        $stmt = $db->prepare('SELECT id FROM product_variants WHERE product_id = ? AND clave = ?');
        $stmt->execute([$productoId, ProductosFisicos::clave($opcionIds)]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Lo que ve quien paga en Mercado Pago: el producto por la cantidad y,
     * aparte, el envío, sólo si se manda (#53). Un renglón en 0 no va:
     * Mercado Pago no lo acepta.
     */
    private static function itemsDelPedido(array $pedido)
    {
        $titulo = $pedido['titulo'] . ($pedido['opciones_texto'] ? ' (' . $pedido['opciones_texto'] . ')' : '');
        $items = [];

        if ($pedido['precio_unitario'] > 0) {
            $items[] = ['titulo' => $titulo, 'cantidad' => $pedido['cantidad'], 'precio' => $pedido['precio_unitario']];
        }

        if ($pedido['forma_entrega'] === 'envio' && $pedido['costo_envio'] > 0) {
            $items[] = ['titulo' => 'Envío', 'cantidad' => 1, 'precio' => $pedido['costo_envio']];
        }

        return $items;
    }

    /**
     * Un físico gratis, con envío gratis: no pasa por Mercado Pago, como el
     * digital gratis, y cuenta para el mismo límite por hora, por email y por
     * IP. A diferencia del digital no se reenvía nada: pedirlo otra vez es
     * otro pedido, que hay que entregar.
     */
    private static function pedirFisicoGratis($db, $productoId, array $comprador, array $pedido, $ip, $mailer)
    {
        if (OrdenesDeProductos::superaLimiteGratis($db, $comprador['email'], $ip)) {
            return Response::error(429, OrdenesDeProductos::MENSAJE_DEMASIADOS_PEDIDOS);
        }

        $codigo = OrdenesDeProductos::crear($db, $productoId, $comprador, 0, $ip, $pedido)['codigo'];

        self::mandarLink($db, $codigo, $mailer);

        return Response::created([
            'success' => true,
            'codigo'  => $codigo,
            'estado'  => 'pagada',
            'url'     => null,
        ]);
    }

    /**
     * Un producto gratis: la orden nace pagada y sale el mail.
     *
     * Si ese email ya lo pidió no se crea otra: se le reenvía el link que ya
     * tiene. La respuesta es la misma en los dos casos, para que el formulario
     * no sirva para averiguar qué emails pidieron qué.
     *
     * Una orden nueva cuenta para el límite por hora, por email y por IP. El
     * reenvío no crea orden y tiene su propio mínimo entre envíos.
     */
    private static function pedirGratis($db, $productoId, array $comprador, $ip, $mailer)
    {
        $codigo = OrdenesDeProductos::gratisDelEmail($db, $productoId, $comprador['email']);
        $reenviar = $codigo !== null;

        if (!$reenviar) {
            if (OrdenesDeProductos::superaLimiteGratis($db, $comprador['email'], $ip)) {
                return Response::error(429, OrdenesDeProductos::MENSAJE_DEMASIADOS_PEDIDOS);
            }

            $codigo = OrdenesDeProductos::crear($db, $productoId, $comprador, 0, $ip)['codigo'];
        }

        self::mandarLink($db, $codigo, $mailer, $reenviar);

        return Response::created([
            'success' => true,
            'codigo'  => $codigo,
            'estado'  => 'pagada',
            'url'     => null,
        ]);
    }

    // ----------------------------------------------------------------- aviso

    /**
     * Aviso de pago de Mercado Pago. Las mismas reglas que CheckoutHandler::aviso:
     * no se cree nada del cuerpo, se le pregunta el pago a la API con la
     * credencial del dueño, y se responde 200 aunque el aviso no aplique para
     * que Mercado Pago no lo reintente para siempre.
     */
    public static function aviso($db, Request $req, $http = null, $mailer = null)
    {
        if ($req->method !== 'POST' && $req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $codigo = $req->param('orden');
        $pagoId = CheckoutHandler::idDePagoDelAviso($req);

        if (!$codigo || !$pagoId) {
            return Response::ok(['recibido' => true, 'motivo' => 'aviso sin datos utilizables']);
        }

        $orden = OrdenesDeProductos::orden($db, $codigo);

        if ($orden === null) {
            return Response::ok(['recibido' => true, 'motivo' => 'orden inexistente']);
        }

        $tokenMp = self::tokenDeLaOrden($db, $orden, $http);

        if ($tokenMp === null) {
            return Response::ok(['recibido' => true, 'motivo' => 'la página no tiene credenciales']);
        }

        $pago = (new MercadoPago($tokenMp, $http))->consultarPago($pagoId);

        if (!$pago['ok']) {
            return Response::error(503, 'No se pudo consultar el pago');
        }

        $problema = self::problemaDelPago($pago, $orden);

        if ($problema !== null) {
            return Response::ok(['recibido' => true, 'motivo' => $problema]);
        }

        // Una orden ya pagada sobre la que Mercado Pago avisa algo nuevo: una
        // devolución, un contracargo, un reclamo. Se anota y, si es un curso
        // devuelto o con contracargo, se le quita el acceso. Un aprobado sin
        // novedades sigue como siempre ("ya estaba pagada").
        if ($orden['estado'] === 'pagada' && ($pago['estado'] !== 'approved' || (float) $pago['devuelto'] > 0)) {
            $posterior = OrdenesDeProductos::registrarPagoPosterior($db, $orden['codigo'], $pagoId, $pago);

            return Response::ok(['recibido' => true, 'motivo' => $posterior['motivo']]);
        }

        $resultado = OrdenesDeProductos::acreditarPago($db, $orden['codigo'], $pagoId, $pago['estado'], $pago);

        if ($resultado['acreditada']) {
            self::mandarLink($db, $orden['codigo'], $mailer);
        }

        return Response::ok(['recibido' => true, 'motivo' => $resultado['motivo']]);
    }

    // ----------------------------------------------------------- conciliación

    /**
     * Le pregunta a Mercado Pago si una orden se pagó, sin conocer el id del
     * pago. La red debajo del aviso, como CheckoutHandler::conciliar.
     *
     * @return array{revisada: bool, acreditada: bool, motivo: string}
     */
    public static function conciliar($db, $codigo, $http = null, $mailer = null)
    {
        $orden = OrdenesDeProductos::orden($db, $codigo);

        if ($orden === null) {
            return ['revisada' => false, 'acreditada' => false, 'motivo' => 'orden inexistente'];
        }

        if (!in_array($orden['estado'], OrdenesDeProductos::ACREDITABLES, true)) {
            return ['revisada' => false, 'acreditada' => false, 'motivo' => 'no hay nada que revisar'];
        }

        $tokenMp = self::tokenDeLaOrden($db, $orden, $http);

        if ($tokenMp === null) {
            return ['revisada' => false, 'acreditada' => false, 'motivo' => 'la página no tiene credenciales'];
        }

        $pago = (new MercadoPago($tokenMp, $http))->buscarPagoPorReferencia($orden['codigo']);

        if (!$pago['ok']) {
            return ['revisada' => true, 'acreditada' => false, 'motivo' => 'sin pagos para esta orden'];
        }

        $problema = self::problemaDelPago($pago, $orden);

        if ($problema !== null) {
            return ['revisada' => true, 'acreditada' => false, 'motivo' => $problema];
        }

        $resultado = OrdenesDeProductos::acreditarPago($db, $orden['codigo'], $pago['id'], $pago['estado'], $pago);

        if ($resultado['acreditada']) {
            self::mandarLink($db, $orden['codigo'], $mailer);
        }

        return [
            'revisada'   => true,
            'acreditada' => $resultado['acreditada'],
            'motivo'     => $resultado['motivo'],
        ];
    }

    /**
     * Le pregunta a Mercado Pago por el pago de una compra de un curso ya
     * acreditada, para enterarse de devoluciones y contracargos hechos por
     * fuera (y resolver las devoluciones pedidas desde Rezon que quedaron
     * inciertas). Sólo pregunta: nunca mueve plata.
     *
     * @return array{revisada: bool, revocados: int, motivo: string}
     */
    public static function revisarPagada($db, $codigo, $http = null)
    {
        $orden = OrdenesDeProductos::orden($db, $codigo);

        if ($orden === null || $orden['estado'] !== 'pagada' || empty($orden['mp_payment_id'])) {
            return ['revisada' => false, 'revocados' => 0, 'motivo' => 'no hay nada que revisar'];
        }

        $tokenMp = self::tokenDeLaOrden($db, $orden, $http);

        if ($tokenMp === null) {
            OrdenesDeProductos::marcarRevisada($db, $orden['id']);

            return ['revisada' => false, 'revocados' => 0, 'motivo' => 'la página no tiene credenciales'];
        }

        $pago = (new MercadoPago($tokenMp, $http))->consultarPago($orden['mp_payment_id']);

        if (!$pago['ok']) {
            OrdenesDeProductos::marcarRevisada($db, $orden['id']);

            return ['revisada' => false, 'revocados' => 0, 'motivo' => 'no se pudo consultar el pago'];
        }

        // Primero las devoluciones pedidas desde Rezon: si Mercado Pago ya
        // las refleja, se aprueban (y revocan) antes de mirar el estado.
        DevolucionesDeCursos::resolver($db, $orden['id'], $pago);
        $posterior = OrdenesDeProductos::registrarPagoPosterior($db, $orden['codigo'], $orden['mp_payment_id'], $pago);

        return ['revisada' => true, 'revocados' => $posterior['revocados'], 'motivo' => $posterior['motivo']];
    }

    // ----------------------------------------------------------------- orden

    /**
     * Estado de una orden, para la pantalla a la que vuelve el comprador.
     *
     * Concilia antes de contestar, como la de entradas: si el aviso todavía no
     * llegó, acá se nota. Sólo dentro de la ventana de la conciliación: el
     * código se ve en una URL, y cada GET de una orden vieja no puede ser una
     * consulta más a Mercado Pago. No devuelve el token ni datos personales:
     * el código no es una credencial.
     */
    public static function orden($db, Request $req, $http = null, $mailer = null)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $codigo = $req->param('codigo');

        if (!$codigo) {
            return Response::error(400, 'codigo requerido');
        }

        $orden = OrdenesDeProductos::orden($db, $codigo);

        if ($orden === null) {
            return Response::notFound('No encontramos esa orden');
        }

        if (in_array($orden['estado'], OrdenesDeProductos::ACREDITABLES, true)
            && OrdenesDeProductos::estaEnVentanaDeConciliacion($orden)) {
            $resultado = self::conciliar($db, $orden['codigo'], $http, $mailer);

            if ($resultado['acreditada'] || $resultado['motivo'] === 'pago rechazado') {
                $orden = OrdenesDeProductos::orden($db, $orden['codigo']);
            }
        }

        $respuesta = [
            'codigo'          => $orden['codigo'],
            'estado'          => OrdenesDeProductos::estaVencida($orden) ? 'vencida' : $orden['estado'],
            'total'           => (float) $orden['total'],
            'moneda'          => 'ARS',
            'producto'        => $orden['producto'],
            // El link del producto, que es público, para las sugerencias de
            // "También te puede interesar". null si el producto se borró.
            'link_id'         => $orden['link_id'] === null ? null : (int) $orden['link_id'],
            'producto_imagen' => $orden['producto_imagen'],
            'archivo_nombre'  => $orden['archivo_nombre'],
            'archivo_bytes'   => $orden['archivo_bytes'] === null ? null : (int) $orden['archivo_bytes'],
            'pagina'          => $orden['pagina'],
            'url_slug'        => $orden['url_slug'],
            'meta_pixel_id'   => isset($orden['meta_pixel_id']) ? $orden['meta_pixel_id'] : null,
        ];

        if (ProductosFisicos::esFisico($orden)) {
            $respuesta = array_merge($respuesta, self::pedidoPublico($db, $orden));
        }

        // Un curso no se descarga: se entra con la cuenta que lo compró.
        if (OrdenesDeProductos::esCurso($orden)) {
            $curso = Cursos::delProducto($db, (int) $orden['product_id']);
            $respuesta['tipo'] = 'curso';
            $respuesta['curso_url'] = $curso === null ? null : Cursos::url($curso['slug']);
        }

        return Response::ok(['orden' => $respuesta]);
    }

    /**
     * Lo de un pedido de un físico que ve quien tiene el código: la foto del
     * pedido, la dirección y los horarios. Nunca el teléfono ni el email, y la
     * calle a medias, para que un código filtrado no exponga el domicilio.
     * El piso y las indicaciones tampoco: no hacen falta para reconocerla.
     *
     * El estado del pedido (#44) va con su línea de tiempo, la fecha de
     * entrega y quién lo lleva. El número de seguimiento y el motivo de una
     * cancelación no: llegan por mail.
     *
     * La forma de entrega (#53) va siempre. El punto de retiro sale entero:
     * es de quien vende, no de quien compra, así que no se recorta.
     */
    private static function pedidoPublico($db, array $orden)
    {
        $envio = PedidosFisicos::envioDe($db, $orden['id']);
        $forma = PedidosFisicos::formaDe($orden);
        $estadoPedido = $orden['estado'] === 'pagada' && !empty($orden['estado_pedido']) ? $orden['estado_pedido'] : null;

        return [
            'tipo'            => 'fisico',
            'archivo_nombre'  => null,
            'archivo_bytes'   => null,
            'opciones'        => $orden['opciones_texto'],
            'cantidad'        => (int) $orden['cantidad'],
            'precio_unitario' => round((float) $orden['precio_unitario'], 2),
            'costo_envio'     => round((float) $orden['costo_envio'], 2),
            'forma_entrega'   => $forma,
            'retiro'          => PedidosFisicos::retiroDe($orden),
            'estado_pedido'   => $estadoPedido,
            'linea_de_tiempo' => $estadoPedido === null
                ? []
                : EstadosDePedidos::lineaDeTiempo($estadoPedido, EstadosDePedidos::historial($db, $orden['id']), $forma),
            'entrega_fecha'   => $estadoPedido === null ? null : $orden['entrega_fecha'],
            'entrega_franja'  => $estadoPedido === null ? null : $orden['entrega_franja'],
            'envio_empresa'   => $estadoPedido === null ? null : $orden['envio_empresa'],
            'envio'           => $envio === null ? null : [
                'calle'         => PedidosFisicos::calleParcial($envio['calle']),
                'localidad'     => $envio['localidad'],
                'provincia'     => $envio['provincia'],
                'codigo_postal' => $envio['codigo_postal'],
            ],
            'horarios'        => $envio === null ? null : [
                'dias'       => $envio['dias'],
                'franjas'    => $envio['franjas'],
                'comentario' => $envio['comentario'],
            ],
        ];
    }

    // -------------------------------------------------------------- descarga

    /**
     * Lo que muestra la pantalla de descarga: qué se va a bajar.
     *
     * El token llega en el cuerpo de un POST, nunca en la URL. Un token que no
     * existe y el de una orden sin pagar dan la misma respuesta.
     */
    public static function descarga($db, Request $req)
    {
        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        $orden = OrdenesDeProductos::pagadaPorToken($db, $req->input('token'));

        if ($orden === null) {
            return Response::notFound(self::MENSAJE_LINK_INVALIDO);
        }

        return Response::ok(['producto' => [
            'titulo'         => $orden['producto'],
            'imagen'         => $orden['producto_imagen'],
            'archivo_nombre' => $orden['archivo_nombre'],
            'archivo_bytes'  => $orden['archivo_bytes'] === null ? null : (int) $orden['archivo_bytes'],
            'pagina'         => $orden['pagina'],
            'url_slug'       => $orden['url_slug'],
        ]]);
    }

    /**
     * El archivo, como adjunto.
     *
     * Lo pide un <form method="post"> común y no un fetch: así el navegador
     * guarda el archivo a medida que llega, sin cargar 50 MB en memoria, que
     * en un celular es lo que hace fallar la descarga. Por eso el token llega
     * como campo de formulario, y los errores vuelven como una página corta y
     * no como JSON: es lo que va a ver la persona.
     *
     * Sin tope de descargas ni vencimiento: cada una suma al contador.
     */
    public static function archivo($db, Request $req, ?FileStorage $storage = null)
    {
        $storage = $storage === null ? new FileStorage() : $storage;

        if ($req->method !== 'POST') {
            return self::paginaDeError(405, 'La descarga se pide desde el botón “Descargar”.');
        }

        $token = $req->formInput('token', $req->input('token'));
        $orden = OrdenesDeProductos::pagadaPorToken($db, $token);

        if ($orden === null) {
            return self::paginaDeError(404, self::MENSAJE_LINK_INVALIDO);
        }

        // El archivo del producto de hoy: si se reemplazó, se baja el nuevo.
        $ruta = $orden['archivo_ruta'];
        $enDisco = ProductosDigitales::rutaValida($ruta) ? ProductosDigitales::rutaEnDisco($ruta) : null;
        $bytes = $enDisco === null ? null : $storage->bytes($enDisco);

        if ($bytes === null) {
            return self::paginaDeError(404, 'El archivo no está disponible en este momento. Probá más tarde.');
        }

        OrdenesDeProductos::registrarDescarga($db, $orden['id']);

        $nombre = ProductosDigitales::nombreOriginal($orden['archivo_nombre']);

        return Response::archivo(200, $enDisco, [
            // Siempre como binario y adjunto: lo que subió el vendedor no se
            // abre nunca como página de nuestro dominio.
            'Content-Type'           => 'application/octet-stream',
            'Content-Disposition'    => "attachment; filename*=UTF-8''" . rawurlencode($nombre),
            'Content-Length'         => (string) $bytes,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ]);
    }

    // -------------------------------------------------------------- internos

    /** Un campo de texto del cuerpo; cualquier otra cosa cuenta como vacío. */
    private static function texto($valor)
    {
        return is_string($valor) || is_int($valor) || is_float($valor) ? (string) $valor : '';
    }

    /** Qué campo excede el largo de su columna, o null. */
    private static function problemaDeLargo(array $comprador)
    {
        $nombres = ['nombre' => 'El nombre', 'email' => 'El email', 'telefono' => 'El teléfono'];

        foreach (self::LARGOS as $campo => $maximo) {
            $valor = trim($comprador[$campo]);
            $largo = function_exists('mb_strlen') ? mb_strlen($valor, 'UTF-8') : strlen($valor);

            if ($largo > $maximo) {
                return $nombres[$campo] . ' puede tener hasta ' . $maximo . ' caracteres.';
            }
        }

        return null;
    }

    /**
     * Por qué un pago no sirve para esta orden, o null si sirve.
     *
     * Más estricto que en las entradas: la referencia y el monto tienen que
     * venir y coincidir. Un pago sin referencia o sin monto no acredita nada.
     */
    private static function problemaDelPago(array $pago, array $orden)
    {
        if (!isset($pago['referencia']) || $pago['referencia'] !== $orden['codigo']) {
            return 'el pago es de otra orden';
        }

        if (!isset($pago['monto']) || abs((float) $pago['monto'] - (float) $orden['total']) > 0.01) {
            return 'el monto no coincide con la orden';
        }

        return null;
    }

    /**
     * Las credenciales de la página del producto.
     *
     * Se buscan por la página y no por el link: el producto puede estar
     * borrado u oculto y lo que se pagó igual se tiene que acreditar.
     */
    private static function tokenDeLaOrden($db, array $orden, $http)
    {
        return empty($orden['pagina_id']) ? null : Cobros::tokenDe($db, (int) $orden['pagina_id'], $http);
    }

    /**
     * Manda el mail de la orden pagada —el link de un digital, o "Recibimos
     * tu pedido" y el aviso a quien vende de un físico— sin que un problema
     * de correo tumbe la operación.
     */
    private static function mandarLink($db, $codigo, $mailer, $reenviar = false)
    {
        try {
            CorreoProductos::enviar($db, $codigo, $mailer, $reenviar);
        } catch (Throwable $e) {
            // Queda pendiente y el cron lo reintenta.
        }
    }

    private static function paginaDeError($status, $mensaje)
    {
        $html = '<!DOCTYPE html><html lang="es"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width,initial-scale=1"><title>Descarga</title></head>'
            . '<body style="font-family:sans-serif;padding:24px;text-align:center"><p>'
            . htmlspecialchars($mensaje, ENT_QUOTES, 'UTF-8')
            . '</p></body></html>';

        return Response::raw($status, $html, [
            'Content-Type'           => 'text/html; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control'          => 'private, no-store',
        ]);
    }

    private static function urlDeRetorno($codigo)
    {
        return rtrim(FRONTEND_URL, '/') . '/compra/' . $codigo;
    }

    /** Como en las entradas: UPLOAD_URL ya es la base de la API. */
    private static function urlDeAviso($codigo)
    {
        return rtrim(UPLOAD_URL, '/') . '/public/aviso-pago-producto.php?orden=' . $codigo;
    }
}
