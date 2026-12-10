<?php

namespace Tests\Unit\Handlers;

use EvaluacionesHandler;
use Request;
use Tests\Support\HandlerTestCase;

/**
 * Los bordes de los endpoints de preguntas y evaluaciones con FakePdo: quién
 * puede llamar, qué métodos y qué se rechaza antes de tocar la base. El
 * circuito con datos de verdad está en Integration/EvaluacionesTest.
 */
class EvaluacionesHandlersTest extends HandlerTestCase
{
    private function puedeAdministrar()
    {
        $this->db->onSelect('SELECT 1 FROM pages p', [[1]]);
    }

    private function cuestionario(array $datos = [])
    {
        $this->db->onSelect('FROM course_quizzes q', [$datos + [
            'id' => 9, 'lesson_id' => 4, 'tipo' => 'evaluacion', 'segundo' => null, 'titulo' => 'Parcial',
            'minimo_aprobacion' => 70, 'reintentos' => 3, 'leccion_titulo' => 'Parcial', 'leccion_tipo' => 'evaluacion',
            'duracion_seg' => null, 'vista_previa' => 0, 'course_id' => 3, 'page_id' => 5, 'curso_estado' => 'publicado',
        ]]);
    }

    public function testResponderPideElTokenDeCursos()
    {
        $this->assertError(401, EvaluacionesHandler::responder($this->db, new Request('POST')));

        $req = new Request('POST', [], [], $this->user(), [], ['Authorization' => 'Bearer jwt-de-rezonar']);
        $this->assertError(401, EvaluacionesHandler::responder($this->db, $req));
        $this->assertNoWrites();
    }

    public function testMetodos()
    {
        $this->assertError(405, EvaluacionesHandler::responder($this->db, new Request('GET')));
        $this->assertError(405, EvaluacionesHandler::cuestionarios($this->db, $this->patch()));
        $this->assertError(405, EvaluacionesHandler::intentos($this->db, $this->put([], $this->user())));
    }

    private function patch()
    {
        return new Request('PATCH', [], [], $this->user(), [], ['Authorization' => 'Bearer token-de-prueba']);
    }

    public function testElEditorPideSesion()
    {
        $this->assertError(401, EvaluacionesHandler::cuestionarios($this->db, $this->get(['leccion_id' => 4])));
        $this->assertError(401, EvaluacionesHandler::intentos($this->db, $this->post(['cuestionario_id' => 9, 'user_id' => 2])));
        $this->assertNoWrites();
    }

    public function testUnaLeccionAjenaNoSeToca()
    {
        $this->db->onSelect('FROM course_lessons l', [['id' => 4, 'tipo' => 'video', 'page_id' => 5, 'course_id' => 3]]);

        $res = EvaluacionesHandler::cuestionarios($this->db, $this->post(['leccion_id' => 4, 'preguntas' => []], $this->user()));

        $this->assertError(404, $res);
        $this->assertNoWrites();
    }

    public function testSinLeccionEs404()
    {
        $this->assertError(404, EvaluacionesHandler::cuestionarios($this->db, $this->get(['leccion_id' => 'x'], $this->user())));
        $this->assertError(404, EvaluacionesHandler::cuestionarios($this->db, $this->put([], $this->user(), ['id' => 77])));
    }

    public function testUnCuestionarioInvalidoNoSeGuarda()
    {
        $this->db->onSelect('FROM course_lessons l', [['id' => 4, 'tipo' => 'video', 'duracion_seg' => 60, 'page_id' => 5, 'course_id' => 3]]);
        $this->puedeAdministrar();

        $res = EvaluacionesHandler::cuestionarios($this->db, $this->post([
            'leccion_id' => 4, 'segundo' => 90, 'preguntas' => [['tipo' => 'verdadero_falso', 'enunciado' => 'x', 'correcta' => true]],
        ], $this->user()));

        $this->assertError(400, $res, 'después del final');
        $this->assertNoWrites();
    }

    public function testAlEditarTambienSeValida()
    {
        $this->cuestionario(['leccion_tipo' => 'video', 'duracion_seg' => 60]);
        $this->puedeAdministrar();

        $res = EvaluacionesHandler::cuestionarios($this->db, $this->put(['preguntas' => []], $this->user(), ['id' => 9]));

        $this->assertError(400, $res, 'al menos una');
        $this->assertNoWrites();
    }

    public function testIntentosDeUnCuestionarioAjeno()
    {
        $this->cuestionario();

        $res = EvaluacionesHandler::intentos($this->db, $this->post(['cuestionario_id' => 9, 'user_id' => 2], $this->user()));

        $this->assertError(404, $res);
        $this->assertNoWrites();
    }

    public function testUnaPlacaDePreguntaNoTieneIntentosExtra()
    {
        $this->cuestionario(['tipo' => 'pregunta', 'leccion_tipo' => 'video']);
        $this->puedeAdministrar();
        $this->db->onSelect('FROM course_access WHERE course_id', [[1]]);

        $res = EvaluacionesHandler::intentos($this->db, $this->post(['cuestionario_id' => 9, 'user_id' => 2], $this->user()));

        $this->assertError(400, $res, 'Sólo las evaluaciones');
        $this->assertNoWrites();
    }

    public function testLasRespuestasDeUnAlumnoPidenSesionGetYElCursoPropio()
    {
        $this->assertError(401, EvaluacionesHandler::respuestas($this->db, new Request('GET', [], ['course_id' => 3, 'user_id' => 2])));
        $this->assertError(405, EvaluacionesHandler::respuestas($this->db, $this->post(['course_id' => 3, 'user_id' => 2], $this->user())));
        $this->assertError(404, EvaluacionesHandler::respuestas($this->db, $this->get(['course_id' => 'x', 'user_id' => 2], $this->user())));

        // Un curso de una página que no administra.
        $this->db->onSelect('SELECT * FROM courses WHERE id', [['id' => 3, 'page_id' => 5, 'slug' => 'guitarra']]);
        $this->assertError(404, EvaluacionesHandler::respuestas($this->db, $this->get(['course_id' => 3, 'user_id' => 2], $this->user())));
        $this->assertFalse($this->db->ran('course_quiz_attempts'));
    }

    public function testLasRespuestasSonDeAlguienQueTuvoElCurso()
    {
        $this->db->onSelect('SELECT * FROM courses WHERE id', [['id' => 3, 'page_id' => 5, 'slug' => 'guitarra']]);
        $this->puedeAdministrar();

        $res = EvaluacionesHandler::respuestas($this->db, $this->get(['course_id' => 3, 'user_id' => 2], $this->user()));

        $this->assertError(404, $res, 'Alumno no encontrado');
        $this->assertFalse($this->db->ran('course_quiz_attempts'));
    }

    public function testResponderUnCuestionarioQueNoExiste()
    {
        $this->db->onSelect('FROM oauth_tokens t', [[
            'id' => 1, 'user_id' => 2, 'expira_en' => gmdate('Y-m-d H:i:s', time() + 600), 'scope' => 'cursos',
            'resource' => 'https://cursos.rezon.ar', 'email' => 'a@test.local', 'name' => 'A',
        ]]);

        $req = new Request('POST', ['cuestionario_id' => 'x'], [], null, [], ['Authorization' => 'Bearer de-cursos']);

        $this->assertError(404, EvaluacionesHandler::responder($this->db, $req));
        $this->assertFalse($this->db->ran('INSERT INTO course_quiz_attempts'));
    }
}
