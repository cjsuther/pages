<?php

namespace Tests\Integration;

use NotificationsHandler;
use PagesHandler;
use PublicHandler;
use Tests\Support\Dias;
use Tests\Support\IntegracionTestCase;
use VentasCompartidas;

/**
 * "Hoy" es el día de Argentina, aunque el servidor y la base estén en UTC.
 *
 * Entre las 21 y las 24 de Argentina, en UTC ya es el día siguiente: lo que se
 * calculaba con CURDATE(), NOW() o date() daba por pasados los shows de esa
 * misma noche. Estos tests pasan por la base de verdad, que sigue la zona de
 * PHP; para ver la noche sin esperarla:
 *
 *   php -d date.timezone=Etc/GMT-13 vendor/bin/phpunit --filter FechaDeArgentinaTest
 */
class FechaDeArgentinaTest extends IntegracionTestCase
{
    private $duenaId;
    private $paginaId;
    private $grupoId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->duenaId = $this->usuario();
        $this->paginaId = $this->pagina($this->duenaId);
        $this->grupoId = $this->grupo($this->paginaId);
    }

    /** Los links de la página del organizador, por id, como los ve el editor. */
    private function linksDelEditor()
    {
        $res = PagesHandler::detail($this->db, $this->get(['id' => $this->paginaId], $this->user($this->duenaId)));
        $this->assertStatus(200, $res);

        $links = [];
        foreach ($res->body['page']['groups'] as $grupo) {
            foreach ($grupo['links'] as $link) {
                $links[(int) $link['id']] = $link;
            }
            foreach (isset($grupo['collaborated_events']) ? $grupo['collaborated_events'] : [] as $link) {
                $links['colaborado-' . $link['id']] = $link;
            }
        }

        return $links;
    }

    // --------------------------------------------- página del organizador

    public function testElShowDeEstaNocheNoFiguraComoPasadoEnElEditor()
    {
        $hoy = $this->evento($this->grupoId, ['event_date' => Dias::relativo(0)]);
        $ayer = $this->evento($this->grupoId, ['event_date' => Dias::relativo(-1)]);

        $links = $this->linksDelEditor();

        $this->assertEquals(0, $links[$hoy]['event_due'], 'el show de hoy todavía no pasó');
        $this->assertEquals(1, $links[$ayer]['event_due']);
    }

    public function testUnLinkConFechaEnOtroTipoDeGrupoTambienUsaLaFechaDeArgentina()
    {
        $otroGrupo = $this->grupo($this->paginaId, 'links', 'Enlaces');
        $hoy = $this->evento($otroGrupo, ['event_date' => Dias::relativo(0)]);

        $this->assertEquals(0, $this->linksDelEditor()[$hoy]['event_due']);
    }

    public function testUnEventoColaboradoDeEstaNocheNoFiguraComoPasado()
    {
        $otraDuena = $this->usuario('otra@test.local', 'Otra');
        $otraPagina = $this->pagina($otraDuena, 'otra-sala', 'Otra Sala');
        $suyo = $this->evento($this->grupo($otraPagina), ['event_date' => Dias::relativo(0)]);

        $this->insertar('event_collaborations', [
            'link_id' => $suyo,
            'requester_page_id' => $otraPagina,
            'collaborator_page_id' => $this->paginaId,
            'collaborator_group_id' => $this->grupoId,
            'status' => 'accepted',
        ]);

        $this->assertEquals(0, $this->linksDelEditor()['colaborado-' . $suyo]['event_due']);
    }

    // ---------------------------------------------------- listado público

    public function testElListadoPublicoSinRangoIncluyeLosShowsDeHoy()
    {
        $hoy = $this->evento($this->grupoId, ['event_date' => Dias::relativo(0)]);
        $ayer = $this->evento($this->grupoId, ['event_date' => Dias::relativo(-1)]);

        $res = PublicHandler::events($this->db, $this->get());
        $ids = array_map('intval', array_column($res->body['events'], 'id'));

        $this->assertContains($hoy, $ids, 'el show de esta noche sale en el listado');
        $this->assertNotContains($ayer, $ids);
    }

    // ------------------------------------------- avisos de eventos nuevos

    public function testElAvisoDiarioIncluyeLosEventosDeHoyYDeManana()
    {
        $this->evento($this->grupoId, ['event_date' => Dias::relativo(0)]);
        $this->evento($this->grupoId, ['event_date' => Dias::relativo(1)]);
        $this->evento($this->grupoId, ['event_date' => Dias::relativo(-1)]);

        $resumen = NotificationsHandler::procesarEventosNuevos($this->db);

        $this->assertSame(2, $resumen['events_processed'], 'hoy y mañana, no ayer');
    }

    // ------------------------------------------------- ritmo de ventas

    public function testUnaVentaDeRecienCuentaParaHoyEnElRitmo()
    {
        $evento = $this->evento($this->grupoId);
        $this->insertar('event_ticketing', ['link_id' => $evento, 'activo' => 1, 'capacidad' => 50, 'precio' => '1000.00']);
        $this->insertar('ticket_orders', [
            'codigo' => 'RITMO0000001',
            'link_id' => $evento,
            'nombre' => 'Ana',
            'email' => 'ana@test.local',
            'telefono' => '',
            'cantidad' => 3,
            'precio_unitario' => 1000,
            'total' => 3000,
            'estado' => 'pagada',
        ]);
        $this->db->exec('UPDATE ticket_orders SET pagada_en = NOW()');

        $ritmo = VentasCompartidas::estado($this->db, $evento)['ritmo'];

        $this->assertCount(30, $ritmo);
        $this->assertSame(['dia' => Dias::relativo(0), 'vendidas' => 3], $ritmo[29], 'la venta de recién es de hoy');
        $this->assertSame(3, array_sum(array_column($ritmo, 'vendidas')));
    }

    public function testElRitmoCortaEnLaMedianocheDeArgentina()
    {
        $evento = $this->evento($this->grupoId);
        $this->insertar('event_ticketing', ['link_id' => $evento, 'activo' => 1, 'capacidad' => 50, 'precio' => '1000.00']);

        // Un minuto antes y un minuto después del primer día del ritmo, en la
        // zona de la base.
        $primerDia = Dias::relativo(-29);
        $inicio = new \DateTime($primerDia . ' 00:00:00', new \DateTimeZone('America/Argentina/Buenos_Aires'));
        $inicio->setTimezone(new \DateTimeZone(date_default_timezone_get()));
        $antes = (clone $inicio)->modify('-1 minute')->format('Y-m-d H:i:s');
        $despues = (clone $inicio)->modify('+1 minute')->format('Y-m-d H:i:s');

        foreach (['RITMOANTES01' => [$antes, 5], 'RITMODESPU01' => [$despues, 2]] as $codigo => $datos) {
            $this->insertar('ticket_orders', [
                'codigo' => $codigo, 'link_id' => $evento, 'nombre' => 'Ana', 'email' => 'ana@test.local',
                'telefono' => '', 'cantidad' => $datos[1], 'precio_unitario' => 1000, 'total' => 1000 * $datos[1],
                'estado' => 'pagada', 'pagada_en' => $datos[0],
            ]);
        }

        $ritmo = VentasCompartidas::estado($this->db, $evento)['ritmo'];

        $this->assertSame(['dia' => $primerDia, 'vendidas' => 2], $ritmo[0]);
        $this->assertSame(2, array_sum(array_column($ritmo, 'vendidas')), 'lo de antes queda afuera');
    }
}
