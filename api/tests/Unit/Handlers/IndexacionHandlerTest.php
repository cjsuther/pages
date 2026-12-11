<?php

namespace Tests\Unit\Handlers;

use IndexacionHandler;
use Request;
use Tests\Support\HandlerTestCase;

/**
 * /api/public/ficha.php, sitemap.php y llms.php (docs/INDEXACION.md).
 * Qué es público lo prueba tests/Integration/IndexacionTest.php contra la base.
 */
class IndexacionHandlerTest extends HandlerTestCase
{
    private function eventoEnLaBase()
    {
        $this->db->onSelect("WHERE l.id = ? AND lg.type = 'eventos'", [[
            'id' => 7, 'text' => 'El show', 'description' => 'Una noche', 'image_url' => null, 'url' => '',
            'url_text' => null, 'event_date' => '2026-12-12', 'event_time' => '21:00:00',
            'event_address' => 'Niceto Club, CABA', 'event_latitude' => null, 'event_longitude' => null,
            'event_maps_url' => null, 'precio_desde' => '3000.00', 'updated_at' => '2026-12-01 10:00:00',
            'pagina_titulo' => 'La Sala', 'pagina_slug' => 'la-sala', 'pagina_imagen' => null,
        ]]);
    }

    private function paginaEnLaBase($columna = 'p.url_slug = ?')
    {
        $this->db->onSelect($columna, [[
            'id' => 3, 'title' => 'La Sala', 'description' => 'Comedia', 'url_slug' => 'la-sala',
            'dominio' => 'lasala.com.ar', 'profile_image' => null, 'background_image' => null,
            'updated_at' => '2026-12-01 10:00:00',
        ]]);
    }

    // ----------------------------------------------------------------- ficha

    public function testLaFichaDeUnEvento()
    {
        $this->eventoEnLaBase();

        $r = IndexacionHandler::ficha($this->db, $this->get(['evento' => '7']));

        $this->assertStatus(200, $r);
        $this->assertSame('El show | La Sala', $r->body['ficha']['titulo']);
        $this->assertSame('https://frontend.test/evento/7', $r->body['ficha']['canonical']);
        $this->assertSame(3000.0, $r->body['ficha']['jsonld']['offers']['price']);
        $this->assertSame('Event', $r->body['ficha']['jsonld']['@type']);
    }

    public function testUnEventoQueNoExisteEs404()
    {
        $r = IndexacionHandler::ficha($this->db, $this->get(['evento' => '99']));

        $this->assertError(404, $r);
    }

    public function testElIdDelEventoTieneQueSerUnNumero()
    {
        $r = IndexacionHandler::ficha($this->db, $this->get(['evento' => '7 OR 1=1']));

        $this->assertError(400, $r);
        $this->assertSame([], $this->db->log());
    }

    public function testLaFichaDeUnaPaginaPorSlug()
    {
        $this->paginaEnLaBase();

        $r = IndexacionHandler::ficha($this->db, $this->get(['slug' => 'la-sala']));

        $this->assertStatus(200, $r);
        $this->assertSame('La Sala | Rezonar', $r->body['ficha']['titulo']);
        $this->assertSame('https://frontend.test/la-sala', $r->body['ficha']['canonical']);
        $this->assertSame(['la-sala'], $this->db->paramsFor('p.url_slug = ?'));
    }

    /** Por dominio propio, con la forma en que se guarda; la canónica sigue siendo la de rezon.ar. */
    public function testLaFichaDeUnaPaginaPorDominioPropio()
    {
        $this->paginaEnLaBase('p.dominio = ?');

        $r = IndexacionHandler::ficha($this->db, $this->get(['dominio' => 'WWW.LaSala.com.ar']));

        $this->assertStatus(200, $r);
        $this->assertSame(['lasala.com.ar'], $this->db->paramsFor('p.dominio = ?'));
        $this->assertSame('la-sala', $r->body['ficha']['slug']);
        $this->assertSame('https://frontend.test/la-sala', $r->body['ficha']['canonical']);
    }

    public function testUnaPaginaQueNoExisteEs404()
    {
        $r = IndexacionHandler::ficha($this->db, $this->get(['slug' => 'nadie']));

        $this->assertError(404, $r);
    }

    public function testSinNadaQueBuscarEs400()
    {
        $this->assertError(400, IndexacionHandler::ficha($this->db, $this->get()));
        $this->assertError(400, IndexacionHandler::ficha($this->db, $this->get(['dominio' => 'no es un dominio'])));
    }

    public function testLaFichaEsSoloLectura()
    {
        $r = IndexacionHandler::ficha($this->db, $this->post(['slug' => 'la-sala']));

        $this->assertSame(405, $r->status);
    }

    // --------------------------------------------------------------- sitemap

    public function testElIndiceDelSitemapCuentaCadaTipo()
    {
        $this->db->onSelect('SELECT COUNT(*) FROM pages', [['COUNT(*)' => 2]]);
        $this->db->onSelect("WHERE lg.type = 'eventos' AND l.event_date >= ?", [['COUNT(*)' => 1]]);
        $this->db->onSelect("WHERE lg.type = 'productos'", [['COUNT(*)' => 0]]);

        $r = IndexacionHandler::sitemap($this->db, $this->get());

        $this->assertSame(200, $r->status);
        $this->assertSame('application/xml; charset=UTF-8', $r->headers['Content-Type']);
        $this->assertStringContainsString('<loc>https://frontend.test/sitemap-paginas.xml</loc>', $r->raw);
        $this->assertStringContainsString('<loc>https://frontend.test/sitemap-eventos.xml</loc>', $r->raw);
        $this->assertStringNotContainsString('sitemap-productos', $r->raw);
    }

    public function testElSitemapDePaginasEmpiezaConLasPantallasDelSitio()
    {
        $this->db->onSelect('AS ultimo_cambio', [[
            'id' => 3, 'title' => 'La Sala', 'description' => null, 'url_slug' => 'la-sala', 'dominio' => null,
            'profile_image' => null, 'background_image' => null, 'updated_at' => '2026-11-01 00:00:00',
            'ultimo_cambio' => '2026-12-01 10:00:00',
        ]]);

        $r = IndexacionHandler::sitemap($this->db, $this->get(['tipo' => 'paginas']));

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('<loc>https://frontend.test/</loc>', $r->raw);
        $this->assertStringContainsString('<url><loc>https://frontend.test/la-sala</loc><lastmod>2026-12-01</lastmod></url>', $r->raw);
        $this->assertStringContainsString('LIMIT 10000 OFFSET 0', $this->db->log()[0]['sql']);
    }

    public function testLaSegundaParteSaltaLasPrimeras()
    {
        $this->db->onSelect('AS precio_referencia', [[
            'id' => 9, 'text' => 'x', 'description' => null, 'image_url' => null, 'url' => '', 'event_date' => '2027-01-01',
            'event_time' => null, 'event_address' => null, 'event_latitude' => null, 'event_longitude' => null,
            'updated_at' => '2026-12-01', 'precio_referencia' => null, 'pagina_id' => 3, 'pagina_titulo' => 'La Sala', 'pagina_slug' => 'la-sala',
        ]]);

        $r = IndexacionHandler::sitemap($this->db, $this->get(['tipo' => 'eventos', 'parte' => '2']));

        $this->assertSame(200, $r->status);
        $this->assertStringContainsString('LIMIT 10000 OFFSET 10000', $this->db->log()[0]['sql']);
        $this->assertStringContainsString('<loc>https://frontend.test/evento/9</loc>', $r->raw);
    }

    public function testUnaParteVaciaOUnTipoQueNoExisteSon404()
    {
        $this->assertSame(404, IndexacionHandler::sitemap($this->db, $this->get(['tipo' => 'eventos', 'parte' => '3']))->status);
        $this->assertSame(404, IndexacionHandler::sitemap($this->db, $this->get(['tipo' => 'usuarios']))->status);
    }

    // ------------------------------------------------------------------ llms

    public function testLlmsEsTextoPlano()
    {
        $r = IndexacionHandler::llms($this->db, $this->get());

        $this->assertSame(200, $r->status);
        $this->assertSame('text/plain; charset=UTF-8', $r->headers['Content-Type']);
        $this->assertStringStartsWith('# Rezonar', $r->raw);
        $this->assertFalse($this->db->ran('FROM page_socials'));
    }

    public function testLlmsCompletoTraeLasRedes()
    {
        $r = IndexacionHandler::llms($this->db, $this->get(['completo' => '1']));

        $this->assertSame(200, $r->status);
        $this->assertTrue($this->db->ran('FROM page_socials'));
    }
}
