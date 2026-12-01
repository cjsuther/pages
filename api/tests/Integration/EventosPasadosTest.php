<?php

namespace Tests\Integration;

use EntradasHandler;
use Tests\Support\Dias;
use Tests\Support\IntegracionTestCase;

/**
 * Llegar a las ventas de todos los eventos pasados de una página.
 *
 * El listado de "Ventas › Entradas" tenía un tope fijo de 200 eventos sin
 * forma de pedir los siguientes: una página con muchos shows vendidos perdía
 * los más viejos, y con ellos el acceso a sus compradores, sus devoluciones y
 * su Excel. Acá se arma una página con 150 shows ya pasados y se recorre el
 * listado de a tandas hasta el más viejo.
 */
class EventosPasadosTest extends IntegracionTestCase
{
    const PASADOS = 150;

    private $duenaId;
    private $paginaId;
    private $grupoId;

    /** @var int[] id de cada show pasado, del más reciente (0) al más viejo */
    private $pasados = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->duenaId = $this->usuario();
        $this->paginaId = $this->pagina($this->duenaId);
        $this->grupoId = $this->grupo($this->paginaId);
    }

    /** Un show con entradas a la venta y, si se pide, compras pagadas. */
    private function show($dias, $texto, $vendidas = 0)
    {
        $linkId = $this->evento($this->grupoId, ['text' => $texto, 'event_date' => Dias::relativo($dias)]);
        $this->insertar('event_ticketing', ['link_id' => $linkId, 'capacidad' => 100, 'precio' => 1000]);

        if ($vendidas > 0) {
            $this->insertar('ticket_orders', [
                'codigo' => substr(md5($linkId . $texto), 0, 12),
                'link_id' => $linkId,
                'nombre' => 'Ana',
                'email' => 'ana@test.local',
                'telefono' => '1100000000',
                'cantidad' => $vendidas,
                'precio_unitario' => 1000,
                'total' => 1000 * $vendidas,
                'estado' => 'pagada',
            ]);
        }

        return $linkId;
    }

    /** 150 shows pasados, uno por día hacia atrás; los pares vendieron. */
    private function muchosPasados()
    {
        for ($i = 0; $i < self::PASADOS; $i++) {
            $this->pasados[] = $this->show(-1 - $i, 'Pasado ' . $i, $i % 2 === 0 ? 2 : 0);
        }
    }

    private function listado(array $query, $userId = null)
    {
        return EntradasHandler::eventos($this->db,
            $this->get($query + ['page_id' => $this->paginaId], $this->user($userId ?: $this->duenaId)));
    }

    /** Pide tandas hasta que no haya más y devuelve todos los eventos. */
    private function recorrer(array $query)
    {
        $todos = [];
        $pagina = 1;

        do {
            $res = $this->listado($query + ['pagina' => $pagina]);
            $this->assertStatus(200, $res);
            $todos = array_merge($todos, $res->body['eventos']);
            $pagina++;
            $this->assertLessThan(20, $pagina, 'el listado tiene que terminar');
        } while ($res->body['hay_mas']);

        return [$todos, $res->body];
    }

    public function testSeLlegaHastaElEventoPasadoMasViejo()
    {
        $this->muchosPasados();
        $this->show(5, 'Próximo');

        list($eventos, $ultima) = $this->recorrer(['estado' => 'vencidos']);

        $this->assertSame(self::PASADOS, $ultima['total']);
        $this->assertCount(self::PASADOS, $eventos, 'ni uno menos');
        $this->assertSame($this->pasados, array_map('intval', array_column($eventos, 'id')),
            'del más reciente al más viejo, sin repetir ni saltear');
        $this->assertSame('Pasado 149', end($eventos)['text']);
    }

    public function testLaPrimeraTandaTraeLosMasRecientesYAvisaQueHayMas()
    {
        $this->muchosPasados();

        $res = $this->listado(['estado' => 'vencidos']);

        $this->assertCount(50, $res->body['eventos']);
        $this->assertSame('Pasado 0', $res->body['eventos'][0]['text']);
        $this->assertTrue($res->body['hay_mas']);
        $this->assertSame(150, $res->body['total']);
    }

    public function testSoloConVentasDejaAfueraLosQueNoVendieron()
    {
        $this->muchosPasados();

        list($eventos, $ultima) = $this->recorrer(['estado' => 'vencidos', 'con_ventas' => '1']);

        $this->assertSame(75, $ultima['total']);
        $this->assertCount(75, $eventos);

        foreach ($eventos as $evento) {
            $this->assertSame(2, $evento['vendidas']);
            $this->assertSame(2000.0, $evento['recaudado']);
        }
    }

    /** Se busca un show viejo por nombre sin recorrer el listado. */
    public function testElBuscadorEncuentraUnPasadoViejo()
    {
        $this->muchosPasados();

        $res = $this->listado(['estado' => 'vencidos', 'q' => 'Pasado 148']);

        $this->assertSame(1, $res->body['total']);
        $this->assertSame((int) $this->pasados[148], (int) $res->body['eventos'][0]['id']);
    }

    public function testLosProximosVanPrimeroElMasCercanoYSinLosPasados()
    {
        $this->show(-3, 'Ya fue', 1);
        $this->show(30, 'Dentro de un mes');
        $this->show(0, 'Hoy');
        $this->show(2, 'Pasado mañana');

        $res = $this->listado([]);

        $this->assertSame(['Hoy', 'Pasado mañana', 'Dentro de un mes'], array_column($res->body['eventos'], 'text'),
            'el de hoy no es pasado (fecha de Argentina)');
    }

    /** Las ventas de otra página no se suman a los eventos de esta. */
    public function testLosTotalesSonSoloDeEstaPagina()
    {
        $linkId = $this->show(-1, 'Propio', 3);

        $otraDuena = $this->usuario('otra@test.local', 'Otra');
        $otroGrupo = $this->grupo($this->pagina($otraDuena, 'otra-sala', 'Otra sala'));
        $ajeno = $this->evento($otroGrupo, ['text' => 'Ajeno', 'event_date' => Dias::relativo(-1)]);
        $this->insertar('event_ticketing', ['link_id' => $ajeno, 'capacidad' => 100, 'precio' => 1000]);
        $this->insertar('ticket_orders', [
            'codigo' => 'AJENO0000001', 'link_id' => $ajeno, 'nombre' => 'B', 'email' => 'b@test.local',
            'telefono' => '1', 'cantidad' => 5, 'precio_unitario' => 1000, 'total' => 5000, 'estado' => 'pagada',
        ]);

        $res = $this->listado(['estado' => 'todos']);

        $this->assertSame([$linkId], array_map('intval', array_column($res->body['eventos'], 'id')));
        $this->assertSame(3, $res->body['eventos'][0]['vendidas']);
    }

    // -------------------------------------------------------------- permisos

    public function testUnAdministradorDeLaPaginaVeLosPasados()
    {
        $this->show(-1, 'Pasado', 1);
        $admin = $this->usuario('admin@test.local', 'Admin');
        $this->insertar('page_admins', [
            'page_id' => $this->paginaId, 'user_id' => $admin, 'status' => 'accepted', 'invited_by' => $this->duenaId,
        ]);
        \Plataforma::olvidar();

        $res = $this->listado(['estado' => 'vencidos'], $admin);

        $this->assertStatus(200, $res);
        $this->assertSame(1, $res->body['total']);
    }

    public function testLaPlataformaVeLosPasadosDeCualquierPagina()
    {
        $this->show(-1, 'Pasado', 1);
        $plataforma = $this->usuario('plataforma@test', 'Plataforma');
        \Plataforma::olvidar();

        $this->assertStatus(200, $this->listado(['estado' => 'vencidos'], $plataforma));
    }

    public function testUnAdministradorPendienteNoVeNada()
    {
        $this->show(-1, 'Pasado', 1);
        $admin = $this->usuario('admin@test.local', 'Admin');
        $this->insertar('page_admins', [
            'page_id' => $this->paginaId, 'user_id' => $admin, 'status' => 'pending', 'invited_by' => $this->duenaId,
        ]);
        \Plataforma::olvidar();

        $this->assertStatus(403, $this->listado(['estado' => 'vencidos'], $admin));
    }

    public function testUnExtranoNoVeNada()
    {
        $this->show(-1, 'Pasado', 1);
        $otro = $this->usuario('otro@test.local', 'Otro');
        \Plataforma::olvidar();

        $this->assertStatus(403, $this->listado(['estado' => 'vencidos'], $otro));
    }
}
