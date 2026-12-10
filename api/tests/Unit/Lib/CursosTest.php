<?php

namespace Tests\Unit\Lib;

use AccesosACursos;
use CargosAlComprador;
use Comision;
use Cursos;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ProgresoDeCursos;
use Tests\Support\FakePdo;

/**
 * Lo de los cursos que no necesita una base de verdad: la validación de lo
 * que manda el editor, la comisión de cursos y las consultas de accesos y
 * progreso. El circuito entero está en Integration/CursosTest.
 */
class CursosTest extends TestCase
{
    protected function tearDown(): void
    {
        CargosAlComprador::forzar(null);
        parent::tearDown();
    }

    // ------------------------------------------------------------ comisión

    public function testLaComisionDeCursosEsSuPropiaConstante()
    {
        $this->assertSame((float) COURSE_FEE_PERCENT, Comision::porcentajeDeCursos());
        $this->assertNotSame(Comision::porcentaje(), Comision::porcentajeDeCursos());
        $this->assertSame(400.0, Comision::sobre(10000, Comision::porcentajeDeCursos()));
        // Sin porcentaje, la de siempre: entradas y productos no cambian.
        $this->assertSame(1000.0, Comision::sobre(10000));
    }

    public function testLaComisionDeCursosRedondeaParaAbajoYTieneTope()
    {
        $this->assertSame(39.99, Comision::sobre(999.99, 4));
        $this->assertSame(0.0, Comision::sobre(1000, 0));
        $this->assertSame(0.0, Comision::sobre(1000, -2));
        $this->assertSame(500.0, Comision::sobre(1000, 90), 'nunca más que el tope');
    }

    public function testElPorDefectoDeCursosEsDosPorCiento()
    {
        $this->assertSame(2.0, Comision::CURSOS_POR_DEFECTO);
    }

    public function testLosCargosDeUnCursoUsanLaComisionDeCursos()
    {
        CargosAlComprador::forzar(false);
        $this->assertNull(CargosAlComprador::tasasDeCurso(true), 'apagados en la plataforma');

        CargosAlComprador::forzar([
            'mp_porcentaje' => 5, 'mp_fijo' => 0, 'mp_iva' => 21,
            'plataforma_porcentaje' => 10, 'plataforma_iva' => 21,
        ]);

        $conSplit = CargosAlComprador::tasasDeCurso(true);
        $this->assertSame((float) COURSE_FEE_PERCENT, $conSplit['plataforma_porcentaje']);
        $this->assertSame(21.0, $conSplit['plataforma_iva']);
        $this->assertSame(0.0, CargosAlComprador::tasasDeCurso(false)['plataforma_porcentaje']);
    }

    // ---------------------------------------------------------- el curso

    public function testUnCursoNuevoNecesitaTitulo()
    {
        $this->assertSame('El título es obligatorio.', Cursos::datosDelCurso([])[1]);
        $this->assertSame('El título es obligatorio.', Cursos::datosDelCurso(['titulo' => '   '])[1]);
        $this->assertNull(Cursos::datosDelCurso(['titulo' => 'Algo'])[1]);
        // Al editar, lo que no viene no se pide.
        $this->assertSame([[], null], Cursos::datosDelCurso([], true));
    }

    public function testValidaElCurso()
    {
        list($datos, $error) = Cursos::datosDelCurso([
            'titulo' => " Guitarra\n ", 'precio' => '1500.505', 'acceso_dias' => '365',
            'cargos_al_comprador' => 'true', 'portada_url' => UPLOAD_URL . '/uploads/abc_123.jpg', 'slug' => 'Guitarra-1',
        ]);

        $this->assertNull($error);
        $this->assertSame('Guitarra', $datos['titulo']);
        $this->assertSame(1500.51, $datos['precio']);
        $this->assertSame(365, $datos['acceso_dias']);
        $this->assertSame(1, $datos['cargos_al_comprador']);
        $this->assertSame('guitarra-1', $datos['slug']);
        $this->assertSame(UPLOAD_URL . '/uploads/abc_123.jpg', $datos['portada_url']);
    }

    public function testPermitirAdelantarEsUnSiONo()
    {
        $this->assertSame([['permitir_adelantar' => 1], null], Cursos::datosDelCurso(['permitir_adelantar' => true], true));
        $this->assertSame([['permitir_adelantar' => 0], null], Cursos::datosDelCurso(['permitir_adelantar' => false], true));
        $this->assertSame([['permitir_adelantar' => 0], null], Cursos::datosDelCurso(['permitir_adelantar' => 'cualquiera'], true));
        $this->assertArrayNotHasKey('permitir_adelantar', Cursos::datosDelCurso(['titulo' => 'Otro'], true)[0], 'si no llega, no se toca');
    }

    /** Vacía, la portada se saca. */
    public function testLaPortadaVaciaSeSaca()
    {
        $this->assertSame([['portada_url' => null], null], Cursos::datosDelCurso(['portada_url' => ''], true));
        $this->assertSame([['portada_url' => null], null], Cursos::datosDelCurso(['portada_url' => null], true));
    }

    /** @dataProvider portadas */
    public function testSoloVaUnaPortadaSubidaARezonar($url, $vale)
    {
        $this->assertSame($vale ? $url : null, Cursos::portadaPropia($url));
    }

    public function portadas()
    {
        $base = UPLOAD_URL . '/uploads/';

        return [
            'subida jpg'             => [$base . '6753a1f2c4b1e_1733700000.jpg', true],
            'subida png'             => [$base . 'abc_1.png', true],
            'subida webp'            => [$base . 'abc_1.webp', true],
            'subida gif'             => [$base . 'abc_1.gif', true],
            'otro sitio'             => ['https://img.test/a.jpg', false],
            'http'                   => [str_replace('https://', 'http://', $base) . 'abc_1.jpg', false],
            'dominio parecido'       => ['https://rezonar.test.evil.com/api/uploads/abc_1.jpg', false],
            'usuario en la url'      => ['https://rezonar.test@evil.com/api/uploads/abc_1.jpg', false],
            'fuera de uploads'       => [UPLOAD_URL . '/otra/abc_1.jpg', false],
            'carpeta privada'        => [$base . 'privado/cursos/abc.jpg', false],
            'subiendo de carpeta'    => [$base . '../config.jpg', false],
            'con query'              => [$base . 'abc_1.jpg?x=1', false],
            'con fragmento'          => [$base . 'abc_1.jpg#x', false],
            'con salto de línea'     => [$base . "abc_1.jpg\n", false],
            'extensión no imagen'    => [$base . 'abc_1.php', false],
            'doble extensión'        => [$base . 'abc_1.php.jpg', false],
            'svg'                    => [$base . 'abc_1.svg', false],
            'sin archivo'            => [$base, false],
            'javascript'             => ['javascript:alert(1)', false],
            'vacía'                  => ['', false],
            'null'                   => [null, false],
            'no texto'               => [['x'], false],
            'larguísima'             => [$base . str_repeat('a', 600) . '.jpg', false],
        ];
    }

    /** @dataProvider cursosInvalidos */
    public function testRechazaUnCursoInvalido(array $body, $fragmento)
    {
        list($datos, $error) = Cursos::datosDelCurso($body + ['titulo' => 'Curso']);

        $this->assertNull($datos);
        $this->assertStringContainsString($fragmento, $error);
    }

    public function cursosInvalidos()
    {
        return [
            'título largo'     => [['titulo' => str_repeat('a', 201)], 'hasta 200'],
            'precio negativo'  => [['precio' => -1], 'precio'],
            'precio texto'     => [['precio' => 'mucho'], 'precio'],
            'acceso cero'      => [['acceso_dias' => 0], 'acceso'],
            'acceso enorme'    => [['acceso_dias' => 4000], 'acceso'],
            'acceso decimal'   => [['acceso_dias' => '1.5'], 'acceso'],
            'portada http'     => [['portada_url' => 'http://img.test/a.jpg'], 'subida a Rezon.ar'],
            'portada js'       => [['portada_url' => 'javascript:alert(1)'], 'subida a Rezon.ar'],
            'portada comillas' => [['portada_url' => 'https://img.test/"onerror=x'], 'subida a Rezon.ar'],
            'portada ajena'    => [['portada_url' => 'https://img.test/a.jpg'], 'otros sitios'],
            'slug raro'        => [['slug' => 'con espacios'], 'dirección'],
            'slug guiones'     => [['slug' => '-a-'], 'dirección'],
        ];
    }

    public function testElAccesoVacioEsDePorVida()
    {
        $this->assertNull(Cursos::datosDelCurso(['titulo' => 'x', 'acceso_dias' => ''])[0]['acceso_dias']);
        $this->assertNull(Cursos::datosDelCurso(['titulo' => 'x', 'acceso_dias' => null])[0]['acceso_dias']);
    }

    public function testLaDireccionSaleDelTitulo()
    {
        $this->assertSame('guitarra-para-empezar', Cursos::slugDe('¡Guitarra para empezar!'));
        $this->assertSame('curso', Cursos::slugDe('¿¿??'));
        $this->assertTrue(Cursos::slugValido(Cursos::slugDe(str_repeat('ñandú ', 50))));
    }

    public function testElCursoSeVeEnCursosRezonar()
    {
        $this->assertSame('https://cursos.rezon.ar/c/guitarra', Cursos::url('guitarra'));
    }

    // ------------------------------------------------------ las lecciones

    public function testValidaLaLeccion()
    {
        list($datos, $error) = Cursos::datosDeLaLeccion([
            'titulo' => 'Uno', 'vista_previa' => 1, 'duracion_seg' => '300',
            'video' => ['proveedor' => 'YouTube', 'id' => 'dQw4w9WgXcQ', 'url' => 'https://youtu.be/dQw4w9WgXcQ'],
        ]);

        $this->assertNull($error);
        $this->assertSame('video', $datos['tipo']);
        $this->assertSame(1, $datos['vista_previa']);
        $this->assertSame(300, $datos['duracion_seg']);
        $this->assertSame('youtube', $datos['video_proveedor']);
        $this->assertSame('dQw4w9WgXcQ', $datos['video_id']);
        $this->assertNull($datos['video_hash']);
        $this->assertSame('sin_verificar', $datos['video_estado']);
    }

    public function testElVideoDeVimeoLlevaSuHash()
    {
        list($video, $error) = Cursos::video(['proveedor' => 'vimeo', 'id' => 76979871, 'hash' => 'a1b2c3']);

        $this->assertNull($error);
        $this->assertSame('76979871', $video['video_id']);
        $this->assertSame('a1b2c3', $video['video_hash']);
    }

    /** Fase 3: el editor manda el link como lo pegó el creador. */
    public function testElVideoPuedeLlegarComoElLinkPegado()
    {
        list($video, $error) = Cursos::video('https://vimeo.com/76979871/a1b2c3?share=copy');

        $this->assertNull($error);
        $this->assertSame('vimeo', $video['video_proveedor']);
        $this->assertSame('76979871', $video['video_id']);
        $this->assertSame('a1b2c3', $video['video_hash']);
        $this->assertSame('https://vimeo.com/76979871/a1b2c3?share=copy', $video['video_url']);
        $this->assertSame('sin_verificar', $video['video_estado']);
    }

    public function testUnLinkInvalidoDevuelveElMensajeDelValidador()
    {
        list($video, $error) = Cursos::video('https://www.youtube.com/@rezonar');

        $this->assertNull($video);
        $this->assertStringContainsString('canal', $error);
    }

    public function testMismoVideo()
    {
        $leccion = ['video_proveedor' => 'vimeo', 'video_id' => '1', 'video_hash' => 'abc'];

        $this->assertTrue(Cursos::mismoVideo(Cursos::video('https://vimeo.com/1/abc')[0], $leccion));
        $this->assertFalse(Cursos::mismoVideo(Cursos::video('https://vimeo.com/1')[0], $leccion));
        $this->assertFalse(Cursos::mismoVideo(Cursos::video('https://vimeo.com/2/abc')[0], $leccion));
        $this->assertFalse(Cursos::mismoVideo(Cursos::video(null)[0], $leccion));
        $this->assertFalse(Cursos::mismoVideo(['titulo' => 'x'], $leccion));
    }

    public function testElEditorVeElMotivoDeUnVideoQueNoAnda()
    {
        $base = ['id' => 1, 'titulo' => 'x', 'tipo' => 'video', 'orden' => 0, 'vista_previa' => 0, 'duracion_seg' => null,
            'contenido' => null, 'video_proveedor' => 'youtube', 'video_id' => 'dQw4w9WgXcQ', 'video_hash' => null,
            'video_url' => null, 'video_titulo' => 'Clase', 'video_miniatura' => null, 'video_verificado_en' => null];

        $roto = Cursos::leccionParaElCreador($base + ['video_estado' => 'no_disponible', 'video_error' => 'privado']);
        $this->assertStringContainsString('privado', $roto['video']['mensaje']);
        $this->assertSame('Clase', $roto['video']['titulo']);

        $bien = Cursos::leccionParaElCreador($base + ['video_estado' => 'ok', 'video_error' => null]);
        $this->assertNull($bien['video']['mensaje']);

        // Al alumno no le llega nada de esto.
        $this->assertArrayNotHasKey('mensaje', Cursos::leccionCompleta($base + ['video_estado' => 'ok', 'video_error' => null])['video']);
    }

    public function testElEditorTieneSuDireccion()
    {
        $this->assertStringEndsWith('/admin/cursos/7', Cursos::urlDelEditor('7'));
    }

    public function testQuitarElVideoLimpiaTodo()
    {
        list($video, $error) = Cursos::video(null);

        $this->assertNull($error);
        $this->assertNull($video['video_proveedor']);
        $this->assertNull($video['video_estado']);
    }

    /** @dataProvider videosInvalidos */
    public function testRechazaUnVideoInvalido($video)
    {
        list($datos, $error) = Cursos::video($video);

        $this->assertNull($datos);
        $this->assertNotNull($error);
    }

    public function videosInvalidos()
    {
        return [
            'no es objeto ni texto' => [42],
            'link de otro servicio' => ['https://www.dailymotion.com/video/x7tgad0'],
            'link de una lista'     => ['https://www.youtube.com/playlist?list=PL123'],
            'otro servicio'         => [['proveedor' => 'dailymotion', 'id' => 'x7tgad0']],
            'id de youtube corto'   => [['proveedor' => 'youtube', 'id' => 'abc']],
            'id con html'           => [['proveedor' => 'youtube', 'id' => '"><script>']],
            'id de vimeo con letras'=> [['proveedor' => 'vimeo', 'id' => '123abc']],
            'hash en youtube'       => [['proveedor' => 'youtube', 'id' => 'dQw4w9WgXcQ', 'hash' => 'abc']],
            'hash con barra'        => [['proveedor' => 'vimeo', 'id' => '1', 'hash' => 'a/b']],
            'link sin https'        => [['proveedor' => 'vimeo', 'id' => '1', 'url' => 'http://vimeo.com/1']],
        ];
    }

    public function testRechazaUnTipoDeLeccionDesconocido()
    {
        $this->assertStringContainsString('tipo', Cursos::datosDeLaLeccion(['titulo' => 'x', 'tipo' => 'quiz'])[1]);
    }

    public function testElIndiceNoTraeElVideoNiElTexto()
    {
        $fila = [
            'id' => '3', 'titulo' => 'Uno', 'tipo' => 'video', 'orden' => '0', 'vista_previa' => '0', 'duracion_seg' => null,
            'contenido' => 'secreto', 'video_proveedor' => 'vimeo', 'video_id' => '1', 'video_hash' => 'h',
            'video_estado' => 'ok', 'video_url' => 'https://vimeo.com/1/h', 'video_verificado_en' => null, 'video_error' => null,
        ];

        $indice = Cursos::leccionEnElIndice($fila);
        $this->assertArrayNotHasKey('video', $indice);
        $this->assertArrayNotHasKey('contenido', $indice);

        $completa = Cursos::leccionCompleta($fila);
        $this->assertSame('secreto', $completa['contenido']);
        $this->assertArrayNotHasKey('url', $completa['video'], 'el link original es del creador');

        $this->assertSame('https://vimeo.com/1/h', Cursos::leccionParaElCreador($fila)['video']['url']);
    }

    // ------------------------------------------------------------ accesos

    public function testUnaOrdenSinCuentaNoDaAcceso()
    {
        $db = new FakePdo();
        $db->onSelect('FROM product_orders o', [['user_id' => null, 'course_id' => 3, 'acceso_dias' => null]]);

        $this->assertFalse(AccesosACursos::otorgarPorOrden($db, 7));
        $this->assertFalse($db->ran('INSERT INTO course_access'));
    }

    public function testUnaOrdenQueNoEsDeUnCursoNoDaAcceso()
    {
        $db = new FakePdo();

        $this->assertFalse(AccesosACursos::otorgarPorOrden($db, 7));
        $this->assertFalse($db->ran('INSERT INTO course_access'));
    }

    public function testElAccesoVenceSegunElCurso()
    {
        $db = new FakePdo();
        $db->onSelect('FROM product_orders o', [['user_id' => 9, 'course_id' => 3, 'acceso_dias' => 30]]);
        $db->onWrite('INSERT INTO course_access', 1);

        $this->assertTrue(AccesosACursos::otorgarPorOrden($db, 7));
        $llamada = $db->callsFor('INSERT INTO course_access')[0];
        $this->assertStringContainsString('NOW() + INTERVAL ? DAY', $llamada['sql']);
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $llamada['sql']);
        $this->assertSame([3, 9, 'compra', 7, 30], $llamada['params']);
    }

    public function testRevocarPideUnMotivoConocido()
    {
        $this->expectException(InvalidArgumentException::class);

        AccesosACursos::revocarPorOrden(new FakePdo(), 7, 'porque si');
    }

    public function testRevocarNoPisaUnaRevocacionAnterior()
    {
        $db = new FakePdo();
        AccesosACursos::revocarPorOrden($db, 7, 'contracargo');

        $this->assertStringContainsString('revocado_en IS NULL', $db->callsFor('UPDATE course_access')[0]['sql']);
    }

    public function testElProgresoGuardaElMaximoYNoDescompleta()
    {
        $db = new FakePdo();
        ProgresoDeCursos::marcar($db, 9, 4, 999999, false);

        $llamada = $db->callsFor('INSERT INTO course_progress')[0];
        $this->assertSame([9, 4, ProgresoDeCursos::SEGUNDOS_MAXIMOS], $llamada['params']);
        $this->assertStringContainsString('GREATEST(segundos_vistos', $llamada['sql']);
        $this->assertStringContainsString('COALESCE(completada_en', $llamada['sql']);
    }

    public function testUnVideoSeCompletaAlNoventaYCincoPorCiento()
    {
        $this->assertFalse(ProgresoDeCursos::llegoAlFinal(900, 1000), 'al 90 % todavía no');
        $this->assertFalse(ProgresoDeCursos::llegoAlFinal(949, 1000));
        $this->assertTrue(ProgresoDeCursos::llegoAlFinal(950, 1000));
        $this->assertTrue(ProgresoDeCursos::llegoAlFinal(1200, 1000));
        $this->assertFalse(ProgresoDeCursos::llegoAlFinal(5000, null), 'sin duración no se adivina');
        $this->assertFalse(ProgresoDeCursos::llegoAlFinal(5000, 0));
    }
}
