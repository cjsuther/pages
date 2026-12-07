<?php

namespace Tests\Integration;

use McpHandler;
use OAuth;
use OAuthHandler;
use Request;
use Tests\Support\Esquema;
use Tests\Support\IntegracionTestCase;

/**
 * El login único de cursos.rezon.ar contra una MariaDB de verdad: el circuito
 * entero del cliente de la casa, que su token no sirva para el MCP ni el del
 * MCP para cursos, el reuso de un refresco y el logout.
 */
class OAuthCursosTest extends IntegracionTestCase
{
    private const VERIFICADOR = 'verificador-de-integracion-0123456789-abcdefghijklmnopq';

    private $ana;

    protected function setUp(): void
    {
        parent::setUp();

        // El cliente sale de la migración misma, no de una copia: si alguien
        // cambia la fila, este test lo ve.
        $this->db->exec($this->sentenciaDeLaMigracion('INSERT IGNORE INTO oauth_clients'));

        $this->ana = $this->usuario('ana@test.local', 'Ana');
    }

    private function sentenciaDeLaMigracion($comienzo)
    {
        $sql = file_get_contents(Esquema::raiz() . '/migration_oauth_cursos.sql');

        foreach (Esquema::sentencias($sql) as $sentencia) {
            if (strpos(ltrim($sentencia), $comienzo) === 0) {
                return $sentencia;
            }
        }

        $this->fail("La migración no tiene «$comienzo»");
    }

    private function desafio()
    {
        return rtrim(strtr(base64_encode(hash('sha256', self::VERIFICADOR, true)), '+/', '-_'), '=');
    }

    private function pedidoCursos()
    {
        return [
            'client_id' => 'cursos',
            'redirect_uri' => 'https://cursos.rezon.ar/auth/vuelta',
            'response_type' => 'code',
            'code_challenge' => $this->desafio(),
            'code_challenge_method' => 'S256',
            'scope' => 'cursos',
            'resource' => 'https://cursos.rezon.ar',
            'state' => 'estado-1',
        ];
    }

    /** Lo que hace cursos.rezon.ar: autorizar (sin pantalla) y canjear. */
    private function entrarACursos()
    {
        $revision = OAuthHandler::revisar($this->db, new Request('GET', [], $this->pedidoCursos()));
        $this->assertStatus(200, $revision);
        $this->assertTrue($revision->body['de_la_casa']);

        $aprobado = OAuthHandler::aprobar($this->db, $this->post($this->pedidoCursos(), $this->user($this->ana, 'ana@test.local')));
        $this->assertStatus(200, $aprobado);

        parse_str((string) parse_url($aprobado->body['redirect_to'], PHP_URL_QUERY), $vuelta);
        $this->assertSame('estado-1', $vuelta['state']);

        $token = OAuthHandler::token($this->db, new Request('POST', [], [], null, [], [], [
            'grant_type' => 'authorization_code',
            'code' => $vuelta['code'],
            'client_id' => 'cursos',
            'redirect_uri' => 'https://cursos.rezon.ar/auth/vuelta',
            'code_verifier' => self::VERIFICADOR,
        ]));
        $this->assertStatus(200, $token);

        return $token->body;
    }

    private function refrescar($refresco)
    {
        return OAuthHandler::token($this->db, new Request('POST', [], [], null, [], [], [
            'grant_type' => 'refresh_token', 'refresh_token' => $refresco, 'client_id' => 'cursos',
        ]));
    }

    private function enCursos($accessToken)
    {
        return (new Request('GET', [], [], null, [], ['Authorization' => 'Bearer ' . $accessToken]))->usuarioDeCursos($this->db);
    }

    private function enMcp($accessToken)
    {
        return McpHandler::rpc($this->db, new Request(
            'POST', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], [], null, [],
            ['Authorization' => 'Bearer ' . $accessToken]
        ));
    }

    // ------------------------------------------------------------------ tests

    public function testElClienteDeCursosEstaDeLaCasaYSoloPideCursos()
    {
        $cliente = OAuth::cliente($this->db, 'cursos');

        $this->assertTrue($cliente['de_la_casa']);
        $this->assertSame(['cursos'], $cliente['scopes']);
        $this->assertSame(['https://cursos.rezon.ar/auth/vuelta'], $cliente['redirect_uris']);
    }

    public function testElCircuitoDeCursosDaUnTokenQueSirveParaCursosYNoParaElMcp()
    {
        $token = $this->entrarACursos();

        $this->assertSame('cursos', $token['scope']);
        $this->assertSame($this->ana, $this->enCursos($token['access_token'])['user_id']);
        $this->assertSame(401, $this->enMcp($token['access_token'])->status);

        $fila = $this->fila('SELECT scope, resource, familia FROM oauth_tokens');
        $this->assertSame('cursos', $fila['scope']);
        $this->assertSame('https://cursos.rezon.ar', $fila['resource']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $fila['familia']);
    }

    /** El MCP de siempre: cliente registrado solo, sin scope, token que sirve para el MCP y no para cursos. */
    public function testElMcpSigueFuncionandoYSuTokenNoEntraACursos()
    {
        $registro = OAuthHandler::registrar($this->db, new Request('POST', [
            'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
        ]));
        $clientId = $registro->body['client_id'];

        $pedido = [
            'client_id' => $clientId,
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'response_type' => 'code',
            'code_challenge' => $this->desafio(),
            'code_challenge_method' => 'S256',
            'resource' => 'https://frontend.test/mcp',
        ];

        $revision = OAuthHandler::revisar($this->db, new Request('GET', [], $pedido));
        $this->assertFalse($revision->body['de_la_casa']);

        $aprobado = OAuthHandler::aprobar($this->db, $this->post($pedido, $this->user($this->ana, 'ana@test.local')));
        parse_str((string) parse_url($aprobado->body['redirect_to'], PHP_URL_QUERY), $vuelta);

        $token = OAuthHandler::token($this->db, new Request('POST', [], [], null, [], [], [
            'grant_type' => 'authorization_code', 'code' => $vuelta['code'], 'client_id' => $clientId,
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => self::VERIFICADOR,
        ]))->body;

        $this->assertSame('eventos', $token['scope']);
        $this->assertSame(200, $this->enMcp($token['access_token'])->status);
        $this->assertNull($this->enCursos($token['access_token']));
    }

    /** Un token de antes de la migración (sin scope) sigue sirviendo para el MCP. */
    public function testUnTokenDeAntesSigueSirviendoParaElMcp()
    {
        $this->insertar('oauth_tokens', [
            'token_hash' => OAuth::hash('token-viejo'), 'refresh_hash' => OAuth::hash('refresco-viejo'),
            'client_id' => 'abc123', 'user_id' => $this->ana, 'resource' => null,
            'expira_en' => date('Y-m-d H:i:s', time() + 600),
        ]);

        $this->assertSame(200, $this->enMcp('token-viejo')->status);
        $this->assertNull($this->enCursos('token-viejo'));
    }

    public function testLaSesionDeRezonarNoEntraACursos()
    {
        $this->entrarACursos();

        $jwt = \JWT::encode(['user_id' => $this->ana, 'email' => 'ana@test.local'], JWT_SECRET);

        $this->assertNull($this->enCursos($jwt));
    }

    public function testUnRefrescoReusadoCierraLaSesionEntera()
    {
        $primero = $this->entrarACursos();

        $segundo = $this->refrescar($primero['refresh_token']);
        $this->assertStatus(200, $segundo);
        $this->assertNotNull($this->enCursos($segundo->body['access_token']));

        // Alguien usa el refresco viejo: se cae también la sesión vigente.
        $reuso = $this->refrescar($primero['refresh_token']);
        $this->assertSame('invalid_grant', $reuso->body['error']);

        $this->assertNull($this->enCursos($segundo->body['access_token']));
        $this->assertSame('invalid_grant', $this->refrescar($segundo->body['refresh_token'])->body['error']);
        $this->assertSame(0, (int) $this->valor('SELECT COUNT(*) FROM oauth_tokens WHERE revocado_en IS NULL'));
    }

    /** El reuso tira abajo sólo esa familia: el otro dispositivo sigue adentro. */
    public function testElReusoNoCierraLaSesionDeOtroDispositivo()
    {
        $telefono = $this->entrarACursos();
        $compu = $this->entrarACursos();

        $this->refrescar($telefono['refresh_token']);
        $this->refrescar($telefono['refresh_token']);

        $this->assertNotNull($this->enCursos($compu['access_token']));
    }

    public function testElLogoutRevocaAccesoYRefresco()
    {
        $token = $this->entrarACursos();

        $r = OAuthHandler::revocar($this->db, new Request('POST', [], [], null, [], [], [
            'token' => $token['refresh_token'], 'token_type_hint' => 'refresh_token', 'client_id' => 'cursos',
        ]));

        $this->assertStatus(200, $r);
        $this->assertNull($this->enCursos($token['access_token']));
        $this->assertSame('invalid_grant', $this->refrescar($token['refresh_token'])->body['error']);
    }

    /** Correr la migración otra vez no rompe ni duplica nada. */
    public function testLaMigracionEsIdempotente()
    {
        $sql = file_get_contents(Esquema::raiz() . '/migration_oauth_cursos.sql');

        foreach (Esquema::sentencias($sql) as $sentencia) {
            $this->db->exec($sentencia);
        }

        $this->assertSame(1, (int) $this->valor("SELECT COUNT(*) FROM oauth_clients WHERE client_id = 'cursos'"));
    }
}
