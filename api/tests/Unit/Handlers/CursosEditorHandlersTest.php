<?php

namespace Tests\Unit\Handlers;

use CursosAdminHandler;
use CursosHandler;
use MaterialesDeCursos;
use OAuth;
use Request;
use Tests\Support\FakeDisco;
use Tests\Support\FakeDiscoDeImagenes;
use Tests\Support\FakeHttpClient;
use Tests\Support\FakeMailer;
use Tests\Support\HandlerTestCase;

/**
 * Los bordes de los endpoints de la fase 3 (editor, videos, materiales,
 * alumnos y lecciones rotas) con FakePdo: quién puede llamar, con qué
 * sesión, y qué se rechaza antes de tocar la base o salir a la red. El
 * circuito con datos de verdad está en Integration/CursosEditorTest.
 */
class CursosEditorHandlersTest extends HandlerTestCase
{
    /** Un pedido con un token de cursos válido de la persona 7. */
    private function conTokenDeCursos($method = 'GET', array $body = [], array $query = [], array $files = [])
    {
        $this->db->onSelect('FROM oauth_tokens t', [[
            'id' => 4, 'user_id' => 7, 'expira_en' => date('Y-m-d H:i:s', time() + 600),
            'scope' => 'cursos', 'resource' => OAuth::RECURSO_CURSOS,
            'email' => 'ana@example.com', 'name' => 'Ana',
        ]]);
        $this->db->onWrite('UPDATE oauth_tokens SET ultimo_uso_en', 1);

        return new Request($method, $body, $query, null, $files, ['Authorization' => 'Bearer token-de-cursos']);
    }

    private function puedeAdministrar()
    {
        $this->db->onSelect('SELECT 1 FROM pages p', [[1]]);
    }

    private function cursoDeLaPagina()
    {
        $this->db->onSelect('FROM courses WHERE id = ?', [['id' => 3, 'page_id' => 5, 'slug' => 'guitarra', 'product_id' => 40]]);
    }

    // ================================================================ sesión

    /** @dataProvider endpointsDelEditor */
    public function testElEditorPideSesion($metodo, $verbo)
    {
        $this->assertError(401, CursosAdminHandler::$metodo($this->db, new Request($verbo)));
        $this->assertNoWrites();
    }

    /** Un token que no es de cursos (o vencido) tampoco entra. */
    /** @dataProvider endpointsDelEditor */
    public function testUnTokenQueNoEsDeCursosNoEntra($metodo, $verbo)
    {
        $this->db->onSelect('FROM oauth_tokens t', [[
            'id' => 4, 'user_id' => 7, 'expira_en' => date('Y-m-d H:i:s', time() + 600),
            'scope' => 'eventos', 'resource' => 'https://frontend.test/mcp', 'email' => 'a@b.c', 'name' => 'A',
        ]]);

        $this->assertError(401, CursosAdminHandler::$metodo($this->db, $this->conTokenInvalido($verbo)));
    }

    public function endpointsDelEditor()
    {
        return [
            'cursos'          => ['cursos', 'GET'],
            'módulos'         => ['modulos', 'POST'],
            'lecciones'       => ['lecciones', 'POST'],
            'publicar'        => ['publicar', 'POST'],
            'verificar video' => ['verificarVideo', 'POST'],
            'probar video'    => ['probarVideo', 'POST'],
            'páginas'         => ['paginas', 'GET'],
            'materiales'      => ['materiales', 'GET'],
            'portada'         => ['portada', 'POST'],
            'alumnos'         => ['alumnos', 'GET'],
            'devolver'        => ['devolver', 'POST'],
        ];
    }

    /** El editor de cursos.rezon.ar entra con el token del SSO. */
    public function testElTokenDeCursosEntraAlEditor()
    {
        $this->db->onSelect('FROM pages p', [['id' => 5, 'title' => 'La Sala', 'url_slug' => 'la-sala', 'cursos' => 2]]);

        $res = CursosAdminHandler::paginas($this->db, $this->conTokenDeCursos());

        $this->assertStatus(200, $res);
        $this->assertSame([['id' => 5, 'titulo' => 'La Sala', 'url_slug' => 'la-sala', 'cursos' => 2]], $res->body['paginas']);
        $this->assertSame([7, 7], $this->db->paramsFor('FROM pages p'));
    }

    /** Devolver plata ya cobrada sigue pidiendo la sesión de rezon.ar. */
    public function testConElTokenDeCursosNoSeDevuelveUnaCompra()
    {
        $http = new FakeHttpClient();

        $res = CursosAdminHandler::devolver($this->db, $this->conTokenDeCursos('POST', ['codigo' => 'abc', 'confirmacion' => 100]), $http);

        $this->assertError(403, $res, 'panel de rezon.ar');
        $this->assertSame([], $http->llamadas);
        $this->assertSame(0, $this->db->countCalls('WHERE o.codigo = ?'));
    }

    public function testMetodos()
    {
        $u = $this->user();

        $this->assertError(405, CursosAdminHandler::verificarVideo($this->db, $this->get([], $u)));
        $this->assertError(405, CursosAdminHandler::probarVideo($this->db, $this->get([], $u)));
        $this->assertError(405, CursosAdminHandler::paginas($this->db, $this->post([], $u)));
        $this->assertError(405, CursosAdminHandler::alumnos($this->db, $this->post([], $u)));
        $this->assertError(405, CursosAdminHandler::materiales($this->db, $this->put([], $u)));
        $this->assertError(405, CursosAdminHandler::portada($this->db, $this->get(['course_id' => 3], $u)));
        $this->assertError(405, CursosHandler::videoRoto($this->db, new Request('GET')));
        $this->assertError(405, CursosHandler::material($this->db, new Request('POST')));
    }

    // ================================================================ videos

    public function testVerificarUnLinkInvalidoNoSaleALaRed()
    {
        $http = new FakeHttpClient();

        $res = CursosAdminHandler::verificarVideo($this->db, $this->post(['url' => 'https://www.youtube.com/playlist?list=PL1'], $this->user()), $http);

        $this->assertError(400, $res, 'lista');
        $this->assertSame([], $http->llamadas);
    }

    public function testVerificarUnLinkDevuelveElVideoNormalizado()
    {
        $http = (new FakeHttpClient())->responde('vimeo.com/api/oembed.json', 200, ['title' => 'Clase 1', 'duration' => 600]);

        $res = CursosAdminHandler::verificarVideo($this->db, $this->post(['url' => 'vimeo.com/123456789/abcdef1234'], $this->user()), $http);

        $this->assertStatus(200, $res);
        $this->assertSame(['proveedor' => 'vimeo', 'id' => '123456789', 'hash' => 'abcdef1234', 'url' => 'https://vimeo.com/123456789/abcdef1234'], $res->body['video']);
        $this->assertSame('ok', $res->body['verificacion']['estado']);
        $this->assertSame(600, $res->body['verificacion']['duracion_seg']);
        $this->assertNull($res->body['verificacion']['mensaje']);
        $this->assertArrayNotHasKey('status', $res->body['verificacion']);
        $this->assertNoWrites();
    }

    public function testVerificarUnVideoQueNoExisteExplicaPorQue()
    {
        $http = (new FakeHttpClient())->responde('youtube.com/oembed', 404, 'Not Found');

        $res = CursosAdminHandler::verificarVideo($this->db, $this->post(['url' => 'https://youtu.be/dQw4w9WgXcQ'], $this->user()), $http);

        $this->assertStatus(200, $res);
        $this->assertSame('no_disponible', $res->body['verificacion']['estado']);
        $this->assertStringContainsString('no existe', $res->body['verificacion']['mensaje']);
    }

    public function testProbarElVideoDeUnaLeccionAjena()
    {
        $this->db->onSelect('FROM course_lessons l', [['id' => 9, 'course_id' => 3, 'page_id' => 5, 'video_id' => 'dQw4w9WgXcQ']]);

        $res = CursosAdminHandler::probarVideo($this->db, $this->post(['leccion_id' => 9, 'video_id' => 'dQw4w9WgXcQ', 'ok' => true], $this->user()));

        $this->assertError(404, $res);
        $this->assertNoWrites();
    }

    public function testLaPruebaDeOtroVideoNoSeAnota()
    {
        $this->db->onSelect('FROM course_lessons l', [['id' => 9, 'course_id' => 3, 'page_id' => 5, 'video_id' => 'dQw4w9WgXcQ']]);
        $this->puedeAdministrar();

        $res = CursosAdminHandler::probarVideo($this->db, $this->post(['leccion_id' => 9, 'video_id' => 'otroVideo12', 'ok' => true], $this->user()));

        $this->assertError(409, $res, 'cambió');
        $this->assertNoWrites();
    }

    // ============================================================ lecciones

    public function testUnLinkInvalidoNoCreaLaLeccion()
    {
        $this->db->onSelect('FROM course_modules m', [['id' => 8, 'course_id' => 3, 'page_id' => 5]]);
        $this->puedeAdministrar();
        $http = new FakeHttpClient();

        $res = CursosAdminHandler::lecciones($this->db, $this->post([
            'module_id' => 8, 'titulo' => 'Uno', 'video' => 'https://www.dailymotion.com/video/x7tgad0',
        ], $this->user()), $http);

        $this->assertError(400, $res, 'YouTube o de Vimeo');
        $this->assertSame([], $http->llamadas);
        $this->assertNoWrites();
    }

    // ======================================================= lección rota

    public function testAvisarUnVideoRotoPideElTokenDeCursos()
    {
        $req = new Request('POST', ['leccion_id' => 9], [], $this->user(), [], ['Authorization' => 'Bearer jwt-de-rezonar']);

        $this->assertError(401, CursosHandler::videoRoto($this->db, $req));
        $this->assertNoWrites();
    }

    public function testNoSeAvisaDeUnaLeccionQueNoSePuedeVer()
    {
        $this->db->onSelect('FROM course_lessons l', [[
            'id' => 9, 'course_id' => 3, 'page_id' => 5, 'curso_estado' => 'publicado', 'vista_previa' => 0, 'video_id' => 'dQw4w9WgXcQ',
        ]]);
        $this->db->onSelect('FROM course_access a', [['cuantos' => 0]]);
        $mailer = new FakeMailer();

        $res = CursosHandler::videoRoto($this->db, $this->conTokenDeCursos('POST', ['leccion_id' => 9]), $mailer);

        $this->assertError(404, $res);
        $this->assertSame([], $mailer->enviados);
        $this->assertSame(0, $this->db->countCalls('course_video_reports'));
    }

    public function testUnaLeccionSinVideoNoSeAvisa()
    {
        $this->db->onSelect('FROM course_lessons l', [[
            'id' => 9, 'course_id' => 3, 'page_id' => 5, 'curso_estado' => 'publicado', 'vista_previa' => 1, 'video_id' => null,
        ]]);
        $this->db->onSelect('FROM course_access a', [['cuantos' => 0]]);

        $this->assertError(400, CursosHandler::videoRoto($this->db, $this->conTokenDeCursos('POST', ['leccion_id' => 9])));
    }

    public function testElAvisoDeUnVideoViejoNoCambiaNada()
    {
        $this->db->onSelect('FROM course_lessons l', [[
            'id' => 9, 'course_id' => 3, 'page_id' => 5, 'curso_estado' => 'publicado', 'vista_previa' => 1, 'video_id' => 'dQw4w9WgXcQ',
        ]]);
        $this->db->onSelect('FROM course_access a', [['cuantos' => 0]]);

        $res = CursosHandler::videoRoto($this->db, $this->conTokenDeCursos('POST', ['leccion_id' => 9, 'video_id' => 'viejoVideo1']));

        $this->assertStatus(200, $res);
        $this->assertFalse($res->body['avisado']);
        $this->assertSame(0, $this->db->countCalls('course_video_reports'));
    }

    // ============================================================== portada

    private function subidaDePortada(array $archivo = null, array $headers = ['Authorization' => 'Bearer x'])
    {
        $this->cursoDeLaPagina();
        $this->puedeAdministrar();

        return new Request('POST', [], ['course_id' => 3], $this->user(), $archivo === null ? [] : ['imagen' => $archivo], $headers);
    }

    private function imagen(array $cambios = [])
    {
        return $cambios + ['name' => 'tapa.png', 'type' => 'image/png', 'tmp_name' => '/tmp/php1', 'size' => 1024, 'error' => UPLOAD_ERR_OK];
    }

    public function testLaPortadaSeSubeYQuedaEnElCursoYEnElLink()
    {
        $this->db->onSelect('SELECT link_id FROM digital_products', [[12]]);
        $req = $this->subidaDePortada($this->imagen(['name' => 'tapa.php']));
        $this->cursoDeLaPagina(); // lo vuelve a leer para responder
        $disco = new FakeDiscoDeImagenes();

        $res = CursosAdminHandler::portada($this->db, $req, $disco);

        $this->assertStatus(200, $res);
        $this->assertCount(1, $disco->guardados);
        $destino = array_keys($disco->guardados)[0];
        // La extensión sale de los bytes (PNG), nunca del nombre que mandó el navegador.
        $this->assertMatchesRegularExpression('#/uploads/[0-9a-f]+_[0-9]+\.png$#', $destino);

        $url = $this->db->paramsFor('UPDATE courses SET portada_url')[0];
        $this->assertSame(UPLOAD_URL . '/uploads/' . basename($destino), $url);
        $this->assertNotNull(\Cursos::portadaPropia($url));
        $this->assertSame([$url, 12], $this->db->paramsFor('UPDATE links SET image_url'));
    }

    public function testSacarLaPortada()
    {
        $this->cursoDeLaPagina();
        $this->puedeAdministrar();
        $this->cursoDeLaPagina();

        $res = CursosAdminHandler::portada($this->db, new Request('DELETE', [], ['course_id' => 3], $this->user()));

        $this->assertStatus(200, $res);
        $this->assertSame([null, 3], $this->db->paramsFor('UPDATE courses SET portada_url'));
    }

    public function testLaPortadaDeUnCursoAjenoNoSeSube()
    {
        $this->cursoDeLaPagina();
        $disco = new FakeDiscoDeImagenes();
        $req = new Request('POST', [], ['course_id' => 3], $this->user(), ['imagen' => $this->imagen()], ['Authorization' => 'Bearer x']);

        $this->assertError(404, CursosAdminHandler::portada($this->db, $req, $disco));
        $this->assertSame([], $disco->guardados);
        $this->assertNoWrites();
    }

    /** @dataProvider portadasRechazadas */
    public function testPortadasRechazadas($archivo, $bytes, $status, $fragmento)
    {
        $disco = new FakeDiscoDeImagenes($bytes);

        $res = CursosAdminHandler::portada($this->db, $this->subidaDePortada($archivo), $disco);

        $this->assertError($status, $res, $fragmento);
        $this->assertSame([], $disco->guardados);
        $this->assertSame(0, $this->db->countCalls('UPDATE courses'));
        $this->assertSame(0, $this->db->countCalls('UPDATE links'));
    }

    public function portadasRechazadas()
    {
        $ok = ['name' => 'tapa.png', 'type' => 'image/png', 'tmp_name' => '/tmp/php1', 'size' => 1024, 'error' => UPLOAD_ERR_OK];
        $png = FakeDiscoDeImagenes::png();

        return [
            'sin archivo'          => [null, null, 400, 'ninguna imagen'],
            'archivo vacío'        => [['error' => UPLOAD_ERR_NO_FILE] + $ok, null, 400, 'ninguna imagen'],
            'cortada por php'      => [['error' => UPLOAD_ERR_INI_SIZE] + $ok, null, 413, '600 KB'],
            'cortada a la mitad'   => [['error' => UPLOAD_ERR_PARTIAL] + $ok, null, 400, 'entera'],
            'más de 600 KB'        => [['size' => CursosAdminHandler::MAX_BYTES_PORTADA + 1] + $ok, null, 413, '600 KB'],
            'pesa más de lo dicho' => [$ok, str_repeat('a', CursosAdminHandler::MAX_BYTES_PORTADA + 1), 400, '600 KB'],
            'no es una imagen'     => [['name' => 'tapa.jpg', 'type' => 'image/jpeg'] + $ok, '<?php echo 1;', 400, 'no es una imagen'],
            'imagen truncada'      => [$ok, substr($png, 0, (int) (strlen($png) / 2)), 400, 'incompleta'],
            'ilegible'             => [$ok, false, 400, 'leer'],
        ];
    }

    public function testUnaPortadaQueSePasoDelMaximoDePhpLlegaSinArchivo()
    {
        $res = CursosAdminHandler::portada($this->db, $this->subidaDePortada(null, [
            'Authorization' => 'Bearer x', 'Content-Length' => '900000000',
        ]), new FakeDiscoDeImagenes());

        $this->assertError(413, $res, '600 KB');
    }

    /** Pegar un link de otro sitio en el JSON del curso tampoco entra. */
    public function testNoSeAceptaUnaPortadaDeOtroSitio()
    {
        $this->cursoDeLaPagina();
        $this->puedeAdministrar();

        $res = CursosAdminHandler::cursos($this->db, $this->put(['portada_url' => 'https://otro.sitio/tapa.jpg'], $this->user(), ['id' => 3]));

        $this->assertError(400, $res, 'subida a Rezon.ar');
        $this->assertSame(0, $this->db->countCalls('UPDATE courses'));
    }

    // =========================================================== materiales

    private function subida(array $archivo, array $query = ['course_id' => 3])
    {
        $this->cursoDeLaPagina();
        $this->puedeAdministrar();

        return new Request('POST', [], $query, $this->user(), ['archivo' => $archivo], ['Authorization' => 'Bearer x']);
    }

    public function testUnMaterialDeUnCursoAjenoNoSeSube()
    {
        $this->cursoDeLaPagina();
        $disco = new FakeDisco();
        $req = new Request('POST', [], ['course_id' => 3], $this->user(), [
            'archivo' => ['name' => 'a.pdf', 'tmp_name' => '/tmp/a', 'size' => 10, 'error' => UPLOAD_ERR_OK],
        ], ['Authorization' => 'Bearer x']);

        $this->assertError(404, CursosAdminHandler::materiales($this->db, $req, $disco));
        $this->assertSame([], $disco->movidos);
    }

    /** @dataProvider subidasRechazadas */
    public function testSubidasRechazadas(array $archivo, $status, $fragmento)
    {
        $disco = new FakeDisco();

        $res = CursosAdminHandler::materiales($this->db, $this->subida($archivo), $disco);

        $this->assertError($status, $res, $fragmento);
        $this->assertSame([], $disco->movidos);
        $this->assertSame(0, $this->db->countCalls('INSERT INTO course_materials'));
    }

    public function subidasRechazadas()
    {
        $ok = ['name' => 'apunte.pdf', 'type' => 'application/pdf', 'tmp_name' => '/tmp/a', 'error' => UPLOAD_ERR_OK];

        return [
            'demasiado grande'      => [['size' => MaterialesDeCursos::MAX_BYTES + 1] + $ok, 413, '20 MB'],
            'cortado por php'       => [['size' => 0, 'error' => UPLOAD_ERR_INI_SIZE] + $ok, 413, '20 MB'],
            'vacío'                 => [['size' => 0] + $ok, 400, 'vacío'],
            'sin archivo'           => [['size' => 0, 'error' => UPLOAD_ERR_NO_FILE] + $ok, 400, 'ningún archivo'],
            'cortado a la mitad'    => [['size' => 10, 'error' => UPLOAD_ERR_PARTIAL] + $ok, 400, 'entero'],
            'video por extensión'   => [['size' => 10, 'name' => 'Clase 1.MP4', 'type' => 'application/octet-stream'] + $ok, 415, 'YouTube o Vimeo'],
            'video por tipo'        => [['size' => 10, 'name' => 'clase', 'type' => 'video/quicktime'] + $ok, 415, 'YouTube o Vimeo'],
        ];
    }

    public function testSinArchivoPeroConCuerpoEsQueSePasoDelMaximoDePhp()
    {
        $this->cursoDeLaPagina();
        $this->puedeAdministrar();
        $req = new Request('POST', [], ['course_id' => 3], $this->user(), [], ['Authorization' => 'Bearer x', 'Content-Length' => '900000000']);

        $this->assertError(413, CursosAdminHandler::materiales($this->db, $req, new FakeDisco()), '20 MB');
    }

    /** El tipo que manda el navegador se puede cambiar: se mira también el contenido. */
    public function testUnVideoDisfrazadoSeBorraDespuesDeGuardarlo()
    {
        $this->db->onSelect('COALESCE(SUM(archivo_bytes)', [['cantidad' => 0, 'bytes' => 0]]);
        $disco = new FakeDisco();
        $disco->mime = 'video/mp4';

        $res = CursosAdminHandler::materiales($this->db, $this->subida([
            'name' => 'apunte.pdf', 'type' => 'application/pdf', 'tmp_name' => '/tmp/a', 'size' => 10, 'error' => UPLOAD_ERR_OK,
        ]), $disco);

        $this->assertError(415, $res);
        $this->assertCount(1, $disco->borrados);
        $this->assertSame(0, $this->db->countCalls('INSERT INTO course_materials'));
    }

    public function testElCursoLlenoNoAceptaMas()
    {
        $this->db->onSelect('COALESCE(SUM(archivo_bytes)', [['cantidad' => 3, 'bytes' => MaterialesDeCursos::MAX_BYTES_POR_CURSO - 5]]);
        $disco = new FakeDisco();

        $res = CursosAdminHandler::materiales($this->db, $this->subida([
            'name' => 'apunte.pdf', 'type' => 'application/pdf', 'tmp_name' => '/tmp/a', 'size' => 10, 'error' => UPLOAD_ERR_OK,
        ]), $disco);

        $this->assertError(409, $res, '200 MB');
        $this->assertSame([], $disco->movidos);
    }

    public function testUnaLeccionDeOtroCursoNoRecibeMateriales()
    {
        $this->db->onSelect('FROM course_lessons l', [['id' => 9, 'course_id' => 99, 'page_id' => 5]]);

        $res = CursosAdminHandler::materiales($this->db, $this->subida([
            'name' => 'apunte.pdf', 'tmp_name' => '/tmp/a', 'size' => 10, 'error' => UPLOAD_ERR_OK,
        ], ['course_id' => 3, 'leccion_id' => 9]), new FakeDisco());

        $this->assertError(400, $res, 'lección');
    }

    public function testSinCarpetaProtegidaNoSeGuarda()
    {
        $this->db->onSelect('COALESCE(SUM(archivo_bytes)', [['cantidad' => 0, 'bytes' => 0]]);
        $disco = new FakeDisco();
        $disco->escribeArchivos = false;

        $res = CursosAdminHandler::materiales($this->db, $this->subida([
            'name' => 'apunte.pdf', 'tmp_name' => '/tmp/a', 'size' => 10, 'error' => UPLOAD_ERR_OK,
        ]), $disco);

        $this->assertError(500, $res);
        $this->assertSame([], $disco->movidos);
    }

    public function testBajarUnMaterialPideElTokenDeCursos()
    {
        $this->assertError(401, CursosHandler::material($this->db, $this->get(['id' => 1], $this->user())));
    }

    public function testSinElCursoNoSeBajaElMaterial()
    {
        $this->db->onSelect('FROM course_materials mat', [[
            'id' => 1, 'course_id' => 3, 'page_id' => 5, 'archivo_ruta' => 'cursos/' . str_repeat('a', 32), 'archivo_nombre' => 'a.pdf',
        ]]);
        $this->db->onSelect('FROM course_access a', [['cuantos' => 0]]);
        $disco = new FakeDisco();

        $res = CursosHandler::material($this->db, $this->conTokenDeCursos('GET', [], ['id' => 1]), $disco);

        $this->assertError(403, $res);
    }

    public function testUnaRutaRaraNoSeLee()
    {
        $this->db->onSelect('FROM course_materials mat', [[
            'id' => 1, 'course_id' => 3, 'page_id' => 5, 'archivo_ruta' => '../config.php', 'archivo_nombre' => 'a.pdf',
        ]]);
        $this->db->onSelect('FROM course_access a', [['cuantos' => 1, 'de_por_vida' => 1, 'vence_en' => null, 'otorgado_en' => '2026-12-01']]);

        $res = CursosHandler::material($this->db, $this->conTokenDeCursos('GET', [], ['id' => 1]), new FakeDisco());

        $this->assertError(404, $res);
    }

    // =============================================================== alumnos

    public function testLosAlumnosDeUnCursoAjenoNoSeVen()
    {
        $this->cursoDeLaPagina();

        $this->assertError(404, CursosAdminHandler::alumnos($this->db, $this->get(['course_id' => 3], $this->user())));
        $this->assertSame(0, $this->db->countCalls('FROM course_access a'));
    }
}
