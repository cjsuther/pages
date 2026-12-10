<?php

namespace Tests\Unit\Handlers;

use CompraProductoHandler;
use CursosAdminHandler;
use CursosHandler;
use Request;
use Tests\Support\FakeHttpClient;
use Tests\Support\HandlerTestCase;

/**
 * Los bordes de los endpoints de cursos con FakePdo: quién puede llamar,
 * qué métodos y qué se rechaza antes de tocar la base. El circuito con datos
 * de verdad está en Integration/CursosTest.
 */
class CursosHandlersTest extends HandlerTestCase
{
    private function puedeAdministrar()
    {
        $this->db->onSelect('SELECT 1 FROM pages p', [[1]]);
    }

    // ================================================================ alumno

    /** @dataProvider endpointsDelAlumno */
    public function testElAlumnoNecesitaElTokenDeCursos($metodo, $verbo)
    {
        $res = CursosHandler::$metodo($this->db, new Request($verbo));

        $this->assertError(401, $res);
    }

    /** El JWT de rezon.ar no es un token de cursos. */
    /** @dataProvider endpointsDelAlumno */
    public function testLaSesionDeRezonarNoAlcanza($metodo, $verbo)
    {
        $req = new Request($verbo, [], [], $this->user(), [], ['Authorization' => 'Bearer jwt-de-rezonar']);

        $this->assertError(401, CursosHandler::$metodo($this->db, $req));
        $this->assertNoWrites();
    }

    public function endpointsDelAlumno()
    {
        return [
            'mis cursos' => ['misCursos', 'GET'],
            'curso'      => ['curso', 'GET'],
            'lección'    => ['leccion', 'GET'],
            'progreso'   => ['progreso', 'POST'],
        ];
    }

    public function testMetodosDelAlumno()
    {
        $this->assertError(405, CursosHandler::misCursos($this->db, new Request('POST')));
        $this->assertError(405, CursosHandler::curso($this->db, new Request('DELETE')));
        $this->assertError(405, CursosHandler::leccion($this->db, new Request('POST')));
        $this->assertError(405, CursosHandler::progreso($this->db, new Request('GET')));
    }

    public function testSoloElCreadorConElCursoSinPublicarEstaEnVistaPrevia()
    {
        $this->assertTrue(CursosHandler::esVistaPrevia('borrador', true));
        $this->assertTrue(CursosHandler::esVistaPrevia('archivado', true));
        $this->assertFalse(CursosHandler::esVistaPrevia('publicado', true), 'publicado, el creador con acceso cursa');
        $this->assertFalse(CursosHandler::esVistaPrevia('borrador', false), 'un alumno sigue cursando un curso despublicado');
    }

    // =============================================================== creador

    public function testElEditorPideSesion()
    {
        $this->assertError(401, CursosAdminHandler::cursos($this->db, $this->post(['page_id' => 5, 'titulo' => 'x'])));
        $this->assertError(401, CursosAdminHandler::modulos($this->db, $this->post(['course_id' => 1, 'titulo' => 'x'])));
        $this->assertError(401, CursosAdminHandler::lecciones($this->db, $this->post(['module_id' => 1, 'titulo' => 'x'])));
        $this->assertError(401, CursosAdminHandler::publicar($this->db, $this->post(['id' => 1])));
        $this->assertError(401, CursosAdminHandler::devolver($this->db, $this->post(['codigo' => 'abc'])));
        $this->assertNoWrites();
    }

    public function testNoSeCreaUnCursoEnUnaPaginaAjena()
    {
        $res = CursosAdminHandler::cursos($this->db, $this->post(['page_id' => 5, 'titulo' => 'Mío'], $this->user()));

        $this->assertError(404, $res);
        $this->assertNoWrites();
    }

    public function testUnCursoSinTituloNoSeCrea()
    {
        $this->puedeAdministrar();

        $res = CursosAdminHandler::cursos($this->db, $this->post(['page_id' => 5, 'titulo' => ''], $this->user()));

        $this->assertError(400, $res, 'título');
        $this->assertNoWrites();
    }

    public function testUnCursoAjenoNoSeEdita()
    {
        $this->db->onSelect('FROM courses WHERE id = ?', [['id' => 3, 'page_id' => 5, 'slug' => 'x', 'product_id' => 40]]);

        $res = CursosAdminHandler::cursos($this->db, $this->put(['titulo' => 'Mío'], $this->user(), ['id' => 3]));

        $this->assertError(404, $res);
        $this->assertNoWrites();
    }

    public function testUnEstadoDesconocidoSeRechaza()
    {
        $this->db->onSelect('FROM courses WHERE id = ?', [['id' => 3, 'page_id' => 5, 'slug' => 'x', 'product_id' => 40]]);
        $this->puedeAdministrar();

        $res = CursosAdminHandler::publicar($this->db, $this->post(['id' => 3, 'estado' => 'vendido'], $this->user()));

        $this->assertError(400, $res, 'estado');
        $this->assertNoWrites();
    }

    public function testUnaLeccionConUnVideoInvalidoNoSeGuarda()
    {
        $this->db->onSelect('FROM course_modules m', [['id' => 8, 'course_id' => 3, 'page_id' => 5]]);
        $this->puedeAdministrar();

        $res = CursosAdminHandler::lecciones($this->db, $this->post([
            'module_id' => 8, 'titulo' => 'Uno', 'video' => ['proveedor' => 'youtube', 'id' => '<script>'],
        ], $this->user()));

        $this->assertError(400, $res, 'video');
        $this->assertNoWrites();
    }

    public function testNoSeDevuelveUnaCompraDeOtraPagina()
    {
        $this->db->onSelect('WHERE o.codigo = ?', [['id' => 7, 'codigo' => 'abc', 'pagina_id' => 5, 'tipo' => 'curso']]);
        $http = new FakeHttpClient();

        $res = CursosAdminHandler::devolver($this->db, $this->post(['codigo' => 'abc', 'confirmacion' => 100], $this->user()), $http);

        $this->assertError(404, $res);
        $this->assertSame([], $http->llamadas);
        $this->assertNoWrites();
    }

    // ================================================================ compra

    public function testComprarUnCursoSinSesionNoCreaNada()
    {
        $this->db->onSelect('lg.type = "productos"', [[
            'id' => 300, 'text' => 'Guitarra', 'image_url' => null, 'page_id' => 5,
            'producto_id' => 40, 'tipo' => 'curso', 'oculto' => 0, 'borrado_en' => null,
            'precio' => '10000.00', 'archivo_ruta' => null, 'archivo_nombre' => null, 'archivo_bytes' => null,
        ]]);
        $http = new FakeHttpClient();

        $res = CompraProductoHandler::comprar($this->db, new Request('POST', [
            'link_id' => 300, 'nombre' => 'Ana', 'email' => 'ana@example.com',
        ]), $http);

        $this->assertError(401, $res, 'iniciar sesión');
        $this->assertSame([], $http->llamadas);
        $this->assertNoWrites();
    }
}
