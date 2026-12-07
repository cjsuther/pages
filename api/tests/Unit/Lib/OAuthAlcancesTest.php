<?php

namespace Tests\Unit\Lib;

use OAuth;
use Tests\Support\HandlerTestCase;

/**
 * Alcances, recursos, cliente de la casa, familias de refresco y revocación.
 *
 * Lo que se cuida acá: un token de cursos no sirve para el MCP, uno del MCP
 * no sirve para cursos, y los tokens de antes de los alcances siguen
 * funcionando para el MCP igual que siempre.
 */
class OAuthAlcancesTest extends HandlerTestCase
{
    private const VERIFICADOR = 'un-verificador-largo-y-aleatorio-de-prueba-1234567890';

    /** Lo que FRONTEND_URL arma para el MCP en los tests. */
    private const RECURSO_MCP = 'https://frontend.test/mcp';

    protected function tearDown(): void
    {
        OAuth::$produccion = null;

        parent::tearDown();
    }

    private function desafio()
    {
        return rtrim(strtr(base64_encode(hash('sha256', self::VERIFICADOR, true)), '+/', '-_'), '=');
    }

    private function hayClienteDeCursos()
    {
        $this->db->onSelect('FROM oauth_clients WHERE client_id', [[
            'id' => 2, 'client_id' => 'cursos', 'secreto_hash' => null,
            'nombre' => 'Rezon.ar Cursos',
            'redirect_uris' => json_encode(['https://cursos.rezon.ar/auth/vuelta']),
            'de_la_casa' => 1, 'scopes' => 'cursos',
        ]]);
    }

    /** Un cliente MCP registrado solo, sin las columnas nuevas o con NULL. */
    private function hayClienteMcp(array $extra = [])
    {
        $this->db->onSelect('FROM oauth_clients WHERE client_id', [array_merge([
            'id' => 1, 'client_id' => 'abc123', 'secreto_hash' => null,
            'nombre' => 'Claude', 'redirect_uris' => json_encode(['https://claude.ai/callback']),
            'de_la_casa' => 0, 'scopes' => null,
        ], $extra)]);
    }

    private function pedidoCursos(array $overrides = [])
    {
        return array_merge([
            'client_id' => 'cursos',
            'redirect_uri' => 'https://cursos.rezon.ar/auth/vuelta',
            'response_type' => 'code',
            'code_challenge' => $this->desafio(),
            'code_challenge_method' => 'S256',
            'scope' => 'cursos',
            'resource' => 'https://cursos.rezon.ar',
        ], $overrides);
    }

    private function pedidoMcp(array $overrides = [])
    {
        return array_merge([
            'client_id' => 'abc123',
            'redirect_uri' => 'https://claude.ai/callback',
            'response_type' => 'code',
            'code_challenge' => $this->desafio(),
            'code_challenge_method' => 'S256',
        ], $overrides);
    }

    // ------------------------------------------------------- cliente de la casa

    public function testElClienteDeCursosPideCursosYQuedaAtadoASuRecurso()
    {
        $this->hayClienteDeCursos();

        $r = OAuth::revisarPedido($this->db, $this->pedidoCursos());

        $this->assertTrue($r['ok']);
        $this->assertTrue($r['cliente']['de_la_casa']);
        $this->assertSame('cursos', $r['pedido']['scope']);
        $this->assertSame(OAuth::RECURSO_CURSOS, $r['pedido']['resource']);
    }

    /** Sin decir nada, el cliente de cursos recibe lo único que puede pedir. */
    public function testSinScopeNiResourceElClienteDeCursosRecibeCursos()
    {
        $this->hayClienteDeCursos();

        $r = OAuth::revisarPedido($this->db, $this->pedidoCursos(['scope' => null, 'resource' => null]));

        $this->assertTrue($r['ok']);
        $this->assertSame('cursos', $r['pedido']['scope']);
        $this->assertSame(OAuth::RECURSO_CURSOS, $r['pedido']['resource']);
    }

    public function testElClienteDeCursosNoPuedePedirEventos()
    {
        $this->hayClienteDeCursos();

        $r = OAuth::revisarPedido($this->db, $this->pedidoCursos(['scope' => 'eventos']));

        $this->assertFalse($r['ok']);
    }

    /** Un token de cursos para el recurso del MCP sería un token del MCP. */
    public function testCursosConElRecursoDelMcpNoPasa()
    {
        $this->hayClienteDeCursos();

        $r = OAuth::revisarPedido($this->db, $this->pedidoCursos(['resource' => self::RECURSO_MCP]));

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('recurso', $r['error']);
    }

    public function testCursosConUnRecursoParecidoNoPasa()
    {
        $this->hayClienteDeCursos();

        $r = OAuth::revisarPedido($this->db, $this->pedidoCursos(['resource' => 'https://cursos.rezon.ar.atacante.com']));

        $this->assertFalse($r['ok']);
    }

    /** Ser de la casa no abre redirecciones en producción. */
    public function testEnProduccionElClienteDeLaCasaNoVuelveALocalhost()
    {
        OAuth::$produccion = true;
        $this->hayClienteDeCursos();

        $r = OAuth::revisarPedido($this->db, $this->pedidoCursos(['redirect_uri' => 'http://localhost:5174/auth/vuelta']));

        $this->assertFalse($r['ok']);
        $this->assertStringContainsString('retorno', $r['error']);
    }

    public function testFueraDeProduccionElClienteDeLaCasaVuelveALocalhost()
    {
        OAuth::$produccion = false;
        $this->hayClienteDeCursos();

        $r = OAuth::revisarPedido($this->db, $this->pedidoCursos(['redirect_uri' => 'http://localhost:5174/auth/vuelta']));

        $this->assertTrue($r['ok']);
        $this->assertSame('http://localhost:5174/auth/vuelta', $r['pedido']['redirect_uri']);
    }

    /** Sólo la vuelta, en localhost y sin agregados. */
    public function testFueraDeProduccionLaVueltaLocalEsEstricta()
    {
        OAuth::$produccion = false;

        foreach ([
            'http://localhost:5174/otra-cosa',
            'http://localhost/auth/vuelta',
            'http://localhost:5174/auth/vuelta?x=1',
            'http://localhost.atacante.com:5174/auth/vuelta',
            'https://localhost:5174/auth/vuelta',
        ] as $redirect) {
            $this->hayClienteDeCursos();
            $r = OAuth::revisarPedido($this->db, $this->pedidoCursos(['redirect_uri' => $redirect]));
            $this->assertFalse($r['ok'], $redirect);
        }
    }

    /** La excepción de localhost es sólo de los clientes de la casa. */
    public function testFueraDeProduccionUnClienteCualquieraNoVuelveALocalhostSinRegistrarlo()
    {
        OAuth::$produccion = false;
        $this->hayClienteMcp();

        $r = OAuth::revisarPedido($this->db, $this->pedidoMcp(['redirect_uri' => 'http://localhost:5174/auth/vuelta']));

        $this->assertFalse($r['ok']);
    }

    public function testElSitioDeTestsEsProduccion()
    {
        // FRONTEND_URL de los tests es https://frontend.test: ante la duda,
        // producción, que es el lado que cierra puertas.
        $this->assertTrue(OAuth::esProduccion());
    }

    // ------------------------------------------------------------ clientes MCP

    /** Un cliente que se registró solo no puede sacar un token de cursos. */
    public function testUnClienteMcpNoPuedePedirCursos()
    {
        $this->hayClienteMcp();

        $r = OAuth::revisarPedido($this->db, $this->pedidoMcp(['scope' => 'cursos']));

        $this->assertFalse($r['ok']);
    }

    public function testUnClienteMcpNoPuedePedirElRecursoDeCursos()
    {
        $this->hayClienteMcp();

        $r = OAuth::revisarPedido($this->db, $this->pedidoMcp(['resource' => OAuth::RECURSO_CURSOS]));

        $this->assertFalse($r['ok']);
    }

    /** Ni aunque alguien le escriba los alcances a mano en la base. */
    public function testUnPedidoDeDosAlcancesNoPasa()
    {
        $this->hayClienteMcp(['scopes' => 'eventos cursos']);

        $r = OAuth::revisarPedido($this->db, $this->pedidoMcp(['scope' => 'eventos cursos']));

        $this->assertFalse($r['ok']);
    }

    /** Como siempre: el MCP sin scope ni resource sale con "eventos". */
    public function testUnClienteMcpDeSiempreSigueSaliendoConEventos()
    {
        $this->hayClienteMcp();

        $r = OAuth::revisarPedido($this->db, $this->pedidoMcp());

        $this->assertTrue($r['ok']);
        $this->assertSame('eventos', $r['pedido']['scope']);
        $this->assertNull($r['pedido']['resource']);
    }

    /** Hay clientes que mandan alcances propios: se ignoran, como antes. */
    public function testLosAlcancesQueNoSonNuestrosSeIgnoran()
    {
        $this->hayClienteMcp();

        $r = OAuth::revisarPedido($this->db, $this->pedidoMcp(['scope' => 'openid profile']));

        $this->assertTrue($r['ok']);
        $this->assertSame('eventos', $r['pedido']['scope']);
    }

    public function testElRecursoDelMcpSeReconoceEscritoDistinto()
    {
        foreach ([self::RECURSO_MCP, self::RECURSO_MCP . '/', 'https://www.frontend.test/mcp', 'https://FRONTEND.test/mcp'] as $recurso) {
            $this->hayClienteMcp();
            $r = OAuth::revisarPedido($this->db, $this->pedidoMcp(['resource' => $recurso]));
            $this->assertTrue($r['ok'], $recurso);
            $this->assertSame($recurso, $r['pedido']['resource']);
        }
    }

    public function testUnRecursoAjenoNoEsElDelMcp()
    {
        foreach (['https://otro.com/mcp', 'https://frontend.test/otra', 'https://frontend.test/mcp?x=1', 'no es url'] as $recurso) {
            $this->hayClienteMcp();
            $r = OAuth::revisarPedido($this->db, $this->pedidoMcp(['resource' => $recurso]));
            $this->assertFalse($r['ok'], $recurso);
        }
    }

    // --------------------------------------------------------- código y token

    public function testElCodigoGuardaElAlcanceYElRecursoRevisados()
    {
        $this->db->onWrite('INSERT INTO oauth_codes', 1);

        OAuth::emitirCodigo($this->db, 7, [
            'client_id' => 'cursos', 'redirect_uri' => 'https://cursos.rezon.ar/auth/vuelta',
            'code_challenge' => $this->desafio(), 'scope' => 'cursos', 'resource' => OAuth::RECURSO_CURSOS,
        ]);

        $params = $this->db->paramsFor('INSERT INTO oauth_codes');
        $this->assertContains('cursos', $params);
        $this->assertContains(OAuth::RECURSO_CURSOS, $params);
    }

    private function hayCodigo(array $overrides = [])
    {
        $this->db->onSelect('FROM oauth_codes WHERE code_hash', [array_merge([
            'id' => 9, 'client_id' => 'cursos', 'user_id' => 7,
            'redirect_uri' => 'https://cursos.rezon.ar/auth/vuelta',
            'code_challenge' => $this->desafio(), 'resource' => OAuth::RECURSO_CURSOS, 'scope' => 'cursos',
            'expira_en' => date('Y-m-d H:i:s', time() + 120), 'usado_en' => null,
        ], $overrides)]);
        $this->db->onWrite('UPDATE oauth_codes SET usado_en', 1);
        $this->db->onWrite('INSERT INTO oauth_tokens', 1);
    }

    private function canjeCursos(array $overrides = [])
    {
        return array_merge([
            'code' => 'el-codigo', 'client_id' => 'cursos',
            'redirect_uri' => 'https://cursos.rezon.ar/auth/vuelta', 'code_verifier' => self::VERIFICADOR,
        ], $overrides);
    }

    public function testElCanjeDeCursosDaUnTokenDeCursosConFamiliaNueva()
    {
        $this->hayCodigo();

        $r = OAuth::canjear($this->db, $this->canjeCursos());

        $this->assertTrue($r['ok']);
        $this->assertSame('cursos', $r['token']['scope']);

        $params = $this->db->paramsFor('INSERT INTO oauth_tokens');
        $this->assertContains('cursos', $params);
        $this->assertContains(OAuth::RECURSO_CURSOS, $params);
        $this->assertSame(1, count(array_filter($params, function ($p) {
            return is_string($p) && preg_match('/^[0-9a-f]{32}$/', $p) === 1;
        })), 'Una familia nueva de 32 caracteres');
    }

    /** PKCE también en el cliente de la casa: no tener consentimiento no es no tener PKCE. */
    public function testElClienteDeLaCasaTambienNecesitaElVerificador()
    {
        $this->hayCodigo();

        $r = OAuth::canjear($this->db, $this->canjeCursos(['code_verifier' => 'otro']));

        $this->assertFalse($r['ok']);
        $this->assertSame(0, $this->db->countCalls('INSERT INTO oauth_tokens'));
    }

    /** Un código de antes de los alcances sale como siempre: del MCP. */
    public function testUnCodigoSinAlcanceDaUnTokenDeEventos()
    {
        $this->hayCodigo([
            'client_id' => 'abc123', 'redirect_uri' => 'https://claude.ai/callback',
            'resource' => null, 'scope' => null,
        ]);

        $r = OAuth::canjear($this->db, $this->canjeCursos([
            'client_id' => 'abc123', 'redirect_uri' => 'https://claude.ai/callback',
        ]));

        $this->assertTrue($r['ok']);
        $this->assertSame('eventos', $r['token']['scope']);
    }

    // ------------------------------------------------------- usar el token

    private function hayToken(array $overrides = [])
    {
        $this->db->onSelect('FROM oauth_tokens t', [array_merge([
            'id' => 4, 'user_id' => 7, 'expira_en' => date('Y-m-d H:i:s', time() + 600),
            'scope' => 'cursos', 'resource' => OAuth::RECURSO_CURSOS,
            'email' => 'ana@example.com', 'name' => 'Ana',
        ], $overrides)]);
        $this->db->onWrite('UPDATE oauth_tokens SET ultimo_uso_en', 1);
    }

    public function testUnTokenDeCursosSirveParaCursos()
    {
        $this->hayToken();

        $u = OAuth::usuario($this->db, 'un-token', OAuth::SCOPE_CURSOS);

        $this->assertSame(7, $u['user_id']);
        $this->assertSame('cursos', $u['scope']);
    }

    /** El cambio más importante: con un token de cursos no se administra nada. */
    public function testUnTokenDeCursosNoSirveParaElMcp()
    {
        $this->hayToken();

        $this->assertNull(OAuth::usuario($this->db, 'un-token', OAuth::SCOPE_EVENTOS));
        $this->assertSame(0, $this->db->countCalls('UPDATE oauth_tokens SET ultimo_uso_en'));
    }

    public function testUnTokenDelMcpNoSirveParaCursos()
    {
        $this->hayToken(['scope' => 'eventos', 'resource' => self::RECURSO_MCP]);

        $this->assertNull(OAuth::usuario($this->db, 'un-token', OAuth::SCOPE_CURSOS));
    }

    public function testUnTokenDelMcpSirveParaElMcp()
    {
        $this->hayToken(['scope' => 'eventos', 'resource' => self::RECURSO_MCP]);

        $this->assertSame(7, OAuth::usuario($this->db, 'un-token', OAuth::SCOPE_EVENTOS)['user_id']);
    }

    /** Los tokens de antes: sirven para el MCP, con el recurso que tengan. */
    public function testUnTokenDeAntesSigueSirviendoParaElMcp()
    {
        $this->hayToken(['scope' => null, 'resource' => 'https://lo-que-mando-el-cliente.example']);

        $this->assertSame(7, OAuth::usuario($this->db, 'un-token', OAuth::SCOPE_EVENTOS)['user_id']);
    }

    public function testUnTokenDeAntesNoSirveParaCursos()
    {
        $this->hayToken(['scope' => null, 'resource' => OAuth::RECURSO_CURSOS]);

        $this->assertNull(OAuth::usuario($this->db, 'un-token', OAuth::SCOPE_CURSOS));
    }

    public function testUnTokenDeAntesQueDiceSerDeCursosNoSirveParaElMcp()
    {
        $this->hayToken(['scope' => null, 'resource' => OAuth::RECURSO_CURSOS]);

        $this->assertNull(OAuth::usuario($this->db, 'un-token', OAuth::SCOPE_EVENTOS));
    }

    /** Alcance y recurso tienen que coincidir los dos. */
    public function testUnTokenDeCursosConOtroRecursoNoSirve()
    {
        $this->hayToken(['resource' => self::RECURSO_MCP]);

        $this->assertNull(OAuth::usuario($this->db, 'un-token', OAuth::SCOPE_CURSOS));
    }

    public function testUnAlcanceInventadoNoSirveParaNada()
    {
        $this->hayToken(['scope' => 'todo']);

        $this->assertNull(OAuth::usuario($this->db, 'un-token', 'todo'));
    }

    // ------------------------------------------------------------ refresco

    private function hayRefresco(array $overrides = [])
    {
        $this->db->onSelect('FROM oauth_tokens WHERE refresh_hash', [array_merge([
            'id' => 4, 'client_id' => 'cursos', 'user_id' => 7,
            'resource' => OAuth::RECURSO_CURSOS, 'scope' => 'cursos',
            'familia' => 'f00dfeedf00dfeedf00dfeedf00dfeed', 'revocado_en' => null,
        ], $overrides)]);
    }

    public function testElRefrescoConservaAlcanceRecursoYFamilia()
    {
        $this->hayRefresco();
        $this->db->onWrite('UPDATE oauth_tokens SET revocado_en = NOW() WHERE id', 1);
        $this->db->onWrite('INSERT INTO oauth_tokens', 1);

        $r = OAuth::refrescar($this->db, ['refresh_token' => 'viejo', 'client_id' => 'cursos']);

        $this->assertTrue($r['ok']);
        $this->assertSame('cursos', $r['token']['scope']);
        $params = $this->db->paramsFor('INSERT INTO oauth_tokens');
        $this->assertContains('cursos', $params);
        $this->assertContains(OAuth::RECURSO_CURSOS, $params);
        $this->assertContains('f00dfeedf00dfeedf00dfeedf00dfeed', $params);
    }

    /**
     * Un refresco ya usado que vuelve a aparecer: alguien se lo llevó. Se
     * revoca la familia entera, también el token que tiene la persona.
     */
    public function testUnRefrescoReusadoRevocaLaFamilia()
    {
        $this->hayRefresco(['revocado_en' => date('Y-m-d H:i:s')]);
        $this->db->onWrite('WHERE familia = ?', 2);

        $r = OAuth::refrescar($this->db, ['refresh_token' => 'viejo', 'client_id' => 'cursos']);

        $this->assertSame('invalid_grant', $r['error']);
        $this->assertSame(1, $this->db->countCalls('WHERE familia = ?'));
        $this->assertSame(['f00dfeedf00dfeedf00dfeedf00dfeed'], $this->db->paramsFor('WHERE familia = ?'));
        $this->assertSame(0, $this->db->countCalls('INSERT INTO oauth_tokens'));
    }

    /** Dos pedidos a la vez con el mismo refresco: sólo uno gana, el otro es reuso. */
    public function testDosRefrescosALaVezCuentanComoReuso()
    {
        $this->hayRefresco();
        $this->db->onWrite('UPDATE oauth_tokens SET revocado_en = NOW() WHERE id', 0);

        $r = OAuth::refrescar($this->db, ['refresh_token' => 'viejo', 'client_id' => 'cursos']);

        $this->assertFalse($r['ok']);
        $this->assertSame(1, $this->db->countCalls('WHERE familia = ?'));
        $this->assertSame(0, $this->db->countCalls('INSERT INTO oauth_tokens'));
    }

    /** Los tokens de antes no tienen familia: se va todo lo de esa aplicación. */
    public function testUnRefrescoDeAntesReusadoRevocaLaAplicacion()
    {
        $this->hayRefresco(['familia' => null, 'scope' => null, 'client_id' => 'abc123', 'revocado_en' => date('Y-m-d H:i:s')]);

        OAuth::refrescar($this->db, ['refresh_token' => 'viejo', 'client_id' => 'abc123']);

        $this->assertSame(0, $this->db->countCalls('WHERE familia = ?'));
        $this->assertSame(1, $this->db->countCalls('WHERE client_id = ? AND user_id = ?'));
    }

    /** Quien no es el dueño del refresco no puede tirar abajo la sesión de nadie. */
    public function testUnRefrescoReusadoDeOtroClienteNoRevocaNada()
    {
        $this->hayRefresco(['revocado_en' => date('Y-m-d H:i:s')]);

        $r = OAuth::refrescar($this->db, ['refresh_token' => 'viejo', 'client_id' => 'otro']);

        $this->assertSame('invalid_client', $r['error']);
        $this->assertSame(0, $this->db->countCalls('UPDATE oauth_tokens'));
    }

    // ------------------------------------------------------------ revocación

    public function testRevocarElTokenDeAccesoRevocaLaFamilia()
    {
        $this->db->onSelect('FROM oauth_tokens WHERE token_hash', [[
            'id' => 4, 'client_id' => 'cursos', 'user_id' => 7, 'familia' => 'f00dfeedf00dfeedf00dfeedf00dfeed',
        ]]);
        $this->db->onWrite('WHERE familia = ?', 1);

        $this->assertTrue(OAuth::revocar($this->db, 'el-token', 'cursos'));
        $this->assertSame(['f00dfeedf00dfeedf00dfeedf00dfeed'], $this->db->paramsFor('WHERE familia = ?'));
        $this->assertSame([OAuth::hash('el-token')], $this->db->paramsFor('WHERE token_hash'));
    }

    public function testRevocarElRefrescoTambienCierraLaSesion()
    {
        $this->db->onSelect('FROM oauth_tokens WHERE refresh_hash', [[
            'id' => 4, 'client_id' => 'cursos', 'user_id' => 7, 'familia' => 'f00dfeedf00dfeedf00dfeedf00dfeed',
        ]]);
        $this->db->onWrite('WHERE familia = ?', 1);

        $this->assertTrue(OAuth::revocar($this->db, 'el-refresco', 'cursos', 'refresh_token'));
        $this->assertSame(0, $this->db->countCalls('WHERE token_hash'), 'Con la pista, se busca primero el refresco');
        $this->assertSame(1, $this->db->countCalls('WHERE familia = ?'));
    }

    /** Sin pista, se prueba con los dos. */
    public function testRevocarSinPistaEncuentraElRefresco()
    {
        $this->db->onSelect('FROM oauth_tokens WHERE refresh_hash', [[
            'id' => 4, 'client_id' => 'cursos', 'user_id' => 7, 'familia' => 'f00dfeedf00dfeedf00dfeedf00dfeed',
        ]]);

        $this->assertTrue(OAuth::revocar($this->db, 'el-refresco', 'cursos'));
    }

    public function testRevocarUnTokenDesconocidoNoHaceNada()
    {
        $this->assertFalse(OAuth::revocar($this->db, 'inventado', 'cursos'));
        $this->assertSame(0, $this->db->countCalls('UPDATE oauth_tokens'));
    }

    /** Una aplicación no puede cerrarle la sesión a otra. */
    public function testRevocarUnTokenDeOtraAplicacionNoHaceNada()
    {
        $this->db->onSelect('FROM oauth_tokens WHERE token_hash', [[
            'id' => 4, 'client_id' => 'abc123', 'user_id' => 7, 'familia' => 'f00dfeedf00dfeedf00dfeedf00dfeed',
        ]]);

        $this->assertFalse(OAuth::revocar($this->db, 'el-token', 'cursos'));
        $this->assertSame(0, $this->db->countCalls('UPDATE oauth_tokens'));
    }
}
