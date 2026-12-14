<?php

namespace Tests\Integration;

use AccesosACursos;
use CargosAlComprador;
use Cobros;
use CompraProductoHandler;
use CursosAdminHandler;
use CursosHandler;
use Devoluciones;
use OAuthHandler;
use OrdenesDeProductos;
use PublicHandler;
use Request;
use Tests\Support\Esquema;
use Tests\Support\FakeHttpClient;
use Tests\Support\FakeMailer;
use Tests\Support\IntegracionTestCase;

/**
 * El circuito entero de un curso contra una MariaDB de verdad: el creador lo
 * arma y lo publica, alguien lo compra (con y sin cargos al comprador), se
 * acredita, el acceso aparece una sola vez, vence, y se revoca con una
 * devolución desde Rezon, con un reembolso o un contracargo informado por
 * Mercado Pago. Mercado Pago y el correo son dobles.
 *
 * El alumno entra con un token OAuth de cursos de verdad, emitido por el
 * mismo circuito que usa cursos.rezon.ar.
 */
class CursosTest extends IntegracionTestCase
{
    private const VERIFICADOR = 'verificador-de-cursos-0123456789-abcdefghijklmnopqrstuv';
    private const PAGO = '777001';

    private $duenaId;
    private $paginaId;
    private $alumnoId;
    /** @var FakeHttpClient */
    private $http;
    /** @var FakeMailer */
    private $mailer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->duenaId = $this->usuario('duena@test.local', 'Dueña');
        $this->paginaId = $this->pagina($this->duenaId);
        $this->alumnoId = $this->usuario('alumno@test.local', 'Alumno Uno');
        $this->http = new FakeHttpClient();
        $this->mailer = new FakeMailer();

        $this->db->exec($this->sentenciaDeOAuth('INSERT IGNORE INTO oauth_clients'));
    }

    protected function tearDown(): void
    {
        CargosAlComprador::forzar(null);
        Devoluciones::forzar(null);

        parent::tearDown();
    }

    // ============================================================ fixtures

    private function duena()
    {
        return $this->user($this->duenaId, 'duena@test.local');
    }

    private function alumno()
    {
        return $this->user($this->alumnoId, 'alumno@test.local');
    }

    /** Crea un curso con un módulo, una lección de video y una de vista previa, y lo publica. */
    private function cursoPublicado(array $datos = [])
    {
        $res = CursosAdminHandler::cursos($this->db, $this->post(array_merge([
            'page_id' => $this->paginaId,
            'titulo'  => 'Guitarra desde cero',
            'precio'  => '10000',
        ], $datos), $this->duena()));
        $this->assertStatus(201, $res);
        $curso = $res->body['curso'];

        $modulo = CursosAdminHandler::modulos($this->db, $this->post([
            'course_id' => $curso['id'], 'titulo' => 'Primeros acordes',
        ], $this->duena()));
        $this->assertStatus(201, $modulo);

        // El oEmbed al guardar (fase 3) nunca sale a la red en un test: sin
        // respuesta preparada, el doble contesta 500 y el video queda sin verificar.
        $sinRed = new FakeHttpClient();
        $leccion = CursosAdminHandler::lecciones($this->db, $this->post([
            'module_id' => $modulo->body['id'], 'titulo' => 'La mano izquierda',
            'video' => ['proveedor' => 'vimeo', 'id' => '123456789', 'hash' => 'abcdef1234', 'url' => 'https://vimeo.com/123456789/abcdef1234'],
        ], $this->duena()), $sinRed);
        $this->assertStatus(201, $leccion);

        $muestra = CursosAdminHandler::lecciones($this->db, $this->post([
            'module_id' => $modulo->body['id'], 'titulo' => 'Clase de muestra', 'vista_previa' => true,
            'video' => ['proveedor' => 'youtube', 'id' => 'dQw4w9WgXcQ'],
        ], $this->duena()), $sinRed);
        $this->assertStatus(201, $muestra);

        $pub = CursosAdminHandler::publicar($this->db, $this->post(['id' => $curso['id']], $this->duena()));
        $this->assertStatus(200, $pub);

        return [
            'id'       => $curso['id'],
            'slug'     => $curso['slug'],
            'link_id'  => $curso['link_id'],
            'leccion'  => $leccion->body['id'],
            'muestra'  => $muestra->body['id'],
        ];
    }

    private function conectarPorOAuth()
    {
        $r = Cobros::guardarDesdeOAuth($this->db, $this->paginaId, [
            'user_id'       => '987654',
            'access_token'  => 'APP_USR-1234567890-token-de-prueba',
            'refresh_token' => 'TG-refresh-de-prueba',
            'public_key'    => 'APP_USR-public-key',
            'modo'          => 'produccion',
            'expira_en'     => gmdate('Y-m-d H:i:s', time() + 90 * 86400),
        ]);

        $this->assertTrue($r['ok']);
    }

    private function preferenciaOk()
    {
        $this->http->responde('/checkout/preferences', 201, [
            'id' => 'pref-curso',
            'init_point' => 'https://www.mercadopago.com.ar/checkout/v1/redirect?pref_id=pref-curso',
        ]);
    }

    private function pago($codigo, $total, $estado = 'approved', array $extra = [])
    {
        $this->http->responde('/v1/payments/', 200, array_merge([
            'id' => (int) self::PAGO,
            'status' => $estado,
            'external_reference' => $codigo,
            'transaction_amount' => $total,
            'transaction_details' => ['net_received_amount' => round($total * 0.9, 2)],
        ], $extra));
    }

    private function comprar($linkId, $user, array $datos = [])
    {
        return CompraProductoHandler::comprar($this->db, $this->post(array_merge([
            'link_id' => $linkId,
            'nombre'  => 'Alumno Uno',
            // Se ignora: el mail sale de la cuenta.
            'email'   => 'otra-persona@test.local',
        ], $datos), $user), $this->http, $this->mailer);
    }

    private function aviso($codigo, $pagoId = self::PAGO)
    {
        return CompraProductoHandler::aviso(
            $this->db,
            $this->post(['type' => 'payment', 'data' => ['id' => $pagoId]], null, ['orden' => $codigo]),
            $this->http,
            $this->mailer
        );
    }

    /** Compra pagada y acreditada; devuelve la orden. */
    private function compraAcreditada(array $curso)
    {
        $this->conectarPorOAuth();
        $this->preferenciaOk();
        $res = $this->comprar($curso['link_id'], $this->alumno());
        $this->assertStatus(201, $res);
        $this->pago($res->body['codigo'], $res->body['total']);
        $this->assertSame('pago acreditado', $this->aviso($res->body['codigo'])->body['motivo']);

        return $this->orden($res->body['codigo']);
    }

    private function orden($codigo)
    {
        return $this->fila('SELECT * FROM product_orders WHERE codigo = ?', [$codigo]);
    }

    private function accesos($cursoId)
    {
        return $this->db->query('SELECT * FROM course_access WHERE course_id = ' . (int) $cursoId . ' ORDER BY id')->fetchAll();
    }

    // ---------------------------------------------------- token de cursos

    private function sentenciaDeOAuth($comienzo)
    {
        foreach (Esquema::sentencias(file_get_contents(Esquema::raiz() . '/migration_oauth_cursos.sql')) as $sentencia) {
            if (strpos(ltrim($sentencia), $comienzo) === 0) {
                return $sentencia;
            }
        }

        $this->fail("La migración no tiene «$comienzo»");
    }

    /** Lo que hace cursos.rezon.ar: autorizar (sin pantalla) y canjear. Devuelve el token de acceso. */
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

    private function enCursos($token, $method = 'GET', array $query = [], array $body = [])
    {
        return new Request($method, $body, $query, null, [], ['Authorization' => 'Bearer ' . $token]);
    }

    // ============================================================ el creador

    public function testElCreadorArmaElCursoComoProductoDeLaPagina()
    {
        $curso = $this->cursoPublicado(['acceso_dias' => '', 'descripcion' => 'Para quien nunca tocó']);

        $producto = $this->fila('SELECT * FROM digital_products WHERE link_id = ?', [$curso['link_id']]);
        $this->assertSame('curso', $producto['tipo']);
        $this->assertSame('10000.00', $producto['precio']);
        $this->assertSame($this->paginaId, (int) $producto['page_id']);

        // La página no tenía grupo de productos: se creó uno.
        $this->assertSame('productos', $this->valor('SELECT lg.type FROM links l INNER JOIN link_groups lg ON lg.id = l.group_id WHERE l.id = ?', [$curso['link_id']]));

        $fila = $this->fila('SELECT * FROM courses WHERE id = ?', [$curso['id']]);
        $this->assertSame('publicado', $fila['estado']);
        $this->assertSame('guitarra-desde-cero', $fila['slug']);
        $this->assertNull($fila['acceso_dias']);
        $this->assertSame((int) $producto['id'], (int) $fila['product_id']);

        $leccion = $this->fila('SELECT * FROM course_lessons WHERE id = ?', [$curso['leccion']]);
        $this->assertSame('vimeo', $leccion['video_proveedor']);
        $this->assertSame('123456789', $leccion['video_id']);
        $this->assertSame('abcdef1234', $leccion['video_hash']);
        $this->assertSame('sin_verificar', $leccion['video_estado']);

        // En la página pública aparece como un producto de tipo curso.
        $publico = PublicHandler::producto($this->db, $this->get(['id' => $curso['link_id']]));
        $this->assertStatus(200, $publico);
        $this->assertSame('curso', $publico->body['producto']['tipo']);
    }

    public function testUnCursoEnBorradorNoSeVendeNiSeVe()
    {
        $res = CursosAdminHandler::cursos($this->db, $this->post([
            'page_id' => $this->paginaId, 'titulo' => 'Sin terminar', 'precio' => 500,
        ], $this->duena()));
        $this->assertStatus(201, $res);

        $this->conectarPorOAuth();
        $this->assertStatus(404, $this->comprar($res->body['curso']['link_id'], $this->alumno()));
        $this->assertStatus(404, PublicHandler::producto($this->db, $this->get(['id' => $res->body['curso']['link_id']])));
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM product_orders'));

        // Sin lecciones no se publica.
        $pub = CursosAdminHandler::publicar($this->db, $this->post(['id' => $res->body['curso']['id']], $this->duena()));
        $this->assertStatus(409, $pub);

        $token = $this->tokenDeCursos($this->alumnoId, 'alumno@test.local');
        $this->assertStatus(404, CursosHandler::curso($this->db, $this->enCursos($token, 'GET', ['slug' => 'sin-terminar'])));
    }

    public function testOtraPaginaNoPuedeTocarElCurso()
    {
        $curso = $this->cursoPublicado();
        $intrusa = $this->user($this->alumnoId, 'alumno@test.local');

        $this->assertStatus(404, CursosAdminHandler::cursos($this->db, $this->put(['titulo' => 'Mío'], $intrusa, ['id' => $curso['id']])));
        $this->assertStatus(404, CursosAdminHandler::lecciones($this->db, $this->put(['titulo' => 'x'], $intrusa, ['id' => $curso['leccion']])));
        $this->assertStatus(404, CursosAdminHandler::publicar($this->db, $this->post(['id' => $curso['id'], 'estado' => 'archivado'], $intrusa)));
        $this->assertStatus(404, CursosAdminHandler::cursos($this->db, $this->post(['page_id' => $this->paginaId, 'titulo' => 'x'], $intrusa)));

        $this->assertSame('Guitarra desde cero', $this->valor('SELECT titulo FROM courses WHERE id = ?', [$curso['id']]));
    }

    public function testEditarElCursoCambiaElProductoDelLinktree()
    {
        $curso = $this->cursoPublicado();

        $res = CursosAdminHandler::cursos($this->db, $this->put(['titulo' => 'Guitarra II', 'precio' => 12500, 'acceso_dias' => 90],
            $this->duena(), ['id' => $curso['id']]));
        $this->assertStatus(200, $res);

        $this->assertSame('Guitarra II', $this->valor('SELECT text FROM links WHERE id = ?', [$curso['link_id']]));
        $this->assertSame('12500.00', $this->valor('SELECT precio FROM digital_products WHERE link_id = ?', [$curso['link_id']]));
        $this->assertSame(90, $res->body['curso']['acceso_dias']);
    }

    // ============================================================ la compra

    public function testComprarUnCursoPideSesion()
    {
        $curso = $this->cursoPublicado();
        $this->conectarPorOAuth();

        $res = $this->comprar($curso['link_id'], null);

        $this->assertStatus(401, $res);
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM product_orders'));
        $this->assertFalse($this->http->llamoA('/checkout/preferences'));
    }

    public function testCompraSinCargosConLaComisionDeCursos()
    {
        $curso = $this->cursoPublicado();
        $this->conectarPorOAuth();
        $this->preferenciaOk();

        $res = $this->comprar($curso['link_id'], $this->alumno());

        $this->assertStatus(201, $res);
        $this->assertSame(10000.0, $res->body['total']);
        $this->assertArrayNotHasKey('token', $res->body);

        $preferencia = $this->http->jsonDe('/checkout/preferences');
        // COURSE_FEE_PERCENT de los tests (4), no el de entradas (10).
        $this->assertSame(400, (int) round($preferencia['marketplace_fee']));
        $this->assertCount(1, $preferencia['items']);
        $this->assertEquals(10000, $preferencia['items'][0]['unit_price']);

        $orden = $this->orden($res->body['codigo']);
        $this->assertSame($this->alumnoId, (int) $orden['user_id']);
        $this->assertSame('alumno@test.local', $orden['email']);
        $this->assertSame('400.00', $orden['comision']);
        $this->assertSame('4.00', $orden['comision_porcentaje']);
        $this->assertSame('0.00', $orden['cargo_mercadopago']);
        $this->assertSame('pendiente', $orden['estado']);
        $this->assertCount(0, $this->accesos($curso['id']));
    }

    public function testCompraConCargosAlComprador()
    {
        CargosAlComprador::forzar([
            'mp_porcentaje' => MP_FEE_PERCENT, 'mp_fijo' => 0, 'mp_iva' => 0,
            'plataforma_porcentaje' => PLATFORM_FEE_PERCENT, 'plataforma_iva' => 0,
        ]);
        $curso = $this->cursoPublicado(['cargos_al_comprador' => true]);
        $this->conectarPorOAuth();
        $this->preferenciaOk();

        $res = $this->comprar($curso['link_id'], $this->alumno());
        $this->assertStatus(201, $res);

        // La de Rezon es la de cursos (4 %), no la de entradas que traen las tasas.
        $esperado = CargosAlComprador::calcular(10000, [
            'mp_porcentaje' => MP_FEE_PERCENT, 'mp_fijo' => 0, 'mp_iva' => 0,
            'plataforma_porcentaje' => COURSE_FEE_PERCENT, 'plataforma_iva' => 0,
        ]);
        $this->assertSame(400.0, $esperado['plataforma']);
        $this->assertSame($esperado['total'], $res->body['total']);
        $this->assertSame($esperado['mercadopago'], $res->body['desglose']['mercadopago']);

        $preferencia = $this->http->jsonDe('/checkout/preferences');
        $this->assertCount(3, $preferencia['items']);
        $this->assertEquals(400, $preferencia['marketplace_fee']);
        $suma = array_sum(array_map(function ($i) { return $i['unit_price'] * $i['quantity']; }, $preferencia['items']));
        $this->assertEqualsWithDelta($esperado['total'], $suma, 0.001);

        $orden = $this->orden($res->body['codigo']);
        $this->assertEqualsWithDelta($esperado['total'], (float) $orden['total'], 0.001);
        $this->assertEqualsWithDelta($esperado['mercadopago'], (float) $orden['cargo_mercadopago'], 0.001);
        $this->assertSame('400.00', $orden['cargo_plataforma']);
        $this->assertSame('400.00', $orden['comision']);

        // Al acreditar se compara con el total con cargos.
        $this->pago($res->body['codigo'], $esperado['total']);
        $this->assertSame('pago acreditado', $this->aviso($res->body['codigo'])->body['motivo']);
        $this->assertCount(1, $this->accesos($curso['id']));
    }

    public function testSinSplitNoSeCobraComisionNiSeSumaLaDeRezon()
    {
        CargosAlComprador::forzar([
            'mp_porcentaje' => MP_FEE_PERCENT, 'mp_fijo' => 0, 'mp_iva' => 0,
            'plataforma_porcentaje' => PLATFORM_FEE_PERCENT, 'plataforma_iva' => 0,
        ]);
        $curso = $this->cursoPublicado(['cargos_al_comprador' => true]);
        $this->insertar('page_payment_settings', [
            'page_id' => $this->paginaId, 'access_token_cifrado' => \Cripto::cifrar('APP_USR-manual-token'),
            'token_ultimos4' => 'oken', 'public_key' => 'APP_USR-public-key', 'modo' => 'produccion', 'conectado_por' => 'manual',
        ]);
        $this->preferenciaOk();

        $res = $this->comprar($curso['link_id'], $this->alumno());

        $this->assertStatus(201, $res);
        $this->assertSame(0.0, $res->body['desglose']['plataforma']);
        $this->assertArrayNotHasKey('marketplace_fee', $this->http->jsonDe('/checkout/preferences'));
    }

    // ======================================================= acreditar y acceso

    public function testAcreditarDaElAccesoUnaSolaVez()
    {
        $curso = $this->cursoPublicado();
        $orden = $this->compraAcreditada($curso);

        $accesos = $this->accesos($curso['id']);
        $this->assertCount(1, $accesos);
        $this->assertSame($this->alumnoId, (int) $accesos[0]['user_id']);
        $this->assertSame('compra', $accesos[0]['origen']);
        $this->assertSame((int) $orden['id'], (int) $accesos[0]['product_order_id']);
        $this->assertNull($accesos[0]['vence_en'], 'de por vida');

        // Mercado Pago reintenta el aviso, y la conciliación también pasa.
        $this->pago($orden['codigo'], 10000.0);
        $this->assertSame('ya estaba pagada', $this->aviso($orden['codigo'])->body['motivo']);
        $this->assertSame('pagada', $this->orden($orden['codigo'])['estado']);
        $this->assertFalse(AccesosACursos::otorgarPorOrden($this->db, $orden['id']));
        $this->assertCount(1, $this->accesos($curso['id']));

        // El mail lleva a cursos.rezon.ar, sin token de descarga.
        $mail = $this->mailer->mensajePara('alumno@test.local');
        $this->assertStringContainsString('https://cursos.rezon.ar/c/' . $curso['slug'], $mail['texto']);
        $this->assertStringNotContainsString('/descarga#', $mail['html']);

        // Y quien ya lo tiene no lo vuelve a pagar.
        $this->assertStatus(409, $this->comprar($curso['link_id'], $this->alumno()));
    }

    public function testElAccesoVenceSegunElCurso()
    {
        $curso = $this->cursoPublicado(['acceso_dias' => 30]);
        $orden = $this->compraAcreditada($curso);

        $dias = (int) $this->valor('SELECT DATEDIFF(vence_en, NOW()) FROM course_access WHERE product_order_id = ?', [$orden['id']]);
        $this->assertSame(30, $dias);

        $token = $this->tokenDeCursos($this->alumnoId, 'alumno@test.local');
        $this->assertCount(1, CursosHandler::misCursos($this->db, $this->enCursos($token))->body['cursos']);
        $this->assertStatus(200, CursosHandler::leccion($this->db, $this->enCursos($token, 'GET', ['id' => $curso['leccion']])));

        // Pasan los 30 días.
        $this->db->exec('UPDATE course_access SET vence_en = NOW() - INTERVAL 1 MINUTE');

        $this->assertSame([], CursosHandler::misCursos($this->db, $this->enCursos($token))->body['cursos']);
        $this->assertStatus(403, CursosHandler::leccion($this->db, $this->enCursos($token, 'GET', ['id' => $curso['leccion']])));
        $this->assertStatus(403, CursosHandler::progreso($this->db, $this->enCursos($token, 'POST', [], ['leccion_id' => $curso['leccion'], 'segundos' => 10])));
        $this->assertNull(CursosHandler::curso($this->db, $this->enCursos($token, 'GET', ['slug' => $curso['slug']]))->body['acceso']);

        // Lo puede volver a comprar: el acceso nuevo es otra fila.
        $this->preferenciaOk();
        $this->assertStatus(201, $this->comprar($curso['link_id'], $this->alumno()));
    }

    public function testUnCursoGratisDaElAccesoSinPasarPorMercadoPago()
    {
        $curso = $this->cursoPublicado(['precio' => 0]);

        $res = $this->comprar($curso['link_id'], $this->alumno());

        $this->assertStatus(201, $res);
        $this->assertSame('pagada', $res->body['estado']);
        $this->assertSame('https://cursos.rezon.ar/c/' . $curso['slug'], $res->body['curso_url']);
        $this->assertFalse($this->http->llamoA('/checkout/preferences'));

        $accesos = $this->accesos($curso['id']);
        $this->assertCount(1, $accesos);
        $this->assertSame('gratis', $accesos[0]['origen']);
    }

    // ============================================================ el alumno

    public function testElAlumnoVeElTemarioLaLeccionYMarcaProgreso()
    {
        $curso = $this->cursoPublicado();
        $this->compraAcreditada($curso);
        $token = $this->tokenDeCursos($this->alumnoId, 'alumno@test.local');

        $temario = CursosHandler::curso($this->db, $this->enCursos($token, 'GET', ['slug' => $curso['slug']]));
        $this->assertStatus(200, $temario);
        $this->assertNotNull($temario->body['acceso']);
        $this->assertCount(2, $temario->body['modulos'][0]['lecciones']);
        $this->assertArrayNotHasKey('video', $temario->body['modulos'][0]['lecciones'][0], 'el índice no trae videos');

        $leccion = CursosHandler::leccion($this->db, $this->enCursos($token, 'GET', ['id' => $curso['leccion']]));
        $this->assertStatus(200, $leccion);
        $this->assertSame(['proveedor' => 'vimeo', 'id' => '123456789', 'hash' => 'abcdef1234', 'estado' => 'sin_verificar'],
            $leccion->body['leccion']['video']);

        $marcar = function ($segundos, $completada = false) use ($token, $curso) {
            return CursosHandler::progreso($this->db, $this->enCursos($token, 'POST', [], [
                'leccion_id' => $curso['leccion'], 'segundos' => $segundos, 'completada' => $completada,
            ]));
        };

        $this->assertStatus(200, $marcar(120));
        $this->assertStatus(200, $marcar(60));
        $r = $marcar(300, true);
        $this->assertSame(['lecciones' => 2, 'completadas' => 1], $r->body['avance']);
        $marcar(10, false);

        $progreso = $this->fila('SELECT * FROM course_progress WHERE user_id = ? AND lesson_id = ?', [$this->alumnoId, $curso['leccion']]);
        $this->assertSame(300, (int) $progreso['segundos_vistos'], 'se guarda la posición máxima');
        $this->assertNotNull($progreso['completada_en'], 'una lección completada no se descompleta');

        $mis = CursosHandler::misCursos($this->db, $this->enCursos($token))->body['cursos'];
        $this->assertSame(1, $mis[0]['completadas']);
    }

    public function testSinComprarSoloSeVeLaVistaPrevia()
    {
        $curso = $this->cursoPublicado();
        $token = $this->tokenDeCursos($this->alumnoId, 'alumno@test.local');

        $this->assertStatus(403, CursosHandler::leccion($this->db, $this->enCursos($token, 'GET', ['id' => $curso['leccion']])));
        $muestra = CursosHandler::leccion($this->db, $this->enCursos($token, 'GET', ['id' => $curso['muestra']]));
        $this->assertStatus(200, $muestra);
        $this->assertSame('youtube', $muestra->body['leccion']['video']['proveedor']);
        $this->assertStatus(403, CursosHandler::progreso($this->db, $this->enCursos($token, 'POST', [], ['leccion_id' => $curso['muestra'], 'segundos' => 5])));

        // El creador lo ve entero sin comprarlo.
        $tokenDuena = $this->tokenDeCursos($this->duenaId, 'duena@test.local');
        $this->assertStatus(200, CursosHandler::leccion($this->db, $this->enCursos($tokenDuena, 'GET', ['id' => $curso['leccion']])));
    }

    private function material($cursoId, $leccionId, $nombre)
    {
        $this->db->prepare('
            INSERT INTO course_materials (course_id, lesson_id, archivo_ruta, archivo_nombre, archivo_bytes, archivo_tipo)
            VALUES (?, ?, ?, ?, 1000, \'application/pdf\')
        ')->execute([$cursoId, $leccionId, 'cursos/' . bin2hex(random_bytes(16)), $nombre]);

        return (int) $this->db->lastInsertId();
    }

    public function testLosMaterialesSonSoloDeQuienTieneElCurso()
    {
        $curso = $this->cursoPublicado();
        $this->material($curso['id'], null, 'programa.pdf');
        $this->material($curso['id'], $curso['leccion'], 'acordes.pdf');
        $this->material($curso['id'], $curso['muestra'], 'muestra.pdf');
        $token = $this->tokenDeCursos($this->alumnoId, 'alumno@test.local');

        // Sin comprar: ni los del curso ni los de la clase de muestra, y sí dónde comprarlo.
        $sin = CursosHandler::curso($this->db, $this->enCursos($token, 'GET', ['slug' => $curso['slug']]));
        $this->assertSame([], $sin->body['materiales']);
        $this->assertSame(['precio' => 10000.0, 'url' => 'https://frontend.test/producto/' . $curso['link_id'] . '?comprar=1'], $sin->body['compra']);
        $muestra = CursosHandler::leccion($this->db, $this->enCursos($token, 'GET', ['id' => $curso['muestra']]));
        $this->assertSame([], $muestra->body['leccion']['materiales']);

        $this->compraAcreditada($curso);

        $con = CursosHandler::curso($this->db, $this->enCursos($token, 'GET', ['slug' => $curso['slug']]));
        $this->assertNull($con->body['compra']);
        $this->assertSame(['programa.pdf'], array_column($con->body['materiales'], 'nombre'));
        $this->assertArrayNotHasKey('archivo_ruta', $con->body['materiales'][0]);

        $leccion = CursosHandler::leccion($this->db, $this->enCursos($token, 'GET', ['id' => $curso['leccion']]));
        $this->assertSame(['acordes.pdf'], array_column($leccion->body['leccion']['materiales'], 'nombre'));
        $this->assertSame($curso['slug'], $leccion->body['leccion']['curso_slug']);
    }

    public function testUnCursoOcultoNoOfreceComprarlo()
    {
        $curso = $this->cursoPublicado();
        $this->db->prepare('UPDATE digital_products SET oculto = 1 WHERE link_id = ?')->execute([$curso['link_id']]);
        $token = $this->tokenDeCursos($this->alumnoId, 'alumno@test.local');

        $this->assertNull(CursosHandler::curso($this->db, $this->enCursos($token, 'GET', ['slug' => $curso['slug']]))->body['compra']);
    }

    public function testElVideoQuedaCompletoAlNoventaYCincoPorCiento()
    {
        $curso = $this->cursoPublicado();
        $this->compraAcreditada($curso);
        $this->db->prepare('UPDATE course_lessons SET duracion_seg = 600 WHERE id = ?')->execute([$curso['leccion']]);
        $token = $this->tokenDeCursos($this->alumnoId, 'alumno@test.local');
        $marcar = function ($segundos) use ($token, $curso) {
            return CursosHandler::progreso($this->db, $this->enCursos($token, 'POST', [], [
                'leccion_id' => $curso['leccion'], 'segundos' => $segundos,
            ]));
        };

        $this->assertFalse($marcar(540)->body['completada'], 'al 90 % todavía no');
        $this->assertFalse($marcar(569)->body['completada']);
        $r = $marcar(570);
        $this->assertTrue($r->body['completada']);
        $this->assertSame(1, $r->body['avance']['completadas']);

        // Al volver, reanuda donde quedó.
        $leccion = CursosHandler::leccion($this->db, $this->enCursos($token, 'GET', ['id' => $curso['leccion']]));
        $this->assertSame(570, $leccion->body['leccion']['segundos_vistos']);
        $this->assertTrue($leccion->body['leccion']['completada']);
    }

    public function testPorDefectoNoSeAdelantaElVideoYElCreadorLoPuedePermitir()
    {
        $curso = $this->cursoPublicado();
        $this->compraAcreditada($curso);
        $token = $this->tokenDeCursos($this->alumnoId, 'alumno@test.local');
        $verLeccion = function () use ($token, $curso) {
            return CursosHandler::leccion($this->db, $this->enCursos($token, 'GET', ['id' => $curso['leccion']]))->body['leccion'];
        };

        $this->assertFalse($verLeccion()['permitir_adelantar'], 'por defecto, no se adelanta');

        $editar = CursosAdminHandler::cursos($this->db, $this->put(['permitir_adelantar' => true], $this->duena(), ['id' => $curso['id']]));
        $this->assertStatus(200, $editar);
        $this->assertTrue($editar->body['curso']['permitir_adelantar']);
        $this->assertTrue($verLeccion()['permitir_adelantar']);

        CursosAdminHandler::cursos($this->db, $this->put(['titulo' => 'Otro título'], $this->duena(), ['id' => $curso['id']]));
        $this->assertTrue($verLeccion()['permitir_adelantar'], 'editar otra cosa no la cambia');
    }

    public function testLaSesionDeRezonarNoEntraALaApiDeCursos()
    {
        $curso = $this->cursoPublicado();
        $this->compraAcreditada($curso);

        // El JWT de rezon.ar (Request::$user) no es un token de cursos.
        $this->assertStatus(401, CursosHandler::misCursos($this->db, $this->get([], $this->alumno())));
    }

    // ================================================ devoluciones y contracargos

    public function testLaDevolucionDesdeRezonQuitaElAcceso()
    {
        Devoluciones::forzar(true);
        $curso = $this->cursoPublicado();
        $orden = $this->compraAcreditada($curso);

        // Primero se calcula (sin confirmar): lo que le llegó al creador.
        $this->pago($orden['codigo'], 10000.0);
        $simulada = CursosAdminHandler::devolver($this->db, $this->post(['codigo' => $orden['codigo']], $this->duena()), $this->http);
        $this->assertStatus(200, $simulada);
        $this->assertSame(9000.0, $simulada->body['monto']);
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM product_order_refunds'));

        $this->http->responde('/refunds', 201, ['id' => 99001, 'amount' => 9000, 'status' => 'approved']);
        $this->pago($orden['codigo'], 10000.0);
        $res = CursosAdminHandler::devolver($this->db, $this->post(['codigo' => $orden['codigo'], 'confirmacion' => 9000], $this->duena()), $this->http);

        $this->assertStatus(200, $res);
        $this->assertSame('aprobada', $res->body['estado']);
        $this->assertSame(['amount' => 9000.0], $this->http->jsonDe('/refunds'));

        $acceso = $this->accesos($curso['id'])[0];
        $this->assertNotNull($acceso['revocado_en']);
        $this->assertSame('devolucion', $acceso['motivo_revocacion']);
        $this->assertSame('9000.00', $this->orden($orden['codigo'])['devuelto']);
        $this->assertSame('aprobada', $this->valor('SELECT estado FROM product_order_refunds'));

        $token = $this->tokenDeCursos($this->alumnoId, 'alumno@test.local');
        $this->assertStatus(403, CursosHandler::leccion($this->db, $this->enCursos($token, 'GET', ['id' => $curso['leccion']])));
    }

    public function testUnaDevolucionInciertaSeResuelveEnLaConciliacion()
    {
        Devoluciones::forzar(true);
        $curso = $this->cursoPublicado();
        $orden = $this->compraAcreditada($curso);

        $this->http->responde('/refunds', 500, '');
        $this->pago($orden['codigo'], 10000.0);
        $res = CursosAdminHandler::devolver($this->db, $this->post(['codigo' => $orden['codigo'], 'confirmacion' => 9000], $this->duena()), $this->http);
        $this->assertStatus(202, $res);
        $this->assertSame('incierta', $this->valor('SELECT estado FROM product_order_refunds'));
        $this->assertNull($this->accesos($curso['id'])[0]['revocado_en'], 'todavía no se sabe');

        // Otra no se puede pedir mientras tanto.
        $this->pago($orden['codigo'], 10000.0);
        $this->assertStatus(409, CursosAdminHandler::devolver($this->db, $this->post(['codigo' => $orden['codigo'], 'confirmacion' => 9000], $this->duena()), $this->http));

        // La conciliación la mira aunque se haya revisado hace instantes.
        $this->assertContains($orden['codigo'], OrdenesDeProductos::cursosPagadosARevisar($this->db));
        $this->pago($orden['codigo'], 10000.0, 'approved', ['transaction_amount_refunded' => 9000]);
        CompraProductoHandler::revisarPagada($this->db, $orden['codigo'], $this->http);

        $this->assertSame('aprobada', $this->valor('SELECT estado FROM product_order_refunds'));
        $this->assertSame('devolucion', $this->accesos($curso['id'])[0]['motivo_revocacion']);
        $reembolsos = array_filter($this->http->llamadas, function ($l) {
            return strpos($l['url'], '/refunds') !== false;
        });
        $this->assertCount(1, $reembolsos, 'nunca se pide el reembolso de nuevo');
    }

    public function testLasDevolucionesApagadasNoMuevenPlata()
    {
        Devoluciones::forzar(false);
        $curso = $this->cursoPublicado();
        $orden = $this->compraAcreditada($curso);

        $res = CursosAdminHandler::devolver($this->db, $this->post(['codigo' => $orden['codigo'], 'confirmacion' => 9000], $this->duena()), $this->http);

        $this->assertStatus(403, $res);
        $this->assertFalse($this->http->llamoA('/refunds'));
        $this->assertNull($this->accesos($curso['id'])[0]['revocado_en']);
    }

    public function testElAvisoDeUnReembolsoQuitaElAcceso()
    {
        $curso = $this->cursoPublicado();
        $orden = $this->compraAcreditada($curso);

        $this->pago($orden['codigo'], 10000.0, 'refunded', ['transaction_amount_refunded' => 10000]);
        $res = $this->aviso($orden['codigo']);

        $this->assertSame('acceso revocado (devolucion)', $res->body['motivo']);
        $fila = $this->orden($orden['codigo']);
        $this->assertSame('refunded', $fila['mp_estado']);
        $this->assertSame('10000.00', $fila['devuelto']);
        $this->assertSame('pagada', $fila['estado'], 'la venta no se borra: queda anotada');
        $this->assertSame('devolucion', $this->accesos($curso['id'])[0]['motivo_revocacion']);

        // Repetido no cambia nada.
        $this->pago($orden['codigo'], 10000.0, 'refunded', ['transaction_amount_refunded' => 10000]);
        $this->aviso($orden['codigo']);
        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM course_access WHERE revocado_en IS NOT NULL'));
    }

    public function testLaConciliacionEncuentraUnContracargo()
    {
        $curso = $this->cursoPublicado();
        $orden = $this->compraAcreditada($curso);

        // Se acaba de acreditar: todavía no hay que revisarla de nuevo.
        $this->db->exec('UPDATE product_orders SET mp_revisado_en = NULL');
        $this->assertSame([$orden['codigo']], OrdenesDeProductos::cursosPagadosARevisar($this->db));

        $this->pago($orden['codigo'], 10000.0, 'charged_back');
        $r = CompraProductoHandler::revisarPagada($this->db, $orden['codigo'], $this->http);

        $this->assertSame(1, $r['revocados']);
        $this->assertSame('contracargo', $this->accesos($curso['id'])[0]['motivo_revocacion']);
        $this->assertSame([], OrdenesDeProductos::cursosPagadosARevisar($this->db), 'una revocada no se mira más');
    }

    public function testLaDevolucionDeOtroPagoNoQuitaElCurso()
    {
        $curso = $this->cursoPublicado();
        $orden = $this->compraAcreditada($curso);

        // Pagó dos veces; el segundo pago se devolvió.
        $this->http->responde('/v1/payments/', 200, [
            'id' => 777999, 'status' => 'refunded', 'external_reference' => $orden['codigo'], 'transaction_amount' => 10000.0,
        ]);
        $res = $this->aviso($orden['codigo'], '777999');

        $this->assertSame('no es el pago que acreditó la orden', $res->body['motivo']);
        $this->assertNull($this->accesos($curso['id'])[0]['revocado_en']);
    }

    public function testUnReclamoAbiertoSeAnotaPeroNoRevoca()
    {
        $curso = $this->cursoPublicado();
        $orden = $this->compraAcreditada($curso);

        $this->pago($orden['codigo'], 10000.0, 'in_mediation');
        $this->aviso($orden['codigo']);

        $this->assertSame('in_mediation', $this->orden($orden['codigo'])['mp_estado']);
        $this->assertNull($this->accesos($curso['id'])[0]['revocado_en']);
    }

    // ================================================================ esquema

    public function testLaMigracionEsIdempotente()
    {
        $curso = $this->cursoPublicado();
        $this->compraAcreditada($curso);

        foreach (Esquema::sentencias(file_get_contents(Esquema::raiz() . '/migration_cursos.sql')) as $sentencia) {
            $this->db->exec($sentencia);
        }

        $this->assertSame(1, (int) $this->valor('SELECT COUNT(*) FROM course_access'));
        $this->assertSame('curso', $this->valor('SELECT tipo FROM digital_products'));
    }
}
