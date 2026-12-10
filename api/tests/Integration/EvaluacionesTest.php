<?php

namespace Tests\Integration;

use AlumnosDeCursos;
use CursosAdminHandler;
use CursosHandler;
use EvaluacionesHandler;
use OAuth;
use Request;
use Tests\Support\Esquema;
use Tests\Support\FakeHttpClient;
use Tests\Support\IntegracionTestCase;

/**
 * Preguntas sobre el video y evaluaciones contra una MariaDB de verdad: el
 * creador las arma, el alumno contesta, la API corrige, guarda los intentos y
 * no lo deja avanzar sin aprobar; el creador ve los resultados y le habilita
 * más intentos.
 */
class EvaluacionesTest extends IntegracionTestCase
{
    private $duenaId;
    private $paginaId;
    private $alumnoId;
    private $curso;
    private $tokens = [];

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

        $this->curso = $this->armarCurso();
    }

    // ============================================================ fixtures

    private function duena()
    {
        return $this->user($this->duenaId, 'duena@test.local');
    }

    /**
     * Un curso publicado con: un video de 10 minutos, una lección de
     * evaluación, una de texto después y otro video al final.
     */
    private function armarCurso()
    {
        $res = CursosAdminHandler::cursos($this->db, $this->post([
            'page_id' => $this->paginaId, 'titulo' => 'Guitarra desde cero', 'precio' => '10000',
        ], $this->duena()));
        $this->assertStatus(201, $res);
        $curso = $res->body['curso'];

        $modulo = CursosAdminHandler::modulos($this->db, $this->post(['course_id' => $curso['id'], 'titulo' => 'Uno'], $this->duena()));
        $sinRed = new FakeHttpClient();
        $leccion = function (array $datos) use ($modulo, $sinRed) {
            $r = CursosAdminHandler::lecciones($this->db, $this->post(['module_id' => $modulo->body['id']] + $datos, $this->duena()), $sinRed);
            $this->assertStatus(201, $r);

            return $r->body['id'];
        };

        $ids = [
            'video'      => $leccion(['titulo' => 'La mano izquierda', 'duracion_seg' => 600,
                'video' => ['proveedor' => 'vimeo', 'id' => '123456789', 'hash' => 'abcdef1234']]),
            'evaluacion' => $leccion(['titulo' => 'Parcial', 'tipo' => 'evaluacion']),
            'texto'      => $leccion(['titulo' => 'Lectura', 'tipo' => 'texto', 'contenido' => 'Hola']),
            'muestra'    => $leccion(['titulo' => 'Muestra', 'vista_previa' => true,
                'video' => ['proveedor' => 'youtube', 'id' => 'dQw4w9WgXcQ']]),
        ];

        $this->assertStatus(200, CursosAdminHandler::publicar($this->db, $this->post(['id' => $curso['id']], $this->duena())));

        return ['id' => $curso['id'], 'slug' => $curso['slug']] + $ids;
    }

    private function darAcceso($userId)
    {
        $this->insertar('course_access', ['course_id' => $this->curso['id'], 'user_id' => $userId, 'origen' => 'manual']);
    }

    /** Un token de cursos de la persona, directo en la base. */
    private function token($userId)
    {
        if (!isset($this->tokens[$userId])) {
            $token = 'token-de-cursos-' . $userId;
            $this->insertar('oauth_tokens', [
                'token_hash' => OAuth::hash($token), 'client_id' => 'cursos', 'user_id' => $userId,
                'resource' => OAuth::RECURSO_CURSOS, 'scope' => OAuth::SCOPE_CURSOS,
                'expira_en' => gmdate('Y-m-d H:i:s', time() + 3600),
            ]);
            $this->tokens[$userId] = $token;
        }

        return $this->tokens[$userId];
    }

    private function enCursos($userId, $method = 'GET', array $query = [], array $body = [])
    {
        return new Request($method, $body, $query, null, [], ['Authorization' => 'Bearer ' . $this->token($userId)]);
    }

    private function opcionMultiple($enunciado, $correcta = 1, $explicacion = null)
    {
        return ['tipo' => 'opcion_multiple', 'enunciado' => $enunciado, 'opciones' => ['Do', 'Re', 'Mi'],
            'correcta' => $correcta, 'explicacion' => $explicacion];
    }

    private function crearCuestionario($leccionId, array $datos)
    {
        $r = EvaluacionesHandler::cuestionarios($this->db, $this->post(['leccion_id' => $leccionId] + $datos, $this->duena()));
        $this->assertStatus(201, $r);

        return $r->body['id'];
    }

    /** Una placa de pregunta en el segundo 30 y la evaluación de la lección Parcial (3 preguntas, 70 %, 1 reintento). */
    private function conPreguntas($reintentos = 1)
    {
        $placa = $this->crearCuestionario($this->curso['video'], [
            'tipo' => 'pregunta', 'segundo' => 30,
            'preguntas' => [$this->opcionMultiple('¿Qué nota es?', 1, 'Es Re: segundo traste.')],
        ]);
        $parcial = $this->crearCuestionario($this->curso['evaluacion'], [
            'titulo' => 'Parcial 1', 'minimo_aprobacion' => 70, 'reintentos' => $reintentos,
            'preguntas' => [
                $this->opcionMultiple('Uno', 0, 'Porque sí'),
                ['tipo' => 'verdadero_falso', 'enunciado' => 'Dos', 'correcta' => true],
                // Ésta no muestra la correcta: sólo cuenta para el puntaje.
                ['tipo' => 'verdadero_falso', 'enunciado' => 'Tres', 'correcta' => false, 'mostrar_correcta' => false],
            ],
        ]);

        return [$placa, $parcial];
    }

    private function preguntasDe($quizId)
    {
        return array_map('intval', $this->db->query('SELECT id FROM course_questions WHERE quiz_id = ' . (int) $quizId . ' ORDER BY orden')
            ->fetchAll(\PDO::FETCH_COLUMN));
    }

    private function responder($userId, $quizId, array $respuestas)
    {
        return EvaluacionesHandler::responder($this->db, $this->enCursos($userId, 'POST', [], [
            'cuestionario_id' => $quizId, 'respuestas' => $respuestas,
        ]));
    }

    /** Responde el parcial con cuántas correctas se pida (de 3). */
    private function rendirParcial($userId, $parcial, $correctas)
    {
        list($a, $b, $c) = $this->preguntasDe($parcial);
        $respuestas = [
            $a => $correctas >= 1 ? 0 : 2,
            $b => $correctas >= 2,
            $c => $correctas >= 3 ? false : true,
        ];

        return $this->responder($userId, $parcial, array_combine(array_map('strval', array_keys($respuestas)), array_values($respuestas)));
    }

    private function leccion($userId, $leccionId)
    {
        return CursosHandler::leccion($this->db, $this->enCursos($userId, 'GET', ['id' => $leccionId]));
    }

    private function progreso($userId, $leccionId, $segundos, $completada = false)
    {
        return CursosHandler::progreso($this->db, $this->enCursos($userId, 'POST', [], [
            'leccion_id' => $leccionId, 'segundos' => $segundos, 'completada' => $completada,
        ]));
    }

    private function alumnos()
    {
        $r = CursosAdminHandler::alumnos($this->db, $this->get(['course_id' => $this->curso['id']], $this->duena()));
        $this->assertStatus(200, $r);

        return $r->body['alumnos'];
    }

    // ============================================================ el creador

    public function testElCreadorArmaPlacasYEvaluacionesYVeLasRespuestas()
    {
        list($placa, $parcial) = $this->conPreguntas();
        $alFinal = $this->crearCuestionario($this->curso['video'], [
            'tipo' => 'evaluacion', 'segundo' => '', 'reintentos' => null,
            'preguntas' => [['tipo' => 'verdadero_falso', 'enunciado' => '¿Seguro?', 'correcta' => 'true']],
        ]);

        $r = EvaluacionesHandler::cuestionarios($this->db, $this->get(['leccion_id' => $this->curso['video']], $this->duena()));
        $this->assertStatus(200, $r);
        $lista = $r->body['cuestionarios'];
        $this->assertSame([$placa, $alFinal], array_column($lista, 'id'), 'por segundo, los del final al final');
        $this->assertSame(30, $lista[0]['segundo']);
        $this->assertNull($lista[1]['segundo']);
        $this->assertNull($lista[1]['reintentos'], 'reintentos ilimitados');
        $this->assertNull($lista[1]['intentos']);
        $this->assertSame(1, $lista[0]['preguntas'][0]['correcta']);
        $this->assertSame('Es Re: segundo traste.', $lista[0]['preguntas'][0]['explicacion']);
        $this->assertTrue($lista[1]['preguntas'][0]['correcta']);

        $parcialEnElEditor = EvaluacionesHandler::cuestionarios($this->db, $this->get(['leccion_id' => $this->curso['evaluacion']], $this->duena()));
        $this->assertSame([true, true, false], array_column($parcialEnElEditor->body['cuestionarios'][0]['preguntas'], 'mostrar_correcta'));

        $eval = $this->fila('SELECT * FROM course_quizzes WHERE id = ?', [$parcial]);
        $this->assertSame('evaluacion', $eval['tipo']);
        $this->assertSame(70, (int) $eval['minimo_aprobacion']);
        $this->assertSame(1, (int) $eval['reintentos']);

        // Los valores por defecto: 70 % e intentos ilimitados (NULL, aunque la
        // columna tenga DEFAULT 3 en la migración ya aplicada).
        $porDefecto = $this->crearCuestionario($this->curso['video'], [
            'tipo' => 'evaluacion', 'segundo' => 300, 'preguntas' => [$this->opcionMultiple('x')],
        ]);
        $fila = $this->fila('SELECT * FROM course_quizzes WHERE id = ?', [$porDefecto]);
        $this->assertSame(70, (int) $fila['minimo_aprobacion']);
        $this->assertNull($fila['reintentos']);

        // Con cantidad de intentos: se guarda como reintentos (además del primero).
        $conTope = $this->crearCuestionario($this->curso['video'], [
            'tipo' => 'evaluacion', 'segundo' => 310, 'intentos' => 4, 'preguntas' => [$this->opcionMultiple('x')],
        ]);
        $this->assertSame(3, (int) $this->fila('SELECT reintentos FROM course_quizzes WHERE id = ?', [$conTope])['reintentos']);

        // Editar reemplaza las preguntas; borrar la saca.
        $r = EvaluacionesHandler::cuestionarios($this->db, $this->put([
            'tipo' => 'pregunta', 'segundo' => 45, 'preguntas' => [$this->opcionMultiple('Otra', 2)],
        ], $this->duena(), ['id' => $placa]));
        $this->assertStatus(200, $r);
        $this->assertSame(45, $r->body['cuestionarios'][0]['segundo']);
        $this->assertSame('Otra', $r->body['cuestionarios'][0]['preguntas'][0]['enunciado']);
        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM course_questions WHERE quiz_id = ?', [$placa]));

        $this->assertStatus(200, EvaluacionesHandler::cuestionarios($this->db, $this->delete(['id' => $porDefecto], $this->duena())));
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM course_questions WHERE quiz_id = ?', [$porDefecto]));
    }

    public function testLoQueNoSePuedeArmar()
    {
        $this->conPreguntas();
        $post = function ($leccionId, array $datos) {
            return EvaluacionesHandler::cuestionarios($this->db, $this->post(['leccion_id' => $leccionId] + $datos, $this->duena()));
        };

        $r = $post($this->curso['video'], ['segundo' => 600, 'preguntas' => [$this->opcionMultiple('x')]]);
        $this->assertStatus(400, $r);
        $this->assertStringContainsString('después del final', $r->body['error']);

        $r = $post($this->curso['video'], ['tipo' => 'pregunta', 'segundo' => 10,
            'preguntas' => [$this->opcionMultiple('a'), $this->opcionMultiple('b')]]);
        $this->assertStatus(400, $r);

        $r = $post($this->curso['texto'], ['preguntas' => [$this->opcionMultiple('x')]]);
        $this->assertStatus(400, $r);

        $r = $post($this->curso['evaluacion'], ['preguntas' => [$this->opcionMultiple('x')]]);
        $this->assertStatus(409, $r, 'una evaluación por lección');

        // Otra página no ve ni toca las preguntas.
        $otraId = $this->usuario('otra@test.local', 'Otra');
        $this->pagina($otraId, 'otra', 'Otra');
        $r = EvaluacionesHandler::cuestionarios($this->db, $this->get(['leccion_id' => $this->curso['video']], $this->user($otraId, 'otra@test.local')));
        $this->assertStatus(404, $r);
    }

    // ============================================================ el alumno

    public function testElAlumnoNoRecibeLasRespuestasAntesDeContestar()
    {
        list($placa) = $this->conPreguntas();
        $this->darAcceso($this->alumnoId);

        $r = $this->leccion($this->alumnoId, $this->curso['video']);
        $this->assertStatus(200, $r);
        $c = $r->body['leccion']['cuestionarios'];
        $this->assertCount(1, $c);
        $this->assertSame($placa, $c[0]['id']);
        $this->assertSame(['Do', 'Re', 'Mi'], $c[0]['preguntas'][0]['opciones']);
        $json = json_encode($r->body);
        $this->assertStringNotContainsString('correcta', $json);
        $this->assertStringNotContainsString('explicacion', $json);
        $this->assertStringNotContainsString('segundo traste', $json);
        $this->assertSame(['intentos' => 0, 'permitidos' => 1, 'restantes' => 1, 'aprobado' => false, 'resuelto' => false,
            'bloqueado' => false, 'mejor_puntaje' => null, 'ultimo_puntaje' => null], $c[0]['estado']);

        // Quien mira la vista previa sin el curso no recibe preguntas.
        $otro = $this->usuario('curioso@test.local', 'Curioso');
        $this->crearCuestionario($this->curso['muestra'], ['segundo' => 5, 'preguntas' => [$this->opcionMultiple('x')]]);
        $r = $this->leccion($otro, $this->curso['muestra']);
        $this->assertStatus(200, $r);
        $this->assertSame([], $r->body['leccion']['cuestionarios']);
        $this->assertStatus(403, $this->responder($otro, $placa, []));
    }

    public function testLaPlacaDePreguntaSeContestaUnaVezYMuestraLaExplicacion()
    {
        list($placa) = $this->conPreguntas();
        $this->darAcceso($this->alumnoId);
        $pregunta = $this->preguntasDe($placa)[0];

        $this->assertStatus(400, $this->responder($this->alumnoId, $placa, []));
        $this->assertStatus(400, $this->responder($this->alumnoId, $placa, [(string) $pregunta => 7]), 'una opción que no existe');

        $r = $this->responder($this->alumnoId, $placa, [(string) $pregunta => 2]);
        $this->assertStatus(200, $r);
        $this->assertFalse($r->body['aprobado']);
        $this->assertSame(0, $r->body['correctas']);
        $this->assertSame([['pregunta_id' => $pregunta, 'correcta' => false, 'respuesta_correcta' => 1,
            'explicacion' => 'Es Re: segundo traste.']], $r->body['detalle']);
        $this->assertTrue($r->body['estado']['resuelto'], 'equivocarse también la resuelve: se sigue');
        $this->assertTrue($r->body['guardado']);

        $this->assertStatus(409, $this->responder($this->alumnoId, $placa, [(string) $pregunta => 1]));

        $intento = $this->fila('SELECT * FROM course_quiz_attempts WHERE quiz_id = ?', [$placa]);
        $this->assertSame(1, (int) $intento['numero']);
        $this->assertSame(0, (int) $intento['puntaje']);
        // Con la foto de la pregunta tal como la vio el alumno.
        $this->assertSame([[
            'pregunta_id' => $pregunta, 'respuesta' => 2, 'correcta' => false, 'tipo' => 'opcion_multiple',
            'enunciado' => '¿Qué nota es?', 'opciones' => ['Do', 'Re', 'Mi'], 'respuesta_correcta' => 1,
        ]], json_decode($intento['respuestas'], true));
    }

    public function testNoSeAdelantaElVideoNiSeCompletaConUnaPlacaPendiente()
    {
        list($placa) = $this->conPreguntas();
        $this->darAcceso($this->alumnoId);

        $r = $this->progreso($this->alumnoId, $this->curso['video'], 590, true);
        $this->assertStatus(200, $r);
        $this->assertFalse($r->body['completada']);
        $this->assertSame(1, $r->body['pendientes']);
        $this->assertSame(30, (int) $this->valor('SELECT segundos_vistos FROM course_progress WHERE lesson_id = ?', [$this->curso['video']]),
            'adelantar más allá de la placa no cuenta');

        $this->responder($this->alumnoId, $placa, [(string) $this->preguntasDe($placa)[0] => 1]);

        $r = $this->progreso($this->alumnoId, $this->curso['video'], 590);
        $this->assertTrue($r->body['completada'], 'con la placa contestada, al 90 % se completa');
        $this->assertSame(0, $r->body['pendientes']);
    }

    public function testContestarLaUltimaPlacaDespuesDeVerElVideoLoCompleta()
    {
        $alFinal = $this->crearCuestionario($this->curso['video'], [
            'tipo' => 'pregunta', 'preguntas' => [['tipo' => 'verdadero_falso', 'enunciado' => '¿Listo?', 'correcta' => true]],
        ]);
        $this->darAcceso($this->alumnoId);

        $r = $this->progreso($this->alumnoId, $this->curso['video'], 600, true);
        $this->assertFalse($r->body['completada']);
        $this->assertSame(600, (int) $this->valor('SELECT segundos_vistos FROM course_progress WHERE lesson_id = ?', [$this->curso['video']]),
            'la placa del final no limita el avance');

        $r = $this->responder($this->alumnoId, $alFinal, [(string) $this->preguntasDe($alFinal)[0] => 'true']);
        $this->assertStatus(200, $r);
        $this->assertTrue($r->body['leccion_completada']);
        $this->assertNotNull($this->valor('SELECT completada_en FROM course_progress WHERE lesson_id = ?', [$this->curso['video']]));
    }

    public function testSinAprobarLaEvaluacionNoSeAvanzaYAlAgotarIntentosQuedaBloqueado()
    {
        list(, $parcial) = $this->conPreguntas(1);
        $this->darAcceso($this->alumnoId);

        // El temario marca lo que viene después de la evaluación.
        $temario = CursosHandler::curso($this->db, $this->enCursos($this->alumnoId, 'GET', ['slug' => $this->curso['slug']]));
        $lecciones = $temario->body['modulos'][0]['lecciones'];
        $this->assertSame([false, false, true, false], array_column($lecciones, 'bloqueada'),
            'la vista previa se sigue viendo');
        $this->assertSame(['leccion_id' => $this->curso['evaluacion'], 'titulo' => 'Parcial 1'], $temario->body['bloqueo']);

        $r = $this->leccion($this->alumnoId, $this->curso['texto']);
        $this->assertStatus(403, $r);
        $this->assertSame('Para seguir, primero aprobá «Parcial 1».', $r->body['error']);
        $this->assertStatus(403, $this->progreso($this->alumnoId, $this->curso['texto'], 0, true));
        $this->assertTrue($this->leccion($this->alumnoId, $this->curso['evaluacion'])->body['leccion']['es_tope']);

        // La lección de evaluación no se completa a mano.
        $this->assertFalse($this->progreso($this->alumnoId, $this->curso['evaluacion'], 0, true)->body['completada']);

        // 1 de 3 (33 %): no aprueba; ve el detalle sólo de las preguntas que lo muestran.
        $r = $this->rendirParcial($this->alumnoId, $parcial, 1);
        $this->assertStatus(200, $r);
        $this->assertSame([1, 3, 33, false, 70], [$r->body['correctas'], $r->body['total'], $r->body['puntaje'], $r->body['aprobado'], $r->body['minimo']]);
        list($a, $b, $c) = $this->preguntasDe($parcial);
        $this->assertSame([$a, $b], array_column($r->body['detalle'], 'pregunta_id'));
        $this->assertSame([true, false], array_column($r->body['detalle'], 'correcta'));
        $this->assertStringNotContainsString('"pregunta_id":' . $c, json_encode($r->body));
        $this->assertSame(1, $r->body['estado']['restantes']);

        // 2 de 3 (66 %): tampoco; se queda sin intentos (1 + 1 reintento).
        $r = $this->rendirParcial($this->alumnoId, $parcial, 2);
        $this->assertFalse($r->body['aprobado']);
        $this->assertTrue($r->body['estado']['bloqueado']);

        $r = $this->rendirParcial($this->alumnoId, $parcial, 3);
        $this->assertStatus(403, $r);
        $this->assertStringContainsString('todos tus intentos', $r->body['error']);
        $this->assertSame(2, (int) $this->valor('SELECT COUNT(*) FROM course_quiz_attempts WHERE quiz_id = ?', [$parcial]));

        // El creador lo ve en la lista de alumnos y le habilita otro intento.
        $alumno = $this->alumnos()[0];
        $this->assertSame([
            'cuestionario_id' => $parcial, 'titulo' => 'Parcial 1', 'intentos' => 2, 'permitidos' => 2, 'restantes' => 0,
            'aprobado' => false, 'resuelto' => false, 'bloqueado' => true, 'mejor_puntaje' => 66, 'ultimo_puntaje' => 66,
        ], $alumno['evaluaciones'][0]);
        $this->assertSame(['total' => 1, 'respondidas' => 0, 'acertadas' => 0], $alumno['preguntas']);

        $intentos = EvaluacionesHandler::intentos($this->db, $this->get(['cuestionario_id' => $parcial, 'user_id' => $this->alumnoId], $this->duena()));
        $this->assertStatus(200, $intentos);
        $this->assertSame([33, 66], array_column($intentos->body['intentos'], 'puntaje'));
        $this->assertCount(3, $intentos->body['intentos'][0]['respuestas']);

        $r = EvaluacionesHandler::intentos($this->db, $this->post(['cuestionario_id' => $parcial, 'user_id' => $this->alumnoId], $this->duena()));
        $this->assertStatus(200, $r);
        $this->assertSame(1, $r->body['estado']['restantes']);
        $this->assertFalse($r->body['estado']['bloqueado']);

        // Ahora aprueba: ve las correctas, la lección se completa y se desbloquea lo que sigue.
        $r = $this->rendirParcial($this->alumnoId, $parcial, 3);
        $this->assertStatus(200, $r);
        $this->assertTrue($r->body['aprobado']);
        $this->assertSame(100, $r->body['puntaje']);
        $this->assertSame([0, true], array_column($r->body['detalle'], 'respuesta_correcta'));
        $this->assertSame('Porque sí', $r->body['detalle'][0]['explicacion']);
        $this->assertTrue($r->body['leccion_completada']);

        $this->assertStatus(200, $this->leccion($this->alumnoId, $this->curso['texto']));
        $this->assertStatus(409, $this->rendirParcial($this->alumnoId, $parcial, 3), 'aprobada no se rinde de nuevo');

        $alumno = $this->alumnos()[0];
        $this->assertTrue($alumno['evaluaciones'][0]['aprobado']);
        $this->assertSame([3, 100], [$alumno['evaluaciones'][0]['intentos'], $alumno['evaluaciones'][0]['mejor_puntaje']]);
        $this->assertSame(1, $alumno['completadas']);
        $this->assertStringContainsString('Parcial 1: aprobada (100 %, 3 de 3 intentos)', $this->textoDelExcel());
    }

    /** El texto del Excel de alumnos (las celdas viven en sharedStrings o inline). */
    private function textoDelExcel()
    {
        $archivo = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($archivo, AlumnosDeCursos::excel($this->alumnos()));
        $zip = new \ZipArchive();
        $zip->open($archivo);
        $texto = '';

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $texto .= $zip->getFromIndex($i);
        }

        $zip->close();
        unlink($archivo);

        return $texto;
    }

    public function testConReintentosIlimitadosNuncaSeBloquea()
    {
        list(, $parcial) = $this->conPreguntas(null);
        $this->darAcceso($this->alumnoId);

        for ($i = 0; $i < 6; $i++) {
            $r = $this->rendirParcial($this->alumnoId, $parcial, 0);
            $this->assertStatus(200, $r);
            $this->assertFalse($r->body['estado']['bloqueado']);
            $this->assertNull($r->body['estado']['restantes']);
        }

        $r = EvaluacionesHandler::intentos($this->db, $this->post(['cuestionario_id' => $parcial, 'user_id' => $this->alumnoId], $this->duena()));
        $this->assertStatus(400, $r);
    }

    public function testUnaEvaluacionDentroDelVideoBloqueaLoQueSigue()
    {
        $placa = $this->crearCuestionario($this->curso['video'], [
            'tipo' => 'evaluacion', 'segundo' => 120, 'titulo' => 'Control', 'minimo_aprobacion' => 100,
            'preguntas' => [['tipo' => 'verdadero_falso', 'enunciado' => 'x', 'correcta' => false]],
        ]);
        $this->darAcceso($this->alumnoId);

        $r = $this->leccion($this->alumnoId, $this->curso['evaluacion']);
        $this->assertStatus(403, $r);
        $this->assertSame(['leccion_id' => $this->curso['video'], 'titulo' => 'Control'], $r->body['bloqueo']);

        $this->assertSame(120, $this->leccion($this->alumnoId, $this->curso['video'])->body['leccion']['cuestionarios'][0]['segundo']);
        $r = $this->responder($this->alumnoId, $placa, [(string) $this->preguntasDe($placa)[0] => false]);
        $this->assertTrue($r->body['aprobado']);
        $this->assertStatus(200, $this->leccion($this->alumnoId, $this->curso['evaluacion']));
    }

    public function testElCreadorPruebaSusPreguntasSinGuardarIntentos()
    {
        list($placa, $parcial) = $this->conPreguntas();

        $this->assertSame([false, false, false, false],
            array_column(CursosHandler::curso($this->db, $this->enCursos($this->duenaId, 'GET', ['slug' => $this->curso['slug']]))
                ->body['modulos'][0]['lecciones'], 'bloqueada'), 'el creador ve todo');
        $this->assertCount(1, $this->leccion($this->duenaId, $this->curso['video'])->body['leccion']['cuestionarios']);

        $r = $this->rendirParcial($this->duenaId, $parcial, 3);
        $this->assertStatus(200, $r);
        $this->assertTrue($r->body['aprobado']);
        $this->assertFalse($r->body['guardado']);
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM course_quiz_attempts'));
    }

    /**
     * Con el curso sin publicar, el creador está en vista previa: aunque
     * también tenga acceso, no deja progreso ni intentos y no ve los que
     * hubiera dejado. Un alumno con acceso a ese curso sigue cursando.
     */
    public function testEnBorradorElCreadorConAccesoNoDejaProgresoNiIntentos()
    {
        list($placa, $parcial) = $this->conPreguntas();
        $this->darAcceso($this->duenaId);
        $this->darAcceso($this->alumnoId);

        // Publicado: el creador con acceso cursa como cualquier alumno.
        $this->assertTrue($this->progreso($this->duenaId, $this->curso['video'], 20)->body['guardado']);
        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM course_progress WHERE user_id = ?', [$this->duenaId]));

        $this->assertStatus(200, CursosAdminHandler::publicar($this->db, $this->post(['id' => $this->curso['id'], 'estado' => 'borrador'], $this->duena())));

        $curso = CursosHandler::curso($this->db, $this->enCursos($this->duenaId, 'GET', ['slug' => $this->curso['slug']]));
        $this->assertStatus(200, $curso);
        $this->assertSame('borrador', $curso->body['curso']['estado']);
        $this->assertTrue($curso->body['creador']);
        $this->assertSame([0, 0, 0, 0], array_column($curso->body['modulos'][0]['lecciones'], 'segundos_vistos'),
            'en vista previa no se muestra el progreso de antes');
        $this->assertSame(0, $this->leccion($this->duenaId, $this->curso['video'])->body['leccion']['segundos_vistos']);
        $this->assertSame([false, false, false, false], array_column($curso->body['modulos'][0]['lecciones'], 'bloqueada'));

        $video = $this->leccion($this->duenaId, $this->curso['video']);
        $this->assertStatus(200, $video);
        $this->assertCount(1, $video->body['leccion']['cuestionarios'], 've las placas');

        $r = $this->progreso($this->duenaId, $this->curso['video'], 600, true);
        $this->assertStatus(200, $r);
        $this->assertFalse($r->body['guardado']);
        $r = $this->responder($this->duenaId, $placa, [(string) $this->preguntasDe($placa)[0] => 1]);
        $this->assertStatus(200, $r);
        $this->assertFalse($r->body['guardado']);
        $r = $this->rendirParcial($this->duenaId, $parcial, 1);
        $this->assertFalse($r->body['guardado']);
        $r = $this->rendirParcial($this->duenaId, $parcial, 3);
        $this->assertTrue($r->body['aprobado']);
        $this->assertFalse($r->body['guardado']);

        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM course_progress WHERE user_id = ?', [$this->duenaId]), 'sólo el de antes');
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM course_quiz_attempts'));

        // El alumno que ya lo tenía sigue cursando aunque esté despublicado.
        $this->assertTrue($this->progreso($this->alumnoId, $this->curso['video'], 10)->body['guardado']);
        $this->assertTrue($this->rendirParcial($this->alumnoId, $parcial, 3)->body['guardado']);
        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM course_quiz_attempts WHERE user_id = ?', [$this->alumnoId]));
    }

    public function testLosIntentosSonDeAlumnosDelCurso()
    {
        list(, $parcial) = $this->conPreguntas();
        $ajeno = $this->usuario('ajeno@test.local', 'Ajeno');

        $r = EvaluacionesHandler::intentos($this->db, $this->post(['cuestionario_id' => $parcial, 'user_id' => $ajeno], $this->duena()));
        $this->assertStatus(404, $r);

        $this->darAcceso($ajeno);
        $r = EvaluacionesHandler::intentos($this->db, $this->post(['cuestionario_id' => $parcial, 'user_id' => $ajeno, 'cantidad' => 50], $this->duena()));
        $this->assertStatus(400, $r);
    }

    private function respuestasDe($userId, $quien = null)
    {
        return EvaluacionesHandler::respuestas($this->db, $this->get(
            ['course_id' => $this->curso['id'], 'user_id' => $userId], $quien === null ? $this->duena() : $quien
        ));
    }

    public function testElCreadorVeLoQueContestoCadaAlumnoPreguntaPorPregunta()
    {
        list($placa, $parcial) = $this->conPreguntas(2);
        $this->darAcceso($this->alumnoId);
        list($pregunta) = $this->preguntasDe($placa);

        $this->assertStatus(200, $this->responder($this->alumnoId, $placa, [(string) $pregunta => 2]));
        $this->assertFalse($this->rendirParcial($this->alumnoId, $parcial, 1)->body['aprobado']);
        $this->assertTrue($this->rendirParcial($this->alumnoId, $parcial, 3)->body['aprobado']);

        $r = $this->respuestasDe($this->alumnoId);
        $this->assertStatus(200, $r);
        $lista = $r->body['cuestionarios'];
        $this->assertSame([$placa, $parcial], array_column($lista, 'cuestionario_id'), 'en el orden del temario');

        // La placa del video: una respuesta, equivocada.
        $this->assertSame('pregunta', $lista[0]['tipo']);
        $this->assertSame(30, $lista[0]['segundo']);
        $this->assertSame('La mano izquierda', $lista[0]['leccion_titulo']);
        $this->assertCount(1, $lista[0]['intentos']);
        $this->assertSame([
            'pregunta_id' => $pregunta, 'tipo' => 'opcion_multiple', 'enunciado' => '¿Qué nota es?', 'opciones' => ['Do', 'Re', 'Mi'],
            'respuesta' => 2, 'respuesta_correcta' => 1, 'acerto' => false, 'modificada' => false,
        ], $lista[0]['intentos'][0]['respuestas'][0]);

        // El parcial: dos intentos, con fecha, puntaje y si aprobó.
        $intentos = $lista[1]['intentos'];
        $this->assertSame([1, 2], array_column($intentos, 'numero'));
        $this->assertSame([33, 100], array_column($intentos, 'puntaje'));
        $this->assertSame([false, true], array_column($intentos, 'aprobado'));
        $this->assertNotEmpty($intentos[0]['fecha']);
        $this->assertSame(['Uno', 'Dos', 'Tres'], array_column($intentos[0]['respuestas'], 'enunciado'));
        $this->assertSame([0, false, true], array_column($intentos[0]['respuestas'], 'respuesta'));
        $this->assertSame([0, true, false], array_column($intentos[0]['respuestas'], 'respuesta_correcta'));
        $this->assertSame([true, false, false], array_column($intentos[0]['respuestas'], 'acerto'));
        $this->assertTrue($lista[1]['estado']['aprobado']);

        // Editar el parcial reemplaza las preguntas (otros ids): lo contestado
        // queda como era, con la pregunta que vio el alumno.
        $this->assertStatus(200, EvaluacionesHandler::cuestionarios($this->db, $this->put([
            'tipo' => 'evaluacion', 'titulo' => 'Parcial 1', 'preguntas' => [$this->opcionMultiple('Nueva', 2)],
        ], $this->duena(), ['id' => $parcial])));
        $despues = $this->respuestasDe($this->alumnoId)->body['cuestionarios'][1]['intentos'];
        $this->assertSame(['Uno', 'Dos', 'Tres'], array_column($despues[1]['respuestas'], 'enunciado'));

        // Un intento de antes de guardar la foto: se cruza con la pregunta de
        // ahora; si ya no está, queda marcada como modificada.
        list($nueva) = $this->preguntasDe($parcial);
        $this->insertar('course_quiz_attempts', [
            'quiz_id' => $parcial, 'user_id' => $this->alumnoId, 'numero' => 3,
            'respuestas' => json_encode([
                ['pregunta_id' => $nueva, 'respuesta' => 2, 'correcta' => true],
                ['pregunta_id' => 999999, 'respuesta' => 1, 'correcta' => false],
            ]),
            'correctas' => 1, 'total' => 2, 'puntaje' => 50, 'aprobado' => 0,
        ]);
        $viejo = $this->respuestasDe($this->alumnoId)->body['cuestionarios'][1]['intentos'][2]['respuestas'];
        $this->assertSame('Nueva', $viejo[0]['enunciado']);
        $this->assertSame(2, $viejo[0]['respuesta_correcta']);
        $this->assertFalse($viejo[0]['modificada']);
        $this->assertNull($viejo[1]['enunciado']);
        $this->assertTrue($viejo[1]['modificada']);
    }

    public function testUnIntentoConRespuestasIlegiblesSeMuestraSinDetalle()
    {
        list($placa, $parcial) = $this->conPreguntas();
        $this->darAcceso($this->alumnoId);
        $intento = ['user_id' => $this->alumnoId, 'numero' => 1, 'correctas' => 0, 'total' => 1, 'puntaje' => 0, 'aprobado' => 0];
        $this->insertar('course_quiz_attempts', ['quiz_id' => $placa, 'respuestas' => 'no es json'] + $intento);
        $this->insertar('course_quiz_attempts', ['quiz_id' => $parcial, 'respuestas' => '[1, {"x": 2}]'] + $intento);

        $lista = $this->respuestasDe($this->alumnoId)->body['cuestionarios'];
        $this->assertSame([], $lista[0]['intentos'][0]['respuestas']);
        $this->assertSame([], $lista[1]['intentos'][0]['respuestas']);
        $this->assertSame(0, $lista[1]['intentos'][0]['puntaje']);
    }

    public function testLasRespuestasSonSoloDeAlumnosYParaQuienAdministra()
    {
        $this->conPreguntas();
        $ajeno = $this->usuario('ajeno@test.local', 'Ajeno');

        $this->assertStatus(404, $this->respuestasDe($ajeno), 'quien nunca tuvo el curso');

        $this->darAcceso($ajeno);
        $r = $this->respuestasDe($ajeno);
        $this->assertStatus(200, $r);
        $this->assertSame([[], []], array_column($r->body['cuestionarios'], 'intentos'), 'sin contestar, sin intentos');

        $otraDuena = $this->usuario('otra@test.local', 'Otra');
        $this->pagina($otraDuena, 'otra-sala', 'Otra sala');
        $this->assertStatus(404, $this->respuestasDe($ajeno, $this->user($otraDuena, 'otra@test.local')));
        $this->assertStatus(401, EvaluacionesHandler::respuestas($this->db, new Request('GET', [], ['course_id' => $this->curso['id'], 'user_id' => $ajeno])));
    }

    public function testUnaLeccionQuePasaATextoDejaDeExigirSusPreguntas()
    {
        $this->crearCuestionario($this->curso['video'], [
            'tipo' => 'evaluacion', 'segundo' => 10, 'preguntas' => [$this->opcionMultiple('x')],
        ]);
        $this->darAcceso($this->alumnoId);
        $this->assertStatus(403, $this->leccion($this->alumnoId, $this->curso['texto']));

        CursosAdminHandler::lecciones($this->db, $this->put(['tipo' => 'texto', 'video' => null], $this->duena(), ['id' => $this->curso['video']]));
        $this->assertStatus(200, $this->leccion($this->alumnoId, $this->curso['texto']));
        $this->assertSame([], $this->leccion($this->alumnoId, $this->curso['video'])->body['leccion']['cuestionarios']);
    }

    // ================================================================ esquema

    public function testLaMigracionEsIdempotente()
    {
        list($placa) = $this->conPreguntas();
        $this->darAcceso($this->alumnoId);
        $this->responder($this->alumnoId, $placa, [(string) $this->preguntasDe($placa)[0] => 1]);

        foreach (['migration_cursos_evaluaciones.sql', 'migration_cursos_evaluaciones_2.sql'] as $archivo) {
            foreach (Esquema::sentencias(file_get_contents(Esquema::raiz() . '/' . $archivo)) as $sentencia) {
                $this->db->exec($sentencia);
            }
        }

        $this->assertSame(2, (int) $this->valor('SELECT COUNT(*) FROM course_quizzes'));
        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM course_quiz_attempts'));
        $this->assertSame('evaluacion', $this->valor('SELECT tipo FROM course_lessons WHERE id = ?', [$this->curso['evaluacion']]));
        $this->assertSame(4, (int) $this->valor('SELECT COUNT(*) FROM course_questions'));
        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM course_questions WHERE mostrar_correcta = 0'),
            'la columna nueva no pisa lo guardado');
    }

    public function testLaMigracionYaAplicadaNoSeToca()
    {
        // migration_cursos_evaluaciones.sql ya corre en producción: lo nuevo va en _2.
        $sql = file_get_contents(Esquema::raiz() . '/migration_cursos_evaluaciones.sql');

        $this->assertStringNotContainsString('mostrar_correcta', $sql);
    }
}
