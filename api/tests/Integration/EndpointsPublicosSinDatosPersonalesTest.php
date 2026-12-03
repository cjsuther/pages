<?php

namespace Tests\Integration;

use CarcajadaHandler;
use ClaveDeEvento;
use CompartirHandler;
use PublicHandler;
use Puerta;
use PuertaHandler;
use Request;
use SugerenciasHandler;
use Tests\Support\Dias;
use Tests\Support\IntegracionTestCase;
use Tests\Support\SinDatosPersonales;

/**
 * Cada endpoint público contra una MariaDB de verdad, con el esquema de
 * producción: la base tiene el mail, el teléfono y el nombre de quien organiza,
 * de quien sigue la página y de quien compró, y ninguna respuesta sin sesión
 * los devuelve. Como las consultas corren contra las tablas reales, un `p.*`
 * que mañana traiga una columna nueva con datos personales hace fallar esto.
 *
 * Los endpoints con link secreto (venta compartida, puerta) se prueban con una
 * clave válida: quien la tiene ve nombres de compradores en la puerta, que es
 * para lo que existe, pero nunca mails ni teléfonos.
 */
class EndpointsPublicosSinDatosPersonalesTest extends IntegracionTestCase
{
    use SinDatosPersonales;

    const MAIL_DUENA = 'duena@privado.test';
    const MAIL_CONTACTO = 'contacto@privado.test';
    const MAIL_SEGUIDOR = 'seguidor@privado.test';
    const MAIL_COMPRADOR = 'comprador@privado.test';
    const TELEFONO = '+5491155550000';

    private $paginaId;
    private $eventoId;
    private $productoId;
    private $showId;
    private $otraSalaId;

    protected function setUp(): void
    {
        parent::setUp();

        $duena = $this->usuario(self::MAIL_DUENA, 'Dueña Privada');
        $this->db->prepare('UPDATE users SET location_latitude = -34.6, location_longitude = -58.4, oauth_id = ? WHERE id = ?')
            ->execute(['google-123', $duena]);
        $this->paginaId = $this->pagina($duena, 'la-sala', 'La Sala');
        $this->db->prepare('UPDATE pages SET email_contacto = ?, description = ? WHERE id = ?')
            ->execute([self::MAIL_CONTACTO, 'Teatro en Almagro', $this->paginaId]);

        $eventos = $this->grupo($this->paginaId, 'eventos', 'Fechas');
        $this->eventoId = $this->evento($eventos, ['text' => 'Rock en La Sala', 'description' => 'Rock']);
        $this->evento($eventos, ['text' => 'Otro rock', 'event_date' => Dias::relativo(12)]);
        $this->insertar('event_ticketing', ['link_id' => $this->eventoId, 'activo' => 1, 'capacidad' => 50, 'precio' => '12000.00']);
        $this->insertar('ticket_orders', [
            'codigo' => 'ABC123', 'link_id' => $this->eventoId, 'nombre' => 'Compradora',
            'email' => self::MAIL_COMPRADOR, 'telefono' => self::TELEFONO,
            'cantidad' => 2, 'precio_unitario' => '12000.00', 'total' => '24000.00', 'estado' => 'pagada',
        ]);

        $links = $this->grupo($this->paginaId, 'links', 'Links');
        $this->insertar('links', ['group_id' => $links, 'url' => 'https://rezon.ar', 'text' => 'Web', 'position' => 0]);
        $this->insertar('page_socials', ['page_id' => $this->paginaId, 'red' => 'instagram', 'url' => 'https://instagram.com/lasala', 'position' => 0]);

        $productos = $this->grupo($this->paginaId, 'productos', 'Tienda');
        $this->productoId = $this->insertar('links', ['group_id' => $productos, 'url' => '', 'text' => 'Guía', 'position' => 0]);
        $this->insertar('digital_products', [
            'link_id' => $this->productoId, 'titulo' => 'Guía', 'page_id' => $this->paginaId, 'precio' => '2500.00',
            'archivo_ruta' => \ProductosDigitales::rutaNueva(), 'archivo_nombre' => 'guia.pdf', 'archivo_bytes' => 10,
            'archivo_tipo' => 'application/pdf',
        ]);

        // Una persona que sigue la página con su propia página, y otra sin.
        $conPagina = $this->usuario('otra@privado.test', 'Otra Persona');
        $this->otraSalaId = $this->pagina($conPagina, 'otra-sala', 'Otra Sala');
        $this->insertar('page_followers', ['user_id' => $conPagina, 'page_id' => $this->paginaId]);
        $sinPagina = $this->usuario(self::MAIL_SEGUIDOR, 'Seguidor Privado');
        $this->insertar('page_followers', ['user_id' => $sinPagina, 'page_id' => $this->paginaId]);

        $ciclo = $this->insertar('carcajada_ciclos', ['nombre' => 'JaJaJaJueves', 'slug' => 'jajajajueves']);
        $this->showId = $this->insertar('carcajada_shows', [
            'ciclo_id' => $ciclo, 'fecha' => Dias::relativo(0), 'hora' => '21:00:00', 'lugar' => 'El Bar',
        ]);
        $comediante = $this->insertar('carcajada_comediantes', [
            'user_id' => $duena, 'page_id' => $this->paginaId, 'nombre' => 'Pepa', 'instagram' => 'pepa',
        ]);
        $this->insertar('carcajada_lineup', ['show_id' => $this->showId, 'comediante_id' => $comediante, 'orden' => 1]);
    }

    private function sinDatos($res)
    {
        $this->assertStatus(200, $res);
        $this->assertSinDatosPersonales($res->body, [
            self::MAIL_DUENA, self::MAIL_CONTACTO, self::MAIL_SEGUIDOR, self::MAIL_COMPRADOR, 'otra@privado.test',
            self::TELEFONO, 'Dueña Privada', 'Seguidor Privado', 'Otra Persona', 'google-123',
        ]);

        return $res->body;
    }

    public function testPage()
    {
        $cuerpo = $this->sinDatos(PublicHandler::page($this->db, $this->get(['slug' => 'la-sala'])));

        $this->assertSame('La Sala', $cuerpo['page']['title']);
        $this->assertSame(2, $cuerpo['page']['follower_count']);
        $this->assertCount(3, $cuerpo['page']['groups']);
    }

    public function testEvent()
    {
        $cuerpo = $this->sinDatos(PublicHandler::event($this->db, $this->get(['id' => (string) $this->eventoId])));

        $this->assertSame('Rock en La Sala', $cuerpo['event']['text']);
    }

    /**
     * La página propia del evento muestra quién lo hace con quién: la
     * colaboración aceptada sale con lo público de su página, la pendiente
     * no sale, y ninguna trae el mail ni el id de quien la maneja.
     */
    public function testEventTraeLosColaboradoresAceptadosSinLosPendientes()
    {
        $this->insertar('event_collaborations', [
            'link_id' => $this->eventoId, 'collaborator_page_id' => $this->otraSalaId,
            'requester_page_id' => $this->paginaId, 'status' => 'accepted',
        ]);
        $pendiente = $this->pagina($this->usuario('pendiente@privado.test', 'Persona Pendiente'), 'sala-pendiente', 'Sala Pendiente');
        $this->insertar('event_collaborations', [
            'link_id' => $this->eventoId, 'collaborator_page_id' => $pendiente,
            'requester_page_id' => $this->paginaId, 'status' => 'pending',
        ]);

        $res = PublicHandler::event($this->db, $this->get(['id' => (string) $this->eventoId]));
        $cuerpo = $this->sinDatos($res);
        $this->assertSinDatosPersonales($cuerpo, ['pendiente@privado.test', 'Persona Pendiente', 'Sala Pendiente']);

        $this->assertSame([[
            'page_id' => $this->otraSalaId,
            'page_title' => 'Otra Sala',
            'page_slug' => 'otra-sala',
            'page_image' => null,
        ]], $cuerpo['event']['collaborators']);
    }

    public function testProducto()
    {
        $cuerpo = $this->sinDatos(PublicHandler::producto($this->db, $this->get(['id' => (string) $this->productoId])));

        $this->assertSame('Guía', $cuerpo['producto']['text']);
    }

    public function testEvents()
    {
        $cuerpo = $this->sinDatos(PublicHandler::events($this->db, $this->get()));

        $this->assertCount(2, $cuerpo['events']);
        $this->assertSame('La Sala', $cuerpo['events'][0]['page_title']);
    }

    public function testFollowers()
    {
        $cuerpo = $this->sinDatos(PublicHandler::followers($this->db, $this->get(['page_id' => (string) $this->paginaId])));

        $this->assertCount(2, $cuerpo['followers']);
        $slugs = array_column($cuerpo['followers'], 'page_slug');
        sort($slugs);
        // Quien no tiene página aparece igual, pero sin nada que lo identifique.
        $this->assertSame([null, 'otra-sala'], $slugs);
    }

    public function testRecentPages()
    {
        $cuerpo = $this->sinDatos(PublicHandler::recentPages($this->db, $this->get()));

        $slugs = array_column($cuerpo['pages'], 'url_slug');
        sort($slugs);
        $this->assertSame(['la-sala', 'otra-sala'], $slugs);
    }

    public function testRecentEvents()
    {
        $cuerpo = $this->sinDatos(PublicHandler::recentEvents($this->db, $this->get()));

        $this->assertSame(['Rock en La Sala', 'Otro rock'], array_column($cuerpo['events'], 'text'));
        $this->assertSame('la-sala', $cuerpo['events'][0]['page_slug']);
    }

    public function testSearch()
    {
        $cuerpo = $this->sinDatos(PublicHandler::search($this->db, $this->get(['q' => 'rock'])));

        $this->assertSame(['event', 'event'], array_column($cuerpo['results'], 'type'));

        $cuerpo = $this->sinDatos(PublicHandler::search($this->db, $this->get(['q' => 'Sala'])));
        $this->assertContains('page', array_column($cuerpo['results'], 'type'));
    }

    public function testCostos()
    {
        $this->sinDatos(PublicHandler::costos($this->db, $this->get()));
    }

    public function testSugerencias()
    {
        $cuerpo = $this->sinDatos(SugerenciasHandler::listar($this->db, $this->get(['tipo' => 'evento', 'id' => (string) $this->eventoId])));
        $this->assertNotEmpty($cuerpo['sugerencias']);

        $this->sinDatos(SugerenciasHandler::listar($this->db, $this->get(['tipo' => 'producto', 'id' => (string) $this->productoId])));
    }

    public function testCarcajadaHoy()
    {
        $cuerpo = $this->sinDatos(CarcajadaHandler::hoy($this->db, $this->get()));
        $this->assertSame('Pepa', $cuerpo['comediantes'][0]['nombre']);

        $this->sinDatos(CarcajadaHandler::hoy($this->db, $this->get(['id' => (string) $this->showId])));
    }

    public function testVentaCompartida()
    {
        $clave = ClaveDeEvento::generar($this->db, $this->eventoId, ClaveDeEvento::VENTAS);

        $cuerpo = $this->sinDatos(CompartirHandler::venta($this->db, new Request('POST', ['clave' => $clave])));
        $this->assertSame('Rock en La Sala', $cuerpo['evento']['text']);

        $this->sinDatos(CompartirHandler::vistaPrevia($this->db, $this->get(['clave' => $clave])));
    }

    public function testPuerta()
    {
        $clave = Puerta::generarClave($this->db, $this->eventoId);

        $cuerpo = $this->sinDatos(PuertaHandler::puerta($this->db, new Request('POST', ['clave' => $clave])));
        // La puerta ve a quién deja pasar, por nombre: es para lo que existe.
        $this->assertSame('Compradora', $cuerpo['ordenes'][0]['nombre']);

        $this->sinDatos(PuertaHandler::puerta($this->db, new Request('POST', ['clave' => $clave, 'accion' => 'mirar', 'codigo' => 'ABC123'])));
    }
}
