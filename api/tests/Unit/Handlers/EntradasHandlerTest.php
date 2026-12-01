<?php

namespace Tests\Unit\Handlers;

use Cripto;
use EntradasHandler;
use MercadoPagoOAuth;
use Request;
use Tests\Support\FakeHttpClient;
use Tests\Support\HandlerTestCase;

class EntradasHandlerTest extends HandlerTestCase
{
    const TOKEN = 'APP_USR-1234567890123456-081612-abcdef0123456789abcdef01234567-123';

    private function sesion()
    {
        return ['user_id' => 7];
    }

    private function puedeAdministrar()
    {
        // PageAccess resuelve el permiso con esta consulta.
        $this->db->onSelect('FROM pages', [['id' => 5, 'user_id' => 7]]);
    }

    // ---------------------------------------------------------- credenciales

    public function testLasCredencialesExigenSesion()
    {
        $r = EntradasHandler::credenciales($this->db, new Request('GET', [], ['page_id' => 5]));

        $this->assertSame(401, $r->status);
    }

    public function testLasCredencialesExigenPageId()
    {
        $r = EntradasHandler::credenciales($this->db, new Request('GET', [], [], $this->sesion()));

        $this->assertSame(400, $r->status);
    }

    /** Las credenciales de cobro son de otra persona: sólo las toca quien administra. */
    public function testUnExtranoNoPuedeVerLasCredenciales()
    {
        $this->db->onSelect('FROM pages', []);

        $r = EntradasHandler::credenciales($this->db, new Request('GET', [], ['page_id' => 5], $this->sesion()));

        $this->assertSame(403, $r->status);
    }

    public function testSinCredencialesCargadasSeInformaAsi()
    {
        $this->puedeAdministrar();

        $r = EntradasHandler::credenciales($this->db, new Request('GET', [], ['page_id' => 5], $this->sesion()));

        $this->assertFalse($r->body['cobros']['configurado']);
    }




    /**
     * Los eventos que ya venden quedarían con el checkout roto, y el dueño se
     * enteraría recién cuando un comprador no pueda pagar.
     */
    public function testDesconectarAvisaSiHayEventosCobrando()
    {
        $this->puedeAdministrar();
        $this->db->onSelect('FROM event_ticketing et', [[3]]);

        $r = EntradasHandler::credenciales($this->db, new Request('DELETE', [], ['page_id' => 5], $this->sesion()));

        $this->assertSame(409, $r->status);
        $this->assertStringContainsString('3 evento', $r->body['error']);
        $this->assertSame(0, $this->db->countCalls('DELETE FROM page_payment_settings'));
    }

    public function testDesconectarConfirmadoBorraIgual()
    {
        $this->puedeAdministrar();
        $this->db->onSelect('FROM event_ticketing et', [[3]]);

        $r = EntradasHandler::credenciales($this->db,
            new Request('DELETE', ['confirmar' => true], ['page_id' => 5], $this->sesion()));

        $this->assertSame(200, $r->status);
        $this->assertTrue($this->db->ran('DELETE FROM page_payment_settings'));
    }


    /**
     * Ni el access token ni el refresh token pueden volver al frontend, ni
     * siquiera para quien conectó la cuenta.
     */
    public function testNingunSecretoVuelveEnLaRespuesta()
    {
        $this->puedeAdministrar();
        $this->db->onSelect('FROM page_payment_settings', [[
            'page_id' => 5,
            'mp_user_id' => '987654321',
            'access_token_cifrado' => Cripto::cifrar(self::TOKEN),
            'refresh_token_cifrado' => Cripto::cifrar('TG-refresh'),
            'modo' => 'produccion',
            'conectado_por' => 'oauth',
            'verificado_en' => '2026-08-16 20:00:00',
        ]]);

        $r = EntradasHandler::credenciales($this->db, new Request('GET', [], ['page_id' => 5], $this->sesion()));
        $serializado = json_encode($r->body);

        $this->assertStringNotContainsString(self::TOKEN, $serializado);
        $this->assertStringNotContainsString('TG-refresh', $serializado);
        $this->assertStringNotContainsString('cifrado', $serializado);
    }

    /** El dueño tiene que saber qué porcentaje se le descuenta. */
    public function testSeInformaElPorcentajeDeComision()
    {
        $this->puedeAdministrar();

        $r = EntradasHandler::credenciales($this->db, new Request('GET', [], ['page_id' => 5], $this->sesion()));

        $this->assertSame(10.0, $r->body['comision']);
    }

    public function testSeInformaSiLaCuentaAdmiteSplit()
    {
        $this->puedeAdministrar();
        $this->db->onSelect('FROM page_payment_settings', [[
            'page_id' => 5, 'mp_user_id' => '1', 'conectado_por' => 'oauth',
            'modo' => 'produccion', 'verificado_en' => null,
        ]]);

        $r = EntradasHandler::credenciales($this->db, new Request('GET', [], ['page_id' => 5], $this->sesion()));

        $this->assertTrue($r->body['cobros']['admite_split']);
    }

    // ------------------------------------------------------------------ OAuth

    public function testConectarExigeSesion()
    {
        $this->assertSame(401, EntradasHandler::conectar($this->db, new Request('POST', [], ['page_id' => 5]))->status);
    }

    /** Sin esto cualquiera podría empezar a conectar cuentas a páginas ajenas. */
    public function testUnExtranoNoPuedeIniciarLaConexion()
    {
        $this->db->onSelect('FROM pages', []);

        $r = EntradasHandler::conectar($this->db, new Request('POST', [], ['page_id' => 5], $this->sesion()));

        $this->assertSame(403, $r->status);
    }

    public function testConectarDevuelveLaUrlDeMercadoPago()
    {
        $this->puedeAdministrar();

        $r = EntradasHandler::conectar($this->db, new Request('POST', [], ['page_id' => 5], $this->sesion()));

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('auth.mercadopago', $r->body['url']);
        $this->assertStringContainsString('client_id=' . MP_APP_ID, $r->body['url']);
    }

    /**
     * El estado firmado es lo que impide que alguien arme el link con el
     * page_id de otro y le conecte la cuenta a una página que no le pertenece.
     */
    public function testLaUrlLlevaUnEstadoFirmadoConLaPagina()
    {
        $this->puedeAdministrar();

        $r = EntradasHandler::conectar($this->db, new Request('POST', [], ['page_id' => 5], $this->sesion()));

        parse_str(parse_url($r->body['url'], PHP_URL_QUERY), $query);
        $estado = MercadoPagoOAuth::leerEstado($query['state']);

        $this->assertSame(5, $estado['page_id']);
        $this->assertSame(7, $estado['user_id']);
    }

    // -------------------------------------------------------- oauth callback

    private function estadoValido()
    {
        return MercadoPagoOAuth::firmarEstado(5, 7);
    }

    private function httpQueCanjea()
    {
        return (new FakeHttpClient())->responde('/oauth/token', 200, [
            'access_token' => 'APP_USR-token-nuevo-del-vendedor',
            'refresh_token' => 'TG-refresh-nuevo',
            'public_key' => 'APP_USR-publica',
            'user_id' => 987654321,
            'live_mode' => true,
            'expires_in' => 15552000,
        ]);
    }

    public function testElCallbackGuardaLasCredencialesYVuelveAlEditor()
    {
        $this->puedeAdministrar();
        $this->db->onWrite('INSERT INTO page_payment_settings', 1);

        $r = EntradasHandler::oauthCallback($this->db,
            new Request('GET', [], ['code' => 'CODIGO-123', 'state' => $this->estadoValido()]),
            $this->httpQueCanjea());

        $this->assertTrue($r->isRedirect());
        $this->assertStringContainsString('conectado=1', $r->redirectUrl);
        // El editor lee la solapa de `s`: con otro nombre la vuelta cae en la
        // configuración general y el resultado de la conexión no se ve.
        $this->assertStringContainsString('?s=entradas', $r->redirectUrl);
        $this->assertTrue($this->db->ran('INSERT INTO page_payment_settings'));
    }

    /** Un estado inventado no puede conectar nada. */
    public function testUnEstadoInvalidoNoGuardaNada()
    {
        $r = EntradasHandler::oauthCallback($this->db,
            new Request('GET', [], ['code' => 'CODIGO-123', 'state' => 'inventado']),
            $this->httpQueCanjea());

        $this->assertStringContainsString('error=estado_invalido', $r->redirectUrl);
        $this->assertNoWrites();
    }

    /**
     * Entre que se firmó el estado y la vuelta pueden haberle sacado el acceso
     * a la página.
     */
    public function testSeVuelveAComprobarElPermisoAlVolver()
    {
        $this->db->onSelect('FROM pages', []);

        $r = EntradasHandler::oauthCallback($this->db,
            new Request('GET', [], ['code' => 'CODIGO-123', 'state' => $this->estadoValido()]),
            $this->httpQueCanjea());

        $this->assertStringContainsString('error=sin_permiso', $r->redirectUrl);
        $this->assertNoWrites();
    }

    public function testSiElDuenoCancelaSeVuelveSinConectarNada()
    {
        $r = EntradasHandler::oauthCallback($this->db,
            new Request('GET', [], ['error' => 'access_denied', 'state' => $this->estadoValido()]),
            new FakeHttpClient());

        $this->assertStringContainsString('error=cancelado', $r->redirectUrl);
        $this->assertNoWrites();
    }

    public function testSiMercadoPagoRechazaElCodigoNoSeGuardaNada()
    {
        $this->puedeAdministrar();
        $http = (new FakeHttpClient())->responde('/oauth/token', 400, ['message' => 'invalid_grant']);

        $r = EntradasHandler::oauthCallback($this->db,
            new Request('GET', [], ['code' => 'VIEJO', 'state' => $this->estadoValido()]), $http);

        $this->assertStringContainsString('error=fallo_mercadopago', $r->redirectUrl);
        $this->assertSame(0, $this->db->countCalls('INSERT INTO page_payment_settings'));
    }

    // ---------------------------------------------------------------- config

    private function puedeAdministrarElEvento()
    {
        // PageAccess::canManageLink resuelve el permiso por el link.
        $this->db->onSelect('FROM links l', [['id' => 100, 'user_id' => 7, 'page_id' => 5]]);
    }

    public function testLaConfiguracionExigeSesion()
    {
        $r = EntradasHandler::config($this->db, new Request('GET', [], ['link_id' => 100]));

        $this->assertSame(401, $r->status);
    }

    public function testUnExtranoNoPuedeConfigurarLaVenta()
    {
        $this->db->onSelect('FROM links l', []);

        $r = EntradasHandler::config($this->db, new Request('GET', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(403, $r->status);
    }

    /**
     * Cobrar sin credencial cargada deja el checkout roto para el comprador:
     * mejor frenarlo al configurar que al vender.
     */
    public function testNoSePuedePonerPrecioSinMercadoPagoConectado()
    {
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('SELECT lg.page_id', [[5]]);

        $r = EntradasHandler::config($this->db, new Request('POST', [
            'capacidad' => 100, 'precio' => 1500,
        ], ['link_id' => 100], $this->sesion()));

        $this->assertSame(400, $r->status);
        $this->assertStringContainsString('conectar Mercado Pago', $r->body['error']);
    }

    /** Una reserva sin precio no necesita Mercado Pago. */
    public function testSePuedeReservarSinPrecioAunqueNoHayaMercadoPago()
    {
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('COALESCE(SUM(cantidad), 0)', [[0]]);
        $this->db->onWrite('INSERT INTO event_ticketing', 1);
        $this->db->onSelect('FROM event_ticketing WHERE link_id', [['capacidad' => 100, 'precio' => '0.00']]);

        $r = EntradasHandler::config($this->db, new Request('POST', [
            'capacidad' => 100, 'precio' => 0,
        ], ['link_id' => 100], $this->sesion()));

        $this->assertSame(200, $r->status);
    }

    public function testDesactivarAvisaSiYaHayEntradasTomadas()
    {
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('COALESCE(SUM(cantidad), 0)', [[12]]);

        $r = EntradasHandler::config($this->db, new Request('DELETE', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(409, $r->status);
        $this->assertStringContainsString('12 entrada', $r->body['error']);
        $this->assertSame(0, $this->db->countCalls('DELETE FROM event_ticketing'));
    }

    // ---------------------------------------------------------------- planos

    private function planoValido()
    {
        return [
            'ancho' => 10, 'alto' => 4,
            'elementos' => [['tipo' => 'fila', 'nombre' => 'A', 'butacas' => 4, 'desde' => 1, 'x' => 0, 'y' => 0]],
        ];
    }

    public function testLosPlanosExigenSesion()
    {
        $r = EntradasHandler::planos($this->db, new Request('GET', [], ['link_id' => 100]));

        $this->assertSame(401, $r->status);
    }

    /** Los planos son de otra gente: un extraño no puede verlos ni copiarlos. */
    public function testUnExtranoNoVeLosPlanosDeLaPagina()
    {
        $this->db->onSelect('FROM links l', []);

        $r = EntradasHandler::planos($this->db, new Request('GET', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(403, $r->status);
        $this->assertFalse($this->db->ran('et.plano IS NOT NULL'));
    }

    public function testDevuelveLosPlanosDeLosOtrosEventosDeLaPagina()
    {
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('SELECT lg.page_id', [[5]]);
        $this->db->onSelect('et.plano IS NOT NULL', [
            ['id' => 90, 'text' => 'Show de agosto', 'event_date' => '2026-08-01', 'plano' => json_encode($this->planoValido())],
            // Uno roto no se ofrece: copiarlo fallaría recién al guardar.
            ['id' => 91, 'text' => 'Roto', 'event_date' => '2026-07-01', 'plano' => '{"ancho": 2}'],
        ]);

        $r = EntradasHandler::planos($this->db, new Request('GET', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(200, $r->status);
        $this->assertCount(1, $r->body['planos']);
        $this->assertSame(90, $r->body['planos'][0]['id']);
        $this->assertSame(4, $r->body['planos'][0]['lugares']);
        $this->assertSame([5, 100], $this->db->paramsFor('et.plano IS NOT NULL'));
    }

    // ---------------------------------------------------------------- ventas

    private function hayVentas(array $overrides = [])
    {
        $this->db->onSelect('FROM ticket_orders', [array_merge([
            'id' => 1, 'codigo' => 'ABC123DEF456', 'nombre' => 'Ana Gómez',
            'email' => 'ana@example.com', 'telefono' => '1122334455',
            'cantidad' => 2, 'precio_unitario' => '1500.00', 'total' => '3000.00',
            'comision' => '300.00', 'comision_porcentaje' => '10.00',
            'moneda' => 'ARS', 'estado' => 'pagada', 'reserva_vence_en' => null,
            'mp_payment_id' => '99', 'pagada_en' => '2026-08-16 20:00:00',
            'created_at' => '2026-08-16 19:58:00', 'vencida' => 0,
        ], $overrides)]);
        // Dos veces: la venta no tiene renglones por tipo, así que el resumen
        // mira si el evento tiene tipos, y después el handler lee la capacidad.
        $this->db->onSelect('FROM event_ticketing WHERE link_id', [['capacidad' => 100]]);
        $this->db->onSelect('FROM event_ticketing WHERE link_id', [['capacidad' => 100]]);
    }

    /** Son datos de contacto de terceros: no los ve cualquiera con el link. */
    public function testUnExtranoNoPuedeVerLasVentas()
    {
        $this->db->onSelect('FROM links l', []);

        $r = EntradasHandler::ventas($this->db, new Request('GET', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(403, $r->status);
    }

    public function testLasVentasExigenSesion()
    {
        $this->assertSame(401, EntradasHandler::ventas($this->db, new Request('GET', [], ['link_id' => 100]))->status);
    }

    public function testLasVentasTraenElResumenYLaCapacidad()
    {
        $this->puedeAdministrarElEvento();
        $this->hayVentas();

        $r = EntradasHandler::ventas($this->db, new Request('GET', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(2, $r->body['resumen']['vendidas']);
        $this->assertSame(3000.0, $r->body['resumen']['recaudado']);
        $this->assertSame(100, $r->body['capacidad']);
    }

    public function testSePuedenExportarLasVentasComoExcel()
    {
        $this->puedeAdministrarElEvento();
        $this->hayVentas();

        $r = EntradasHandler::ventas($this->db, new Request('GET', [],
            ['link_id' => 100, 'formato' => 'excel', 'evento' => 'Fiesta de fin de año'], $this->sesion()));

        $cabeceras = implode(' ', $r->headers);

        $this->assertStringContainsString('spreadsheetml.sheet', $cabeceras);
        $this->assertStringContainsString('attachment', $cabeceras);
        // El nombre lleva el evento: se baja uno por show y después se mezclan.
        $this->assertStringContainsString('filename="ventas-fiesta-de-fin-de-ano.xlsx"', $cabeceras);
        $this->assertStringContainsString('Ana Gómez', $this->hojaDe($r->raw));
    }

    /** Una pantalla vieja que no se recargó pide "csv" y tiene que bajar el Excel igual. */
    public function testElFormatoViejoTambienBajaElExcel()
    {
        $this->puedeAdministrarElEvento();
        $this->hayVentas();

        $r = EntradasHandler::ventas($this->db,
            new Request('GET', [], ['link_id' => 100, 'formato' => 'csv'], $this->sesion()));

        $this->assertStringContainsString('spreadsheetml.sheet', implode(' ', $r->headers));
        $this->assertStringContainsString('filename="ventas.xlsx"', implode(' ', $r->headers));
    }

    // --------------------------------------------- ventas de eventos borrados

    private function veElRegistro($organizadora = true)
    {
        // canManageRecord: la primera es la de ver; la segunda, la de devolver.
        $this->db->onSelect('FROM event_record_pages rp', [['1' => 1]]);
        $this->db->onSelect('FROM event_record_pages rp', $organizadora ? [['1' => 1]] : []);
    }

    private function hayRegistro(array $overrides = [])
    {
        $this->db->onSelect('FROM event_records WHERE id', [array_merge([
            'id' => 40, 'link_id' => null, 'page_id' => 5, 'titulo' => 'Noche Borrada',
            'event_date' => '2026-08-20', 'event_time' => '21:00:00', 'event_address' => 'Humboldt 1574',
        ], $overrides)]);
    }

    private function ventasDelRegistro(array $params = [])
    {
        return EntradasHandler::ventas($this->db, new Request('GET', [], $params + ['record_id' => 40], $this->sesion()));
    }

    /** Otra página no ve los compradores de un evento borrado ajeno. */
    public function testOtraPaginaNoVeLasVentasDeUnEventoBorrado()
    {
        $this->hayRegistro();
        $this->hayVentas();

        $r = $this->ventasDelRegistro();

        $this->assertSame(403, $r->status);
        $this->assertArrayNotHasKey('ordenes', $r->body);
        $this->assertFalse($this->db->ran('FROM ticket_orders'), 'ni se leen las compras');
        $this->assertFalse($this->db->ran('FROM links l'), 'el permiso no se resuelve por link');
    }

    public function testElExcelDeUnEventoBorradoAjenoTampoco()
    {
        $this->hayRegistro();

        $this->assertSame(403, $this->ventasDelRegistro(['formato' => 'excel'])->status);
    }

    public function testUnRecordIdInvalidoEsUnError()
    {
        $this->assertSame(400, $this->ventasDelRegistro(['record_id' => 'x'])->status);
    }

    public function testLasVentasDeUnEventoBorradoSeLeenPorSuRegistro()
    {
        $this->veElRegistro();
        $this->hayRegistro();
        $this->hayVentas();

        $r = $this->ventasDelRegistro();

        $this->assertSame(200, $r->status);
        $this->assertTrue($r->body['eliminado']);
        $this->assertSame('Noche Borrada', $r->body['evento']['titulo']);
        $this->assertSame(2, $r->body['resumen']['vendidas']);
        $this->assertSame(3000.0, $r->body['resumen']['recaudado']);
        $this->assertSame(0, $r->body['capacidad'], 'el cupo se borró con el evento');
        $this->assertTrue($r->body['puede_devolver']);
        $this->assertStringContainsString('WHERE record_id = ?', $this->db->callsFor('FROM ticket_orders')[0]['sql']);
        $this->assertSame([40], $this->db->paramsFor('FROM ticket_orders'));
        $this->assertFalse($this->db->ran('FROM event_ticketing'), 'no hay configuración que leer');
    }

    public function testUnaColaboradoraVePeroNoDevuelve()
    {
        $this->veElRegistro(false);
        $this->hayRegistro();
        $this->hayVentas();

        $r = $this->ventasDelRegistro();

        $this->assertSame(200, $r->status);
        $this->assertFalse($r->body['puede_devolver']);
    }

    /** Un evento vivo se pide por link_id, que tiene sus propias reglas. */
    public function testUnEventoVivoNoSePidePorRegistro()
    {
        $this->veElRegistro();
        $this->hayRegistro(['link_id' => 100]);

        $r = $this->ventasDelRegistro();

        $this->assertSame(409, $r->status);
        $this->assertFalse($this->db->ran('FROM ticket_orders'));
    }

    public function testElExcelDeUnEventoBorradoLlevaSuNombre()
    {
        $this->veElRegistro();
        $this->hayRegistro();
        $this->hayVentas();

        $r = $this->ventasDelRegistro(['formato' => 'excel']);

        $this->assertStringContainsString('filename="ventas-noche-borrada.xlsx"', implode(' ', $r->headers));
        $this->assertStringContainsString('Ana Gómez', $this->hojaDe($r->raw));
    }

    /** El XML de la hoja del archivo que se descarga. */
    private function hojaDe($contenido)
    {
        $ruta = tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($ruta, $contenido);

        $zip = new \ZipArchive();
        $zip->open($ruta);
        $hoja = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($ruta);

        return $hoja;
    }

    // --------------------------------------------------- eventos con ventas

    private function hayEventosConEntradas()
    {
        $this->db->onSelect('FROM links l', [[
            'id' => 100, 'text' => 'Corta la Semana', 'event_date' => '2026-09-02',
            'event_time' => '21:00:00', 'event_address' => 'Humboldt 1574',
            'activo' => 1, 'capacidad' => 80, 'precio' => '5000.00', 'moneda' => 'ARS',
            'ordenes' => '4', 'vendidas' => '6', 'reservadas' => '2', 'recaudado' => '30000.00',
        ]]);
    }

    public function testElListadoDeEventosExigeSesion()
    {
        $r = EntradasHandler::eventos($this->db, new Request('GET', [], ['page_id' => 5]));

        $this->assertSame(401, $r->status);
    }

    public function testElListadoDeEventosExigePageId()
    {
        $r = EntradasHandler::eventos($this->db, new Request('GET', [], [], $this->sesion()));

        $this->assertSame(400, $r->status);
    }

    /** El listado dice cuánto vendió cada show: no lo ve cualquiera. */
    public function testUnExtranoNoPuedeVerLosEventosDeUnaPagina()
    {
        $this->db->onSelect('FROM pages', []);

        $r = EntradasHandler::eventos($this->db, new Request('GET', [], ['page_id' => 5], $this->sesion()));

        $this->assertSame(403, $r->status);
    }

    public function testElListadoTraeLosTotalesDeCadaEvento()
    {
        $this->puedeAdministrar();
        $this->hayEventosConEntradas();

        $r = EntradasHandler::eventos($this->db, new Request('GET', [], ['page_id' => 5], $this->sesion()));

        $evento = $r->body['eventos'][0];
        $this->assertSame('Corta la Semana', $evento['text']);
        $this->assertSame(6, $evento['vendidas'], 'los totales llegan como número, no como texto');
        $this->assertSame(2, $evento['reservadas']);
        $this->assertSame(30000.0, $evento['recaudado']);
        $this->assertTrue($evento['activo']);
    }

    public function testSePuedeBuscarPorNombre()
    {
        $this->puedeAdministrar();
        $this->hayEventosConEntradas();

        EntradasHandler::eventos($this->db,
            new Request('GET', [], ['page_id' => 5, 'q' => 'Corta'], $this->sesion()));

        $this->assertContains('%Corta%', $this->db->paramsFor('FROM links l'));
    }

    /**
     * Quien busca "100%" busca eso. Sin escapar, el % del texto es el comodín
     * de LIKE y la búsqueda trae cualquier cosa que empiece con 100.
     */
    public function testLosComodinesDelTextoNoSonComodines()
    {
        $this->puedeAdministrar();
        $this->hayEventosConEntradas();

        EntradasHandler::eventos($this->db,
            new Request('GET', [], ['page_id' => 5, 'q' => '100%'], $this->sesion()));

        $this->assertContains('%100\%%', $this->db->paramsFor('FROM links l'));
    }

    public function testSePuedeBuscarPorRangoDeFechas()
    {
        $this->puedeAdministrar();
        $this->hayEventosConEntradas();

        EntradasHandler::eventos($this->db, new Request('GET', [],
            ['page_id' => 5, 'desde' => '2026-09-01', 'hasta' => '2026-09-30'], $this->sesion()));

        $params = $this->db->paramsFor('FROM links l');
        $this->assertContains('2026-09-01', $params);
        $this->assertContains('2026-09-30', $params);
    }

    /** Una fecha que no es una fecha se ignora en vez de romper la consulta. */
    // ------------------------------------------------ vencidos y sin vencer

    private function eventos(array $params)
    {
        $this->puedeAdministrar();
        $this->hayEventosConEntradas();

        $r = EntradasHandler::eventos($this->db,
            new Request('GET', [], $params + ['page_id' => 5], $this->sesion()));

        return [$r, $this->db->callsFor('FROM links l')[0]['sql']];
    }

    /**
     * La lista se usa para mirar cómo va la venta de lo que viene. Con el
     * histórico entero adelante hay que buscar el show de esta semana entre
     * todos los del año pasado, así que por defecto se muestran los que
     * todavía no pasaron.
     */
    public function testPorDefectoMuestraLosQueNoVencieron()
    {
        list($r, $sql) = $this->eventos([]);

        $this->assertSame('vigentes', $r->body['estado']);
        $this->assertStringContainsString('event_date >=', $sql);
    }

    /** Sin fecha no hay contra qué comparar: no está vencido. */
    public function testUnEventoSinFechaCuentaComoVigente()
    {
        list(, $sql) = $this->eventos([]);

        $this->assertStringContainsString('event_date IS NULL', $sql);
    }

    public function testPuedePedirSoloLosVencidos()
    {
        list($r, $sql) = $this->eventos(['estado' => 'vencidos']);

        $this->assertSame('vencidos', $r->body['estado']);
        $this->assertStringContainsString('event_date <', $sql);
        $this->assertStringNotContainsString('event_date IS NULL', $sql);
    }

    public function testPuedePedirTodos()
    {
        list($r, $sql) = $this->eventos(['estado' => 'todos']);

        $this->assertSame('todos', $r->body['estado']);
        $this->assertStringNotContainsString('event_date >=', $sql);
        $this->assertStringNotContainsString('event_date <', $sql);
    }

    /**
     * Un estado que no existe cae en el de siempre: el filtro es una comodidad
     * de la pantalla, y devolver 400 por un parámetro viejo sólo la rompería.
     */
    public function testUnEstadoDesconocidoCaeEnElPorDefecto()
    {
        list($r, $sql) = $this->eventos(['estado' => 'cualquiera']);

        $this->assertSame('vigentes', $r->body['estado']);
        $this->assertStringContainsString('event_date >=', $sql);
    }

    public function testUnaFechaInvalidaNoLlegaALaConsulta()
    {
        $this->puedeAdministrar();
        $this->hayEventosConEntradas();

        // estado=todos apaga el filtro de vencidos, que también compara por
        // event_date: sin eso este test no puede distinguir su cláusula de la
        // que agrega el filtro por defecto.
        EntradasHandler::eventos($this->db,
            new Request('GET', [], ['page_id' => 5, 'desde' => 'ayer', 'estado' => 'todos'], $this->sesion()));

        $sql = $this->db->callsFor('FROM links l')[0]['sql'];
        $this->assertStringNotContainsString('event_date >=', $sql);
    }

    /**
     * Si el dueño apaga las entradas de un show que ya vendió, las ventas
     * hechas tienen que seguir apareciendo.
     */
    public function testUnEventoSinEntradasPeroConVentasSigueApareciendo()
    {
        $this->puedeAdministrar();
        $this->hayEventosConEntradas();

        EntradasHandler::eventos($this->db, new Request('GET', [], ['page_id' => 5], $this->sesion()));

        $sql = $this->db->callsFor('FROM links l')[0]['sql'];
        $this->assertStringContainsString('et.id IS NOT NULL OR v.link_id IS NOT NULL', $sql);
    }

    // ----------------------------------------------------- eventos borrados

    public function testEliminadosLeeLosRegistrosSinLink()
    {
        $this->puedeAdministrar();
        $this->db->onSelect('FROM event_records r', [[
            'id' => null, 'record_id' => 40, 'eliminado' => 1, 'text' => 'Noche Borrada',
            'event_date' => '2026-08-20', 'event_time' => '21:00:00', 'event_address' => '',
            'activo' => 0, 'capacidad' => 0, 'precio' => null, 'moneda' => null,
            'ordenes' => '3', 'vendidas' => '4', 'reservadas' => '0', 'recaudado' => '40000.00', 'invitados' => '0',
        ]]);

        $r = EntradasHandler::eventos($this->db,
            new Request('GET', [], ['page_id' => 5, 'estado' => 'eliminados', 'con_ventas' => '1'], $this->sesion()));

        $this->assertSame('eliminados', $r->body['estado']);
        $evento = $r->body['eventos'][0];
        $this->assertTrue($evento['eliminado']);
        $this->assertNull($evento['id']);
        $this->assertSame(40, $evento['record_id']);
        $this->assertSame(4, $evento['vendidas']);
        $this->assertSame(40000.0, $evento['recaudado']);

        $sql = $this->db->callsFor('FROM event_records r')[0]['sql'];
        $this->assertStringContainsString('r.link_id IS NULL', $sql);
        $this->assertStringContainsString('JOIN event_record_pages rp ON rp.record_id = r.id AND rp.page_id = ?', $sql);
        $this->assertStringContainsString('COALESCE(v.vendidas, 0) > 0', $sql, 'sólo con ventas, igual que los vivos');
        $this->assertStringNotContainsString('FROM links l', $sql);
        $this->assertSame([5, 5], $this->db->paramsFor('FROM event_records r'));
    }

    public function testEliminadosBuscaPorElTituloDelRegistro()
    {
        $this->puedeAdministrar();

        EntradasHandler::eventos($this->db, new Request('GET', [],
            ['page_id' => 5, 'estado' => 'eliminados', 'q' => 'Noche', 'desde' => '2026-01-01'], $this->sesion()));

        $sql = $this->db->callsFor('FROM event_records r')[0]['sql'];
        $this->assertStringContainsString('r.titulo LIKE ?', $sql);
        $this->assertStringContainsString('r.event_date >= ?', $sql);
        $this->assertSame([5, 5, '%Noche%', '2026-01-01'], $this->db->paramsFor('FROM event_records r'));
    }

    /** Todos: vivos y borrados en una sola lista, ordenada y paginada junta. */
    public function testTodosJuntaVivosYEliminados()
    {
        list($r, $sql) = $this->eventos(['estado' => 'todos', 'q' => 'Corta']);

        $this->assertSame('todos', $r->body['estado']);
        $this->assertStringContainsString('UNION ALL', $sql);
        $this->assertStringContainsString('FROM event_records r', $sql);
        $this->assertStringContainsString('ORDER BY e.event_date DESC', $sql);
        $this->assertSame([5, 5, '%Corta%', 5, 5, '%Corta%'], $this->db->paramsFor('FROM links l'));
        $this->assertFalse($r->body['eventos'][0]['eliminado']);
        $this->assertSame(100, $r->body['eventos'][0]['id']);
    }

    public function testProximosYPasadosNoTraenEliminados()
    {
        list(, $sql) = $this->eventos(['estado' => 'vencidos']);

        $this->assertStringNotContainsString('event_records', $sql);
    }

    // ------------------------------------------------------------ paginación

    /** n eventos con entradas para la consulta del listado. */
    private function hayNEventos($n)
    {
        $filas = [];

        for ($i = 0; $i < $n; $i++) {
            $filas[] = [
                'id' => 1000 + $i, 'text' => "Show $i", 'event_date' => '2025-01-01',
                'event_time' => '21:00:00', 'event_address' => '', 'activo' => 1, 'capacidad' => 50,
                'precio' => '1000.00', 'moneda' => 'ARS', 'ordenes' => 1, 'vendidas' => 1,
                'reservadas' => 0, 'recaudado' => '1000.00',
            ];
        }

        $this->db->onSelect('SELECT COUNT(*) AS total', [['total' => 150]]);
        $this->db->onSelect('FROM links l', $filas);
    }

    private function listado(array $params)
    {
        $this->puedeAdministrar();

        return EntradasHandler::eventos($this->db,
            new Request('GET', [], $params + ['page_id' => 5], $this->sesion()));
    }

    /**
     * Antes había un tope fijo de 200 y nada más: con más shows vendidos que
     * eso, los más viejos quedaban afuera sin aviso. Ahora va de a tandas.
     */
    public function testElListadoVaDeATandasConLimiteYOffset()
    {
        $this->hayNEventos(50);

        $r = $this->listado(['estado' => 'vencidos', 'pagina' => 3]);

        $sql = $this->db->callsFor('FROM links l')[0]['sql'];
        $this->assertStringContainsString('LIMIT 50 OFFSET 100', $sql);
        $this->assertSame(3, $r->body['pagina']);
        $this->assertSame(50, $r->body['por_pagina']);
    }

    public function testDiceCuantosHayYSiQuedanMas()
    {
        $this->hayNEventos(50);

        $r = $this->listado(['estado' => 'vencidos']);

        $this->assertSame(150, $r->body['total']);
        $this->assertTrue($r->body['hay_mas']);
    }

    public function testEnLaUltimaTandaNoQuedanMas()
    {
        $this->hayNEventos(50);

        $r = $this->listado(['estado' => 'vencidos', 'pagina' => 3]);

        $this->assertFalse($r->body['hay_mas'], '100 + 50 = 150: no hay más');
    }

    /** Si la primera tanda no se llena, el total ya se sabe: no se cuenta aparte. */
    public function testUnaPrimeraTandaIncompletaNoCuentaAparte()
    {
        $this->hayNEventos(3);

        $r = $this->listado(['estado' => 'todos']);

        $this->assertSame(3, $r->body['total']);
        $this->assertFalse($r->body['hay_mas']);
        $this->assertCount(0, $this->db->callsFor('SELECT COUNT(*) AS total'));
    }

    /** Nadie pide mil de una: el tamaño de la tanda tiene techo. */
    public function testElTamanioDeLaTandaTieneTecho()
    {
        $this->hayNEventos(3);

        $r = $this->listado(['por_pagina' => 5000, 'pagina' => -4]);

        $sql = $this->db->callsFor('FROM links l')[0]['sql'];
        $this->assertStringContainsString('LIMIT 100 OFFSET 0', $sql);
        $this->assertSame(1, $r->body['pagina']);
    }

    /** Lo que pasó, del más reciente al más viejo: el último show arriba. */
    public function testLosVencidosVanDelMasRecienteAlMasViejo()
    {
        $this->hayNEventos(1);
        $this->listado(['estado' => 'vencidos']);

        $sql = $this->db->callsFor('FROM links l')[0]['sql'];
        $this->assertStringContainsString('ORDER BY l.event_date DESC', $sql);
    }

    /** Lo que viene, del más cercano: el show de esta semana en la primera tanda. */
    public function testLosProximosVanDelMasCercanoAlMasLejano()
    {
        $this->hayNEventos(1);
        $this->listado([]);

        $sql = $this->db->callsFor('FROM links l')[0]['sql'];
        $this->assertStringContainsString('l.event_date ASC', $sql);
    }

    public function testSePuedenPedirSoloLosQueVendieron()
    {
        $this->hayNEventos(1);
        $this->listado(['estado' => 'vencidos', 'con_ventas' => '1']);

        $sql = $this->db->callsFor('FROM links l')[0]['sql'];
        $this->assertStringContainsString('COALESCE(v.vendidas, 0) > 0', $sql);
    }

    public function testSinPedirloAparecenTambienLosQueNoVendieron()
    {
        $this->hayNEventos(1);
        $this->listado(['estado' => 'vencidos']);

        $sql = $this->db->callsFor('FROM links l')[0]['sql'];
        $this->assertStringNotContainsString('COALESCE(v.vendidas, 0) > 0', $sql);
    }

    /** Vencido es antes de hoy en Argentina, no en el reloj del servidor. */
    public function testVencidoSeDecideConLaFechaDeArgentina()
    {
        $this->hayNEventos(1);
        $this->listado(['estado' => 'vencidos']);

        $this->assertContains(\Fechas::hoy(), $this->db->paramsFor('FROM links l'));
    }

    /** Las ventas que se resumen son sólo las de la página, no las de todo el sitio. */
    public function testElResumenDeVentasSeLimitaALaPagina()
    {
        $this->hayNEventos(1);
        $this->listado(['estado' => 'vencidos']);

        $sql = $this->db->callsFor('FROM links l')[0]['sql'];
        $this->assertStringContainsString('WHERE lgo.page_id = ?', $sql);
        $this->assertSame([5, 5], array_slice($this->db->paramsFor('FROM links l'), 0, 2));
    }

    // ------------------------------------------------------ exportación segura

    /**
     * En un CSV, Excel interpretaba como fórmula lo que empezaba con = + - o
     * @, así que un nombre cargado a propósito podía ejecutar algo al abrir el
     * archivo. En el xlsx la celda declara que es texto y no se evalúa.
     */
    public function testUnNombreQueParezcaFormulaViajaComoTexto()
    {
        $this->puedeAdministrarElEvento();
        $this->hayVentas(['nombre' => '=1+1']);

        $r = EntradasHandler::ventas($this->db,
            new Request('GET', [], ['link_id' => 100, 'formato' => 'excel'], $this->sesion()));

        $hoja = $this->hojaDe($r->raw);

        $this->assertStringContainsString('t="inlineStr"><is><t xml:space="preserve">=1+1', $hoja);
        $this->assertStringNotContainsString('<f>', $hoja, 'nada tiene que ser una fórmula');
    }

    // -------------------------------------------------------------- cancelar

    private function hayCompra($estado = 'pagada')
    {
        $this->db->onSelect('FROM ticket_orders o', [[
            'id' => 1, 'codigo' => 'ABC123', 'link_id' => 100, 'estado' => $estado, 'cantidad' => 2,
        ]]);
        $this->db->onSelect('SELECT estado, cantidad FROM ticket_orders', [[
            'estado' => $estado, 'cantidad' => 2,
        ]]);
    }

    private function cancelar(array $body, $conSesion = true)
    {
        return EntradasHandler::cancelar(
            $this->db,
            new Request('POST', $body, [], $conSesion ? $this->sesion() : null)
        );
    }

    public function testCancelarExigeSesion()
    {
        $this->assertSame(401, $this->cancelar(['codigo' => 'ABC123'], false)->status);
    }

    public function testCancelarExigePost()
    {
        $r = EntradasHandler::cancelar($this->db, new Request('GET', [], [], $this->sesion()));

        $this->assertSame(405, $r->status);
    }

    public function testCancelarExigeElCodigo()
    {
        $this->assertSame(400, $this->cancelar([])->status);
    }

    public function testNoSePuedeCancelarUnaCompraQueNoExiste()
    {
        $this->db->onSelect('FROM ticket_orders o', []);

        $this->assertSame(404, $this->cancelar(['codigo' => 'NO-EXISTE'])->status);
    }

    /**
     * El comprador tiene el código de su orden. Si alcanzara para cancelar,
     * cualquiera que lo viera podría dar de baja entradas ajenas.
     */
    public function testUnExtranoNoPuedeCancelarCompras()
    {
        $this->hayCompra();
        $this->db->onSelect('FROM links l', []);

        $this->assertSame(403, $this->cancelar(['codigo' => 'ABC123'])->status);
    }

    public function testElAdministradorCancelaLaCompra()
    {
        $this->hayCompra();
        $this->puedeAdministrarElEvento();
        $this->db->onWrite('UPDATE ticket_orders', 1);

        $r = $this->cancelar(['codigo' => 'ABC123']);

        $this->assertSame(200, $r->status);
        $this->assertTrue($r->body['cancelada']);
    }

    /** Quien cancela quiere ver el cupo actualizado, no volver a pedirlo. */
    public function testAlCancelarSeDevuelveElEstadoDeLasVentas()
    {
        $this->hayCompra();
        $this->puedeAdministrarElEvento();
        $this->db->onWrite('UPDATE ticket_orders', 1);

        $r = $this->cancelar(['codigo' => 'ABC123']);

        $this->assertArrayHasKey('ventas', $r->body);
    }

    public function testCancelarDosVecesNoLiberaElDoble()
    {
        $this->hayCompra('cancelada');
        $this->puedeAdministrarElEvento();

        $r = $this->cancelar(['codigo' => 'ABC123']);

        $this->assertSame(409, $r->status);
        $this->assertSame(0, $this->db->countCalls('UPDATE ticket_orders'));
    }

    // ------------------------------------------------------------ modificar

    private function modificar(array $body, $conSesion = true)
    {
        return EntradasHandler::modificar(
            $this->db,
            new Request('POST', $body, [], $conSesion ? $this->sesion() : null),
            new \Tests\Support\FakeMailer()
        );
    }

    public function testModificarExigeSesion()
    {
        $this->assertSame(401, $this->modificar(['codigo' => 'ABC123', 'cantidad' => 3], false)->status);
    }

    public function testModificarNoAceptaOtrosMetodos()
    {
        $r = EntradasHandler::modificar($this->db, new Request('DELETE', [], [], $this->sesion()));

        $this->assertSame(405, $r->status);
    }

    public function testModificarExigeUnCodigoValido()
    {
        $this->assertSame(400, $this->modificar(['cantidad' => 3])->status);
        $this->assertSame(400, $this->modificar(['codigo' => "ABC' OR 1=1", 'cantidad' => 3])->status);
        $this->assertNoWrites();
    }

    public function testNoSePuedeModificarUnaCompraQueNoExiste()
    {
        $this->db->onSelect('FROM ticket_orders o', []);

        $this->assertSame(404, $this->modificar(['codigo' => 'NOEXISTE', 'cantidad' => 3])->status);
    }

    /** Con el código de la orden alcanzaría para sumarse entradas gratis. */
    public function testUnExtranoNoPuedeModificarCompras()
    {
        $this->hayCompra();
        $this->db->onSelect('FROM links l', []);

        $r = $this->modificar(['codigo' => 'ABC123', 'cantidad' => 5]);

        $this->assertSame(403, $r->status);
        $this->assertNoWrites();
    }

    public function testParaEditarUnExtranoTampocoVeLaCompra()
    {
        $this->hayCompra();
        $this->db->onSelect('FROM links l', []);

        $r = EntradasHandler::modificar($this->db, new Request('GET', [], ['codigo' => 'ABC123'], $this->sesion()));

        $this->assertSame(403, $r->status);
    }

    // ------------------------------------------------------- casos de borde

    public function testLasCredencialesNoAceptanOtrosMetodos()
    {
        $this->puedeAdministrar();

        $r = EntradasHandler::credenciales($this->db, new Request('PATCH', [], ['page_id' => 5], $this->sesion()));

        $this->assertSame(405, $r->status);
        $this->assertNoWrites();
    }

    public function testConectarNoAceptaOtrosMetodos()
    {
        $r = EntradasHandler::conectar($this->db, new Request('DELETE', [], ['page_id' => 5], $this->sesion()));

        $this->assertSame(405, $r->status);
    }

    public function testConectarExigePageId()
    {
        $r = EntradasHandler::conectar($this->db, new Request('POST', [], [], $this->sesion()));

        $this->assertSame(400, $r->status);
    }

    /** Volver sin código es una vuelta rota: no hay nada que canjear ni guardar. */
    public function testElCallbackSinCodigoVuelveAvisandolo()
    {
        $http = new FakeHttpClient();

        $r = EntradasHandler::oauthCallback($this->db,
            new Request('GET', [], ['state' => $this->estadoValido()]), $http);

        $this->assertStringContainsString('error=sin_codigo', $r->redirectUrl);
        $this->assertFalse($http->llamoA('/oauth/token'));
        $this->assertNoWrites();
    }

    /**
     * Mercado Pago respondió 200 pero sin un token utilizable. No se guarda
     * una conexión vacía: el dueño vería "conectado" y sus ventas fallarían.
     */
    public function testUnCanjeSinTokenNoDejaLaCuentaComoConectada()
    {
        $this->puedeAdministrar();
        $http = (new FakeHttpClient())->responde('/oauth/token', 200, [
            'access_token' => '', 'user_id' => 987654321, 'public_key' => 'APP_USR-publica',
        ]);

        $r = EntradasHandler::oauthCallback($this->db,
            new Request('GET', [], ['code' => 'CODIGO-123', 'state' => $this->estadoValido()]), $http);

        $this->assertStringContainsString('error=no_se_pudo_guardar', $r->redirectUrl);
        $this->assertSame(0, $this->db->countCalls('INSERT INTO page_payment_settings'));
    }

    public function testLaConfiguracionExigeElEvento()
    {
        $r = EntradasHandler::config($this->db, new Request('GET', [], [], $this->sesion()));

        $this->assertSame(400, $r->status);
    }

    /**
     * El editor muestra en una sola pantalla la venta, lo vendido, las
     * butacas que no se pueden sacar y los dos descuentos. Si falta alguno,
     * el dueño pone un precio sin saber cuánto le queda.
     */
    public function testLaConfiguracionTraeTodoLoQueNecesitaElEditor()
    {
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('FROM event_ticketing WHERE link_id', [[
            'link_id' => 100, 'activo' => 1, 'capacidad' => 80, 'precio' => '2000.00',
            'moneda' => 'ARS', 'max_por_compra' => 6, 'plano' => null,
        ]]);
        $this->db->onSelect('COALESCE(SUM(cantidad), 0)', [[7]]);
        $this->db->onSelect('FROM ticket_order_lugares tl', [['lugar' => 'f:A:1']]);
        $this->db->onSelect('SELECT lg.page_id', [[5]]);
        $this->db->onSelect('FROM page_payment_settings WHERE page_id', [[
            'page_id' => 5, 'mp_user_id' => '987654321', 'modo' => 'produccion',
            'conectado_por' => 'oauth', 'verificado_en' => '2026-08-16 20:00:00',
        ]]);

        $r = EntradasHandler::config($this->db, new Request('GET', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(200, $r->status);
        $this->assertSame(80, (int) $r->body['entradas']['capacidad']);
        $this->assertSame(7, $r->body['ocupadas']);
        $this->assertSame(['f:A:1'], $r->body['lugares_ocupados']);
        $this->assertTrue($r->body['cobros']['admite_split']);
        $this->assertSame(10.0, $r->body['comision']);
        $this->assertSame(['porcentaje' => 7.25, 'dias' => 3], $r->body['mercadopago']);
        $this->assertNoWrites();
    }

    /** El plano que manda el editor llega a la base tal cual, como JSON. */
    public function testElPlanoQueMandaElEditorSeGuarda()
    {
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('COALESCE(SUM(cantidad), 0)', [[0]]);
        $this->db->onWrite('INSERT INTO event_ticketing', 1);

        $r = EntradasHandler::config($this->db, new Request('POST', [
            'precio' => 0, 'plano' => $this->planoValido(),
        ], ['link_id' => 100], $this->sesion()));

        $this->assertSame(200, $r->status);
        $params = $this->db->paramsFor('INSERT INTO event_ticketing');
        $this->assertSame(4, $params[2], 'con plano, la capacidad son sus lugares');
        $this->assertEquals($this->planoValido(), json_decode($params[6], true));
    }

    public function testUnaConfiguracionInvalidaDevuelveElMotivo()
    {
        $this->puedeAdministrarElEvento();

        $r = EntradasHandler::config($this->db, new Request('POST', [
            'capacidad' => 0, 'precio' => 0,
        ], ['link_id' => 100], $this->sesion()));

        $this->assertSame(400, $r->status);
        $this->assertStringContainsString('capacidad', $r->body['error']);
        $this->assertSame(0, $this->db->countCalls('INSERT INTO event_ticketing'));
    }

    public function testDesactivarSinNadaVendidoNoPideConfirmacion()
    {
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('COALESCE(SUM(cantidad), 0)', [[0]]);

        $r = EntradasHandler::config($this->db, new Request('DELETE', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(200, $r->status);
        $this->assertSame([100], $this->db->paramsFor('DELETE FROM event_ticketing'));
    }

    /** Confirmado, se desactiva aunque haya ventas: las órdenes no se tocan. */
    public function testDesactivarConfirmadoConVentasSoloSacaLaConfiguracion()
    {
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('COALESCE(SUM(cantidad), 0)', [[12]]);

        $r = EntradasHandler::config($this->db,
            new Request('DELETE', ['confirmar' => true], ['link_id' => 100], $this->sesion()));

        $this->assertSame(200, $r->status);
        $this->assertTrue($this->db->ran('DELETE FROM event_ticketing'));
        $this->assertSame(0, $this->db->countCalls('ticket_orders SET'));
        $this->assertSame(0, $this->db->countCalls('DELETE FROM ticket_orders'));
    }

    public function testLaConfiguracionNoAceptaOtrosMetodos()
    {
        $this->puedeAdministrarElEvento();

        $r = EntradasHandler::config($this->db, new Request('PATCH', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(405, $r->status);
    }

    public function testLasVentasSoloSeLeen()
    {
        $r = EntradasHandler::ventas($this->db, new Request('POST', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(405, $r->status);
    }

    public function testElListadoDeEventosSoloSeLee()
    {
        $r = EntradasHandler::eventos($this->db, new Request('POST', [], ['page_id' => 5], $this->sesion()));

        $this->assertSame(405, $r->status);
    }

    public function testLosPlanosSoloSeLeen()
    {
        $r = EntradasHandler::planos($this->db, new Request('POST', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(405, $r->status);
    }

    public function testLosPlanosExigenElEvento()
    {
        $r = EntradasHandler::planos($this->db, new Request('GET', [], [], $this->sesion()));

        $this->assertSame(400, $r->status);
    }

    // ------------------------------------------- comisiones a cargo del comprador

    protected function tearDown(): void
    {
        \CargosAlComprador::forzar(null);
        parent::tearDown();
    }

    /** Mientras la función global esté apagada el editor ni ofrece la opción. */
    public function testConLaFuncionApagadaElEditorNoOfreceCargos()
    {
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('FROM event_ticketing WHERE link_id', [[
            'link_id' => 100, 'activo' => 1, 'capacidad' => 80, 'precio' => '2000.00',
            'moneda' => 'ARS', 'max_por_compra' => 6, 'plano' => null,
        ]]);

        $r = EntradasHandler::config($this->db, new Request('GET', [], ['link_id' => 100], $this->sesion()));

        $this->assertNull($r->body['cargos']);
        $this->assertFalse($r->body['entradas']['cargos_al_comprador']);
        $this->assertFalse($r->body['cargos_por_defecto']);
    }

    public function testConLaFuncionEncendidaElEditorRecibeLasTasas()
    {
        \CargosAlComprador::forzar([
            'mp_porcentaje' => 4.39, 'mp_fijo' => 0, 'mp_iva' => 21, 'plataforma_porcentaje' => 1.5, 'plataforma_iva' => 0,
        ]);
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('FROM event_ticketing WHERE link_id', [[
            'link_id' => 100, 'activo' => 1, 'capacidad' => 80, 'precio' => '2000.00',
            'moneda' => 'ARS', 'max_por_compra' => 6, 'plano' => null, 'cargos_al_comprador' => 1,
        ]]);
        // Una para el estado de la cuenta y otra para saber si admite split.
        for ($i = 0; $i < 2; $i++) {
            $this->db->onSelect('SELECT lg.page_id', [[5]]);
            $this->db->onSelect('FROM page_payment_settings WHERE page_id', [[
                'page_id' => 5, 'mp_user_id' => '987654321', 'modo' => 'produccion',
                'conectado_por' => 'oauth', 'verificado_en' => '2026-08-16 20:00:00',
            ]]);
        }

        $r = EntradasHandler::config($this->db, new Request('GET', [], ['link_id' => 100], $this->sesion()));

        $this->assertSame(4.39, $r->body['cargos']['mp_porcentaje']);
        $this->assertTrue($r->body['entradas']['cargos_al_comprador']);
        // Para un evento sin configuración todavía, la llave arranca prendida.
        $this->assertTrue($r->body['cargos_por_defecto']);
    }

    public function testNoSePuedenSumarCargosConLaFuncionApagada()
    {
        $this->puedeAdministrarElEvento();

        $r = EntradasHandler::config($this->db, new Request('POST', [
            'precio' => 0, 'cargos_al_comprador' => true,
        ], ['link_id' => 100], $this->sesion()));

        $this->assertSame(400, $r->status);
        $this->assertSame(0, $this->db->countCalls('INSERT INTO event_ticketing'));
    }

    public function testApagarLosCargosSiempreSePuede()
    {
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('COALESCE(SUM(cantidad), 0)', [[0]]);
        $this->db->onWrite('INSERT INTO event_ticketing', 1);

        $r = EntradasHandler::config($this->db, new Request('POST', [
            'capacidad' => 100, 'precio' => 0, 'cargos_al_comprador' => false,
        ], ['link_id' => 100], $this->sesion()));

        $this->assertSame(200, $r->status);
        $this->assertSame(0, $this->db->paramsFor('INSERT INTO event_ticketing')[8]);
    }

    public function testConLaFuncionEncendidaElEventoPuedeSumarCargos()
    {
        \CargosAlComprador::forzar([
            'mp_porcentaje' => 4.39, 'mp_fijo' => 0, 'mp_iva' => 21, 'plataforma_porcentaje' => 1.5, 'plataforma_iva' => 0,
        ]);
        $this->puedeAdministrarElEvento();
        $this->db->onSelect('COALESCE(SUM(cantidad), 0)', [[0]]);
        $this->db->onWrite('INSERT INTO event_ticketing', 1);

        $r = EntradasHandler::config($this->db, new Request('POST', [
            'capacidad' => 100, 'precio' => 0, 'cargos_al_comprador' => true,
        ], ['link_id' => 100], $this->sesion()));

        $this->assertSame(200, $r->status);
        $this->assertSame(1, $this->db->paramsFor('INSERT INTO event_ticketing')[8]);
    }
}
