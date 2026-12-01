<?php

/**
 * Parte privada del módulo de entradas: lo que ve y toca el dueño de la página.
 *
 * Tres endpoints:
 *   - credenciales: alta y baja de las credenciales de Mercado Pago
 *   - config:       capacidad y precio de cada evento
 *   - ventas:       listado de órdenes de un evento
 *   - modificar:    cambiar cantidad, tipos o lugares de una compra
 */
class EntradasHandler
{
    // ----------------------------------------------------------- credenciales

    /**
     * Estado del cobro de una página y desconexión.
     *
     * El alta ya no admite pegar credenciales: se hace por OAuth, que es lo
     * único que permite descontar la comisión de la plataforma.
     */
    public static function credenciales($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        $pageId = (int) $req->param('page_id');

        if (!$pageId) {
            return Response::error(400, 'page_id requerido');
        }

        if (!PageAccess::canManage($db, $pageId, $req->userId())) {
            return Response::error(403, 'No podés administrar esta página');
        }

        if ($req->method === 'GET') {
            return Response::ok([
                'cobros'      => Cobros::estado($db, $pageId),
                'comision'    => Comision::porcentaje(),
                // Lo que cobra Mercado Pago va con lo nuestro: el dueño hace
                // la cuenta con los dos descuentos o no le cierra.
                'mercadopago' => Comision::mercadoPago(),
                // Sin la aplicación de marketplace configurada no hay forma de
                // conectar ninguna cuenta, y conviene decirlo en vez de mostrar
                // un botón que lleva a un error de Mercado Pago.
                'disponible'  => MercadoPagoOAuth::configurado(),
            ]);
        }

        if ($req->method === 'DELETE') {
            // Los eventos que ya venden quedarían con checkout roto: mejor
            // avisar que dejar que falle recién cuando alguien intente pagar.
            $enVenta = self::eventosPagosEnVenta($db, $pageId);

            if ($enVenta > 0 && !$req->input('confirmar')) {
                return Response::error(409, "Hay $enVenta evento(s) cobrando entradas con esta cuenta. "
                    . 'Volvé a enviar con confirmar=true si querés desconectarla igual.');
            }

            Cobros::borrar($db, $pageId);

            return Response::ok(['success' => true, 'cobros' => Cobros::estado($db, $pageId)]);
        }

        return Response::methodNotAllowed();
    }

    // ------------------------------------------------------------------ OAuth

    /** Devuelve a dónde mandar al dueño para que autorice su cuenta. */
    public static function conectar($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        if ($req->method !== 'POST' && $req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $pageId = (int) $req->param('page_id');

        if (!$pageId) {
            return Response::error(400, 'page_id requerido');
        }

        if (!PageAccess::canManage($db, $pageId, $req->userId())) {
            return Response::error(403, 'No podés administrar esta página');
        }

        if (!MercadoPagoOAuth::configurado()) {
            return Response::error(503, 'La plataforma todavía no tiene configurada su aplicación de Mercado Pago');
        }

        $estado = MercadoPagoOAuth::firmarEstado($pageId, $req->userId());

        return Response::ok(['url' => MercadoPagoOAuth::urlDeAutorizacion($estado)]);
    }

    /**
     * Vuelta desde Mercado Pago con el código de autorización.
     *
     * No lleva sesión: el navegador viene redirigido desde Mercado Pago. Quién
     * autorizó y para qué página lo dice el `state` firmado, que es lo que
     * impide que alguien conecte una cuenta a una página ajena.
     */
    public static function oauthCallback($db, Request $req, $http = null)
    {
        $estado = MercadoPagoOAuth::leerEstado($req->param('state'));

        if ($estado === null) {
            return self::volverAlEditor(null, 'estado_invalido');
        }

        if ($req->param('error')) {
            // El dueño canceló en la pantalla de Mercado Pago.
            return self::volverAlEditor($estado['page_id'], 'cancelado');
        }

        $codigo = $req->param('code');

        if (!$codigo) {
            return self::volverAlEditor($estado['page_id'], 'sin_codigo');
        }

        // Se vuelve a comprobar el permiso: entre que se firmó el estado y la
        // vuelta pudieron sacarle el acceso a la página.
        if (!PageAccess::canManage($db, $estado['page_id'], $estado['user_id'])) {
            return self::volverAlEditor($estado['page_id'], 'sin_permiso');
        }

        $canje = (new MercadoPagoOAuth($http))->canjearCodigo($codigo);

        if (!$canje['ok']) {
            return self::volverAlEditor($estado['page_id'], 'fallo_mercadopago');
        }

        $guardado = Cobros::guardarDesdeOAuth($db, $estado['page_id'], $canje['credenciales']);

        if (!$guardado['ok']) {
            return self::volverAlEditor($estado['page_id'], 'no_se_pudo_guardar');
        }

        return self::volverAlEditor($estado['page_id'], null);
    }

    private static function volverAlEditor($pageId, $error)
    {
        // El editor lee la solapa de `s`. Con `seccion` —como estaba— la vuelta
        // desde Mercado Pago caía en la configuración general de la página, y
        // el resultado de la conexión se veía recién si alguien entraba a
        // ENTRADAS por su cuenta.
        $destino = rtrim(FRONTEND_URL, '/') . '/page/' . (int) $pageId . '?s=entradas';

        return Response::redirect($destino . ($error === null ? '&conectado=1' : '&error=' . $error));
    }

    // ------------------------------------------------------------------ config

    /** Configuración de venta de un evento. */
    public static function config($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        $linkId = (int) $req->param('link_id');

        if (!$linkId) {
            return Response::error(400, 'link_id requerido');
        }

        if (!PageAccess::canManageLink($db, $linkId, $req->userId())) {
            return Response::error(403, 'No podés administrar este evento');
        }

        if ($req->method === 'GET') {
            return Response::ok([
                'entradas' => Entradas::configDelEvento($db, $linkId),
                'ocupadas' => Entradas::ocupadas($db, $linkId),
                // El editor del plano los marca: son los lugares que no se
                // pueden sacar.
                'lugares_ocupados' => Entradas::lugaresOcupados($db, $linkId),
                // Y el de cada tipo: su cupo no puede bajar de acá.
                'ocupadas_por_tipo' => (object) Entradas::ocupadasPorTipo($db, $linkId),
                'cobros'   => Cobros::estado($db, self::pageIdDelLink($db, $linkId)),
                // El dueño define el precio acá: necesita ver qué se le
                // descuenta en la misma pantalla, no en otra sección. Y los
                // dos descuentos, no sólo el nuestro.
                'comision' => Comision::porcentaje(),
                'mercadopago' => Comision::mercadoPago(),
                // Si se puede ofrecer que las comisiones las pague quien
                // compra, y con qué tasas, para mostrar cuánto le queda al
                // comprador. null mientras la función esté apagada: la opción
                // ni aparece.
                'cargos'   => CargosAlComprador::disponible()
                    ? CargosAlComprador::tasasDelEvento(
                        ['cargos_al_comprador' => true],
                        Cobros::admiteSplit($db, self::pageIdDelLink($db, $linkId))
                    )
                    : null,
                // Con qué valor arranca la llave en un evento sin
                // configuración todavía. El de uno ya configurado está en
                // 'entradas'.
                'cargos_por_defecto' => CargosAlComprador::porDefecto(),
            ]);
        }

        if ($req->method === 'POST' || $req->method === 'PUT') {
            $precio = (float) $req->input('precio', 0);

            // Cobrar sin credencial cargada deja el checkout roto para el
            // comprador. Una reserva sin precio no necesita Mercado Pago.
            if (self::cobra($db, $linkId, $req, $precio) && !Cobros::estaConfigurado($db, self::pageIdDelLink($db, $linkId))) {
                return Response::error(400,
                    'Para cobrar entradas primero tenés que conectar Mercado Pago en la sección Entradas de la página');
            }

            $datos = [
                'activo'         => $req->input('activo', 1),
                'capacidad'      => $req->input('capacidad'),
                'precio'         => $precio,
                'moneda'         => $req->input('moneda', 'ARS'),
                'max_por_compra' => $req->input('max_por_compra', 10),
            ];

            // Sólo si vino: un pedido sin plano —el del asistente, por
            // ejemplo— deja el que haya como está. Uno con plano null lo saca.
            if (array_key_exists('plano', $req->body)) {
                $datos['plano'] = $req->body['plano'];
            }

            // Los tipos, igual: sin la clave quedan los que había.
            if (array_key_exists('tipos', $req->body)) {
                $datos['tipos'] = $req->body['tipos'];
            }

            // Y la llave de las comisiones a cargo de quien compra. Encenderla
            // sólo se puede con la función global encendida; apagarla, siempre.
            if (array_key_exists('cargos_al_comprador', $req->body)) {
                $quiere = !empty($req->body['cargos_al_comprador']);

                if ($quiere && !CargosAlComprador::disponible()) {
                    return Response::error(400, 'Todavía no se pueden sumar las comisiones al precio');
                }

                $datos['cargos_al_comprador'] = $quiere;
            }

            $resultado = Entradas::guardarConfig($db, $linkId, $datos);

            if (!$resultado['ok']) {
                return Response::error(400, $resultado['error']);
            }

            return Response::ok([
                'success'  => true,
                'entradas' => Entradas::configDelEvento($db, $linkId),
            ]);
        }

        if ($req->method === 'DELETE') {
            $ocupadas = Entradas::ocupadas($db, $linkId);

            if ($ocupadas > 0 && !$req->input('confirmar')) {
                return Response::error(409, "Ya hay $ocupadas entrada(s) vendidas o reservadas. "
                    . 'Volvé a enviar con confirmar=true si querés desactivar la venta igual.');
            }

            Entradas::borrarConfig($db, $linkId);

            return Response::ok(['success' => true]);
        }

        return Response::methodNotAllowed();
    }

    // ------------------------------------------------------------------ ventas

    public static function ventas($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        // Un evento borrado se pide por su registro: el link ya no existe.
        if ($req->param('record_id') !== null && $req->param('record_id') !== '') {
            return self::ventasDeEventoEliminado($db, $req);
        }

        $linkId = (int) $req->param('link_id');

        if (!$linkId) {
            return Response::error(400, 'link_id requerido');
        }

        // Los datos de contacto de los compradores son de terceros: sólo los ve
        // quien administra la página.
        if (!PageAccess::canManageLink($db, $linkId, $req->userId())) {
            return Response::error(403, 'No podés ver las ventas de este evento');
        }

        $ventas = Entradas::ventasDelEvento($db, $linkId);
        $config = Entradas::configDelEvento($db, $linkId);

        $ventas['capacidad'] = $config === null ? 0 : (int) $config['capacidad'];
        // Para que la pantalla ofrezca devolver sólo si la plataforma lo permite.
        $ventas['devoluciones'] = Devoluciones::habilitadas();

        if (in_array($req->param('formato'), ['excel', 'csv'], true)) {
            // csv sigue aceptándose como nombre: es lo que manda una pantalla
            // vieja que todavía no se recargó, y baja el mismo Excel.
            return self::excel($ventas['ordenes'], $req->param('evento', ''));
        }

        return Response::ok($ventas);
    }

    /**
     * Ventas de un evento borrado, en sólo lectura.
     *
     * Las ven las páginas que veían a sus compradores cuando se borró —la
     * organizadora y las colaboradoras, según event_record_pages— y quien
     * administra la plataforma. Es el mismo criterio que Clientes: no hay
     * otro rastro de a quién pertenecía el evento.
     *
     * Sólo para eventos borrados: uno vivo se pide por link_id, donde una
     * colaboradora no ve las ventas de otra página.
     */
    private static function ventasDeEventoEliminado($db, Request $req)
    {
        $recordId = (int) $req->param('record_id');

        if ($recordId <= 0) {
            return Response::error(400, 'record_id inválido');
        }

        // Antes que saber si existe: si no, el 404 diría qué ids hay.
        if (!PageAccess::canManageRecord($db, $recordId, $req->userId())) {
            return Response::error(403, 'No podés ver las ventas de este evento');
        }

        $registro = Entradas::registro($db, $recordId);

        if ($registro === null) {
            return Response::notFound('No encontramos ese evento');
        }

        if ($registro['link_id'] !== null) {
            return Response::error(409, 'Ese evento no está eliminado: sus ventas se ven desde el evento');
        }

        $ventas = Entradas::ventasDelRegistro($db, $recordId);

        if (in_array($req->param('formato'), ['excel', 'csv'], true)) {
            return self::excel($ventas['ordenes'], $req->param('evento', $registro['titulo']));
        }

        // Sin cupo: la configuración de entradas se borró con el evento.
        $ventas['capacidad'] = 0;
        $ventas['devoluciones'] = Devoluciones::habilitadas();
        $ventas['eliminado'] = true;
        $ventas['evento'] = [
            'record_id'     => (int) $registro['id'],
            'titulo'        => $registro['titulo'],
            'event_date'    => $registro['event_date'],
            'event_time'    => $registro['event_time'],
            'event_address' => $registro['event_address'],
        ];
        // Devolver sale de la cuenta de Mercado Pago de quien organizó: una
        // página que sólo colaboró ve las compras pero no devuelve.
        $ventas['puede_devolver'] = PageAccess::canManageRecord($db, $recordId, $req->userId(), true);

        return Response::ok($ventas);
    }

    // --------------------------------------------------------------- eventos

    /**
     * Eventos de una página que venden o vendieron entradas.
     *
     * Es la puerta de entrada a las ventas desde la solapa Entradas: hasta
     * ahora el único camino era abrir el evento en el editor de contenido, y
     * para eso hay que acordarse en qué grupo quedó cargado. Acá se busca por
     * nombre o por fecha.
     *
     * Devuelve totales, no compradores: los datos de contacto se piden después
     * con ventas.php, evento por evento, como hasta ahora.
     */
    public static function eventos($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $pageId = (int) $req->param('page_id');

        if (!$pageId) {
            return Response::error(400, 'page_id requerido');
        }

        if (!PageAccess::canManage($db, $pageId, $req->userId())) {
            return Response::error(403, 'No podés ver las ventas de esta página');
        }

        // Un estado que no existe se trata como el de siempre y no como error:
        // el filtro es una comodidad de la pantalla, no un dato del que dependa
        // nada, y devolver 400 por un parámetro viejo sólo rompería la vista.
        $estado = (string) $req->param('estado', Entradas::ESTADO_POR_DEFECTO);

        if (!in_array($estado, Entradas::ESTADOS_EVENTOS, true)) {
            $estado = Entradas::ESTADO_POR_DEFECTO;
        }

        // Paginado: una página con cientos de shows vendidos no se manda
        // entera, y con un tope fijo los más viejos quedaban afuera sin aviso.
        $porPagina = (int) $req->param('por_pagina', Entradas::EVENTOS_POR_PAGINA);
        $porPagina = max(1, min(Entradas::MAX_EVENTOS_POR_PAGINA, $porPagina));
        $pagina = max(1, (int) $req->param('pagina', 1));

        $filtros = [
            'texto'      => (string) $req->param('q', ''),
            'desde'      => (string) $req->param('desde', ''),
            'hasta'      => (string) $req->param('hasta', ''),
            'estado'     => $estado,
            'con_ventas' => in_array((string) $req->param('con_ventas', ''), ['1', 'true', 'si'], true),
        ];

        $offset = ($pagina - 1) * $porPagina;
        $eventos = Entradas::eventosConEntradas($db, $pageId, $filtros + [
            'limite' => $porPagina,
            'offset' => $offset,
        ]);

        // Si la primera tanda no se llenó, ya se sabe el total sin contar.
        $total = ($pagina === 1 && count($eventos) < $porPagina)
            ? count($eventos)
            : Entradas::contarEventosConEntradas($db, $pageId, $filtros);

        return Response::ok([
            'estado'     => $estado,
            'eventos'    => $eventos,
            'pagina'     => $pagina,
            'por_pagina' => $porPagina,
            'total'      => $total,
            'hay_mas'    => $offset + count($eventos) < $total,
        ]);
    }

    // ---------------------------------------------------------------- planos

    /**
     * Planos de los otros eventos de la misma página, para copiar uno.
     *
     * Se pide por el evento que se está editando y no por la página: es lo
     * que tiene a mano la pantalla, y el permiso se chequea sobre él.
     */
    public static function planos($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $linkId = (int) $req->param('link_id');

        if (!$linkId) {
            return Response::error(400, 'link_id requerido');
        }

        if (!PageAccess::canManageLink($db, $linkId, $req->userId())) {
            return Response::error(403, 'No podés administrar este evento');
        }

        return Response::ok([
            'planos' => Entradas::planosDeLaPagina($db, self::pageIdDelLink($db, $linkId), $linkId),
        ]);
    }

    // -------------------------------------------------------------- cancelar

    /**
     * Cancela una compra y le devuelve los lugares al evento.
     *
     * La cancela quien administra la página, no quien compró: es el que sabe
     * si la persona avisó que no va o si el pago nunca entró. El comprador
     * tiene el código de su orden, y con eso cualquiera que lo viera podría
     * cancelar entradas ajenas.
     */
    public static function cancelar($db, Request $req)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        if ($req->method !== 'POST') {
            return Response::methodNotAllowed();
        }

        $codigo = trim((string) $req->input('codigo'));

        if ($codigo === '') {
            return Response::error(400, 'codigo requerido');
        }

        $orden = Entradas::orden($db, $codigo);

        if ($orden === null) {
            return Response::error(404, 'No encontramos esa compra');
        }

        if (!PageAccess::canManageLink($db, (int) $orden['link_id'], $req->userId())) {
            return Response::error(403, 'No podés cancelar compras de este evento');
        }

        $resultado = Entradas::cancelar($db, $codigo);

        if (!$resultado['cancelada']) {
            return Response::error(409, $resultado['motivo']);
        }

        return Response::ok([
            'cancelada' => true,
            'mensaje' => $resultado['motivo'],
            'ventas' => Entradas::ventasDelEvento($db, (int) $orden['link_id']),
        ]);
    }

    // -------------------------------------------------------------- modificar

    /**
     * Modifica una compra confirmada: cantidad, tipos o lugares.
     *
     * GET devuelve lo que necesita la pantalla para editarla; POST aplica el
     * cambio y le avisa por mail a quien compró. No se cobra ni se devuelve
     * nada: ver ModificarEntradas.
     *
     * Como cancelar, sólo lo hace quien administra la página: el comprador
     * tiene el código de su orden, y con eso cualquiera podría sumarse
     * entradas.
     */
    public static function modificar($db, Request $req, $mailer = null)
    {
        if (!$req->user) {
            return Response::unauthorized();
        }

        if (!in_array($req->method, ['GET', 'POST'], true)) {
            return Response::methodNotAllowed();
        }

        $codigo = trim((string) ($req->method === 'GET' ? $req->param('codigo') : $req->input('codigo')));

        if ($codigo === '' || !preg_match('/^[A-Z0-9]{1,12}$/', $codigo)) {
            return Response::error(400, 'codigo requerido');
        }

        $orden = Entradas::orden($db, $codigo);

        if ($orden === null) {
            return Response::error(404, 'No encontramos esa compra');
        }

        $linkId = (int) $orden['link_id'];

        if (!PageAccess::canManageLink($db, $linkId, $req->userId())) {
            return Response::error(403, 'No podés modificar compras de este evento');
        }

        if ($req->method === 'GET') {
            $r = ModificarEntradas::datosParaEditar($db, $codigo);

            return $r['ok'] ? Response::ok($r['datos']) : Response::error($r['status'], $r['error']);
        }

        $pedido = [];

        foreach (['cantidad', 'tipos', 'lugares'] as $campo) {
            if (array_key_exists($campo, $req->body)) {
                $pedido[$campo] = $req->body[$campo];
            }
        }

        $r = ModificarEntradas::modificar($db, $codigo, $pedido, $req->userId());

        if (!$r['ok']) {
            $cuerpo = ['error' => $r['error']];

            // Como en la venta: con los lugares tomados la pantalla actualiza
            // el plano sin tener que volver a abrir la compra.
            if (isset($r['ocupados'])) {
                $cuerpo['ocupados'] = $r['ocupados'];
            }

            return Response::json($r['status'], $cuerpo);
        }

        // Después del commit: el mail no puede voltear el cambio. Si falla,
        // la compra queda modificada igual y la pantalla lo avisa.
        try {
            $envio = CorreoEntradas::enviarModificacion($db, $codigo, $mailer);
        } catch (Throwable $e) {
            $envio = ['enviado' => false, 'motivo' => 'no se pudo enviar el mail'];
        }

        ModificarEntradas::anotarMail($db, $r['modificacion_id'], $envio);

        return Response::ok([
            'modificada' => true,
            'antes' => $r['antes'],
            'despues' => $r['despues'],
            'mail' => $envio,
            'ventas' => Entradas::ventasDelEvento($db, $linkId),
        ]);
    }

    // --------------------------------------------------------------- internos

    /**
     * Las ventas en un archivo de Excel.
     *
     * Antes era un CSV, que en Excel en español entraba todo en una columna
     * —el separador de listas es el punto y coma— y además reinterpretaba los
     * códigos y las fechas. Acá cada celda lleva su tipo: las cantidades y los
     * importes son números y se pueden sumar en la planilla.
     */
    private static function excel(array $ordenes, $evento)
    {
        $filas = [];

        foreach ($ordenes as $o) {
            $filas[] = [
                $o['codigo'],
                $o['nombre'],
                $o['email'],
                $o['telefono'],
                (int) $o['cantidad'],
                isset($o['ingresadas']) ? (int) $o['ingresadas'] : 0,
                Plano::resumir(isset($o['lugares']) ? $o['lugares'] : []),
                TiposDeEntrada::resumir(isset($o['items']) ? $o['items'] : []),
                (float) $o['total'],
                // Lo devuelto y lo que le quedó al organizador después de
                // devolver (vacío si Mercado Pago todavía no informó el neto).
                isset($o['devuelto']) ? (float) $o['devuelto'] : 0.0,
                isset($o['mp_neto']) && $o['mp_neto'] !== null
                    ? round((float) $o['mp_neto'] - (isset($o['devuelto']) ? (float) $o['devuelto'] : 0.0), 2)
                    : '',
                $o['moneda'],
                $o['estado'],
                // Los invitados van en la misma planilla, marcados, para que
                // la lista de la puerta esté completa; su total es 0.
                !empty($o['invitado']) ? 'Invitado' : 'Venta',
                $o['created_at'],
            ];
        }

        $contenido = Excel::tabla(
            ['Código', 'Nombre', 'Email', 'Teléfono', 'Cantidad', 'Ingresaron', 'Lugares',
             'Tipos', 'Total', 'Devuelto', 'Te queda', 'Moneda', 'Estado', 'Origen', 'Fecha'],
            $filas,
            'Ventas'
        );

        return Response::raw(200, $contenido, Excel::cabeceras(self::nombreDelArchivo($evento)));
    }

    /** "ventas-fiesta-de-fin-de-ano.xlsx": se baja uno por evento y se mezclan. */
    private static function nombreDelArchivo($evento)
    {
        $limpio = strtolower(trim((string) $evento));
        $limpio = strtr($limpio, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ñ' => 'n']);
        $limpio = trim(preg_replace('/[^a-z0-9]+/', '-', $limpio), '-');

        return 'ventas' . ($limpio === '' ? '' : '-' . mb_substr($limpio, 0, 60)) . '.xlsx';
    }

    /**
     * Si la configuración que se guarda cobra algo.
     *
     * Con tipos, cobra si alguno tiene precio: un "Invitado" en 0 no hace
     * gratis al resto. Si el pedido no trae tipos se miran los guardados,
     * que son los que van a quedar.
     */
    private static function cobra($db, $linkId, Request $req, $precio)
    {
        if (array_key_exists('tipos', $req->body)) {
            $tipos = is_array($req->body['tipos']) ? $req->body['tipos'] : [];
        } else {
            $config = Entradas::configDelEvento($db, $linkId);
            $tipos = $config === null || $config['tipos'] === null ? [] : $config['tipos'];
        }

        if ($tipos === []) {
            return $precio > 0;
        }

        foreach ($tipos as $tipo) {
            if (is_array($tipo) && isset($tipo['precio']) && (float) $tipo['precio'] > 0) {
                return true;
            }
        }

        return false;
    }

    private static function pageIdDelLink($db, $linkId)
    {
        $stmt = $db->prepare('
            SELECT lg.page_id
            FROM links l
            INNER JOIN link_groups lg ON lg.id = l.group_id
            WHERE l.id = ?
        ');
        $stmt->execute([(int) $linkId]);

        return (int) $stmt->fetchColumn();
    }

    /** Eventos de la página que cobran entradas (precio > 0) y están activos. */
    private static function eventosPagosEnVenta($db, $pageId)
    {
        $stmt = $db->prepare('
            SELECT COUNT(*)
            FROM event_ticketing et
            INNER JOIN links l ON l.id = et.link_id
            INNER JOIN link_groups lg ON lg.id = l.group_id
            WHERE lg.page_id = ? AND et.activo = 1 AND et.precio > 0
        ');
        $stmt->execute([(int) $pageId]);

        return (int) $stmt->fetchColumn();
    }
}
