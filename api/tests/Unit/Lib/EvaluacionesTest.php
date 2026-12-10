<?php

namespace Tests\Unit\Lib;

use Evaluaciones;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakePdo;

/**
 * Lo de las preguntas y evaluaciones que no necesita una base de verdad: la
 * validación de lo que arma el creador, la corrección, el estado del alumno y
 * lo que se le muestra. El circuito entero está en Integration/EvaluacionesTest.
 */
class EvaluacionesTest extends TestCase
{
    private const VIDEO = ['tipo' => 'video', 'duracion_seg' => 600];

    private function mc($correcta = 1, array $extra = [])
    {
        return $extra + ['tipo' => 'opcion_multiple', 'enunciado' => '¿Cuál?', 'opciones' => ['A', 'B', 'C'], 'correcta' => $correcta];
    }

    private function vf($correcta = true)
    {
        return ['tipo' => 'verdadero_falso', 'enunciado' => '¿Sí?', 'correcta' => $correcta];
    }

    private function datos(array $body, array $leccion = self::VIDEO)
    {
        return Evaluaciones::datosDelCuestionario($body, $leccion);
    }

    private function error(array $body, array $leccion = self::VIDEO)
    {
        list($datos, $error) = $this->datos($body, $leccion);
        $this->assertNull($datos);

        return $error;
    }

    // ============================================================ validar

    public function testUnaPlacaDePreguntaConSusValoresPorDefecto()
    {
        list($datos, $error) = $this->datos(['segundo' => '95', 'preguntas' => [$this->mc('2', ['explicacion' => "  Porque C \n"])]]);

        $this->assertNull($error);
        $this->assertSame('pregunta', $datos['tipo']);
        $this->assertSame(95, $datos['segundo']);
        $this->assertNull($datos['titulo']);
        $this->assertSame(70, $datos['minimo_aprobacion']);
        $this->assertNull($datos['reintentos'], 'sin cantidad, intentos ilimitados');
        $this->assertSame([
            'tipo' => 'opcion_multiple', 'enunciado' => '¿Cuál?', 'opciones' => ['A', 'B', 'C'], 'correcta' => 2, 'explicacion' => 'Porque C',
            'mostrar_correcta' => true,
        ], $datos['preguntas'][0]);
    }

    public function testAlFinalDelVideoEsSinSegundo()
    {
        $this->assertNull($this->datos(['segundo' => '', 'preguntas' => [$this->vf()]])[0]['segundo']);
        $this->assertNull($this->datos(['segundo' => null, 'preguntas' => [$this->vf()]])[0]['segundo']);
        $this->assertNull($this->datos(['preguntas' => [$this->vf()]])[0]['segundo']);
    }

    public function testUnaLeccionDeEvaluacionSiempreEsEvaluacionYSinSegundo()
    {
        list($datos) = $this->datos(['tipo' => 'pregunta', 'segundo' => 10, 'preguntas' => [$this->vf(), $this->vf(false)]], ['tipo' => 'evaluacion']);

        $this->assertSame('evaluacion', $datos['tipo']);
        $this->assertNull($datos['segundo']);
        $this->assertSame([true, false], array_column($datos['preguntas'], 'correcta'));
    }

    public function testReintentosIlimitadosYConfigurables()
    {
        $this->assertNull($this->datos(['tipo' => 'evaluacion', 'reintentos' => null, 'preguntas' => [$this->vf()]])[0]['reintentos']);
        $this->assertNull($this->datos(['tipo' => 'evaluacion', 'reintentos' => 'ilimitados', 'preguntas' => [$this->vf()]])[0]['reintentos']);
        $this->assertSame(0, $this->datos(['tipo' => 'evaluacion', 'reintentos' => '0', 'preguntas' => [$this->vf()]])[0]['reintentos']);
        // La cantidad total de intentos (lo que configura el creador) se guarda como reintentos.
        $this->assertSame(2, $this->datos(['tipo' => 'evaluacion', 'intentos' => '3', 'preguntas' => [$this->vf()]])[0]['reintentos']);
        $this->assertSame(0, $this->datos(['tipo' => 'evaluacion', 'intentos' => 1, 'preguntas' => [$this->vf()]])[0]['reintentos']);
        $this->assertNull($this->datos(['tipo' => 'evaluacion', 'intentos' => '', 'preguntas' => [$this->vf()]])[0]['reintentos']);
        $this->assertNull($this->datos(['tipo' => 'evaluacion', 'intentos' => null, 'reintentos' => 3, 'preguntas' => [$this->vf()]])[0]['reintentos']);
        $this->assertSame(85, $this->datos(['tipo' => 'evaluacion', 'minimo_aprobacion' => 85, 'preguntas' => [$this->vf()]])[0]['minimo_aprobacion']);
    }

    /** @dataProvider cuestionariosInvalidos */
    public function testLoQueSeRechaza(array $body, $fragmento, array $leccion = self::VIDEO)
    {
        $this->assertStringContainsString($fragmento, $this->error($body, $leccion));
    }

    public function cuestionariosInvalidos()
    {
        $vf = ['tipo' => 'verdadero_falso', 'enunciado' => 'x', 'correcta' => true];
        $mc = ['tipo' => 'opcion_multiple', 'enunciado' => 'x', 'opciones' => ['A', 'B'], 'correcta' => 0];

        return [
            'lección de texto'        => [['preguntas' => [$vf]], 'Sólo las lecciones', ['tipo' => 'texto']],
            'tipo desconocido'        => [['tipo' => 'examen', 'preguntas' => [$vf]], 'tipo'],
            'segundo negativo'        => [['segundo' => -1, 'preguntas' => [$vf]], 'segundo del video'],
            'segundo no numérico'     => [['segundo' => '1:20', 'preguntas' => [$vf]], 'segundo del video'],
            'después del final'       => [['segundo' => 600, 'preguntas' => [$vf]], 'después del final'],
            'título largo'            => [['titulo' => str_repeat('a', 201), 'preguntas' => [$vf]], 'título'],
            'mínimo > 100'            => [['minimo_aprobacion' => 101, 'preguntas' => [$vf]], 'porcentaje'],
            'mínimo con coma'         => [['minimo_aprobacion' => '70.5', 'preguntas' => [$vf]], 'porcentaje'],
            'reintentos negativos'    => [['reintentos' => -1, 'preguntas' => [$vf]], 'reintentos'],
            'reintentos de más'       => [['reintentos' => 100, 'preguntas' => [$vf]], 'reintentos'],
            'cero intentos'           => [['intentos' => 0, 'preguntas' => [$vf]], 'cantidad de intentos'],
            'intentos de más'         => [['intentos' => 101, 'preguntas' => [$vf]], 'cantidad de intentos'],
            'intentos con coma'       => [['intentos' => '2.5', 'preguntas' => [$vf]], 'cantidad de intentos'],
            'sin preguntas'           => [['preguntas' => []], 'al menos una'],
            'preguntas no lista'      => [['preguntas' => 'hola'], 'al menos una'],
            'placa con dos'           => [['tipo' => 'pregunta', 'preguntas' => [$vf, $vf]], 'una sola pregunta'],
            'demasiadas'              => [['tipo' => 'evaluacion', 'preguntas' => array_fill(0, 51, $vf)], 'hasta 50'],
            'tipo de pregunta'        => [['preguntas' => [['tipo' => 'abierta', 'enunciado' => 'x']]], 'tipo de pregunta'],
            'pregunta no es objeto'   => [['preguntas' => ['texto']], 'tipo de pregunta'],
            'sin enunciado'           => [['preguntas' => [['enunciado' => ' '] + $vf]], 'obligatoria'],
            'explicación larga'       => [['preguntas' => [['explicacion' => str_repeat('a', 2001)] + $vf]], 'explicación'],
            'vf sin correcta'         => [['preguntas' => [['correcta' => 'quizás'] + $vf]], 'verdadero o falso'],
            'una opción'              => [['preguntas' => [['opciones' => ['A']] + $mc]], 'de 2 a 8'],
            'nueve opciones'          => [['preguntas' => [['opciones' => array_fill(0, 9, 'A')] + $mc]], 'de 2 a 8'],
            'opción vacía'            => [['preguntas' => [['opciones' => ['A', '  ']] + $mc]], 'opción vacía'],
            'opción larga'            => [['preguntas' => [['opciones' => ['A', str_repeat('b', 301)]] + $mc]], 'hasta 300'],
            'correcta fuera de rango' => [['preguntas' => [['correcta' => 2] + $mc]], 'correcta'],
            'correcta no numérica'    => [['preguntas' => [['correcta' => 'B'] + $mc]], 'correcta'],
        ];
    }

    public function testElErrorDiceQuePreguntaEs()
    {
        $error = $this->error(['tipo' => 'evaluacion', 'preguntas' => [$this->vf(), ['tipo' => 'verdadero_falso', 'enunciado' => '']]]);

        $this->assertStringStartsWith('Pregunta 2: ', $error);
    }

    public function testSinDuracionConocidaCualquierSegundoVale()
    {
        $this->assertSame(5000, $this->datos(['segundo' => 5000, 'preguntas' => [$this->vf()]], ['tipo' => 'video', 'duracion_seg' => null])[0]['segundo']);
    }

    // ============================================================ corregir

    public function testEsCorrecta()
    {
        $mc = ['tipo' => 'opcion_multiple', 'opciones' => ['A', 'B', 'C'], 'correcta' => 1];
        $vf = ['tipo' => 'verdadero_falso', 'opciones' => null, 'correcta' => false];

        $this->assertTrue(Evaluaciones::esCorrecta($mc, 1));
        $this->assertTrue(Evaluaciones::esCorrecta($mc, '1'));
        $this->assertFalse(Evaluaciones::esCorrecta($mc, 0));
        $this->assertNull(Evaluaciones::esCorrecta($mc, 3));
        $this->assertNull(Evaluaciones::esCorrecta($mc, 'B'));
        $this->assertNull(Evaluaciones::esCorrecta($mc, [1]));
        $this->assertTrue(Evaluaciones::esCorrecta($vf, false));
        $this->assertTrue(Evaluaciones::esCorrecta($vf, 'false'));
        $this->assertFalse(Evaluaciones::esCorrecta($vf, 1));
        $this->assertNull(Evaluaciones::esCorrecta($vf, 'sí'));
        $this->assertNull(Evaluaciones::esCorrecta(['tipo' => 'abierta', 'correcta' => 'x'], 'x'));
    }

    private function cuestionario($tipo = 'evaluacion', $minimo = 70)
    {
        return [
            'tipo' => $tipo, 'minimo_aprobacion' => $minimo, 'reintentos' => 3,
            'preguntas' => [
                ['id' => 11, 'tipo' => 'opcion_multiple', 'enunciado' => 'Uno', 'opciones' => ['A', 'B'], 'correcta' => 0, 'explicacion' => 'Por A', 'mostrar_correcta' => true],
                ['id' => 12, 'tipo' => 'verdadero_falso', 'enunciado' => 'Dos', 'opciones' => null, 'correcta' => true, 'explicacion' => null, 'mostrar_correcta' => false],
                ['id' => 13, 'tipo' => 'verdadero_falso', 'enunciado' => 'Tres', 'opciones' => null, 'correcta' => false, 'explicacion' => null, 'mostrar_correcta' => true],
            ],
        ];
    }

    public function testCorregirUnIntento()
    {
        list($r, $error) = Evaluaciones::corregir($this->cuestionario(), ['11' => 0, '12' => true, '13' => true]);

        $this->assertNull($error);
        $this->assertSame([2, 3, 66, false], [$r['correctas'], $r['total'], $r['puntaje'], $r['aprobado']]);
        $this->assertSame([
            ['pregunta_id' => 11, 'respuesta' => 0, 'correcta' => true],
            ['pregunta_id' => 12, 'respuesta' => true, 'correcta' => true],
            ['pregunta_id' => 13, 'respuesta' => true, 'correcta' => false],
        ], $r['respuestas']);

        // Con claves numéricas (un array de PHP) también.
        list($r) = Evaluaciones::corregir($this->cuestionario('evaluacion', 66), [11 => 0, 12 => 'true', 13 => 'true']);
        $this->assertTrue($r['aprobado'], '66 % alcanza si el mínimo es 66');
    }

    public function testElPuntajeExactoApruebaYElCien()
    {
        $c = $this->cuestionario('evaluacion', 100);
        list($r) = Evaluaciones::corregir($c, ['11' => 0, '12' => true, '13' => false]);

        $this->assertSame(100, $r['puntaje']);
        $this->assertTrue($r['aprobado']);
    }

    public function testCorregirPideTodasLasRespuestas()
    {
        $this->assertSame([null, 'Faltan las respuestas.'], Evaluaciones::corregir($this->cuestionario(), 'hola'));
        $this->assertSame([null, 'Contestá todas las preguntas.'], Evaluaciones::corregir($this->cuestionario(), ['11' => 0, '12' => true]));
        $this->assertSame([null, 'Contestá todas las preguntas.'], Evaluaciones::corregir($this->cuestionario(), ['11' => 5, '12' => true, '13' => true]));
    }

    public function testUnaPreguntaSeApruebaSoloAcertando()
    {
        $c = ['tipo' => 'pregunta', 'minimo_aprobacion' => 0, 'preguntas' => [$this->cuestionario()['preguntas'][0]]];

        $this->assertFalse(Evaluaciones::corregir($c, ['11' => 1])[0]['aprobado']);
        $this->assertTrue(Evaluaciones::corregir($c, ['11' => 0])[0]['aprobado']);
    }

    // ============================================================== estado

    public function testEstadoDeUnaEvaluacion()
    {
        $c = ['tipo' => 'evaluacion', 'reintentos' => 2];

        $sinHacer = Evaluaciones::estado($c, null);
        $this->assertSame([0, 3, 3, false, false, false], [$sinHacer['intentos'], $sinHacer['permitidos'], $sinHacer['restantes'],
            $sinHacer['aprobado'], $sinHacer['resuelto'], $sinHacer['bloqueado']]);

        $agotada = Evaluaciones::estado($c, ['intentos' => 3, 'aprobado' => false, 'mejor_puntaje' => '60', 'ultimo_puntaje' => '40', 'extra' => 0]);
        $this->assertTrue($agotada['bloqueado']);
        $this->assertSame(0, $agotada['restantes']);
        $this->assertSame([60, 40], [$agotada['mejor_puntaje'], $agotada['ultimo_puntaje']]);

        $conExtra = Evaluaciones::estado($c, ['intentos' => 3, 'aprobado' => false, 'mejor_puntaje' => 60, 'ultimo_puntaje' => 40, 'extra' => 2]);
        $this->assertSame([5, 2, false], [$conExtra['permitidos'], $conExtra['restantes'], $conExtra['bloqueado']]);

        $aprobada = Evaluaciones::estado($c, ['intentos' => 3, 'aprobado' => true, 'mejor_puntaje' => 90, 'ultimo_puntaje' => 90]);
        $this->assertSame([true, true, false], [$aprobada['aprobado'], $aprobada['resuelto'], $aprobada['bloqueado']]);
    }

    public function testEstadoConReintentosIlimitadosYDeUnaPregunta()
    {
        $ilimitada = Evaluaciones::estado(['tipo' => 'evaluacion', 'reintentos' => null], ['intentos' => 40, 'aprobado' => false, 'mejor_puntaje' => 0, 'ultimo_puntaje' => 0]);
        $this->assertSame([null, null, false], [$ilimitada['permitidos'], $ilimitada['restantes'], $ilimitada['bloqueado']]);

        $pregunta = ['tipo' => 'pregunta', 'reintentos' => 3];
        $this->assertFalse(Evaluaciones::estado($pregunta, null)['resuelto']);
        $mal = Evaluaciones::estado($pregunta, ['intentos' => 1, 'aprobado' => false, 'mejor_puntaje' => 0, 'ultimo_puntaje' => 0]);
        $this->assertSame([true, false, 0, 1], [$mal['resuelto'], $mal['bloqueado'], $mal['restantes'], $mal['permitidos']]);
    }

    public function testPendientesYSegundoMaximo()
    {
        $placas = [
            ['id' => 1, 'tipo' => 'pregunta', 'segundo' => 90, 'reintentos' => 3],
            ['id' => 2, 'tipo' => 'pregunta', 'segundo' => 30, 'reintentos' => 3],
            ['id' => 3, 'tipo' => 'evaluacion', 'segundo' => null, 'reintentos' => 3],
        ];
        $respondida = ['intentos' => 1, 'aprobado' => false, 'mejor_puntaje' => 0, 'ultimo_puntaje' => 0];

        $pendientes = Evaluaciones::pendientes($placas, [2 => $respondida]);
        $this->assertSame([1, 3], array_column($pendientes, 'id'));
        $this->assertSame(90, Evaluaciones::segundoMaximo($pendientes));
        $this->assertSame(30, Evaluaciones::segundoMaximo(Evaluaciones::pendientes($placas, [])));
        $this->assertNull(Evaluaciones::segundoMaximo([$placas[2]]));
        $this->assertNull(Evaluaciones::segundoMaximo([]));
    }

    // ============================================================= mostrar

    public function testElAlumnoNoVeLaCorrectaNiLaExplicacion()
    {
        $c = $this->cuestionario() + ['id' => 5, 'segundo' => 30, 'titulo' => null];
        $visto = Evaluaciones::paraElAlumno($c, null);

        $this->assertSame(['id' => 11, 'tipo' => 'opcion_multiple', 'enunciado' => 'Uno', 'opciones' => ['A', 'B']], $visto['preguntas'][0]);
        $this->assertSame(5, $visto['id']);
        $this->assertSame(30, $visto['segundo']);
        $this->assertStringNotContainsString('correcta', json_encode($visto));
        $this->assertStringNotContainsString('Por A', json_encode($visto));
    }

    public function testLaDevolucionMuestraElDetalleSoloDeLasPreguntasMarcadas()
    {
        $c = $this->cuestionario();
        list($mal) = Evaluaciones::corregir($c, ['11' => 1, '12' => true, '13' => true]);
        list($bien) = Evaluaciones::corregir($c, ['11' => 0, '12' => true, '13' => false]);

        // Apruebe o no, la 12 no muestra nada: sólo cuenta para el puntaje.
        $devolucion = Evaluaciones::devolucion($c, $mal);
        $this->assertSame(70, $devolucion['minimo']);
        $this->assertSame([
            ['pregunta_id' => 11, 'correcta' => false, 'respuesta_correcta' => 0, 'explicacion' => 'Por A'],
            ['pregunta_id' => 13, 'correcta' => false, 'respuesta_correcta' => false, 'explicacion' => null],
        ], $devolucion['detalle']);
        $this->assertSame([11, 13], array_column(Evaluaciones::devolucion($c, $bien)['detalle'], 'pregunta_id'));

        $pregunta = ['tipo' => 'pregunta', 'minimo_aprobacion' => 70, 'preguntas' => [$c['preguntas'][1]]];
        list($r) = Evaluaciones::corregir($pregunta, ['12' => false]);
        $devolucion = Evaluaciones::devolucion($pregunta, $r);
        $this->assertNull($devolucion['minimo']);
        $this->assertSame([], $devolucion['detalle']);
        $this->assertSame(0, $devolucion['puntaje']);
    }

    public function testMostrarLaCorrectaEsPorPreguntaYPorDefectoSi()
    {
        list($datos) = Evaluaciones::datosDelCuestionario(['tipo' => 'evaluacion', 'preguntas' => [
            $this->vf(), ['mostrar_correcta' => false] + $this->vf(), ['mostrar_correcta' => '0'] + $this->mc(),
        ]], self::VIDEO);

        $this->assertSame([true, false, false], array_column($datos['preguntas'], 'mostrar_correcta'));
        $this->assertStringContainsString('respuesta correcta', $this->error(['preguntas' => [['mostrar_correcta' => 'tal vez'] + $this->vf()]]));
    }

    // ============================================================== base

    public function testSinEvaluacionesNoHayBloqueo()
    {
        $db = new FakePdo();
        $db->onSelect('FROM course_quizzes q', [
            ['id' => 1, 'lesson_id' => 4, 'tipo' => 'pregunta', 'segundo' => 10, 'titulo' => null, 'minimo_aprobacion' => 70, 'reintentos' => 3],
        ]);

        $this->assertSame(['tope' => null, 'bloqueadas' => [], 'evaluacion' => null], Evaluaciones::bloqueo($db, 7, 3));
        $this->assertFalse($db->ran('course_quiz_attempts'), 'sin evaluaciones no hace falta mirar los intentos');
    }

    public function testUnErrorDeLaBaseQueNoEsUnIntentoRepetidoNoSeTraga()
    {
        $db = new FakePdo();
        $db->failOn('INSERT INTO course_quiz_attempts', 'se cayó la base');

        $this->expectException(\PDOException::class);
        Evaluaciones::anotarIntento($db, 1, 2, 1, ['respuestas' => [], 'correctas' => 0, 'total' => 1, 'puntaje' => 0, 'aprobado' => false]);
    }

    public function testElIntentoGuardaUnaFotoDeCadaPregunta()
    {
        $c = ['preguntas' => [
            ['id' => 1, 'tipo' => 'opcion_multiple', 'enunciado' => '¿Qué nota?', 'opciones' => ['Do', 'Re'], 'correcta' => 1],
            ['id' => 2, 'tipo' => 'verdadero_falso', 'enunciado' => '¿Seguro?', 'opciones' => null, 'correcta' => true],
        ]];
        $respuestas = [
            ['pregunta_id' => 1, 'respuesta' => 0, 'correcta' => false],
            ['pregunta_id' => 2, 'respuesta' => true, 'correcta' => true],
        ];

        $this->assertSame([
            ['pregunta_id' => 1, 'respuesta' => 0, 'correcta' => false, 'tipo' => 'opcion_multiple', 'enunciado' => '¿Qué nota?',
                'opciones' => ['Do', 'Re'], 'respuesta_correcta' => 1],
            ['pregunta_id' => 2, 'respuesta' => true, 'correcta' => true, 'tipo' => 'verdadero_falso', 'enunciado' => '¿Seguro?',
                'opciones' => null, 'respuesta_correcta' => true],
        ], json_decode(Evaluaciones::respuestasParaGuardar($c, $respuestas), true));

        $db = new FakePdo();
        Evaluaciones::anotarIntento($db, 1, 2, 1, ['respuestas' => $respuestas, 'correctas' => 1, 'total' => 2, 'puntaje' => 50, 'aprobado' => false], $c);
        $this->assertStringContainsString('¿Qué nota?', $db->paramsFor('INSERT INTO course_quiz_attempts')[3]);
    }

    public function testSiLaFotoNoEntraEnLaColumnaSeGuardaSinElla()
    {
        $largo = str_repeat('á', 1000);
        $preguntas = [];
        $respuestas = [];

        for ($i = 1; $i <= 50; $i++) {
            $preguntas[] = ['id' => $i, 'tipo' => 'opcion_multiple', 'enunciado' => $largo, 'opciones' => [$largo, $largo], 'correcta' => 0];
            $respuestas[] = ['pregunta_id' => $i, 'respuesta' => 0, 'correcta' => true];
        }

        $json = Evaluaciones::respuestasParaGuardar(['preguntas' => $preguntas], $respuestas);

        $this->assertLessThanOrEqual(Evaluaciones::BYTES_MAXIMOS_DEL_INTENTO, strlen($json));
        $this->assertSame($respuestas, json_decode($json, true));
    }

    public function testPorIdSinNumeroEsNull()
    {
        $this->assertNull(Evaluaciones::porId(new FakePdo(), 'abc'));
        $this->assertNull(Evaluaciones::porId(new FakePdo(), null));
    }
}
