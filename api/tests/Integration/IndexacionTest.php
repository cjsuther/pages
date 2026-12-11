<?php

namespace Tests\Integration;

use IndexacionHandler;
use ProductosDigitales;
use Tests\Support\Dias;
use Tests\Support\IntegracionTestCase;

/**
 * Lo que leen los buscadores y los bots de IA —la ficha de index.php, el
 * sitemap y llms.txt— contra la base de verdad (docs/INDEXACION.md).
 *
 * Lo importante es lo que NO sale: eventos pasados en los listados, productos
 * ocultos, cursos en borrador, mails de usuarios, de contacto o de quien
 * compró, teléfonos y el pixel de la página.
 */
class IndexacionTest extends IntegracionTestCase
{
    const MAIL_DUENA = 'duena@privado.test';
    const MAIL_CONTACTO = 'contacto@privado.test';
    const MAIL_COMPRADORA = 'compradora@privado.test';
    const TELEFONO = '1155556666';
    const PIXEL = '998877665544';

    private $paginaId;
    private $futuro;
    private $pasado;
    private $colaborado;
    private $producto;
    private $oculto;
    private $cursoBorrador;
    private $cursoPublicado;

    protected function setUp(): void
    {
        parent::setUp();

        $duena = $this->usuario(self::MAIL_DUENA, 'Dueña Privada');
        $this->paginaId = $this->insertar('pages', [
            'user_id' => $duena, 'title' => 'La Sala', 'url_slug' => 'la-sala',
            'description' => 'Comedia en Palermo.', 'email_contacto' => self::MAIL_CONTACTO,
            'meta_pixel_id' => self::PIXEL, 'dominio' => 'lasala.com.ar',
        ]);

        $this->insertar('page_socials', ['page_id' => $this->paginaId, 'red' => 'instagram', 'url' => 'https://instagram.com/lasala', 'position' => 0]);
        $this->insertar('page_socials', ['page_id' => $this->paginaId, 'red' => 'email', 'url' => 'mailto:' . self::MAIL_CONTACTO, 'position' => 1]);
        $this->insertar('page_socials', ['page_id' => $this->paginaId, 'red' => 'whatsapp', 'url' => 'https://wa.me/' . self::TELEFONO, 'position' => 2]);

        $links = $this->grupo($this->paginaId, 'links', 'Links');
        $this->insertar('links', ['group_id' => $links, 'url' => 'https://open.spotify.com/lasala', 'text' => 'Spotify', 'position' => 0]);
        $this->insertar('links', ['group_id' => $links, 'url' => 'tel:' . self::TELEFONO, 'text' => 'Llamanos', 'position' => 1]);

        $fechas = $this->grupo($this->paginaId);
        $this->futuro = $this->evento($fechas, [
            'text' => 'Noche de stand up', 'event_date' => Dias::relativo(10),
            'event_latitude' => -34.5859, 'event_longitude' => -58.4372,
        ]);
        $this->insertar('event_ticketing', ['link_id' => $this->futuro, 'activo' => 1, 'capacidad' => 50, 'precio' => '12000.00']);
        $this->insertar('ticket_orders', [
            'codigo' => 'ABC123', 'link_id' => $this->futuro, 'nombre' => 'Compradora Privada',
            'email' => self::MAIL_COMPRADORA, 'telefono' => self::TELEFONO,
            'cantidad' => 2, 'precio_unitario' => '12000.00', 'total' => '24000.00', 'estado' => 'pagada',
        ]);
        $this->pasado = $this->evento($fechas, ['text' => 'Show que ya pasó', 'event_date' => Dias::relativo(-3)]);

        // Un evento de otra página en el que La Sala colabora.
        $otra = $this->pagina($this->usuario('otra@privado.test', 'Otra Persona'), 'el-club', 'El Club');
        $this->colaborado = $this->evento($this->grupo($otra), ['text' => 'Fiesta en El Club', 'event_date' => Dias::relativo(20)]);
        $this->insertar('event_collaborations', [
            'link_id' => $this->colaborado, 'requester_page_id' => $otra, 'collaborator_page_id' => $this->paginaId,
            'collaborator_group_id' => $fechas, 'status' => 'accepted',
        ]);

        $tienda = $this->grupo($this->paginaId, 'productos', 'Tienda');
        $this->producto = $this->productoDigital($tienda, 'Guía de la sala');
        $this->oculto = $this->productoDigital($tienda, 'Producto oculto', ['oculto' => 1]);
        $this->cursoBorrador = $this->curso($tienda, 'Curso en borrador', 'borrador');
        $this->cursoPublicado = $this->curso($tienda, 'Curso publicado', 'publicado');
    }

    private function productoDigital($grupo, $titulo, array $extra = [])
    {
        $id = $this->insertar('links', ['group_id' => $grupo, 'url' => '', 'text' => $titulo, 'position' => 0]);
        $this->insertar('digital_products', array_merge([
            'link_id' => $id, 'titulo' => $titulo, 'page_id' => $this->paginaId, 'precio' => '2500.00',
            'archivo_ruta' => ProductosDigitales::rutaNueva(), 'archivo_nombre' => 'guia.pdf', 'archivo_bytes' => 10,
            'archivo_tipo' => 'application/pdf',
        ], $extra));

        return $id;
    }

    private function curso($grupo, $titulo, $estado)
    {
        $id = $this->insertar('links', ['group_id' => $grupo, 'url' => '', 'text' => $titulo, 'position' => 0]);
        $productoId = $this->insertar('digital_products', [
            'link_id' => $id, 'titulo' => $titulo, 'page_id' => $this->paginaId, 'precio' => '9000.00', 'tipo' => 'curso',
        ]);
        $this->insertar('courses', [
            'page_id' => $this->paginaId, 'product_id' => $productoId, 'slug' => 'curso-' . $id,
            'titulo' => $titulo, 'estado' => $estado,
        ]);

        return $id;
    }

    /** Ningún dato personal sembrado puede aparecer en $texto. */
    private function assertSinPrivados($texto)
    {
        foreach ([self::MAIL_DUENA, self::MAIL_CONTACTO, self::MAIL_COMPRADORA, 'otra@privado.test',
            'Compradora Privada', 'Dueña Privada', 'Otra Persona', self::TELEFONO, self::PIXEL,
            'archivo_ruta', 'guia.pdf'] as $privado) {
            $this->assertStringNotContainsString($privado, $texto);
        }
    }

    // ----------------------------------------------------------------- ficha

    public function testLaFichaDeLaPaginaTraeLoPublicoYNadaPrivado()
    {
        $res = IndexacionHandler::ficha($this->db, $this->get(['slug' => 'la-sala']));
        $this->assertStatus(200, $res);
        $ficha = $res->body['ficha'];
        $todo = json_encode($ficha, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->assertSame('La Sala | Rezonar', $ficha['titulo']);
        $this->assertStringContainsString('/evento/' . $this->futuro . '">Noche de stand up</a>', $ficha['cuerpo']);
        $this->assertStringContainsString('/evento/' . $this->colaborado . '">Fiesta en El Club</a>', $ficha['cuerpo']);
        $this->assertStringContainsString('organiza <a href="https://frontend.test/el-club">El Club</a>', $ficha['cuerpo']);
        $this->assertStringContainsString('Spotify', $ficha['cuerpo']);
        $this->assertStringContainsString('/producto/' . $this->producto . '"', $ficha['cuerpo']);
        $this->assertStringContainsString('/producto/' . $this->cursoPublicado . '"', $ficha['cuerpo']);
        $this->assertStringContainsString('https://instagram.com/lasala', $todo);

        $this->assertStringNotContainsString('Show que ya pasó', $todo);
        $this->assertStringNotContainsString('Producto oculto', $todo);
        $this->assertStringNotContainsString('Curso en borrador', $todo);
        $this->assertSinPrivados($todo);

        $eventos = array_values(array_filter($ficha['jsonld']['@graph'], function ($n) {
            return $n['@type'] === 'Event';
        }));
        $this->assertSame(['Noche de stand up', 'Fiesta en El Club'], array_column($eventos, 'name'));
    }

    public function testLaFichaPorDominioPropioEsLaMismaPagina()
    {
        $res = IndexacionHandler::ficha($this->db, $this->get(['dominio' => 'www.lasala.com.ar']));

        $this->assertStatus(200, $res);
        $this->assertSame('la-sala', $res->body['ficha']['slug']);
        $this->assertSame('https://frontend.test/la-sala', $res->body['ficha']['canonical']);
    }

    public function testLaFichaDelEventoQueVendeEntradas()
    {
        $res = IndexacionHandler::ficha($this->db, $this->get(['evento' => (string) $this->futuro]));
        $this->assertStatus(200, $res);
        $ficha = $res->body['ficha'];
        $ld = $ficha['jsonld'];

        $this->assertSame('Noche de stand up | La Sala', $ficha['titulo']);
        $this->assertSame(Dias::relativo(10) . 'T21:00:00-03:00', $ld['startDate']);
        $this->assertSame(-34.5859, $ld['location']['geo']['latitude']);
        $this->assertSame('https://frontend.test/evento/' . $this->futuro, $ld['offers']['url']);
        $this->assertSame(12000.0, $ld['offers']['price']);
        $this->assertSame('https://schema.org/InStock', $ld['offers']['availability']);
        $this->assertSinPrivados(json_encode($ficha, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** Un evento pasado sigue teniendo su ficha: la dirección no deja de andar. */
    public function testUnEventoPasadoTieneFichaPeroNoEstaEnLosListados()
    {
        $this->assertStatus(200, IndexacionHandler::ficha($this->db, $this->get(['evento' => (string) $this->pasado])));

        $sitemap = IndexacionHandler::sitemap($this->db, $this->get(['tipo' => 'eventos']))->raw;
        $this->assertStringNotContainsString('/evento/' . $this->pasado . '<', $sitemap);
    }

    /** Un link que no es un evento (un producto) no tiene ficha de evento. */
    public function testUnProductoNoEsUnEvento()
    {
        $this->assertSame(404, IndexacionHandler::ficha($this->db, $this->get(['evento' => (string) $this->producto]))->status);
    }

    // --------------------------------------------------------------- sitemap

    public function testElSitemap()
    {
        $indice = IndexacionHandler::sitemap($this->db, $this->get())->raw;
        $this->assertStringContainsString('/sitemap-paginas.xml<', $indice);
        $this->assertStringContainsString('/sitemap-eventos.xml<', $indice);
        $this->assertStringContainsString('/sitemap-productos.xml<', $indice);

        $paginas = IndexacionHandler::sitemap($this->db, $this->get(['tipo' => 'paginas']))->raw;
        $this->assertStringContainsString('<loc>https://frontend.test/la-sala</loc><lastmod>', $paginas);
        $this->assertStringContainsString('<loc>https://frontend.test/el-club</loc>', $paginas);

        $eventos = IndexacionHandler::sitemap($this->db, $this->get(['tipo' => 'eventos']))->raw;
        $this->assertStringContainsString('/evento/' . $this->futuro . '<', $eventos);
        $this->assertStringContainsString('/evento/' . $this->colaborado . '<', $eventos);

        $productos = IndexacionHandler::sitemap($this->db, $this->get(['tipo' => 'productos']))->raw;
        $this->assertStringContainsString('/producto/' . $this->producto . '<', $productos);
        $this->assertStringContainsString('/producto/' . $this->cursoPublicado . '<', $productos);
        $this->assertStringNotContainsString('/producto/' . $this->oculto . '<', $productos);
        $this->assertStringNotContainsString('/producto/' . $this->cursoBorrador . '<', $productos);

        foreach ([$indice, $paginas, $eventos, $productos] as $xml) {
            $this->assertNotFalse(simplexml_load_string($xml));
            $this->assertSinPrivados($xml);
        }
    }

    // ------------------------------------------------------------------ llms

    public function testLlmsYLlmsCompleto()
    {
        $corto = IndexacionHandler::llms($this->db, $this->get())->raw;
        $completo = IndexacionHandler::llms($this->db, $this->get(['completo' => '1']))->raw;

        foreach ([$corto, $completo] as $texto) {
            $this->assertStringContainsString('[Noche de stand up](https://frontend.test/evento/' . $this->futuro . ')', $texto);
            $this->assertStringContainsString('https://frontend.test/la-sala', $texto);
            $this->assertStringNotContainsString('Show que ya pasó', $texto);
            $this->assertSinPrivados($texto);
        }

        $this->assertStringContainsString('Redes: Instagram: https://instagram.com/lasala', $completo);
        $this->assertStringContainsString('Entradas: Desde $ 12.000', $completo);
    }
}
