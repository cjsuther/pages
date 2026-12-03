<?php

namespace Tests\Unit\Handlers;

use DuplicarEvento;
use LinksHandler;
use Tests\Support\HandlerTestCase;

/**
 * Duplicar un evento (POST links/duplicar.php?id=).
 *
 * Acá van las reglas del endpoint: método, sesión, permiso, que sea un evento
 * y que todo corra en una transacción. Que se copie cada tabla y columna que
 * corresponde lo cuida DuplicarEventoTest de integración, contra el esquema
 * real.
 */
class DuplicarEventoTest extends HandlerTestCase
{
    private function duplicar(array $query, $user)
    {
        return LinksHandler::duplicar($this->db, $this->post([], $user, $query));
    }

    /** Hace que PageAccess::canManageLink devuelva true. */
    private function autorizarLink()
    {
        $this->db->onSelect('FROM links l JOIN link_groups lg', [['1' => 1]]);
    }

    private function eventoOriginal(array $datos = [])
    {
        $this->db->onSelect('WHERE l.id = ? AND lg.type = "eventos"', [array_merge([
            'id' => 10,
            'group_id' => 3,
            'url' => 'https://otra.boleteria/show',
            'url_text' => 'Entradas',
            'embed_url' => null,
            'text' => 'Noche de Tango',
            'image_url' => 'https://rezonar.test/api/uploads/afiche.jpg',
            'description' => 'Con orquesta',
            'event_date' => '2026-11-20',
            'event_time' => '21:00:00',
            'event_address' => 'Av. Corrientes 1234',
            'event_latitude' => '-34.6',
            'event_longitude' => '-58.4',
            'event_maps_url' => 'https://maps.test/x',
            'precio_desde' => '5000.00',
            'position' => 4,
            'origen' => 'niceto',
            'origen_id' => 'abc',
            'campos_editados' => '["text"]',
        ], $datos)]);
    }

    public function testRechazaMetodosDistintosDePost()
    {
        $res = LinksHandler::duplicar($this->db, $this->get(['id' => 10], $this->user()));

        $this->assertError(405, $res);
        $this->assertNoWrites();
    }

    public function testExigeElId()
    {
        $res = $this->duplicar([], $this->user());

        $this->assertError(400, $res, 'Link ID is required');
        $this->assertNoWrites();
    }

    public function testExigeSesion()
    {
        $res = $this->duplicar(['id' => 10], null);

        $this->assertError(401, $res);
        $this->assertNoWrites();
    }

    public function testQuienNoPuedeEditarElEventoNoLoDuplica()
    {
        $this->eventoOriginal();

        $res = $this->duplicar(['id' => 10], $this->user(2));

        $this->assertError(404, $res, 'Link not found');
        $this->assertNoWrites();
    }

    public function testUnLinkQueNoEsEventoNoSeDuplica()
    {
        $this->autorizarLink();

        $res = $this->duplicar(['id' => 10], $this->user());

        $this->assertError(400, $res, LinksHandler::ERROR_NO_ES_EVENTO);
        $this->assertNoWrites();
    }

    public function testCreaLaCopiaSinFechaYConElTituloMarcado()
    {
        $this->autorizarLink();
        $this->eventoOriginal();
        $this->db->onInsert('INSERT INTO links', 77);
        $this->db->onSelect('SELECT * FROM links WHERE id = ?', [['id' => 77, 'text' => 'Copia de Noche de Tango']]);

        $res = $this->duplicar(['id' => 10], $this->user());

        $this->assertStatus(201, $res);
        $this->assertSame(77, (int) $res->body['link']['id']);

        $insert = $this->db->callsFor('INSERT INTO links')[0];
        $this->assertStringContainsString('event_date) VALUES', preg_replace('/\s+/', ' ', $insert['sql']));
        $this->assertStringContainsString(', NULL)', $insert['sql']);
        $this->assertContains('Copia de Noche de Tango', $insert['params']);
        $this->assertNotContains('2026-11-20', $insert['params'], 'La fecha no se copia');
        $this->assertNotContains('niceto', $insert['params'], 'El origen del importador no se copia');
        $this->assertNotContains('abc', $insert['params']);
        $this->assertContains('https://rezonar.test/api/uploads/afiche.jpg', $insert['params']);
        $this->assertContains('Av. Corrientes 1234', $insert['params']);
    }

    public function testCopiaLaVentaYCorreEnUnaTransaccion()
    {
        $this->autorizarLink();
        $this->eventoOriginal();
        $this->db->onInsert('INSERT INTO links', 77);

        $this->duplicar(['id' => 10], $this->user());

        $this->assertSame([77, 10], $this->db->paramsFor('INSERT INTO event_ticketing'));
        $this->assertStringContainsString('FROM event_ticketing WHERE link_id = ?', preg_replace('/\s+/', ' ', $this->db->callsFor('INSERT INTO event_ticketing')[0]['sql']));
        $this->assertTrue($this->db->committed);
        $this->assertFalse($this->db->rolledBack);
        $this->assertSame(0, $this->db->transactionDepth);
    }

    public function testLosLinksConClaveSeGeneranDeNuevoParaLaCopia()
    {
        $this->autorizarLink();
        $this->eventoOriginal();
        $this->db->onInsert('INSERT INTO links', 77);
        $this->db->onSelect('SELECT tipo FROM event_access_links', [['tipo' => 'puerta'], ['tipo' => 'ventas']]);

        $this->duplicar(['id' => 10], $this->user());

        $claves = $this->db->callsFor('INSERT INTO event_access_links');
        $this->assertCount(2, $claves);
        $this->assertSame([77, 'puerta'], array_slice($claves[0]['params'], 0, 2));
        $this->assertSame([77, 'ventas'], array_slice($claves[1]['params'], 0, 2));
    }

    public function testNoCopiaNadaOperativo()
    {
        $this->autorizarLink();
        $this->eventoOriginal();
        $this->db->onInsert('INSERT INTO links', 77);

        $this->duplicar(['id' => 10], $this->user());

        foreach (['ticket_orders', 'ticket_order_lugares', 'event_records', 'event_collaborations', 'notifications'] as $tabla) {
            $this->assertFalse($this->db->ran('INSERT INTO ' . $tabla), $tabla . ' no se copia');
        }
    }

    public function testSiFallaAlgoNoQuedaNadaAMedias()
    {
        $this->autorizarLink();
        $this->eventoOriginal();
        $this->db->onInsert('INSERT INTO links', 77);
        $this->db->failOn('INSERT INTO event_ticketing');

        $res = $this->duplicar(['id' => 10], $this->user());

        $this->assertError(500, $res);
        $this->assertTrue($this->db->rolledBack);
        $this->assertFalse($this->db->committed);
    }

    public function testElTituloDeLaCopiaNoSePasaDelLargoDeLaColumna()
    {
        $this->assertSame('Copia de Show', DuplicarEvento::titulo('Show'));

        $largo = DuplicarEvento::titulo(str_repeat('ñ', 255));

        $this->assertSame(255, mb_strlen($largo));
        $this->assertStringStartsWith('Copia de ', $largo);
    }
}
