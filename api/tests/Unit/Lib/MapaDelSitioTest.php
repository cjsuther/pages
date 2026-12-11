<?php

namespace Tests\Unit\Lib;

use MapaDelSitio;
use PHPUnit\Framework\TestCase;

/** sitemap.xml y llms.txt (docs/INDEXACION.md). */
class MapaDelSitioTest extends TestCase
{
    const BASE = 'https://rezon.ar';

    private function xml($texto)
    {
        $previo = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($texto);
        libxml_use_internal_errors($previo);
        $this->assertNotFalse($doc, "XML inválido:\n" . $texto);

        return $doc;
    }

    private function evento(array $cambios = [])
    {
        return array_merge([
            'id' => 7, 'text' => 'Show [en vivo]', 'description' => 'Una noche.', 'image_url' => null, 'url' => '',
            'event_date' => '2026-12-12', 'event_time' => '21:00:00', 'event_address' => 'Niceto Club, CABA',
            'event_latitude' => null, 'event_longitude' => null, 'updated_at' => '2026-12-01 10:00:00',
            'precio_referencia' => 0.0, 'pagina_id' => 3, 'pagina_titulo' => 'La Sala', 'pagina_slug' => 'la-sala',
        ], $cambios);
    }

    private function pagina(array $cambios = [])
    {
        return array_merge([
            'id' => 3, 'title' => 'La Sala', 'description' => "Comedia\nen Palermo", 'url_slug' => 'la-sala',
            'dominio' => null, 'profile_image' => null, 'background_image' => null,
            'updated_at' => '2026-11-01 10:00:00', 'ultimo_cambio' => '2026-12-01 10:00:00',
        ], $cambios);
    }

    // --------------------------------------------------------------- sitemap

    public function testElIndiceListaUnArchivoPorTipoYPorTanda()
    {
        $doc = $this->xml(MapaDelSitio::indice(self::BASE, [
            'paginas' => 3, 'eventos' => MapaDelSitio::POR_ARCHIVO + 1, 'productos' => 0,
        ]));

        $locs = array_map('strval', $doc->xpath('//*[local-name()="loc"]'));
        $this->assertSame([
            'https://rezon.ar/sitemap-paginas.xml',
            'https://rezon.ar/sitemap-eventos.xml',
            'https://rezon.ar/sitemap-eventos-2.xml',
        ], $locs);
        $this->assertSame('sitemapindex', $doc->getName());
    }

    public function testUnSitemapDeUrlsConLastmodDelDia()
    {
        $urls = array_merge(
            MapaDelSitio::urlsDePantallas(self::BASE),
            MapaDelSitio::urlsDePaginas(self::BASE, [$this->pagina(['url_slug' => 'a&b'])]),
            MapaDelSitio::urlsDeEventos(self::BASE, [$this->evento()]),
            MapaDelSitio::urlsDeProductos(self::BASE, [['id' => 40, 'updated_at' => '0000-00-00 00:00:00']])
        );
        $doc = $this->xml(MapaDelSitio::urlset($urls));

        $this->assertSame('urlset', $doc->getName());
        $locs = array_map('strval', $doc->xpath('//*[local-name()="loc"]'));
        $this->assertContains('https://rezon.ar/', $locs);
        $this->assertContains('https://rezon.ar/artistas', $locs);
        $this->assertContains('https://rezon.ar/a%26b', $locs);
        $this->assertContains('https://rezon.ar/evento/7', $locs);
        $this->assertContains('https://rezon.ar/producto/40', $locs);

        $lastmods = array_map('strval', $doc->xpath('//*[local-name()="lastmod"]'));
        // Las pantallas y la fecha en cero no llevan lastmod.
        $this->assertSame(['2026-12-01', '2026-12-01'], $lastmods);
    }

    // ------------------------------------------------------------------ llms

    public function testLlmsDiceQueEsRezonarYListaEventosYPaginas()
    {
        $t = MapaDelSitio::llms(self::BASE, [$this->pagina()], [$this->evento()]);

        $this->assertStringStartsWith("# Rezonar\n\n> Rezonar (rezon.ar) es una plataforma", $t);
        $this->assertStringContainsString("## Próximos eventos\n\n- [Show (en vivo)](https://rezon.ar/evento/7): sábado 12 de diciembre de 2026, 21:00 h · Niceto Club, CABA · organiza La Sala · Gratis\n", $t);
        $this->assertStringContainsString("## Páginas\n\n- [La Sala](https://rezon.ar/la-sala): Comedia en Palermo\n", $t);
        $this->assertStringContainsString('(https://rezon.ar/llms-full.txt)', $t);
        $this->assertStringContainsString('(https://rezon.ar/sitemap.xml)', $t);
    }

    public function testLlmsSinEventosLoDice()
    {
        $t = MapaDelSitio::llms(self::BASE, [], []);

        $this->assertStringContainsString('Por ahora no hay eventos próximos publicados.', $t);
    }

    public function testLlmsRecortaLosEventosYMandaALaVersionCompleta()
    {
        $eventos = [];
        for ($i = 1; $i <= MapaDelSitio::EVENTOS_EN_LLMS + 5; $i++) {
            $eventos[] = $this->evento(['id' => $i]);
        }

        $t = MapaDelSitio::llms(self::BASE, [], $eventos);

        $this->assertStringContainsString('/evento/' . MapaDelSitio::EVENTOS_EN_LLMS . ')', $t);
        $this->assertStringNotContainsString('/evento/' . (MapaDelSitio::EVENTOS_EN_LLMS + 1) . ')', $t);
        $this->assertStringContainsString('[Todos los próximos eventos](https://rezon.ar/llms-full.txt)', $t);
    }

    public function testLlmsCompletoTraeCadaPaginaConSusRedesYEventosSinContactos()
    {
        $redes = [3 => [
            ['red' => 'instagram', 'url' => 'https://instagram.com/lasala'],
            ['red' => 'email', 'url' => 'mailto:duena@lasala.test'],
            ['red' => 'whatsapp', 'url' => 'https://wa.me/5491100000000'],
        ]];

        $t = MapaDelSitio::llmsCompleto(self::BASE, [$this->pagina()], [$this->evento()], $redes);

        $this->assertStringContainsString("### La Sala\n\nURL: https://rezon.ar/la-sala\n\nComedia en Palermo\n", $t);
        $this->assertStringContainsString('Redes: Instagram: https://instagram.com/lasala', $t);
        $this->assertStringContainsString("### Show (en vivo)\n\nURL: https://rezon.ar/evento/7\nCuándo: sábado 12 de diciembre de 2026, 21:00 h (2026-12-12T21:00:00-03:00)\nDónde: Niceto Club, CABA\nOrganiza: La Sala (https://rezon.ar/la-sala)\nEntradas: Gratis\n\nUna noche.\n", $t);
        $this->assertStringNotContainsString('duena@lasala.test', $t);
        $this->assertStringNotContainsString('wa.me', $t);
    }
}
