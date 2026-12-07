<?php

namespace Tests\Unit\Lib;

use JWT;
use OAuth;
use Request;
use Tests\Support\HandlerTestCase;

/**
 * Cómo un endpoint de cursos sabe quién llama: sólo con un token OAuth de
 * cursos. La sesión de rezon.ar (el JWT) y los tokens del MCP no sirven.
 */
class RequestUsuarioDeCursosTest extends HandlerTestCase
{
    private function conBearer($token, $user = null)
    {
        return new Request('GET', [], [], $user, [], ['Authorization' => 'Bearer ' . $token]);
    }

    public function testSinTokenNoHayNadie()
    {
        $this->assertNull((new Request('GET'))->usuarioDeCursos($this->db));
        $this->assertSame(0, $this->db->countCalls('FROM oauth_tokens'));
    }

    public function testUnTokenDeCursosIdentifica()
    {
        $this->db->onSelect('FROM oauth_tokens t', [[
            'id' => 4, 'user_id' => 7, 'expira_en' => date('Y-m-d H:i:s', time() + 600),
            'scope' => 'cursos', 'resource' => OAuth::RECURSO_CURSOS,
            'email' => 'ana@example.com', 'name' => 'Ana',
        ]]);
        $this->db->onWrite('UPDATE oauth_tokens SET ultimo_uso_en', 1);

        $u = $this->conBearer('token-de-cursos')->usuarioDeCursos($this->db);

        $this->assertSame(7, $u['user_id']);
        $this->assertSame('cursos', $u['scope']);
        $this->assertSame([OAuth::hash('token-de-cursos')], $this->db->paramsFor('FROM oauth_tokens t'));
    }

    public function testUnTokenDelMcpNoIdentifica()
    {
        $this->db->onSelect('FROM oauth_tokens t', [[
            'id' => 4, 'user_id' => 7, 'expira_en' => date('Y-m-d H:i:s', time() + 600),
            'scope' => 'eventos', 'resource' => 'https://frontend.test/mcp',
            'email' => 'ana@example.com', 'name' => 'Ana',
        ]]);

        $this->assertNull($this->conBearer('token-del-mcp')->usuarioDeCursos($this->db));
    }

    /**
     * La sesión de un año de rezon.ar no entra a cursos, aunque Api::run ya
     * la haya puesto en $req->user: lo que se lleve una XSS en cursos tiene
     * que ser un token corto y sin permisos de administración.
     */
    public function testLaSesionDeRezonarNoIdentificaEnCursos()
    {
        $jwt = JWT::encode(['user_id' => 7, 'email' => 'ana@example.com'], JWT_SECRET);
        $req = $this->conBearer($jwt, ['user_id' => 7, 'email' => 'ana@example.com']);

        $this->assertNull($req->usuarioDeCursos($this->db));
    }

    /** Y al revés: un token de OAuth no es una sesión de rezon.ar. */
    public function testUnTokenDeCursosNoEsUnaSesionDeRezonar()
    {
        $this->assertNull(JWT::getUserFromHeaders(['Authorization' => 'Bearer ' . bin2hex(random_bytes(32))]));
    }
}
