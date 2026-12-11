<?php

namespace Tests\Unit\Lib;

use FichaHtml;
use PHPUnit\Framework\TestCase;

/**
 * Lo que va en el HTML inicial de una página o un evento: lo que leen los
 * buscadores y los bots de IA (docs/INDEXACION.md).
 */
class FichaHtmlTest extends TestCase
{
    const BASE = 'https://rezon.ar';

    private function evento(array $cambios = [])
    {
        return array_merge([
            'id' => 7, 'text' => 'Noche de stand up', 'description' => "Cinco comediantes.\n\nUna noche.",
            'image_url' => '/api/uploads/afiche.jpg', 'url' => 'https://tickets.test/x', 'url_text' => 'Comprar',
            'event_date' => '2026-12-12', 'event_time' => '21:30:00',
            'event_address' => 'Niceto Club, Niceto Vega 5510, CABA',
            'event_latitude' => '-34.5859', 'event_longitude' => '-58.4372', 'event_maps_url' => null,
            'updated_at' => '2026-12-01 10:00:00',
            'pagina_titulo' => 'La Sala', 'pagina_slug' => 'la-sala', 'pagina_imagen' => null,
            'colaboradores' => [], 'vende_entradas' => false, 'agotado' => false, 'moneda' => 'ARS',
            'precio_referencia' => 5000.0,
        ], $cambios);
    }

    private function pagina(array $cambios = [])
    {
        return array_merge([
            'id' => 3, 'title' => 'La Sala', 'description' => 'Un lugar de comedia en Palermo.',
            'url_slug' => 'la-sala', 'dominio' => null,
            'profile_image' => 'https://rezon.ar/api/uploads/logo.jpg', 'background_image' => null,
            'updated_at' => '2026-12-01 10:00:00',
            'redes' => [
                ['red' => 'instagram', 'url' => 'https://instagram.com/lasala'],
                ['red' => 'email', 'url' => 'mailto:duena@lasala.test'],
                ['red' => 'whatsapp', 'url' => 'https://wa.me/5491100000000'],
            ],
            'links' => [
                ['text' => 'Spotify', 'url' => 'https://open.spotify.com/x', 'description' => null],
                ['text' => 'Llamanos', 'url' => 'tel:1100000000', 'description' => null],
                ['text' => 'Raro', 'url' => 'javascript:alert(1)', 'description' => null],
            ],
            'eventos' => [$this->evento()],
            'productos' => [['id' => 40, 'text' => 'Curso de stand up', 'description' => null, 'precio' => '12000.00']],
        ], $cambios);
    }

    // ---------------------------------------------------------------- evento

    public function testElEventoTieneTituloDescripcionCanonicalEImagenAbsoluta()
    {
        $f = FichaHtml::evento($this->evento(), self::BASE);

        $this->assertSame('Noche de stand up | La Sala', $f['titulo']);
        $this->assertSame('Cinco comediantes. Una noche.', $f['descripcion']);
        $this->assertSame('https://rezon.ar/evento/7', $f['canonical']);
        $this->assertSame('https://rezon.ar/api/uploads/afiche.jpg', $f['imagen']);
        $this->assertSame('la-sala', $f['slug']);
    }

    public function testSinDescripcionLaArmaConFechaLugarYQuienOrganiza()
    {
        $f = FichaHtml::evento($this->evento(['description' => '']), self::BASE);

        $this->assertSame('sábado 12 de diciembre de 2026, 21:30 h · Niceto Club, Niceto Vega 5510, CABA · Organiza La Sala', $f['descripcion']);
    }

    public function testElJsonLdEsUnEventConFechaLugarGeoOrganizadorYOferta()
    {
        $ld = FichaHtml::evento($this->evento(), self::BASE)['jsonld'];

        $this->assertSame('https://schema.org', $ld['@context']);
        $this->assertSame('Event', $ld['@type']);
        $this->assertSame('Noche de stand up', $ld['name']);
        $this->assertSame('2026-12-12T21:30:00-03:00', $ld['startDate']);
        $this->assertSame('Niceto Club', $ld['location']['name']);
        $this->assertSame('Niceto Club, Niceto Vega 5510, CABA', $ld['location']['address']['streetAddress']);
        $this->assertSame(-34.5859, $ld['location']['geo']['latitude']);
        $this->assertSame(-58.4372, $ld['location']['geo']['longitude']);
        $this->assertSame('https://rezon.ar/la-sala', $ld['organizer']['url']);
        // No vende por Rezonar: la oferta lleva al link que cargó quien organiza.
        $this->assertSame(['@type' => 'Offer', 'url' => 'https://tickets.test/x', 'priceCurrency' => 'ARS', 'price' => 5000.0], $ld['offers']);
    }

    public function testSiVendePorRezonarLaOfertaEsLaFichaYDiceSiEstaAgotado()
    {
        $ld = FichaHtml::evento($this->evento(['vende_entradas' => true, 'agotado' => true]), self::BASE)['jsonld'];

        $this->assertSame('https://rezon.ar/evento/7', $ld['offers']['url']);
        $this->assertSame('https://schema.org/SoldOut', $ld['offers']['availability']);
    }

    public function testSinPrecioNiVentaNoHayOferta()
    {
        $ld = FichaHtml::evento($this->evento(['precio_referencia' => null]), self::BASE)['jsonld'];

        $this->assertArrayNotHasKey('offers', $ld);
    }

    public function testGratisEsPrecioCero()
    {
        $f = FichaHtml::evento($this->evento(['precio_referencia' => 0.0]), self::BASE);

        $this->assertSame(0.0, $f['jsonld']['offers']['price']);
        $this->assertStringContainsString('<dd>Gratis</dd>', $f['cuerpo']);
    }

    public function testSinHoraLaFechaEsSoloElDia()
    {
        $ld = FichaHtml::evento($this->evento(['event_time' => null]), self::BASE)['jsonld'];

        $this->assertSame('2026-12-12', $ld['startDate']);
    }

    public function testSinCoordenadasNoHayGeoYSinDireccionNoHayLugar()
    {
        $ld = FichaHtml::evento($this->evento(['event_latitude' => null]), self::BASE)['jsonld'];
        $this->assertArrayNotHasKey('geo', $ld['location']);

        $ld = FichaHtml::evento($this->evento(['event_address' => '  ']), self::BASE)['jsonld'];
        $this->assertArrayNotHasKey('location', $ld);
    }

    public function testLosColaboradoresTambienOrganizan()
    {
        $f = FichaHtml::evento($this->evento(['colaboradores' => [['pagina_titulo' => 'El Club', 'pagina_slug' => 'el-club']]]), self::BASE);

        $this->assertCount(2, $f['jsonld']['organizer']);
        $this->assertStringContainsString('<a href="https://rezon.ar/el-club">El Club</a>', $f['cuerpo']);
    }

    public function testElCuerpoTieneNombreFechaLugarPrecioDescripcionYLinks()
    {
        $c = FichaHtml::evento($this->evento(), self::BASE)['cuerpo'];

        $this->assertStringContainsString('<h1 class="text-3xl font-bold">Noche de stand up</h1>', $c);
        $this->assertStringContainsString('<time datetime="2026-12-12T21:30:00-03:00">sábado 12 de diciembre de 2026, 21:30 h</time>', $c);
        $this->assertStringContainsString('Niceto Club, Niceto Vega 5510, CABA', $c);
        $this->assertStringContainsString('Desde $ 5.000', $c);
        $this->assertStringContainsString('<p>Cinco comediantes.</p><p>Una noche.</p>', $c);
        $this->assertStringContainsString('<a href="https://tickets.test/x" rel="noopener ugc">Comprar</a>', $c);
        $this->assertStringContainsString('query=-34.5859,-58.4372', $c);
    }

    public function testTodoLoQueCargaQuienOrganizaSaleEscapado()
    {
        $f = FichaHtml::evento($this->evento([
            'text' => '<img src=x onerror=alert(1)>',
            'description' => '</script><script>alert(1)</script>',
            'event_address' => '"><b>',
            'url' => 'javascript:alert(1)',
        ]), self::BASE);

        $this->assertStringNotContainsString('<img', $f['cuerpo']);
        $this->assertStringNotContainsString('<script', $f['cuerpo']);
        $this->assertStringNotContainsString('"><b>', $f['cuerpo']);
        $this->assertStringNotContainsString('javascript:', $f['cuerpo']);

        // Dentro de <script type="application/ld+json"> no puede cerrar el script.
        $json = FichaHtml::jsonLd($f['jsonld']);
        $this->assertStringNotContainsString('</script', $json);
        $this->assertStringNotContainsString('<', $json);
        $this->assertSame('</script><script>alert(1)</script>', json_decode($json, true)['description']);
    }

    public function testUnaDescripcionLargaSeCortaEnUnaPalabra()
    {
        $f = FichaHtml::evento($this->evento(['description' => str_repeat('palabra ', 100)]), self::BASE);

        $this->assertLessThanOrEqual(FichaHtml::LARGO_DESCRIPCION, mb_strlen($f['descripcion']));
        $this->assertStringEndsWith('palabra…', $f['descripcion']);
    }

    // ---------------------------------------------------------------- página

    public function testLaPaginaTieneTituloCanonicalImagenYDescripcion()
    {
        $f = FichaHtml::pagina($this->pagina(), self::BASE);

        $this->assertSame('La Sala | Rezonar', $f['titulo']);
        $this->assertSame('Un lugar de comedia en Palermo.', $f['descripcion']);
        $this->assertSame('https://rezon.ar/la-sala', $f['canonical']);
        $this->assertSame('https://rezon.ar/api/uploads/logo.jpg', $f['imagen']);
        $this->assertSame('profile', $f['tipo_og']);
    }

    public function testElJsonLdDeLaPaginaEsUnaOrganizacionConSusRedesYSusEventos()
    {
        $ld = FichaHtml::pagina($this->pagina(['dominio' => 'lasala.com.ar']), self::BASE)['jsonld'];
        $tipos = array_column($ld['@graph'], '@type');

        $this->assertSame(['ProfilePage', 'Organization', 'Event'], $tipos);
        $org = $ld['@graph'][1];
        $this->assertSame('La Sala', $org['name']);
        // Las redes de contacto (mail, WhatsApp) no son un perfil: no salen.
        $this->assertSame(['https://lasala.com.ar/', 'https://instagram.com/lasala'], $org['sameAs']);
        $this->assertSame($org['@id'], $ld['@graph'][2]['organizer']['@id']);
    }

    public function testElCuerpoDeLaPaginaListaEventosLinksYProductosSinDatosDeContacto()
    {
        $c = FichaHtml::pagina($this->pagina(), self::BASE)['cuerpo'];

        $this->assertStringContainsString('<h1 class="text-3xl font-bold">La Sala</h1>', $c);
        $this->assertStringContainsString('<a href="https://rezon.ar/evento/7">Noche de stand up</a>', $c);
        $this->assertStringContainsString('<a href="https://open.spotify.com/x" rel="noopener ugc">Spotify</a>', $c);
        $this->assertStringContainsString('<a href="https://instagram.com/lasala" rel="me noopener">Instagram</a>', $c);
        $this->assertStringContainsString('<a href="https://rezon.ar/producto/40">Curso de stand up</a> · $ 12.000', $c);

        foreach (['mailto:', 'duena@lasala.test', 'wa.me', 'tel:', '1100000000', 'javascript:'] as $privado) {
            $this->assertStringNotContainsString($privado, $c);
        }
    }

    public function testUnEventoDeOtraPaginaDiceQuienLoOrganiza()
    {
        $otro = $this->evento(['id' => 8, 'pagina_titulo' => 'El Club', 'pagina_slug' => 'el-club']);
        $c = FichaHtml::pagina($this->pagina(['eventos' => [$otro]]), self::BASE)['cuerpo'];

        $this->assertStringContainsString('organiza <a href="https://rezon.ar/el-club">El Club</a>', $c);
    }

    public function testUnaPaginaSinDescripcionTieneUnaDescripcionPropia()
    {
        $f = FichaHtml::pagina($this->pagina(['description' => null]), self::BASE);
        $this->assertSame('Próximos eventos, links y redes de La Sala en Rezonar.', $f['descripcion']);

        $f = FichaHtml::pagina($this->pagina(['description' => '', 'eventos' => []]), self::BASE);
        $this->assertSame('Links y redes de La Sala en Rezonar.', $f['descripcion']);
    }

    // ------------------------------------------------------------ utilidades

    public function testImagenesAbsolutas()
    {
        $this->assertSame('https://rezon.ar/a.jpg', FichaHtml::absoluta(self::BASE, '/a.jpg'));
        $this->assertSame('https://cdn.test/a.jpg', FichaHtml::absoluta(self::BASE, 'https://cdn.test/a.jpg'));
        $this->assertNull(FichaHtml::absoluta(self::BASE, '//otro.test/a.jpg'));
        $this->assertNull(FichaHtml::absoluta(self::BASE, 'javascript:x'));
        $this->assertNull(FichaHtml::absoluta(self::BASE, null));
    }

    public function testPrecios()
    {
        $this->assertSame('Gratis', FichaHtml::precio(0));
        $this->assertSame('Desde $ 2.500,50', FichaHtml::precio('2500.5'));
        $this->assertSame('$ 1.000', FichaHtml::precio(1000, false));
        $this->assertNull(FichaHtml::precio(null));
    }
}
