<?php

namespace Tests\Integration;

use AlumnosDeCursos;
use ImagenesHuerfanas;
use CursosAdminHandler;
use CursosHandler;
use OAuthHandler;
use ProductosDigitales;
use Request;
use Tests\Support\Esquema;
use Tests\Support\FakeDisco;
use Tests\Support\FakeDiscoDeImagenes;
use Tests\Support\FakeHttpClient;
use Tests\Support\FakeMailer;
use Tests\Support\IntegracionTestCase;
use VideosDeCursos;

/**
 * La fase 3 de cursos contra una MariaDB de verdad: el creador arma el curso
 * desde cursos.rezon.ar con el token del SSO, pega links de video que se
 * normalizan y verifican por oEmbed (simulado), los prueba en el editor,
 * sube materiales y ve a sus alumnos; un alumno avisa que un video no carga
 * y el cron diario revisa los videos y le avisa al creador.
 */
class CursosEditorTest extends IntegracionTestCase
{
    private const VERIFICADOR = 'verificador-de-cursos-0123456789-abcdefghijklmnopqrstuv';

    private $duenaId;
    private $paginaId;
    private $alumnoId;
    private $tokenDuena;
    private $tokenAlumno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->duenaId = $this->usuario('duena@test.local', 'Dueña');
        $this->paginaId = $this->pagina($this->duenaId);
        $this->alumnoId = $this->usuario('alumno@test.local', 'Alumno Uno');

        foreach (Esquema::sentencias(file_get_contents(Esquema::raiz() . '/migration_oauth_cursos.sql')) as $sentencia) {
            if (strpos(ltrim($sentencia), 'INSERT IGNORE INTO oauth_clients') === 0) {
                $this->db->exec($sentencia);
            }
        }

        $this->tokenDuena = $this->tokenDeCursos($this->duenaId, 'duena@test.local');
        $this->tokenAlumno = $this->tokenDeCursos($this->alumnoId, 'alumno@test.local');
    }

    // ============================================================ fixtures

    private function tokenDeCursos($userId, $email)
    {
        $pedido = [
            'client_id' => 'cursos', 'redirect_uri' => 'https://cursos.rezon.ar/auth/vuelta', 'response_type' => 'code',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFICADOR, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256', 'scope' => 'cursos', 'resource' => 'https://cursos.rezon.ar', 'state' => 'e',
        ];
        $aprobado = OAuthHandler::aprobar($this->db, $this->post($pedido, $this->user($userId, $email)));
        $this->assertStatus(200, $aprobado);
        parse_str((string) parse_url($aprobado->body['redirect_to'], PHP_URL_QUERY), $vuelta);

        $token = OAuthHandler::token($this->db, new Request('POST', [], [], null, [], [], [
            'grant_type' => 'authorization_code', 'code' => $vuelta['code'], 'client_id' => 'cursos',
            'redirect_uri' => 'https://cursos.rezon.ar/auth/vuelta', 'code_verifier' => self::VERIFICADOR,
        ]));
        $this->assertStatus(200, $token);

        return $token->body['access_token'];
    }

    /** Un pedido desde cursos.rezon.ar: sin JWT, con el token del SSO. */
    private function enCursos($token, $method = 'GET', array $body = [], array $query = [], array $files = [])
    {
        return new Request($method, $body, $query, null, $files, ['Authorization' => 'Bearer ' . $token]);
    }

    /** Crea un curso con un módulo desde el editor de cursos.rezon.ar. Devuelve [cursoId, moduloId]. */
    private function cursoConModulo()
    {
        $res = CursosAdminHandler::cursos($this->db, $this->enCursos($this->tokenDuena, 'POST', [
            'page_id' => $this->paginaId, 'titulo' => 'Guitarra desde cero', 'precio' => '10000',
        ]));
        $this->assertStatus(201, $res);
        $cursoId = $res->body['curso']['id'];

        $modulo = CursosAdminHandler::modulos($this->db, $this->enCursos($this->tokenDuena, 'POST', [
            'course_id' => $cursoId, 'titulo' => 'Primeros acordes',
        ]));
        $this->assertStatus(201, $modulo);

        return [$cursoId, $modulo->body['id']];
    }

    private function leccionConVideo($moduloId, $link, FakeHttpClient $http, array $extra = [])
    {
        $res = CursosAdminHandler::lecciones($this->db, $this->enCursos($this->tokenDuena, 'POST', $extra + [
            'module_id' => $moduloId, 'titulo' => 'La mano izquierda', 'video' => $link,
        ]), $http);
        $this->assertStatus(201, $res);

        return $res->body['id'];
    }

    private function leccion($id)
    {
        return $this->fila('SELECT * FROM course_lessons WHERE id = ?', [$id]);
    }

    private function darAcceso($cursoId, $userId)
    {
        $this->insertar('course_access', ['course_id' => $cursoId, 'user_id' => $userId, 'origen' => 'manual']);
    }

    private function publicar($cursoId)
    {
        $this->assertStatus(200, CursosAdminHandler::publicar($this->db, $this->enCursos($this->tokenDuena, 'POST', ['id' => $cursoId])));
    }

    private function hace($horas, $columna, $leccionId)
    {
        $this->db->prepare("UPDATE course_lessons SET $columna = NOW() - INTERVAL $horas HOUR WHERE id = ?")->execute([$leccionId]);
    }

    // ============================================================== editor

    public function testElEditorDeCursosEntraConElTokenDelSso()
    {
        $res = CursosAdminHandler::paginas($this->db, $this->enCursos($this->tokenDuena));
        $this->assertStatus(200, $res);
        $this->assertSame([['id' => $this->paginaId, 'titulo' => 'La Sala', 'url_slug' => 'la-sala', 'cursos' => 0]], $res->body['paginas']);

        list($cursoId) = $this->cursoConModulo();

        $this->assertSame(1, CursosAdminHandler::paginas($this->db, $this->enCursos($this->tokenDuena))->body['paginas'][0]['cursos']);
        $this->assertSame([], CursosAdminHandler::paginas($this->db, $this->enCursos($this->tokenAlumno))->body['paginas']);

        // El alumno no puede editar el curso de otra página.
        $this->assertStatus(404, CursosAdminHandler::cursos($this->db, $this->enCursos($this->tokenAlumno, 'GET', [], ['id' => $cursoId])));
    }

    public function testPegarUnLinkGuardaElVideoNormalizadoYVerificado()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $http = (new FakeHttpClient())->responde('vimeo.com/api/oembed.json', 200, [
            'title' => 'Clase 1', 'duration' => 754, 'thumbnail_url' => 'https://i.vimeocdn.com/video/1.jpg',
        ]);

        $id = $this->leccionConVideo($moduloId, 'vimeo.com/123456789/abcdef1234', $http);
        $l = $this->leccion($id);

        $this->assertSame('vimeo', $l['video_proveedor']);
        $this->assertSame('123456789', $l['video_id']);
        $this->assertSame('abcdef1234', $l['video_hash']);
        $this->assertSame('https://vimeo.com/123456789/abcdef1234', $l['video_url']);
        $this->assertSame('ok', $l['video_estado']);
        $this->assertNotNull($l['video_verificado_en']);
        $this->assertSame('Clase 1', $l['video_titulo']);
        $this->assertSame('https://i.vimeocdn.com/video/1.jpg', $l['video_miniatura']);
        $this->assertSame(754, (int) $l['duracion_seg']);

        $temario = CursosAdminHandler::cursos($this->db, $this->enCursos($this->tokenDuena, 'GET', [], ['id' => $cursoId]))->body;
        $video = $temario['modulos'][0]['lecciones'][0]['video'];
        $this->assertSame('ok', $video['estado']);
        $this->assertSame('Clase 1', $video['titulo']);
        $this->assertNull($video['mensaje']);
    }

    public function testSiElServicioNoContestaLaLeccionSeGuardaIgual()
    {
        list(, $moduloId) = $this->cursoConModulo();
        $http = (new FakeHttpClient())->responde('youtube.com/oembed', 0, '');

        $l = $this->leccion($this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ', $http));

        $this->assertSame('dQw4w9WgXcQ', $l['video_id']);
        $this->assertSame('sin_verificar', $l['video_estado']);
        $this->assertSame('sin_respuesta', $l['video_error']);
    }

    public function testUnVideoQueNoExisteQuedaNoDisponibleConElMotivo()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $http = (new FakeHttpClient())->responde('youtube.com/oembed', 404, 'Not Found');
        $mailer = new FakeMailer();

        $l = $this->leccion($this->leccionConVideo($moduloId, 'https://www.youtube.com/shorts/dQw4w9WgXcQ', $http));

        $this->assertSame('no_disponible', $l['video_estado']);
        $this->assertSame('no_encontrado', $l['video_error']);

        $temario = CursosAdminHandler::cursos($this->db, $this->enCursos($this->tokenDuena, 'GET', [], ['id' => $cursoId]))->body;
        $this->assertStringContainsString('no existe', $temario['modulos'][0]['lecciones'][0]['video']['mensaje']);
        $this->assertSame([], $mailer->enviados, 'el creador lo está viendo: no hace falta mail');
    }

    public function testVolverAGuardarElMismoVideoNoBorraLaVerificacion()
    {
        list(, $moduloId) = $this->cursoConModulo();
        $http = (new FakeHttpClient())->responde('youtube.com/oembed', 200, ['title' => 'Clase']);
        $id = $this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ', $http);

        $otro = new FakeHttpClient();
        $res = CursosAdminHandler::lecciones($this->db, $this->enCursos($this->tokenDuena, 'PUT', [
            'titulo' => 'Otro título', 'video' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=5',
        ], ['id' => $id]), $otro);
        $this->assertStatus(200, $res);

        $l = $this->leccion($id);
        $this->assertSame('ok', $l['video_estado']);
        $this->assertSame('Clase', $l['video_titulo']);
        $this->assertSame('https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=5', $l['video_url']);
        $this->assertSame([], $otro->llamadas, 'el mismo video no se vuelve a verificar');
    }

    public function testCambiarElVideoLoVuelveAVerificarYOlvidaLosAvisos()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $id = $this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ',
            (new FakeHttpClient())->responde('oembed', 200, ['title' => 'Vieja']));
        $this->publicar($cursoId);
        $this->darAcceso($cursoId, $this->alumnoId);
        CursosHandler::videoRoto($this->db, $this->enCursos($this->tokenAlumno, 'POST', ['leccion_id' => $id]), new FakeMailer());
        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM course_video_reports WHERE lesson_id = ?', [$id]));

        $http = (new FakeHttpClient())->responde('vimeo.com/api', 200, ['title' => 'Nueva']);
        $res = CursosAdminHandler::lecciones($this->db, $this->enCursos($this->tokenDuena, 'PUT', [
            'video' => 'https://player.vimeo.com/video/123456789?h=abcdef1234',
        ], ['id' => $id]), $http);
        $this->assertStatus(200, $res);

        $l = $this->leccion($id);
        $this->assertSame('vimeo', $l['video_proveedor']);
        $this->assertSame('ok', $l['video_estado']);
        $this->assertSame('Nueva', $l['video_titulo']);
        $this->assertNull($l['video_aviso_en']);
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM course_video_reports WHERE lesson_id = ?', [$id]));
    }

    public function testQuitarElVideoLimpiaTodo()
    {
        list(, $moduloId) = $this->cursoConModulo();
        $id = $this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ', (new FakeHttpClient())->responde('oembed', 200, ['title' => 'x']));

        $res = CursosAdminHandler::lecciones($this->db, $this->enCursos($this->tokenDuena, 'PUT', ['tipo' => 'texto', 'video' => null], ['id' => $id]), new FakeHttpClient());
        $this->assertStatus(200, $res);

        $l = $this->leccion($id);
        $this->assertNull($l['video_proveedor']);
        $this->assertNull($l['video_estado']);
        $this->assertNull($l['video_titulo']);
    }

    public function testLaPruebaDelEditorEsLaQueVale()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        // Vimeo restringido a cursos.rezon.ar: el oEmbed no lo puede confirmar.
        $id = $this->leccionConVideo($moduloId, 'https://vimeo.com/123456789', (new FakeHttpClient())->responde('oembed', 403, ''));
        $this->assertSame('sin_verificar', $this->leccion($id)['video_estado']);
        $this->assertSame('restringido', $this->leccion($id)['video_error']);

        $res = CursosAdminHandler::probarVideo($this->db, $this->enCursos($this->tokenDuena, 'POST', [
            'leccion_id' => $id, 'video_id' => '123456789', 'ok' => true, 'duracion_seg' => 321,
        ]));
        $this->assertStatus(200, $res);
        $l = $this->leccion($id);
        $this->assertSame('ok', $l['video_estado']);
        $this->assertNull($l['video_error']);
        $this->assertSame(321, (int) $l['duracion_seg']);

        $res = CursosAdminHandler::probarVideo($this->db, $this->enCursos($this->tokenDuena, 'POST', [
            'leccion_id' => $id, 'video_id' => '123456789', 'ok' => false, 'motivo' => 'dominio',
        ]));
        $this->assertStatus(200, $res);
        $this->assertSame('no_disponible', $this->leccion($id)['video_estado']);
        $this->assertSame('dominio', $this->leccion($id)['video_error']);
        $this->assertStringContainsString('cursos.rezon.ar', $res->body['modulos'][0]['lecciones'][0]['video']['mensaje']);

        // Un motivo inventado se guarda como genérico.
        CursosAdminHandler::probarVideo($this->db, $this->enCursos($this->tokenDuena, 'POST', [
            'leccion_id' => $id, 'video_id' => '123456789', 'ok' => false, 'motivo' => '<script>',
        ]));
        $this->assertSame('reproductor', $this->leccion($id)['video_error']);
        $this->assertNotNull($cursoId);
    }

    // ======================================================= lección rota

    public function testUnAlumnoAvisaQueUnVideoNoCargaYLeLlegaUnMailAlCreador()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $id = $this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ', (new FakeHttpClient())->responde('oembed', 200, ['title' => 'x']));
        $this->publicar($cursoId);
        $this->darAcceso($cursoId, $this->alumnoId);
        $mailer = new FakeMailer();

        $res = CursosHandler::videoRoto($this->db, $this->enCursos($this->tokenAlumno, 'POST', [
            'leccion_id' => $id, 'video_id' => 'dQw4w9WgXcQ', 'motivo' => 'embed_deshabilitado',
        ]), $mailer);

        $this->assertStatus(200, $res);
        $this->assertTrue($res->body['avisado']);
        $this->assertStringContainsString('ya le avisamos al creador', $res->body['mensaje']);
        $l = $this->leccion($id);
        $this->assertSame('no_disponible', $l['video_estado']);
        $this->assertSame('embed_deshabilitado', $l['video_error']);
        $this->assertNotNull($l['video_aviso_en']);

        $mail = $mailer->mensajePara('duena@test.local');
        $this->assertNotNull($mail);
        $this->assertStringContainsString('no se puede ver', $mail['asunto']);
        $this->assertStringContainsString('La mano izquierda', $mail['html']);
        $this->assertStringContainsString('/admin/cursos/' . $cursoId, $mail['texto']);
        $this->assertStringContainsString('no permite que se lo inserte', $mail['texto']);

        // El mismo alumno otra vez: no cambia nada ni sale otro mail.
        $res = CursosHandler::videoRoto($this->db, $this->enCursos($this->tokenAlumno, 'POST', ['leccion_id' => $id]), $mailer);
        $this->assertStatus(200, $res);
        $this->assertFalse($res->body['avisado']);
        $this->assertCount(1, $mailer->enviados);

        // Otro alumno el mismo día: se anota, pero el creador ya tiene su mail.
        $otro = $this->usuario('otro@test.local', 'Otro');
        $this->darAcceso($cursoId, $otro);
        CursosHandler::videoRoto($this->db, $this->enCursos($this->tokenDeCursos($otro, 'otro@test.local'), 'POST', ['leccion_id' => $id]), $mailer);
        $this->assertCount(1, $mailer->enviados);
        $this->assertSame(2, (int) $this->valor('SELECT COUNT(*) FROM course_video_reports WHERE lesson_id = ?', [$id]));

        // Al día siguiente, otro aviso sí llega.
        $this->hace(25, 'video_aviso_en', $id);
        $this->db->prepare('UPDATE course_video_reports SET reportado_en = NOW() - INTERVAL 25 HOUR')->execute();
        CursosHandler::videoRoto($this->db, $this->enCursos($this->tokenAlumno, 'POST', ['leccion_id' => $id]), $mailer);
        $this->assertCount(2, $mailer->enviados);
    }

    public function testSiElMailNoSaleSeVuelveAIntentarConElProximoAviso()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $id = $this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ', (new FakeHttpClient())->responde('oembed', 200, ['title' => 'x']));
        $this->publicar($cursoId);
        $this->darAcceso($cursoId, $this->alumnoId);

        $res = CursosHandler::videoRoto($this->db, $this->enCursos($this->tokenAlumno, 'POST', ['leccion_id' => $id]),
            (new FakeMailer())->fallarCon('SMTP caído'));

        $this->assertStatus(200, $res);
        $this->assertNull($this->leccion($id)['video_aviso_en']);
    }

    public function testSinAccesoSoloSeAvisaDeUnaVistaPrevia()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $http = (new FakeHttpClient())->responde('oembed', 200, ['title' => 'x'])->responde('oembed', 200, ['title' => 'y']);
        $paga = $this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ', $http);
        $muestra = $this->leccionConVideo($moduloId, 'https://youtu.be/a-B_c1D2e3F', $http, ['vista_previa' => true]);
        $mailer = new FakeMailer();

        // En borrador no existe para el alumno.
        $this->assertStatus(404, CursosHandler::videoRoto($this->db, $this->enCursos($this->tokenAlumno, 'POST', ['leccion_id' => $muestra]), $mailer));

        $this->publicar($cursoId);
        $this->assertStatus(404, CursosHandler::videoRoto($this->db, $this->enCursos($this->tokenAlumno, 'POST', ['leccion_id' => $paga]), $mailer));
        $this->assertStatus(200, CursosHandler::videoRoto($this->db, $this->enCursos($this->tokenAlumno, 'POST', ['leccion_id' => $muestra]), $mailer));
        $this->assertSame('ok', $this->leccion($paga)['video_estado']);
        $this->assertSame('no_disponible', $this->leccion($muestra)['video_estado']);
    }

    // ============================================================== cron

    public function testLaRevisionDiaria()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $alta = (new FakeHttpClient())
            ->responde('oembed', 200, ['title' => 'a'])->responde('oembed', 200, ['title' => 'b'])
            ->responde('oembed', 200, ['title' => 'c'])->responde('oembed', 200, ['title' => 'd']);
        $borrado = $this->leccionConVideo($moduloId, 'https://youtu.be/aaaaaaaaaaa', $alta);
        $vuelve = $this->leccionConVideo($moduloId, 'https://youtu.be/bbbbbbbbbbb', $alta);
        $restringido = $this->leccionConVideo($moduloId, 'https://vimeo.com/123456789', $alta);
        $reciente = $this->leccionConVideo($moduloId, 'https://youtu.be/ccccccccccc', $alta);
        $this->db->prepare("UPDATE course_lessons SET video_estado = 'no_disponible', video_error = 'privado' WHERE id = ?")->execute([$vuelve]);

        // Un curso en borrador no tiene alumnos: no se revisa.
        $mailer = new FakeMailer();
        $this->assertSame(0, VideosDeCursos::revisar($this->db, 100, new FakeHttpClient(), $mailer)['revisadas']);

        $this->publicar($cursoId);
        foreach ([$borrado, $vuelve, $restringido] as $id) {
            $this->hace(30, 'video_verificado_en', $id);
        }

        $http = (new FakeHttpClient())
            ->responde('aaaaaaaaaaa', 404, 'Not Found')
            ->responde('bbbbbbbbbbb', 200, ['title' => 'De nuevo'])
            ->responde('123456789', 403, '');

        $resumen = VideosDeCursos::revisar($this->db, 100, $http, $mailer);

        $this->assertSame(['revisadas' => 3, 'ok' => 1, 'rotas' => 1, 'sin_respuesta' => 1, 'avisos' => 1], $resumen);
        $this->assertCount(3, $http->llamadas, 'la revisada hace poco no se vuelve a pedir');
        $this->assertSame('no_disponible', $this->leccion($borrado)['video_estado']);
        $this->assertSame('ok', $this->leccion($vuelve)['video_estado'], 'el video volvió: la lección se arregla sola');
        $this->assertNull($this->leccion($vuelve)['video_error']);
        $this->assertSame('ok', $this->leccion($restringido)['video_estado'], 'un 403 de Vimeo no da por roto un video que se vio');
        $this->assertSame('ok', $this->leccion($reciente)['video_estado']);

        $this->assertCount(1, $mailer->enviados);
        $this->assertStringContainsString('no existe', $mailer->enviados[0]['texto']);

        // Otra corrida enseguida: no hay nada para revisar.
        $this->assertSame(0, VideosDeCursos::revisar($this->db, 100, new FakeHttpClient(), $mailer)['revisadas']);

        // Al otro día, el video sigue borrado: no se repite el mail por la misma rotura.
        $this->hace(30, 'video_verificado_en', $borrado);
        VideosDeCursos::revisar($this->db, 100, (new FakeHttpClient())->responde('aaaaaaaaaaa', 404, ''), $mailer);
        $this->assertCount(1, $mailer->enviados);
    }

    public function testLaRevisionVaEnTandasYJuntaLasRotasEnUnMail()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $alta = new FakeHttpClient();
        $ids = [];

        foreach (['aaaaaaaaaaa', 'bbbbbbbbbbb', 'ccccccccccc'] as $video) {
            $alta->responde('oembed', 200, ['title' => $video]);
            $ids[] = $this->leccionConVideo($moduloId, 'https://youtu.be/' . $video, $alta);
        }

        $this->publicar($cursoId);
        $this->db->prepare('UPDATE course_lessons SET video_verificado_en = NULL')->execute();
        $mailer = new FakeMailer();

        $http = (new FakeHttpClient())->responde('oembed', 401, '')->responde('oembed', 401, '');
        $this->assertSame(2, VideosDeCursos::revisar($this->db, 2, $http, $mailer)['revisadas']);
        $this->assertCount(1, $mailer->enviados);
        $this->assertStringContainsString('2 lecciones', $mailer->enviados[0]['asunto']);

        $http = (new FakeHttpClient())->responde('oembed', 500, '');
        $this->assertSame(1, VideosDeCursos::revisar($this->db, 2, $http, $mailer)['sin_respuesta']);
        $this->assertSame('ok', $this->leccion($ids[2])['video_estado'], 'si el servicio no contesta, no cambia nada');
    }

    public function testSinEmailValidoNoSeAvisa()
    {
        $this->db->prepare("UPDATE users SET email = 'no-es-un-mail' WHERE id = ?")->execute([$this->duenaId]);
        $this->assertNull(VideosDeCursos::destinatario($this->db, $this->paginaId));
        $this->assertNull(VideosDeCursos::destinatario($this->db, 999999));

        $this->db->prepare("UPDATE pages SET email_contacto = 'contacto@la-sala.test' WHERE id = ?")->execute([$this->paginaId]);
        $this->assertSame('contacto@la-sala.test', VideosDeCursos::destinatario($this->db, $this->paginaId)['email']);
        $this->assertFalse(VideosDeCursos::avisar($this->db, $this->paginaId, [], new FakeMailer()));
    }

    // ============================================================= portada

    private function subirPortada($cursoId, $token, FakeDiscoDeImagenes $disco)
    {
        return CursosAdminHandler::portada($this->db, $this->enCursos($token, 'POST', [], ['course_id' => $cursoId], [
            'imagen' => ['name' => 'tapa.jpg', 'type' => 'image/jpeg', 'tmp_name' => '/tmp/php9', 'size' => 300, 'error' => UPLOAD_ERR_OK],
        ]), $disco);
    }

    public function testLaPortadaSeSubeARezonarYLlegaAlLinkYAlAlumno()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ', (new FakeHttpClient())->responde('oembed', 200, ['title' => 'x']));
        $this->publicar($cursoId);
        $disco = new FakeDiscoDeImagenes();

        // Quien no administra la página no la cambia.
        $this->assertStatus(404, $this->subirPortada($cursoId, $this->tokenAlumno, $disco));
        $this->assertSame([], $disco->guardados);

        $res = $this->subirPortada($cursoId, $this->tokenDuena, $disco);

        $this->assertStatus(200, $res);
        $url = $res->body['curso']['portada_url'];
        $this->assertStringStartsWith(UPLOAD_URL . '/uploads/', $url);
        $this->assertStringEndsWith('.png', $url, 'la extensión sale de los bytes, no del nombre');
        $this->assertSame($url, $this->valor('SELECT portada_url FROM courses WHERE id = ?', [$cursoId]));
        $this->assertSame($url, $this->valor('SELECT l.image_url FROM links l JOIN digital_products d ON d.link_id = l.id JOIN courses c ON c.product_id = d.id WHERE c.id = ?', [$cursoId]));

        // La limpieza de imágenes no la toma por huérfana.
        $this->assertArrayHasKey(basename($url), ImagenesHuerfanas::enUso($this->db));

        // El alumno la ve.
        $this->darAcceso($cursoId, $this->alumnoId);
        $slug = $this->valor('SELECT slug FROM courses WHERE id = ?', [$cursoId]);
        $this->assertSame($url, CursosHandler::curso($this->db, $this->enCursos($this->tokenAlumno, 'GET', [], ['slug' => $slug]))->body['curso']['portada_url']);
        $this->assertSame($url, CursosHandler::misCursos($this->db, $this->enCursos($this->tokenAlumno))->body['cursos'][0]['portada_url']);

        // Volver a mandar la misma dirección en el JSON vale; una de otro sitio, no.
        $this->assertStatus(200, CursosAdminHandler::cursos($this->db, $this->enCursos($this->tokenDuena, 'PUT', ['portada_url' => $url], ['id' => $cursoId])));
        $this->assertStatus(400, CursosAdminHandler::cursos($this->db, $this->enCursos($this->tokenDuena, 'PUT', ['portada_url' => 'https://otro.sitio/tapa.jpg'], ['id' => $cursoId])));
        $this->assertSame($url, $this->valor('SELECT portada_url FROM courses WHERE id = ?', [$cursoId]));

        // Sacarla la saca de los dos lados.
        $sin = CursosAdminHandler::portada($this->db, $this->enCursos($this->tokenDuena, 'DELETE', [], ['course_id' => $cursoId]));
        $this->assertStatus(200, $sin);
        $this->assertNull($sin->body['curso']['portada_url']);
        $this->assertNull($this->valor('SELECT portada_url FROM courses WHERE id = ?', [$cursoId]));
        $this->assertNull($this->valor('SELECT l.image_url FROM links l JOIN digital_products d ON d.link_id = l.id JOIN courses c ON c.product_id = d.id WHERE c.id = ?', [$cursoId]));
    }

    public function testCrearUnCursoConUnaPortadaDeOtroSitioNoSePuede()
    {
        $res = CursosAdminHandler::cursos($this->db, $this->enCursos($this->tokenDuena, 'POST', [
            'page_id' => $this->paginaId, 'titulo' => 'Con portada ajena', 'portada_url' => 'https://otro.sitio/tapa.jpg',
        ]));

        $this->assertStatus(400, $res);
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM courses'));
    }

    /** Una portada vieja de otro sitio que quedó en la base no llega a ningún <img>. */
    public function testUnaPortadaAjenaQueQuedoEnLaBaseNoSeMuestra()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ', (new FakeHttpClient())->responde('oembed', 200, ['title' => 'x']));
        $this->db->prepare('UPDATE courses SET portada_url = ? WHERE id = ?')->execute(['https://otro.sitio/tapa.jpg', $cursoId]);
        $this->publicar($cursoId);
        $this->darAcceso($cursoId, $this->alumnoId);
        $slug = $this->valor('SELECT slug FROM courses WHERE id = ?', [$cursoId]);

        $this->assertNull(CursosAdminHandler::cursos($this->db, $this->enCursos($this->tokenDuena, 'GET', [], ['id' => $cursoId]))->body['curso']['portada_url']);
        $this->assertNull(CursosHandler::curso($this->db, $this->enCursos($this->tokenAlumno, 'GET', [], ['slug' => $slug]))->body['curso']['portada_url']);
        $this->assertNull(CursosHandler::misCursos($this->db, $this->enCursos($this->tokenAlumno))->body['cursos'][0]['portada_url']);
        // Al publicar tampoco se copió al link del linktree.
        $this->assertNull($this->valor('SELECT l.image_url FROM links l JOIN digital_products d ON d.link_id = l.id JOIN courses c ON c.product_id = d.id WHERE c.id = ?', [$cursoId]));
    }

    // ========================================================== materiales

    public function testMaterialesDelCurso()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $leccionId = $this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ', (new FakeHttpClient())->responde('oembed', 200, ['title' => 'x']));
        $disco = new FakeDisco();

        $res = CursosAdminHandler::materiales($this->db, $this->enCursos($this->tokenDuena, 'POST', [], ['course_id' => $cursoId, 'leccion_id' => $leccionId], [
            'archivo' => ['name' => '../../Acordes "básicos".pdf', 'type' => 'application/pdf', 'tmp_name' => '/tmp/php123', 'size' => 2048, 'error' => UPLOAD_ERR_OK],
        ]), $disco);

        $this->assertStatus(201, $res);
        $material = $res->body['materiales'][0];
        $this->assertSame('Acordes básicos.pdf', $material['nombre']);
        $this->assertSame($leccionId, $material['leccion_id']);
        $this->assertSame(2048, $material['bytes']);
        $this->assertArrayNotHasKey('archivo_ruta', $material);

        $ruta = $this->valor('SELECT archivo_ruta FROM course_materials WHERE id = ?', [$material['id']]);
        $this->assertMatchesRegularExpression('#^cursos/[0-9a-f]{32}$#', $ruta);
        $enDisco = ProductosDigitales::rutaEnDisco($ruta);
        $this->assertArrayHasKey($enDisco, $disco->archivos);
        $this->assertArrayHasKey(ProductosDigitales::raiz() . 'cursos/.htaccess', $disco->archivos);

        // El alumno sin el curso no lo baja; con el curso, sí, como adjunto.
        $this->assertStatus(403, CursosHandler::material($this->db, $this->enCursos($this->tokenAlumno, 'GET', [], ['id' => $material['id']]), $disco));
        $this->darAcceso($cursoId, $this->alumnoId);
        $bajada = CursosHandler::material($this->db, $this->enCursos($this->tokenAlumno, 'GET', [], ['id' => $material['id']]), $disco);
        $this->assertStatus(200, $bajada);
        $this->assertSame('application/octet-stream', $bajada->headers['Content-Type']);
        $this->assertStringContainsString('attachment;', $bajada->headers['Content-Disposition']);

        // La creadora también lo baja, sin haberlo comprado.
        $this->assertStatus(200, CursosHandler::material($this->db, $this->enCursos($this->tokenDuena, 'GET', [], ['id' => $material['id']]), $disco));

        $lista = CursosAdminHandler::materiales($this->db, $this->enCursos($this->tokenDuena, 'GET', [], ['course_id' => $cursoId]), $disco);
        $this->assertCount(1, $lista->body['materiales']);

        // El alumno no los administra.
        $this->assertStatus(404, CursosAdminHandler::materiales($this->db, $this->enCursos($this->tokenAlumno, 'DELETE', [], ['id' => $material['id']]), $disco));

        $borrado = CursosAdminHandler::materiales($this->db, $this->enCursos($this->tokenDuena, 'DELETE', [], ['id' => $material['id']]), $disco);
        $this->assertStatus(200, $borrado);
        $this->assertSame([], $borrado->body['materiales']);
        $this->assertContains($enDisco, $disco->borrados);
        $this->assertStatus(404, CursosHandler::material($this->db, $this->enCursos($this->tokenAlumno, 'GET', [], ['id' => $material['id']]), $disco));
    }

    public function testUnMaterialSinArchivoEnDiscoDa404()
    {
        list($cursoId) = $this->cursoConModulo();
        $id = $this->insertar('course_materials', [
            'course_id' => $cursoId, 'archivo_ruta' => 'cursos/' . str_repeat('b', 32), 'archivo_nombre' => 'x.pdf', 'archivo_bytes' => 10,
        ]);

        $this->assertStatus(404, CursosHandler::material($this->db, $this->enCursos($this->tokenDuena, 'GET', [], ['id' => $id]), new FakeDisco()));
    }

    // ============================================================= alumnos

    public function testLaListaDeAlumnosYSuExcel()
    {
        list($cursoId, $moduloId) = $this->cursoConModulo();
        $leccionId = $this->leccionConVideo($moduloId, 'https://youtu.be/dQw4w9WgXcQ', (new FakeHttpClient())->responde('oembed', 200, ['title' => 'x']));
        $this->darAcceso($cursoId, $this->alumnoId);
        $this->insertar('course_progress', ['user_id' => $this->alumnoId, 'lesson_id' => $leccionId, 'segundos_vistos' => 100, 'completada_en' => date('Y-m-d H:i:s')]);
        $otro = $this->usuario('otra@test.local', 'Otra');
        $this->insertar('course_access', ['course_id' => $cursoId, 'user_id' => $otro, 'origen' => 'manual', 'revocado_en' => date('Y-m-d H:i:s'), 'motivo_revocacion' => 'manual']);
        $vencida = $this->usuario('vencida@test.local', 'Vencida');
        $this->insertar('course_access', ['course_id' => $cursoId, 'user_id' => $vencida, 'origen' => 'gratis', 'vence_en' => '2020-01-01 00:00:00']);

        $res = CursosAdminHandler::alumnos($this->db, $this->enCursos($this->tokenDuena, 'GET', [], ['course_id' => $cursoId]));

        $this->assertStatus(200, $res);
        $porEmail = array_column($res->body['alumnos'], null, 'email');
        $this->assertSame('vigente', $porEmail['alumno@test.local']['estado']);
        $this->assertSame(1, $porEmail['alumno@test.local']['completadas']);
        $this->assertSame(1, $porEmail['alumno@test.local']['lecciones']);
        $this->assertSame('revocado', $porEmail['otra@test.local']['estado']);
        $this->assertSame(0, $porEmail['otra@test.local']['completadas']);
        $this->assertSame('vencido', $porEmail['vencida@test.local']['estado']);

        $excel = CursosAdminHandler::alumnos($this->db, $this->enCursos($this->tokenDuena, 'GET', [], ['course_id' => $cursoId, 'formato' => 'excel']));
        $this->assertStatus(200, $excel);
        $this->assertStringStartsWith('PK', $excel->raw);
        $this->assertStringContainsString('alumnos-guitarra-desde-cero.xlsx', implode(' ', array_map('strval', $excel->headers)));

        // Con un curso sin alumnos, la lista está vacía.
        $res = CursosAdminHandler::cursos($this->db, $this->enCursos($this->tokenDuena, 'POST', ['page_id' => $this->paginaId, 'titulo' => 'Otro']));
        $this->assertSame([], AlumnosDeCursos::delCurso($this->db, $res->body['curso']['id']));

        // El alumno no ve la lista.
        $this->assertStatus(404, CursosAdminHandler::alumnos($this->db, $this->enCursos($this->tokenAlumno, 'GET', [], ['course_id' => $cursoId])));
    }
}
