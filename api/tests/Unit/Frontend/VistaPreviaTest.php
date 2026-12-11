<?php

namespace Tests\Unit\Frontend;

use PHPUnit\Framework\TestCase;

/**
 * La vista previa que arma frontend/public/index.php al compartir un link
 * (WhatsApp, redes): los meta tags og:*.
 *
 * index.php le pide los datos a la API por HTTP, así que acá se levanta una
 * API falsa con `php -S` (tests/Fixtures/vista-previa/api-falsa.php) y se
 * corre index.php contra ella en otro proceso.
 */
class VistaPreviaTest extends TestCase
{
    /** @var resource|null */
    private static $servidor;
    private static $url;
    private static $log;

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('proc_open')) {
            return;
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $direccion = stream_socket_get_name($socket, false);
        fclose($socket);

        // Sin opcache: no hace falta, y en algunos entornos no puede crear su
        // archivo de bloqueo en /tmp y el servidor no arranca.
        $comando = [PHP_BINARY, '-d', 'opcache.enable=0', '-d', 'opcache.enable_cli=0', '-S', $direccion, dirname(__DIR__, 2) . '/Fixtures/vista-previa/api-falsa.php'];
        self::$log = tempnam(sys_get_temp_dir(), 'api-falsa');
        $log = ['file', self::$log, 'w'];
        self::$servidor = proc_open($comando, [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log], $pipes);

        for ($i = 0; $i < 100; $i++) {
            $conexion = @fsockopen('127.0.0.1', (int) substr(strrchr($direccion, ':'), 1), $errno, $errstr, 0.1);
            if ($conexion) {
                fclose($conexion);
                self::$url = 'http://' . $direccion;
                return;
            }
            usleep(50000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$servidor) {
            proc_terminate(self::$servidor);
            proc_close(self::$servidor);
            self::$servidor = null;
        }
    }

    protected function setUp(): void
    {
        if (!self::$url) {
            $this->markTestSkipped('No se pudo levantar la API falsa con php -S: ' . (self::$log ? @file_get_contents(self::$log) : ''));
        }
    }

    /** Lo que index.php devuelve para esa dirección. */
    private function vistaPrevia($uri, $host = 'rezon.ar')
    {
        // Las deprecaciones no cuentan como aviso: PHP 8.5 marca curl_close(),
        // y en producción corre 8.3.
        $comando = [PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0',
            '-d', 'error_reporting=' . (E_ALL & ~E_DEPRECATED), dirname(__DIR__, 2) . '/Fixtures/vista-previa/correr-index.php', $uri, $host];
        $proceso = proc_open($comando, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['API_URL' => self::$url]);
        $html = stream_get_contents($pipes[1]);
        $errores = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $salida = proc_close($proceso);

        $this->assertSame(0, $salida, $errores);
        $this->assertSame('', $errores, 'index.php no tiene que dejar avisos');

        return $html;
    }

    /** El content de un meta tag, o null si no está. */
    private function meta($html, $propiedad)
    {
        if (!preg_match('/<meta property="' . preg_quote($propiedad, '/') . '" content="([^"]*)">/', $html, $m)) {
            return null;
        }

        return html_entity_decode($m[1], ENT_QUOTES, 'UTF-8');
    }

    public function testUnProductoMuestraSuTituloDescripcionEImagen()
    {
        $html = $this->vistaPrevia('/producto/400');

        $this->assertSame('Guía de viaje | La Sala', $this->meta($html, 'og:title'));
        $this->assertSame('Todo lo que hay que saber', $this->meta($html, 'og:description'));
        $this->assertSame('https://img.test/tapa.jpg', $this->meta($html, 'og:image'));
        $this->assertStringContainsString('<title>Guía de viaje | La Sala</title>', $html);
    }

    public function testSinDescripcionMuestraElPrecio()
    {
        $html = $this->vistaPrevia('/producto/401');

        $this->assertSame('Mapa | La Sala', $this->meta($html, 'og:title'));
        $this->assertSame('$ 2.500,50', $this->meta($html, 'og:description'));
        $this->assertNull($this->meta($html, 'og:image'));
    }

    public function testUnProductoGratisSinDescripcionDiceGratisYEscapaElTitulo()
    {
        $html = $this->vistaPrevia('/producto/402');

        $this->assertSame('Pack <gratis> | La Sala', $this->meta($html, 'og:title'));
        $this->assertStringNotContainsString('<gratis>', $html);
        $this->assertSame('Gratis', $this->meta($html, 'og:description'));
    }

    /** Oculto, borrado, sin archivo o inexistente: la API da 404 y queda la genérica. */
    public function testUnProductoQueNoEstaEnVentaDejaLaVistaPreviaGenerica()
    {
        $html = $this->vistaPrevia('/producto/999');

        $this->assertSame('Rezonar - Crea tu Espacio, Comparte Eventos, Conecta', $this->meta($html, 'og:title'));
        $this->assertNull($this->meta($html, 'og:image'));
    }

    /** Lo mismo que ya hacía /evento/<id>, que no tenía test. */
    public function testUnEventoMuestraElEvento()
    {
        $html = $this->vistaPrevia('/evento/300');

        $this->assertSame('El show | La Sala', $this->meta($html, 'og:title'));
        $this->assertSame('Una noche', $this->meta($html, 'og:description'));
        $this->assertSame('https://img.test/afiche.jpg', $this->meta($html, 'og:image'));
    }

    public function testUnSlugSigueMostrandoLaPagina()
    {
        $html = $this->vistaPrevia('/la-sala');

        $this->assertSame('Página la-sala | Rezonar', $this->meta($html, 'og:title'));
    }

    // ------------------------------------------------ indexación (docs/INDEXACION.md)

    /** El contenido de #root, que el SPA reemplaza al montarse. */
    private function raiz($html)
    {
        $this->assertSame(1, preg_match('#<div id="root">(.*?)</div>\s*(<!--|<script>|</body>)#s', $html, $m), 'no hay #root');

        return $m[1];
    }

    private function jsonLd($html)
    {
        if (!preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m)) {
            return null;
        }

        return json_decode($m[1], true);
    }

    private function canonical($html)
    {
        return preg_match('#<link rel="canonical" href="([^"]*)">#', $html, $m) ? html_entity_decode($m[1]) : null;
    }

    private function robots($html)
    {
        return preg_match('#<meta name="robots" content="([^"]*)">#', $html, $m) ? $m[1] : null;
    }

    public function testUnEventoTraeJsonLdCanonicalYContenidoEnElHtml()
    {
        $html = $this->vistaPrevia('/evento/300?utm_source=wa');

        $this->assertSame('Event', $this->jsonLd($html)['@type']);
        $this->assertSame('https://rezon.ar/evento/300', $this->canonical($html));
        $this->assertSame('https://rezon.ar/evento/300', $this->meta($html, 'og:url'));
        $this->assertSame('<main><h1>El show</h1><p>Una noche</p></main>', $this->raiz($html));
        $this->assertSame('index, follow', $this->robots($html));
    }

    /** Lo que cargó quien organiza no puede cerrar el <script> del JSON-LD. */
    public function testElJsonLdNoPuedeCerrarElScript()
    {
        $html = $this->vistaPrevia('/evento/300');

        $this->assertStringNotContainsString('<script>alert(1)', $html);
        $this->assertSame('El show </script><script>alert(1)</script>', $this->jsonLd($html)['name']);
    }

    public function testUnaPaginaTraeSuContenidoDentroDeRoot()
    {
        $html = $this->vistaPrevia('/la-sala');

        $this->assertSame('<main><h1>Página la-sala</h1></main>', $this->raiz($html));
        $this->assertSame('Organization', $this->jsonLd($html)['@type']);
        $this->assertSame('https://rezon.ar/la-sala', $this->canonical($html));
        $this->assertSame('profile', $this->meta($html, 'og:type'));
    }

    /** Las pantallas privadas no se buscan como página y piden no ser indexadas. */
    public function testUnaPantallaPrivadaLlevaNoindexYNoSeBuscaComoPagina()
    {
        foreach (['/entrada/ABC123', '/page/12', '/login', '/venta/' . str_repeat('9', 32)] as $uri) {
            $html = $this->vistaPrevia($uri);

            $this->assertSame('noindex, nofollow', $this->robots($html), $uri);
            $this->assertNull($this->canonical($html), $uri);
            $this->assertNull($this->jsonLd($html), $uri);
            $this->assertSame('', $this->raiz($html), $uri);
            $this->assertStringNotContainsString('Página', (string) $this->meta($html, 'og:title'), $uri);
        }
    }

    public function testLasPantallasPublicasDelSitioNoSeBuscanComoPagina()
    {
        $html = $this->vistaPrevia('/precios');

        $this->assertSame('index, follow', $this->robots($html));
        $this->assertSame('Rezonar - Crea tu Espacio, Comparte Eventos, Conecta', $this->meta($html, 'og:title'));
        $this->assertSame('https://rezon.ar/precios', $this->canonical($html));
    }

    public function testUnaPaginaQueNoExisteLlevaNoindex()
    {
        $html = $this->vistaPrevia('/no-existe');

        $this->assertSame('noindex, nofollow', $this->robots($html));
        $this->assertSame('', $this->raiz($html));
    }

    /** Un 404 que no viene de la API (la API sin desplegar) no puede desindexar una página real. */
    public function testSiLaApiNoContestaLaPaginaSigueIndexable()
    {
        $html = $this->vistaPrevia('/api-rota');

        $this->assertSame('index, follow', $this->robots($html));
    }

    /** En un dominio propio la raíz es la página, con la canónica de rezon.ar. */
    public function testElDominioPropioMuestraLaPaginaConLaCanonicaDeRezonar()
    {
        $html = $this->vistaPrevia('/', 'www.lasala.com.ar');

        $this->assertSame('<main><h1>La Sala</h1></main>', $this->raiz($html));
        $this->assertSame('https://rezon.ar/la-sala', $this->canonical($html));
        $this->assertStringContainsString('window.__PAGINA_DEL_DOMINIO__ = "la-sala";', $html);
    }
}
