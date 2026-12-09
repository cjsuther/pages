<?php

namespace Tests\Unit\Lib;

use HttpClient;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\FakeHttpClient;
use VideoInvalido;
use Videos;

/**
 * Los links de video que pega el creador: cada formato de YouTube y Vimeo
 * que se acepta, lo que se rechaza con un mensaje claro, y la verificación
 * por oEmbed (con el servicio simulado: nunca sale a la red).
 */
class VideosTest extends TestCase
{
    // ============================================================ YouTube

    /** @dataProvider linksDeYouTube */
    public function testFormatosDeYouTube($link)
    {
        $video = Videos::analizar($link);

        $this->assertSame('youtube', $video['proveedor']);
        $this->assertSame('dQw4w9WgXcQ', $video['id']);
        $this->assertNull($video['hash']);
        $this->assertStringStartsWith('https://', $video['url']);
    }

    public function linksDeYouTube()
    {
        return [
            'watch'                  => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'watch sin www'          => ['https://youtube.com/watch?v=dQw4w9WgXcQ'],
            'watch con tiempo'       => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=42s'],
            'watch dentro de lista'  => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=PL123&index=2'],
            'watch con otro orden'   => ['https://www.youtube.com/watch?feature=share&v=dQw4w9WgXcQ'],
            'móvil'                  => ['https://m.youtube.com/watch?v=dQw4w9WgXcQ'],
            'music'                  => ['https://music.youtube.com/watch?v=dQw4w9WgXcQ'],
            'corto'                  => ['https://youtu.be/dQw4w9WgXcQ'],
            'corto con si y tiempo'  => ['https://youtu.be/dQw4w9WgXcQ?si=AbC123xyz&t=10'],
            'shorts'                 => ['https://www.youtube.com/shorts/dQw4w9WgXcQ'],
            'shorts con barra final' => ['https://youtube.com/shorts/dQw4w9WgXcQ/'],
            'embed'                  => ['https://www.youtube.com/embed/dQw4w9WgXcQ'],
            'embed con parámetros'   => ['https://www.youtube.com/embed/dQw4w9WgXcQ?start=30&rel=0'],
            'nocookie'               => ['https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ'],
            'nocookie sin www'       => ['https://youtube-nocookie.com/embed/dQw4w9WgXcQ'],
            'live'                   => ['https://www.youtube.com/live/dQw4w9WgXcQ?feature=share'],
            'v viejo'                => ['https://www.youtube.com/v/dQw4w9WgXcQ'],
            'sin https'              => ['www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'sin nada'               => ['youtu.be/dQw4w9WgXcQ'],
            'http'                   => ['http://www.youtube.com/watch?v=dQw4w9WgXcQ'],
            'mayúsculas en el host'  => ['https://WWW.YouTube.com/watch?v=dQw4w9WgXcQ'],
            'con espacios alrededor' => ["  https://youtu.be/dQw4w9WgXcQ \n"],
            'barras dobles'          => ['https://www.youtube.com//shorts//dQw4w9WgXcQ'],
        ];
    }

    public function testUnIdConGuionesYGuionesBajos()
    {
        $this->assertSame('a-B_c1D2e3F', Videos::analizar('https://youtu.be/a-B_c1D2e3F')['id']);
    }

    public function testElLinkHttpSeGuardaComoHttps()
    {
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ', Videos::analizar('http://www.youtube.com/watch?v=dQw4w9WgXcQ')['url']);
        $this->assertSame('https://youtu.be/dQw4w9WgXcQ', Videos::analizar('youtu.be/dQw4w9WgXcQ')['url']);
    }

    /** @dataProvider youtubeInvalidos */
    public function testYouTubeInvalido($link, $fragmento)
    {
        $this->assertRechazado($link, $fragmento);
    }

    public function youtubeInvalidos()
    {
        return [
            'lista'                => ['https://www.youtube.com/playlist?list=PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG', 'lista'],
            'watch sólo con lista' => ['https://www.youtube.com/watch?list=PLx0sYbCqOb8TBPRdmBHs5Iftvv9TPboYG', 'lista'],
            'embed de lista'       => ['https://www.youtube.com/embed/videoseries?list=PL123', 'lista'],
            'canal por handle'     => ['https://www.youtube.com/@rezonar', 'canal'],
            'canal por id'         => ['https://www.youtube.com/channel/UC1234567890', 'canal'],
            'canal viejo'          => ['https://www.youtube.com/c/rezonar', 'canal'],
            'usuario'              => ['https://www.youtube.com/user/rezonar', 'canal'],
            'id corto'             => ['https://youtu.be/dQw4w9WgXc', 'video válido'],
            'id largo'             => ['https://www.youtube.com/watch?v=dQw4w9WgXcQQ', 'video válido'],
            'id con caracteres'    => ['https://www.youtube.com/watch?v=dQw4w9W%3CcQ', 'video válido'],
            'id en array'          => ['https://www.youtube.com/watch?v[]=dQw4w9WgXcQ', 'video válido'],
            'shorts sin id'        => ['https://www.youtube.com/shorts/', 'video válido'],
            'youtu.be vacío'       => ['https://youtu.be/', 'video válido'],
            'inicio de youtube'    => ['https://www.youtube.com/', 'No reconocemos'],
            'resultados'           => ['https://www.youtube.com/results?search_query=guitarra', 'No reconocemos'],
        ];
    }

    // ============================================================== Vimeo

    /** @dataProvider linksDeVimeo */
    public function testFormatosDeVimeo($link, $id, $hash)
    {
        $video = Videos::analizar($link);

        $this->assertSame('vimeo', $video['proveedor']);
        $this->assertSame($id, $video['id']);
        $this->assertSame($hash, $video['hash']);
    }

    public function linksDeVimeo()
    {
        return [
            'público'                  => ['https://vimeo.com/123456789', '123456789', null],
            'con www'                  => ['https://www.vimeo.com/123456789', '123456789', null],
            'no listado'               => ['https://vimeo.com/123456789/abcdef1234', '123456789', 'abcdef1234'],
            'no listado con share'     => ['https://vimeo.com/123456789/abcdef1234?share=copy', '123456789', 'abcdef1234'],
            'con h en el query'        => ['https://vimeo.com/123456789?h=abcdef1234', '123456789', 'abcdef1234'],
            'reproductor'              => ['https://player.vimeo.com/video/123456789', '123456789', null],
            'reproductor no listado'   => ['https://player.vimeo.com/video/123456789?h=abcdef1234&badge=0', '123456789', 'abcdef1234'],
            'canal'                    => ['https://vimeo.com/channels/staffpicks/123456789', '123456789', null],
            'grupo'                    => ['https://vimeo.com/groups/musica/videos/123456789', '123456789', null],
            'showcase'                 => ['https://vimeo.com/showcase/9876543/video/123456789', '123456789', null],
            'álbum'                    => ['https://vimeo.com/album/9876543/video/123456789', '123456789', null],
            'biblioteca'               => ['https://vimeo.com/manage/videos/123456789', '123456789', null],
            'biblioteca no listado'    => ['https://vimeo.com/manage/videos/123456789/abcdef1234', '123456789', 'abcdef1234'],
            'sin https'                => ['vimeo.com/123456789/abcdef1234', '123456789', 'abcdef1234'],
            'barra final'              => ['https://vimeo.com/123456789/', '123456789', null],
        ];
    }

    /** @dataProvider vimeoInvalidos */
    public function testVimeoInvalido($link, $fragmento)
    {
        $this->assertRechazado($link, $fragmento);
    }

    public function vimeoInvalidos()
    {
        return [
            'showcase entero'       => ['https://vimeo.com/showcase/9876543', 'lista'],
            'álbum entero'          => ['https://vimeo.com/album/9876543', 'lista'],
            'perfil'                => ['https://vimeo.com/rezonar', 'canal'],
            'canal entero'          => ['https://vimeo.com/channels/staffpicks', 'canal'],
            'hash con caracteres'   => ['https://vimeo.com/123456789/abc-def', 'incompleto'],
            'h con caracteres'      => ['https://player.vimeo.com/video/123456789?h=abc%3Cdef', 'incompleto'],
            'reproductor sin video' => ['https://player.vimeo.com/123456789', 'No reconocemos'],
            'reproductor sin id'    => ['https://player.vimeo.com/video/abc', 'No reconocemos'],
            'id demasiado largo'    => ['https://player.vimeo.com/video/1234567890123456', 'No reconocemos'],
            'inicio'                => ['https://vimeo.com/', 'No reconocemos'],
            'ayuda'                 => ['https://vimeo.com/help/faq', 'No reconocemos'],
        ];
    }

    // ===================================================== cualquier link

    /** @dataProvider linksQueNoSonDeVideo */
    public function testLinksQueNoSonDeUnServicioAceptado($link, $fragmento)
    {
        $this->assertRechazado($link, $fragmento);
    }

    public function linksQueNoSonDeVideo()
    {
        return [
            'vacío'                      => ['', 'Pegá el link'],
            'sólo espacios'              => ['   ', 'Pegá el link'],
            'no es texto'                => [['https://youtu.be/dQw4w9WgXcQ'], 'Pegá el link'],
            'otro servicio'              => ['https://www.dailymotion.com/video/x7tgad0', 'YouTube o de Vimeo'],
            'parecido a youtube'         => ['https://youtube.com.evil.example/watch?v=dQw4w9WgXcQ', 'YouTube o de Vimeo'],
            'subdominio inventado'       => ['https://evil.youtube.com.ar/watch?v=dQw4w9WgXcQ', 'YouTube o de Vimeo'],
            'youtube en el camino'       => ['https://evil.example/youtube.com/watch?v=dQw4w9WgXcQ', 'YouTube o de Vimeo'],
            'notyoutube'                 => ['https://notyoutube.com/watch?v=dQw4w9WgXcQ', 'YouTube o de Vimeo'],
            'vimeo en el query'          => ['https://evil.example/?u=https://vimeo.com/123456789', 'YouTube o de Vimeo'],
            'usuario en la url'          => ['https://youtube.com@evil.example/watch?v=dQw4w9WgXcQ', 'YouTube o de Vimeo'],
            'otro puerto'                => ['https://www.youtube.com:8443/watch?v=dQw4w9WgXcQ', 'YouTube o de Vimeo'],
            'javascript'                 => ['javascript:alert(1)//youtu.be/dQw4w9WgXcQ', 'no parece un link'],
            'ftp'                        => ['ftp://youtu.be/dQw4w9WgXcQ', 'no parece un link'],
            'data'                       => ['data://text/html,hola', 'no parece un link'],
            'html'                       => ['<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ"></iframe>', 'caracteres raros'],
            'comillas'                   => ['https://youtu.be/dQw4w9WgXcQ"onload="x', 'caracteres raros'],
            'espacio en el medio'        => ['https://youtu.be/dQw4w9WgXcQ y otro', 'caracteres raros'],
            'demasiado largo'            => ['https://youtu.be/dQw4w9WgXcQ?x=' . str_repeat('a', 600), 'demasiado largo'],
        ];
    }

    // ============================================================ oEmbed

    public function testVerificaUnVideoDeYouTube()
    {
        $http = (new FakeHttpClient())->responde('youtube.com/oembed', 200, [
            'type' => 'video', 'title' => "La mano izquierda\n", 'thumbnail_url' => 'https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg',
            'html' => '<iframe src="https://evil.example"></iframe>',
        ]);

        $r = Videos::verificar('youtube', 'dQw4w9WgXcQ', null, $http);

        $this->assertSame('ok', $r['estado']);
        $this->assertNull($r['error']);
        $this->assertSame('La mano izquierda', $r['titulo']);
        $this->assertNull($r['duracion_seg']);
        $this->assertSame('https://i.ytimg.com/vi/dQw4w9WgXcQ/hqdefault.jpg', $r['miniatura']);
        $this->assertArrayNotHasKey('html', $r, 'el HTML del proveedor nunca se toma');
        $this->assertStringContainsString(rawurlencode('https://www.youtube.com/watch?v=dQw4w9WgXcQ'), $http->llamadas[0]['url']);
    }

    public function testVerificaUnVimeoNoListadoConSuHashYElReferer()
    {
        $http = (new FakeHttpClient())->responde('vimeo.com/api/oembed.json', 200, [
            'title' => 'Clase 1', 'duration' => 754, 'thumbnail_url' => 'https://i.vimeocdn.com/video/1.jpg',
        ]);

        $r = Videos::verificar('vimeo', '123456789', 'abcdef1234', $http);

        $this->assertSame('ok', $r['estado']);
        $this->assertSame(754, $r['duracion_seg']);
        $this->assertStringContainsString(rawurlencode('https://vimeo.com/123456789/abcdef1234'), $http->llamadas[0]['url']);
        $this->assertContains('Referer: https://cursos.rezon.ar/', $http->cabecerasDe('vimeo.com/api'));
    }

    public function testUnaMiniaturaDeOtroHostNoSeGuarda()
    {
        $http = (new FakeHttpClient())->responde('oembed', 200, ['title' => 'x', 'thumbnail_url' => 'https://evil.example/a.jpg']);

        $this->assertNull(Videos::verificar('youtube', 'dQw4w9WgXcQ', null, $http)['miniatura']);
    }

    public function testUnaDuracionAbsurdaSeAcota()
    {
        $http = (new FakeHttpClient())->responde('oembed', 200, ['duration' => 999999999]);
        $this->assertSame(86400, Videos::verificar('vimeo', '1', null, $http)['duracion_seg']);

        $http = (new FakeHttpClient())->responde('oembed', 200, ['duration' => 'mucho', 'title' => ['x']]);
        $r = Videos::verificar('vimeo', '1', null, $http);
        $this->assertNull($r['duracion_seg']);
        $this->assertNull($r['titulo']);
    }

    /** @dataProvider respuestasDeError */
    public function testErroresDeOEmbed($proveedor, $id, $status, $estado, $error)
    {
        $http = (new FakeHttpClient())->responde('oembed', $status, 'Not Found');

        $r = Videos::verificar($proveedor, $id, null, $http);

        $this->assertSame($estado, $r['estado']);
        $this->assertSame($error, $r['error']);
        $this->assertSame($status, $r['status']);
        $this->assertNotNull(Videos::mensaje($error));
    }

    public function respuestasDeError()
    {
        return [
            'youtube borrado'       => ['youtube', 'dQw4w9WgXcQ', 404, 'no_disponible', 'no_encontrado'],
            'youtube id malo'       => ['youtube', 'dQw4w9WgXcQ', 400, 'no_disponible', 'no_encontrado'],
            'youtube privado'       => ['youtube', 'dQw4w9WgXcQ', 401, 'no_disponible', 'privado'],
            'youtube prohibido'     => ['youtube', 'dQw4w9WgXcQ', 403, 'no_disponible', 'privado'],
            'youtube caído'         => ['youtube', 'dQw4w9WgXcQ', 503, 'sin_verificar', 'sin_respuesta'],
            'youtube limitado'      => ['youtube', 'dQw4w9WgXcQ', 429, 'sin_verificar', 'sin_respuesta'],
            'vimeo borrado'         => ['vimeo', '123456789', 404, 'no_disponible', 'no_encontrado'],
            // Puede ser un video restringido a cursos.rezon.ar: no se da por roto.
            'vimeo restringido'     => ['vimeo', '123456789', 403, 'sin_verificar', 'restringido'],
            'vimeo privado'         => ['vimeo', '123456789', 401, 'sin_verificar', 'restringido'],
            'vimeo caído'           => ['vimeo', '123456789', 500, 'sin_verificar', 'sin_respuesta'],
            'sin respuesta'         => ['vimeo', '123456789', 0, 'sin_verificar', 'sin_respuesta'],
        ];
    }

    public function testUnCuerpoQueNoEsJsonQuedaSinVerificar()
    {
        $http = (new FakeHttpClient())->responde('oembed', 200, '<html>hola</html>');

        $r = Videos::verificar('youtube', 'dQw4w9WgXcQ', null, $http);

        $this->assertSame('sin_verificar', $r['estado']);
        $this->assertSame('sin_respuesta', $r['error']);
    }

    public function testUnaExcepcionDelClienteNoRompeNada()
    {
        $http = new class extends HttpClient {
            public function get($url, array $headers = [])
            {
                throw new RuntimeException('timeout');
            }
        };

        $r = Videos::verificar('youtube', 'dQw4w9WgXcQ', null, $http);

        $this->assertSame('sin_verificar', $r['estado']);
        $this->assertSame('sin_respuesta', $r['error']);
    }

    public function testNoSaleALaRedConUnServicioOUnIdQueNoSirven()
    {
        $http = new FakeHttpClient();

        $this->assertSame('no_disponible', Videos::verificar('dailymotion', 'x7tgad0', null, $http)['estado']);
        $this->assertSame('no_disponible', Videos::verificar('youtube', '../../etc', null, $http)['estado']);
        $this->assertSame('no_disponible', Videos::verificar('youtube', 'dQw4w9WgXcQ', 'hash', $http)['estado']);
        $this->assertSame('no_disponible', Videos::verificar('vimeo', '123', 'a/b', $http)['estado']);
        $this->assertSame([], $http->llamadas);
    }

    public function testMensajes()
    {
        $this->assertNull(Videos::mensaje('inventado'));
        $this->assertNull(Videos::mensaje(null));

        foreach (Videos::MOTIVOS_DEL_REPRODUCTOR as $motivo) {
            $this->assertNotNull(Videos::mensaje($motivo));
        }
    }

    public function testElClienteHttpTieneTopesPropios()
    {
        $this->assertInstanceOf(HttpClient::class, new HttpClient(Videos::TIMEOUT, Videos::TIMEOUT_CONEXION));
        $this->assertLessThan(HttpClient::TIMEOUT, Videos::TIMEOUT);
    }

    private function assertRechazado($link, $fragmento)
    {
        try {
            Videos::analizar($link);
            $this->fail('Se aceptó ' . json_encode($link));
        } catch (VideoInvalido $e) {
            $this->assertStringContainsString($fragmento, $e->getMessage());
        }
    }
}
