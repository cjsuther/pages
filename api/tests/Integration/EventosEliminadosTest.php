<?php

namespace Tests\Integration;

use CheckoutHandler;
use Clientes;
use Cobros;
use CodigoQR;
use Devoluciones;
use DevolucionesHandler;
use EntradasHandler;
use LinksHandler;
use PlataformaHandler;
use Tests\Support\Dias;
use Tests\Support\FakeDisco;
use Tests\Support\FakeHttpClient;
use Tests\Support\FakeMailer;
use Tests\Support\IntegracionTestCase;

/**
 * Las ventas de los eventos que se borraron.
 *
 * Borrar un evento borra el link de verdad, pero sus compras quedan con
 * link_id null y atadas a su registro (migration_clientes.sql). Acá se vende
 * por el checkout, se borra el evento por el mismo endpoint que usa el editor
 * y se verifica que esas ventas se sigan viendo —listado, detalle, Excel,
 * devoluciones— sólo para quien corresponde: la organizadora, las páginas que
 * colaboraban cuando se borró y la plataforma.
 */
class EventosEliminadosTest extends IntegracionTestCase
{
    const NETO = 9368.81;

    private $duenaId;
    private $paginaId;
    private $grupoId;
    private $colaboradoraId;
    private $paginaColaboradora;
    private $extranaId;
    private $paginaExtrana;
    /** @var FakeHttpClient */
    private $http;
    /** @var FakeMailer */
    private $mailer;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        ob_start();
        CodigoQR::png('https://rezonar.test/entrada/PRECARGA');
        ob_end_clean();
    }

    protected function setUp(): void
    {
        parent::setUp();

        Devoluciones::forzar(true);
        $this->duenaId = $this->usuario();
        $this->paginaId = $this->pagina($this->duenaId);
        $this->grupoId = $this->grupo($this->paginaId);

        $this->colaboradoraId = $this->usuario('colabora@test.local', 'Colaboradora');
        $this->paginaColaboradora = $this->pagina($this->colaboradoraId, 'la-colaboradora', 'La Colaboradora');

        $this->extranaId = $this->usuario('extrana@test.local', 'Extraña');
        $this->paginaExtrana = $this->pagina($this->extranaId, 'otra-sala', 'Otra Sala');

        $this->http = new FakeHttpClient();
        $this->mailer = new FakeMailer();

        $r = Cobros::guardarDesdeOAuth($this->db, $this->paginaId, [
            'user_id'       => '987654',
            'access_token'  => 'APP_USR-1234567890-token-de-prueba',
            'refresh_token' => 'TG-refresh-de-prueba',
            'public_key'    => 'APP_USR-public-key',
            'modo'          => 'produccion',
            'expira_en'     => gmdate('Y-m-d H:i:s', time() + 90 * 86400),
        ]);
        $this->assertTrue($r['ok']);
    }

    protected function tearDown(): void
    {
        Devoluciones::forzar(null);
        parent::tearDown();
    }

    // ============================================================ fixtures

    private function eventoPago($texto, $dias = 10)
    {
        $linkId = $this->evento($this->grupoId, ['text' => $texto, 'event_date' => Dias::relativo($dias)]);

        $res = EntradasHandler::config($this->db, $this->post([
            'activo' => 1, 'capacidad' => 10, 'precio' => 10000, 'max_por_compra' => 10,
        ], $this->user($this->duenaId), ['link_id' => $linkId]));
        $this->assertStatus(200, $res);

        return $linkId;
    }

    /** Compra por el checkout del público y la deja pagada, como el aviso de MP. */
    private function compraPagada($linkId, $email = 'ana@test.local', $cantidad = 1)
    {
        $http = new FakeHttpClient();
        $http->responde('/checkout/preferences', 201, [
            'id' => 'pref-123',
            'init_point' => 'https://www.mercadopago.com.ar/checkout/v1/redirect?pref_id=pref-123',
        ]);

        $res = CheckoutHandler::comprar($this->db, $this->post([
            'link_id' => $linkId, 'nombre' => 'Ana Compradora', 'email' => $email, 'cantidad' => $cantidad,
        ]), $http, $this->mailer);
        $this->assertStatus(201, $res);
        $codigo = $res->body['codigo'];

        $neto = self::NETO * $cantidad;
        $this->db->prepare("
            UPDATE ticket_orders
            SET estado = 'pagada', pagada_en = NOW(), mp_payment_id = ?, mp_neto = ?,
                mp_comision_cobrada = comision, mp_comisiones = total - ?
            WHERE codigo = ?
        ")->execute(['pago-' . $codigo, $neto, $neto, $codigo]);

        $this->mailer->enviados = [];

        return $codigo;
    }

    /** La página colaboradora muestra el evento, aceptado. */
    private function colabora($linkId)
    {
        $grupo = $this->grupo($this->paginaColaboradora);
        $this->insertar('event_collaborations', [
            'link_id' => $linkId,
            'collaborator_page_id' => $this->paginaColaboradora,
            'requester_page_id' => $this->paginaId,
            'status' => 'accepted',
            'collaborator_group_id' => $grupo,
        ]);
        Clientes::registrarEvento($this->db, $linkId);
    }

    /** Lo borra como el editor: DELETE de links, de verdad. */
    private function borrar($linkId)
    {
        $res = LinksHandler::detail($this->db, $this->delete(['id' => $linkId], $this->user($this->duenaId)), new FakeDisco());
        $this->assertStatus(200, $res);
        $this->assertFalse($this->valor('SELECT id FROM links WHERE id = ?', [$linkId]), 'el link ya no existe');
    }

    private function registroDe($codigo)
    {
        return (int) $this->valor('SELECT record_id FROM ticket_orders WHERE codigo = ?', [$codigo]);
    }

    private function listado(array $query, $userId = null, $pageId = null)
    {
        return EntradasHandler::eventos($this->db, $this->get(
            $query + ['page_id' => $pageId ?: $this->paginaId],
            $this->user($userId ?: $this->duenaId)
        ));
    }

    private function ventas($recordId, $userId = null, array $extra = [])
    {
        return EntradasHandler::ventas($this->db, $this->get(
            ['record_id' => $recordId] + $extra,
            $this->user($userId ?: $this->duenaId)
        ));
    }

    /** Un show borrado con dos compras pagadas, y uno vivo con una. Devuelve el registro del borrado. */
    private function unoBorradoYUnoVivo()
    {
        $borrado = $this->eventoPago('Noche Borrada', -5);
        $a = $this->compraPagada($borrado, 'ana@test.local');
        $this->compraPagada($borrado, 'beto@test.local');

        $vivo = $this->eventoPago('Noche Viva', 10);
        $this->compraPagada($vivo, 'caro@test.local');

        $this->borrar($borrado);

        return $this->registroDe($a);
    }

    private function mpTieneElPago($codigo, $neto = self::NETO)
    {
        $orden = $this->fila('SELECT * FROM ticket_orders WHERE codigo = ?', [$codigo]);

        $this->http->responde('/v1/payments/pago-' . $codigo, 200, [
            'id' => 'pago-' . $codigo,
            'status' => 'approved',
            'external_reference' => $codigo,
            'transaction_amount' => (float) $orden['total'],
            'transaction_amount_refunded' => 0,
            'transaction_details' => ['net_received_amount' => $neto],
            'fee_details' => [
                ['type' => 'mercadopago_fee', 'amount' => round((float) $orden['total'] - $neto - (float) $orden['comision'], 2)],
                ['type' => 'application_fee', 'amount' => (float) $orden['comision']],
            ],
        ]);
    }

    private function devolver($codigo, array $pedido, $userId = null)
    {
        return DevolucionesHandler::devolucion(
            $this->db,
            $this->post(['codigo' => $codigo] + $pedido, $this->user($userId ?: $this->duenaId)),
            $this->http,
            $this->mailer
        );
    }

    // ============================================================ listado

    public function testElListadoTieneUnaSolapaDeEliminadosConSusTotales()
    {
        $recordId = $this->unoBorradoYUnoVivo();

        $res = $this->listado(['estado' => 'eliminados']);

        $this->assertStatus(200, $res);
        $this->assertSame(1, $res->body['total']);
        $evento = $res->body['eventos'][0];
        $this->assertTrue($evento['eliminado']);
        $this->assertNull($evento['id'], 'ya no hay link');
        $this->assertSame($recordId, $evento['record_id']);
        $this->assertSame('Noche Borrada', $evento['text'], 'el título sale del registro');
        $this->assertSame(Dias::relativo(-5), $evento['event_date']);
        $this->assertSame(2, $evento['vendidas']);
        $this->assertSame(20000.0, $evento['recaudado']);
    }

    public function testTodosIncluyeLosEliminadosYProximosYPasadosNo()
    {
        $this->unoBorradoYUnoVivo();

        $todos = $this->listado(['estado' => 'todos']);
        $this->assertSame(['Noche Viva', 'Noche Borrada'], array_column($todos->body['eventos'], 'text'));
        $this->assertSame([false, true], array_column($todos->body['eventos'], 'eliminado'));

        $this->assertSame(['Noche Viva'], array_column($this->listado(['estado' => 'vigentes'])->body['eventos'], 'text'));
        $this->assertSame([], $this->listado(['estado' => 'vencidos'])->body['eventos'], 'pasados son sólo eventos vivos');
    }

    /** Lo de todos los eventos suma lo mismo que cada compra: ni falta lo borrado ni se cuenta dos veces. */
    public function testLosTotalesDeTodosNoPierdenNiDuplicanVentas()
    {
        $this->unoBorradoYUnoVivo();

        $eventos = $this->listado(['estado' => 'todos'])->body['eventos'];

        $this->assertSame(30000.0, array_sum(array_column($eventos, 'recaudado')));
        $this->assertSame(3, array_sum(array_column($eventos, 'vendidas')));
        $this->assertSame(
            (float) $this->valor("SELECT SUM(total) FROM ticket_orders WHERE estado = 'pagada'"),
            array_sum(array_column($eventos, 'recaudado'))
        );
    }

    public function testElPaginadoCuentaVivosYEliminadosJuntos()
    {
        $this->unoBorradoYUnoVivo();

        $primera = $this->listado(['estado' => 'todos', 'por_pagina' => 1]);
        $segunda = $this->listado(['estado' => 'todos', 'por_pagina' => 1, 'pagina' => 2]);

        $this->assertSame(2, $primera->body['total']);
        $this->assertTrue($primera->body['hay_mas']);
        $this->assertSame('Noche Viva', $primera->body['eventos'][0]['text']);
        $this->assertSame('Noche Borrada', $segunda->body['eventos'][0]['text']);
        $this->assertFalse($segunda->body['hay_mas']);
    }

    public function testSoloConVentasTambienFiltraLosEliminados()
    {
        $this->unoBorradoYUnoVivo();

        // Un show borrado al que sólo le quedó una reserva vencida.
        $sinVentas = $this->eventoPago('Reserva Caída', -3);
        $recordId = Clientes::registrarEvento($this->db, $sinVentas);
        $this->insertar('ticket_orders', [
            'codigo' => 'RESVENCIDA01', 'link_id' => $sinVentas, 'record_id' => $recordId,
            'nombre' => 'Dani', 'email' => 'dani@test.local', 'telefono' => '',
            'cantidad' => 1, 'precio_unitario' => 10000, 'total' => 10000,
            'estado' => 'reservada', 'reserva_vence_en' => date('Y-m-d H:i:s', time() - 3600),
        ]);
        $this->borrar($sinVentas);

        $this->assertSame(2, $this->listado(['estado' => 'eliminados'])->body['total']);

        $conVentas = $this->listado(['estado' => 'eliminados', 'con_ventas' => '1']);
        $this->assertSame(['Noche Borrada'], array_column($conVentas->body['eventos'], 'text'));
    }

    public function testSeBuscaPorNombreYFechaEnLosEliminados()
    {
        $this->unoBorradoYUnoVivo();

        $this->assertSame(1, $this->listado(['estado' => 'todos', 'q' => 'Borrada'])->body['total']);
        $this->assertSame(0, $this->listado(['estado' => 'eliminados', 'q' => 'Viva'])->body['total']);
        $this->assertSame(0, $this->listado(['estado' => 'eliminados', 'desde' => Dias::relativo(0)])->body['total']);
        $this->assertSame(1, $this->listado(['estado' => 'eliminados', 'hasta' => Dias::relativo(0)])->body['total']);
    }

    // ============================================================ detalle

    /** Lo mismo que se veía antes de borrarlo, sin cupo ni configuración. */
    public function testLasVentasDeUnEventoEliminadoSonLasMismasQueAntes()
    {
        $linkId = $this->eventoPago('Noche Borrada', -5);
        $codigo = $this->compraPagada($linkId, 'ana@test.local', 2);
        $this->compraPagada($linkId, 'beto@test.local');
        $antes = EntradasHandler::ventas($this->db, $this->get(['link_id' => $linkId], $this->user($this->duenaId)));
        $this->assertStatus(200, $antes);

        $this->borrar($linkId);
        $res = $this->ventas($this->registroDe($codigo));

        $this->assertStatus(200, $res);
        $this->assertTrue($res->body['eliminado']);
        $this->assertSame('Noche Borrada', $res->body['evento']['titulo']);
        $this->assertTrue($res->body['puede_devolver']);
        $this->assertSame(0, $res->body['capacidad']);
        $this->assertCount(2, $res->body['ordenes']);
        $this->assertSame(array_column($antes->body['ordenes'], 'codigo'), array_column($res->body['ordenes'], 'codigo'));

        foreach (['vendidas', 'recaudado', 'comision_cobrada', 'comision_mercadopago', 'neto', 'devuelto', 'acreditado', 'por_acreditar'] as $clave) {
            $this->assertSame($antes->body['resumen'][$clave], $res->body['resumen'][$clave], $clave);
        }
        $this->assertSame(30000.0, $res->body['resumen']['recaudado']);
    }

    public function testElExcelDeUnEventoEliminadoTraeASusCompradores()
    {
        $recordId = $this->unoBorradoYUnoVivo();

        $res = $this->ventas($recordId, null, ['formato' => 'excel']);

        $this->assertSame(200, $res->status);
        $this->assertStringContainsString('filename="ventas-noche-borrada.xlsx"', implode(' ', $res->headers));

        $ruta = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($ruta, $res->raw);
        $zip = new \ZipArchive();
        $zip->open($ruta);
        $hoja = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        unlink($ruta);

        $this->assertStringContainsString('ana@test.local', $hoja);
        $this->assertStringContainsString('beto@test.local', $hoja);
        $this->assertStringNotContainsString('caro@test.local', $hoja, 'sólo las del evento borrado');
    }

    /** Un evento vivo se pide por link_id: por registro una colaboradora vería lo que no le toca. */
    public function testUnEventoVivoNoSePidePorSuRegistro()
    {
        $linkId = $this->eventoPago('Noche Viva');
        $codigo = $this->compraPagada($linkId);

        $this->assertStatus(409, $this->ventas($this->registroDe($codigo)));
    }

    // ============================================================ permisos

    public function testOtraPaginaNoVeLasVentasDeUnEventoEliminado()
    {
        $recordId = $this->unoBorradoYUnoVivo();

        $res = $this->ventas($recordId, $this->extranaId);
        $this->assertStatus(403, $res);
        $this->assertArrayNotHasKey('ordenes', $res->body);

        $excel = $this->ventas($recordId, $this->extranaId, ['formato' => 'excel']);
        $this->assertStatus(403, $excel);

        $suyo = $this->listado(['estado' => 'todos'], $this->extranaId, $this->paginaExtrana);
        $this->assertStatus(200, $suyo);
        $this->assertSame(0, $suyo->body['total'], 'el evento borrado no aparece en otra página');

        // Ni pidiendo el listado de la organizadora.
        $this->assertStatus(403, $this->listado(['estado' => 'eliminados'], $this->extranaId));
    }

    public function testOtraPaginaNoPuedeDevolverNiVerElDetalleDeUnaCompra()
    {
        $linkId = $this->eventoPago('Noche Borrada', -5);
        $codigo = $this->compraPagada($linkId);
        $this->borrar($linkId);

        $get = DevolucionesHandler::devolucion($this->db, $this->get(['codigo' => $codigo], $this->user($this->extranaId)), $this->http);
        $this->assertStatus(403, $get);

        $post = $this->devolver($codigo, ['modo' => 'completa', 'confirmacion' => self::NETO], $this->extranaId);
        $this->assertStatus(403, $post);
        $this->assertSame([], $this->http->llamadas, 'no se llega a Mercado Pago');
        $this->assertSame('0', (string) $this->valor('SELECT COUNT(*) FROM ticket_order_devoluciones'));
    }

    /** Un id inventado da lo mismo que uno ajeno: no se puede sondear qué registros hay. */
    public function testUnRegistroQueNoExisteNoSeDistingueDeUnoAjeno()
    {
        $this->assertStatus(403, $this->ventas(999999));
    }

    /** Como en Clientes: la colaboradora del momento del borrado ve las ventas, pero no devuelve plata. */
    public function testLaColaboradoraVeLasVentasPeroNoDevuelve()
    {
        $linkId = $this->eventoPago('Noche Compartida', -5);
        $codigo = $this->compraPagada($linkId);
        $this->colabora($linkId);
        $this->borrar($linkId);
        $recordId = $this->registroDe($codigo);

        $lista = $this->listado(['estado' => 'eliminados'], $this->colaboradoraId, $this->paginaColaboradora);
        $this->assertStatus(200, $lista);
        $this->assertSame(['Noche Compartida'], array_column($lista->body['eventos'], 'text'));

        $res = $this->ventas($recordId, $this->colaboradoraId);
        $this->assertStatus(200, $res);
        $this->assertCount(1, $res->body['ordenes']);
        $this->assertFalse($res->body['puede_devolver']);

        $this->assertStatus(403, DevolucionesHandler::devolucion(
            $this->db, $this->get(['codigo' => $codigo], $this->user($this->colaboradoraId)), $this->http));
        $this->assertStatus(403, $this->devolver($codigo, ['modo' => 'completa', 'confirmacion' => self::NETO], $this->colaboradoraId));
    }

    /** Una colaboración deshecha antes del borrado ya no da acceso. */
    public function testUnaColaboracionDeshechaAntesDeBorrarNoVe()
    {
        $linkId = $this->eventoPago('Noche Compartida', -5);
        $codigo = $this->compraPagada($linkId);
        $this->colabora($linkId);
        $this->db->prepare("UPDATE event_collaborations SET status = 'rejected' WHERE link_id = ?")->execute([$linkId]);
        Clientes::actualizarEvento($this->db, $linkId);
        $this->borrar($linkId);

        $this->assertStatus(403, $this->ventas($this->registroDe($codigo), $this->colaboradoraId));
        $this->assertSame(0, $this->listado(['estado' => 'eliminados'], $this->colaboradoraId, $this->paginaColaboradora)->body['total']);
    }

    public function testUnAdministradorDeLaOrganizadoraVeYDevuelve()
    {
        $recordId = $this->unoBorradoYUnoVivo();
        $admin = $this->usuario('admin@test.local', 'Admin');
        $this->insertar('page_admins', [
            'page_id' => $this->paginaId, 'user_id' => $admin, 'status' => 'accepted', 'invited_by' => $this->duenaId,
        ]);
        \Plataforma::olvidar();

        $res = $this->ventas($recordId, $admin);
        $this->assertStatus(200, $res);
        $this->assertTrue($res->body['puede_devolver']);
    }

    public function testLaPlataformaVeLasVentasDeUnEventoEliminado()
    {
        $recordId = $this->unoBorradoYUnoVivo();
        $plataforma = $this->usuario('plataforma@test', 'Plataforma');
        \Plataforma::olvidar();

        $res = $this->ventas($recordId, $plataforma);
        $this->assertStatus(200, $res);
        $this->assertCount(2, $res->body['ordenes']);
    }

    // ======================================================== devoluciones

    public function testSeDevuelveUnaCompraDeUnEventoEliminado()
    {
        $linkId = $this->eventoPago('Noche Borrada', -5);
        $codigo = $this->compraPagada($linkId);
        $this->borrar($linkId);

        $this->mpTieneElPago($codigo);
        $pantalla = DevolucionesHandler::devolucion($this->db, $this->get(['codigo' => $codigo], $this->user($this->duenaId)), $this->http);
        $this->assertStatus(200, $pantalla);
        $this->assertSame(self::NETO, $pantalla->body['desglose']['devolvible']);
        $this->assertSame('Noche Borrada', $pantalla->body['orden']['evento']);
        $this->assertSame(['forma' => 'completa'], $pantalla->body['por_entrada'], 'sin el evento no hay tipos ni plano');
        $this->assertNull($pantalla->body['aviso']);

        $this->http = new FakeHttpClient();
        $this->mpTieneElPago($codigo);
        $this->http->responde('/v1/payments/pago-' . $codigo . '/refunds', 201, ['id' => 777, 'amount' => self::NETO, 'status' => 'approved']);

        $res = $this->devolver($codigo, ['modo' => 'completa', 'confirmacion' => self::NETO]);

        $this->assertStatus(200, $res);
        $this->assertSame('aprobada', $res->body['estado']);
        $this->assertContains('Authorization: Bearer APP_USR-1234567890-token-de-prueba',
            $this->http->cabecerasDe('/refunds'), 'con la cuenta de la organizadora');

        $orden = $this->fila('SELECT * FROM ticket_orders WHERE codigo = ?', [$codigo]);
        $this->assertSame('cancelada', $orden['estado']);
        $this->assertSame('9368.81', $orden['devuelto']);

        // Las ventas que vuelven son las del evento borrado, con lo devuelto.
        $this->assertSame(self::NETO, $res->body['ventas']['resumen']['devuelto']);
        $this->assertSame(10000.0, $res->body['ventas']['resumen']['recaudado'], 'devuelta entera, se cobró igual');

        $mail = $this->mailer->mensajePara('ana@test.local');
        $this->assertSame('Te devolvieron $9.368,81 de tu compra para Noche Borrada', $mail['asunto']);
    }

    public function testDeUnEventoEliminadoSoloSeDevuelveLaCompraCompleta()
    {
        $linkId = $this->eventoPago('Noche Borrada', -5);
        $codigo = $this->compraPagada($linkId, 'ana@test.local', 2);
        $this->borrar($linkId);
        $this->mpTieneElPago($codigo, self::NETO * 2);

        $res = $this->devolver($codigo, ['modo' => 'entradas', 'cantidad' => 1, 'confirmacion' => self::NETO]);

        $this->assertStatus(409, $res);
        $this->assertStringContainsString('compra completa', $res->body['error']);
        $this->assertSame([], $this->http->llamadas);
    }

    public function testLaConciliacionTambienResuelveLasDeEventosEliminados()
    {
        $linkId = $this->eventoPago('Noche Borrada', -5);
        $codigo = $this->compraPagada($linkId);
        $this->borrar($linkId);

        $this->mpTieneElPago($codigo);
        $this->http->responde('/v1/payments/pago-' . $codigo . '/refunds', 503, '');
        $this->devolver($codigo, ['modo' => 'completa', 'confirmacion' => self::NETO]);
        $this->assertSame('incierta', $this->valor('SELECT estado FROM ticket_order_devoluciones'));

        $this->http = new FakeHttpClient();
        $this->http->responde('/v1/payments/pago-' . $codigo . '/refunds', 200, [
            ['id' => 888, 'amount' => self::NETO, 'status' => 'approved'],
        ]);
        $this->http->responde('/v1/payments/pago-' . $codigo, 200, ['status' => 'refunded', 'fee_details' => []]);

        $r = Devoluciones::conciliar($this->db, $this->http, $this->mailer);

        $this->assertSame(1, $r['aprobadas']);
        $this->assertSame('aprobada', $this->valor('SELECT estado FROM ticket_order_devoluciones'));
        $this->assertSame('cancelada', $this->valor('SELECT estado FROM ticket_orders WHERE codigo = ?', [$codigo]));
    }

    // =============================================== reporte de la plataforma

    /** El total y el detalle por página tienen que contar las mismas ventas. */
    public function testLasComisionesPorPaginaIncluyenLasDeEventosEliminados()
    {
        $this->unoBorradoYUnoVivo();
        $plataforma = $this->usuario('plataforma@test', 'Plataforma');
        \Plataforma::olvidar();

        $res = PlataformaHandler::comisiones($this->db, $this->get([], $this->user($plataforma)));

        $this->assertStatus(200, $res);
        $this->assertSame(3, $res->body['por_tipo']['entradas']['ventas']);
        $this->assertCount(1, $res->body['paginas']);
        $this->assertSame($this->paginaId, (int) $res->body['paginas'][0]['id']);
        $this->assertSame(3, $res->body['paginas'][0]['ventas'], 'las dos del evento borrado y la del vivo');
        $this->assertSame(30000.0, $res->body['paginas'][0]['recaudado']);
    }
}
