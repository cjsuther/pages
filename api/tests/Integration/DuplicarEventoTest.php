<?php

namespace Tests\Integration;

use ClaveDeEvento;
use DuplicarEvento;
use LinksHandler;
use NotificationsHandler;
use PagesHandler;
use PublicHandler;
use Tests\Support\Dias;
use Tests\Support\IntegracionTestCase;

/**
 * Duplicar un evento contra una MariaDB de verdad.
 *
 * Lo que se cuida: que la copia se lleve toda la configuración de venta —con
 * plano y tipos— y nada de lo que pasó en el original (compras, lugares
 * ocupados, clientes, colaboraciones, avisos), y que no se publique hasta que
 * alguien le ponga la fecha.
 */
class DuplicarEventoTest extends IntegracionTestCase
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

    // ============================================================ fixtures

    private function plano()
    {
        return json_encode([
            'ancho' => 10, 'alto' => 6,
            'elementos' => [
                ['tipo' => 'fila', 'nombre' => 'A', 'butacas' => 4, 'desde' => 1, 'x' => 0, 'y' => 0, 'tipoEntrada' => 'platea'],
                ['tipo' => 'fila', 'nombre' => 'B', 'butacas' => 4, 'desde' => 1, 'x' => 0, 'y' => 1, 'tipoEntrada' => 'promo'],
            ],
        ]);
    }

    private function tipos()
    {
        return json_encode([
            ['id' => 'platea', 'nombre' => 'Platea', 'precio' => 8000, 'personas' => 1, 'cupo' => null],
            ['id' => 'promo', 'nombre' => '2x1', 'precio' => 12000, 'personas' => 2, 'cupo' => 3],
        ]);
    }

    /** Un show pasado con plano, tipos, compras y todo lo que deja haber vendido. */
    private function showConHistoria(array $datos = [])
    {
        $linkId = $this->evento($this->grupoId, array_merge([
            'text' => 'Noche de Tango',
            'url' => 'https://otra.boleteria/tango',
            'url_text' => 'Comprar',
            'image_url' => 'https://rezonar.test/api/uploads/afiche-tango.jpg',
            'description' => 'Con orquesta en vivo',
            'event_date' => Dias::relativo(-7),
            'event_time' => '21:30:00',
            'event_address' => 'Av. Corrientes 1234, CABA',
            'event_latitude' => -34.6037,
            'event_longitude' => -58.3816,
            'event_maps_url' => 'https://maps.google.com/?q=tango',
            'precio_desde' => 8000,
            'position' => 3,
            'origen' => 'niceto',
            'origen_id' => 'tango-123',
            'campos_editados' => '["text"]',
        ], $datos));

        $this->insertar('event_ticketing', [
            'link_id' => $linkId, 'activo' => 1, 'capacidad' => 8, 'precio' => '8000.00', 'moneda' => 'ARS',
            'max_por_compra' => 4, 'max_invitados' => 6, 'cargos_al_comprador' => 1,
            'tipos' => $this->tipos(), 'plano' => $this->plano(),
        ]);

        $recordId = $this->insertar('event_records', [
            'link_id' => $linkId, 'page_id' => $this->paginaId, 'titulo' => 'Noche de Tango',
        ]);

        $ordenId = $this->insertar('ticket_orders', [
            'codigo' => 'TANGO0000001', 'link_id' => $linkId, 'record_id' => $recordId,
            'nombre' => 'Ana', 'email' => 'ana@test.local', 'telefono' => '',
            'cantidad' => 2, 'ingresadas' => 1, 'precio_unitario' => 8000, 'total' => 16000, 'estado' => 'pagada',
        ]);
        $this->insertar('ticket_order_items', [
            'order_id' => $ordenId, 'tipo' => 'platea', 'nombre' => 'Platea', 'precio_unitario' => 8000, 'cantidad' => 2,
        ]);
        $this->insertar('ticket_order_lugares', ['order_id' => $ordenId, 'link_id' => $linkId, 'lugar' => 'f:A:1']);
        $this->insertar('ticket_order_lugares', ['order_id' => $ordenId, 'link_id' => $linkId, 'lugar' => 'f:A:2']);
        // Una reserva y un invitado, que también son compras.
        $this->insertar('ticket_orders', [
            'codigo' => 'TANGO0000002', 'link_id' => $linkId, 'nombre' => 'Beto', 'email' => 'beto@test.local',
            'telefono' => '', 'cantidad' => 1, 'precio_unitario' => 8000, 'total' => 8000, 'estado' => 'reservada',
        ]);
        $this->insertar('ticket_orders', [
            'codigo' => 'TANGO0000003', 'link_id' => $linkId, 'origen' => 'invitado', 'nombre' => 'Caro',
            'email' => 'caro@test.local', 'telefono' => '', 'cantidad' => 1, 'precio_unitario' => 0, 'total' => 0,
            'estado' => 'pagada',
        ]);

        ClaveDeEvento::generar($this->db, $linkId, ClaveDeEvento::PUERTA);
        ClaveDeEvento::generar($this->db, $linkId, ClaveDeEvento::VENTAS);

        $otraDuena = $this->usuario('otra@test.local', 'Otra');
        $otraPagina = $this->pagina($otraDuena, 'otra-sala', 'Otra Sala');
        $this->insertar('event_collaborations', [
            'link_id' => $linkId, 'requester_page_id' => $this->paginaId, 'collaborator_page_id' => $otraPagina,
            'collaborator_group_id' => $this->grupo($otraPagina), 'status' => 'accepted',
        ]);
        $this->insertar('notifications', [
            'user_id' => $otraDuena, 'page_id' => $this->paginaId, 'link_id' => $linkId,
            'title' => 'Nuevo evento', 'message' => 'Noche de Tango', 'type' => 'new_event',
        ]);
        $this->insertar('image_uploads', [
            'token_hash' => str_repeat('a', 64), 'user_id' => $this->duenaId, 'link_id' => $linkId,
            'expira_en' => date('Y-m-d H:i:s', time() + 3600),
        ]);

        return $linkId;
    }

    private function duplicar($linkId, $userId = null)
    {
        return LinksHandler::duplicar($this->db, $this->post([], $this->user($userId ?: $this->duenaId), ['id' => $linkId]));
    }

    private function cuantos($tabla, $linkId)
    {
        return (int) $this->valor("SELECT COUNT(*) FROM `$tabla` WHERE link_id = ?", [$linkId]);
    }

    /** Las tablas del esquema real que tienen una columna link_id. */
    private function tablasConLinkId()
    {
        $tablas = [];

        foreach (self::esquema() as $tabla => $columnas) {
            if (array_key_exists('link_id', $columnas)) {
                $tablas[] = $tabla;
            }
        }

        sort($tablas);

        return $tablas;
    }

    private function idsPublicos()
    {
        $res = PublicHandler::page($this->db, $this->get(['slug' => 'la-sala']));
        $this->assertStatus(200, $res);

        $ids = [];
        foreach ($res->body['page']['groups'] as $grupo) {
            foreach ($grupo['links'] as $link) {
                $ids[] = (int) $link['id'];
            }
        }

        return $ids;
    }

    private function delEditor($linkId)
    {
        $res = PagesHandler::detail($this->db, $this->get(['id' => $this->paginaId], $this->user($this->duenaId)));
        $this->assertStatus(200, $res);

        foreach ($res->body['page']['groups'] as $grupo) {
            foreach ($grupo['links'] as $link) {
                if ((int) $link['id'] === (int) $linkId) {
                    return $link;
                }
            }
        }

        return null;
    }

    // ============================================================== tests

    /**
     * Cada tabla que cuelga de un evento y cada columna de links y de
     * event_ticketing tiene que estar decidida en DuplicarEvento. Una nueva
     * sin decidir hace fallar esto, antes de que la copia la ignore callada.
     */
    public function testTodaTablaYColumnaDelEventoTieneDecididoSiSeCopia()
    {
        $esquema = self::esquema();

        $clasificadas = array_keys(DuplicarEvento::TABLAS);
        sort($clasificadas);
        $this->assertSame($this->tablasConLinkId(), $clasificadas, 'Tablas con link_id sin decidir (o que ya no existen) en DuplicarEvento::TABLAS');

        $deLinks = array_merge(DuplicarEvento::COLUMNAS_COPIADAS, array_keys(DuplicarEvento::COLUMNAS_NO_COPIADAS));
        sort($deLinks);
        $enLaBase = array_keys($esquema['links']);
        sort($enLaBase);
        $this->assertSame($enLaBase, $deLinks, 'Columnas de links sin decidir en DuplicarEvento');

        $deVenta = array_merge(DuplicarEvento::VENTA_COPIADA, array_keys(DuplicarEvento::VENTA_NO_COPIADA));
        sort($deVenta);
        $enLaBase = array_keys($esquema['event_ticketing']);
        sort($enLaBase);
        $this->assertSame($enLaBase, $deVenta, 'Columnas de event_ticketing sin decidir en DuplicarEvento');
    }

    public function testLaCopiaSeLlevaElEventoYSuVentaConPlanoYTipos()
    {
        $original = $this->showConHistoria();

        $res = $this->duplicar($original);

        $this->assertStatus(201, $res);
        $copia = (int) $res->body['link']['id'];
        $this->assertNotSame($original, $copia);

        $antes = $this->fila('SELECT * FROM links WHERE id = ?', [$original]);
        $despues = $this->fila('SELECT * FROM links WHERE id = ?', [$copia]);

        foreach (DuplicarEvento::COLUMNAS_COPIADAS as $columna) {
            if ($columna !== 'text') {
                $this->assertSame($antes[$columna], $despues[$columna], "links.$columna");
            }
        }
        $this->assertSame((int) $this->grupoId, (int) $despues['group_id'], 'mismo grupo, misma página');
        $this->assertSame('Copia de Noche de Tango', $despues['text']);
        $this->assertNull($despues['event_date'], 'la fecha queda para completar');
        $this->assertNull($despues['origen']);
        $this->assertNull($despues['origen_id']);
        $this->assertNull($despues['campos_editados']);

        $ventaAntes = $this->fila('SELECT * FROM event_ticketing WHERE link_id = ?', [$original]);
        $ventaDespues = $this->fila('SELECT * FROM event_ticketing WHERE link_id = ?', [$copia]);
        $this->assertNotNull($ventaDespues);
        foreach (DuplicarEvento::VENTA_COPIADA as $columna) {
            $this->assertSame($ventaAntes[$columna], $ventaDespues[$columna], "event_ticketing.$columna");
        }
        $this->assertSame($this->plano(), $ventaDespues['plano']);
        $this->assertSame($this->tipos(), $ventaDespues['tipos']);
        $this->assertSame('1', (string) $ventaDespues['cargos_al_comprador']);
    }

    public function testNoSeCopiaNadaDeLoQuePasoEnElOriginal()
    {
        $original = $this->showConHistoria();
        $tablas = array_diff($this->tablasConLinkId(), ['event_ticketing', 'event_access_links']);
        $antes = [];
        foreach ($tablas as $tabla) {
            $antes[$tabla] = $this->cuantos($tabla, $original);
        }

        $copia = (int) $this->duplicar($original)->body['link']['id'];

        foreach ($tablas as $tabla) {
            $this->assertSame(0, $this->cuantos($tabla, $copia), "$tabla no se copia");
            $this->assertSame($antes[$tabla], $this->cuantos($tabla, $original), "$tabla del original queda igual");
        }
        // Las compras que no tienen link_id propio cuelgan de las órdenes del original.
        $this->assertSame(0, (int) $this->valor(
            'SELECT COUNT(*) FROM ticket_order_items i JOIN ticket_orders o ON o.id = i.order_id WHERE o.link_id = ?',
            [$copia]
        ));
        $this->assertSame(3, $this->cuantos('ticket_orders', $original));
        $this->assertSame(2, $this->cuantos('ticket_order_lugares', $original), 'los lugares ocupados siguen en el original');
    }

    public function testLosLinksDePuertaYDeVentaDeLaCopiaTienenOtraClave()
    {
        $original = $this->showConHistoria();
        $puertaOriginal = ClaveDeEvento::clave($this->db, $original, ClaveDeEvento::PUERTA);
        $ventasOriginal = ClaveDeEvento::clave($this->db, $original, ClaveDeEvento::VENTAS);

        $copia = (int) $this->duplicar($original)->body['link']['id'];

        foreach ([ClaveDeEvento::PUERTA => $puertaOriginal, ClaveDeEvento::VENTAS => $ventasOriginal] as $tipo => $vieja) {
            $nueva = ClaveDeEvento::clave($this->db, $copia, $tipo);

            $this->assertNotNull($nueva, "la copia tiene link de $tipo");
            $this->assertNotSame($vieja, $nueva);
            $this->assertSame($original, (int) ClaveDeEvento::evento($this->db, $vieja, $tipo)['id'], 'la clave vieja sigue abriendo el original');
            $this->assertSame($copia, (int) ClaveDeEvento::evento($this->db, $nueva, $tipo)['id']);
        }
    }

    public function testUnEventoSinVentaNiClavesSeDuplicaIgual()
    {
        $original = $this->evento($this->grupoId, ['text' => 'Feria', 'event_latitude' => -34.6, 'event_longitude' => -58.4]);

        $res = $this->duplicar($original);

        $this->assertStatus(201, $res);
        $copia = (int) $res->body['link']['id'];
        $this->assertSame(0, $this->cuantos('event_ticketing', $copia));
        $this->assertSame(0, $this->cuantos('event_access_links', $copia));
    }

    /**
     * Sin fecha, la copia no sale en la página ni dispara avisos aunque el
     * original sea futuro; en el editor sí, entre los próximos. Recién cuando
     * se guarda con fecha se publica.
     */
    public function testLaCopiaNoSePublicaHastaQueSeGuardaConFecha()
    {
        $seguidora = $this->usuario('fan@test.local', 'Fan');
        $this->insertar('page_followers', ['user_id' => $seguidora, 'page_id' => $this->paginaId, 'notify_all_events' => 1]);
        $original = $this->showConHistoria(['event_date' => Dias::relativo(10)]);

        $copia = (int) $this->duplicar($original)->body['link']['id'];

        $this->assertContains($original, $this->idsPublicos());
        $this->assertNotContains($copia, $this->idsPublicos(), 'sin fecha no sale en la página');
        NotificationsHandler::procesarEventosNuevos($this->db);
        $this->assertSame(0, $this->cuantos('notifications', $copia), 'sin fecha no se avisa a nadie');

        $enElEditor = $this->delEditor($copia);
        $this->assertNotNull($enElEditor, 'el editor la muestra');
        $this->assertEmpty($enElEditor['event_due'], 'y no entre los pasados');

        $res = LinksHandler::detail($this->db, $this->put(
            ['event_date' => Dias::relativo(40), 'text' => 'Noche de Tango II'],
            $this->user($this->duenaId),
            ['id' => $copia]
        ));
        $this->assertStatus(200, $res);

        $this->assertContains($copia, $this->idsPublicos(), 'con fecha ya se publica');
        NotificationsHandler::procesarEventosNuevos($this->db);
        $this->assertSame(1, $this->cuantos('notifications', $copia), 'y el aviso diario la toma como evento nuevo');
    }

    public function testUnAdministradorDeLaPaginaPuedeDuplicar()
    {
        $original = $this->showConHistoria();
        $admin = $this->usuario('admin@test.local', 'Admin');
        $this->insertar('page_admins', ['page_id' => $this->paginaId, 'user_id' => $admin, 'status' => 'accepted']);

        $this->assertStatus(201, $this->duplicar($original, $admin));
    }

    public function testLaPlataformaPuedeDuplicar()
    {
        $original = $this->showConHistoria();
        $plataforma = $this->usuario('plataforma@test', 'Plataforma');

        $this->assertStatus(201, $this->duplicar($original, $plataforma));
    }

    public function testQuienNoAdministraLaPaginaNoPuedeDuplicarNiEnterarseDelEvento()
    {
        $original = $this->showConHistoria();
        $ajena = $this->usuario('ajena@test.local', 'Ajena');
        $pendiente = $this->usuario('pendiente@test.local', 'Pendiente');
        $this->insertar('page_admins', ['page_id' => $this->paginaId, 'user_id' => $pendiente, 'status' => 'pending']);
        $links = (int) $this->valor('SELECT COUNT(*) FROM links');

        $this->assertStatus(404, $this->duplicar($original, $ajena));
        $this->assertStatus(404, $this->duplicar($original, $pendiente));
        $this->assertSame($links, (int) $this->valor('SELECT COUNT(*) FROM links'));
    }

    public function testUnLinkQueNoEsEventoNoSeDuplica()
    {
        $grupoDeLinks = $this->grupo($this->paginaId, 'links', 'Links');
        $link = $this->insertar('links', ['group_id' => $grupoDeLinks, 'url' => 'https://rezon.ar', 'text' => 'Web', 'position' => 0]);

        $this->assertStatus(400, $this->duplicar($link));
        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM links'));
    }
}
