<?php

namespace Tests\Integration;

use FeedHandler;
use PublicHandler;
use Tests\Support\Dias;
use Tests\Support\IntegracionTestCase;

/**
 * Los listados de eventos —la home, el feed de páginas seguidas y el
 * buscador— traen la misma disponibilidad que la ficha, para que la tarjeta
 * ofrezca comprar sin pasar por el detalle. Contra una base de verdad: la
 * marca que dice quién vende sale de un JOIN que FakePdo no ejecuta.
 */
class EntradasEnListadosTest extends IntegracionTestCase
{
    private $paginaId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->paginaId = $this->pagina($this->usuario());
        $grupo = $this->grupo($this->paginaId);
        $base = ['event_latitude' => '-34.6', 'event_longitude' => '-58.4'];

        $vende = $this->evento($grupo, $base + ['text' => 'Show Vende', 'event_date' => $this->dentroDe(1)]);
        $agotado = $this->evento($grupo, $base + ['text' => 'Show Agotado', 'event_date' => $this->dentroDe(2)]);
        $this->evento($grupo, $base + [
            'text' => 'Show Link', 'event_date' => $this->dentroDe(3),
            'url' => 'https://ticketera.example/show', 'url_text' => 'Entradas en la ticketera',
        ]);
        $apagada = $this->evento($grupo, $base + ['text' => 'Show Apagada', 'event_date' => $this->dentroDe(4)]);

        $this->insertar('event_ticketing', ['link_id' => $vende, 'activo' => 1, 'capacidad' => 50, 'precio' => '12000.00']);
        $this->insertar('event_ticketing', ['link_id' => $agotado, 'activo' => 1, 'capacidad' => 0, 'precio' => '5000.00']);
        $this->insertar('event_ticketing', ['link_id' => $apagada, 'activo' => 0, 'capacidad' => 50, 'precio' => '5000.00']);
    }

    private function dentroDe($dias)
    {
        return Dias::relativo($dias);
    }

    private function porTitulo(array $eventos, $campo)
    {
        $porTitulo = [];

        foreach ($eventos as $evento) {
            $porTitulo[$evento[$campo]] = $evento;
        }

        return $porTitulo;
    }

    private function verificar(array $eventos)
    {
        $this->assertCount(4, $eventos);

        $this->assertTrue($eventos['Show Vende']['entradas']['activo']);
        $this->assertFalse($eventos['Show Vende']['entradas']['agotado']);
        $this->assertSame(50, $eventos['Show Vende']['entradas']['disponibles']);
        $this->assertTrue($eventos['Show Agotado']['entradas']['agotado']);
        $this->assertNull($eventos['Show Link']['entradas']);
        $this->assertNull($eventos['Show Apagada']['entradas'], 'con la venta apagada no se ofrece comprar');

        $this->assertSame('https://ticketera.example/show', $eventos['Show Link']['url']);
        $this->assertSame('Entradas en la ticketera', $eventos['Show Link']['url_text']);

        foreach ($eventos as $titulo => $evento) {
            $this->assertArrayNotHasKey('vende_entradas', $evento, $titulo);
        }
    }

    public function testLosEventosRecientesTraenLaDisponibilidad()
    {
        $res = PublicHandler::recentEvents($this->db, $this->get());
        $this->assertStatus(200, $res);

        $this->verificar($this->porTitulo($res->body['events'], 'text'));
    }

    public function testLaBusquedaTraeLaDisponibilidadYElLink()
    {
        $res = PublicHandler::search($this->db, $this->get(['q' => 'Show']));
        $this->assertStatus(200, $res);

        $eventos = array_filter($res->body['results'], function ($r) { return $r['type'] === 'event'; });

        $this->verificar($this->porTitulo($eventos, 'title'));
    }

    public function testElFeedTraeLaDisponibilidad()
    {
        $fan = $this->usuario('fan@test.local', 'Fan');
        $this->insertar('page_followers', ['page_id' => $this->paginaId, 'user_id' => $fan, 'notify_all_events' => 1]);

        $res = FeedHandler::events($this->db, $this->get([], $this->user($fan, 'fan@test.local')));
        $this->assertStatus(200, $res);

        $this->verificar($this->porTitulo($res->body['events'], 'text'));
    }
}
