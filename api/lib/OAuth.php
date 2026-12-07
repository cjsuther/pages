<?php

/**
 * Autorización OAuth 2.1: para el server MCP y para cursos.rezon.ar.
 *
 * El circuito completo: un cliente MCP se registra solo, manda a la persona a
 * autorizar en el navegador, y con el código que vuelve canjea un token. Nadie
 * copia una credencial a mano, que es lo que hace que esto sirva para
 * cualquier dueño de páginas y no sólo para quien administra el servidor.
 *
 * Dos reglas ordenan todo lo demás:
 *
 * PKCE es obligatorio. Los clientes MCP son aplicaciones que corren en la
 * máquina de la persona, así que no pueden guardar un secreto: cualquiera que
 * abra el programa lo lee. El desafío de PKCE reemplaza al secreto, probando
 * al canjear que quien canjea es el mismo que pidió.
 *
 * De códigos y tokens se guarda sólo el hash, igual que con las contraseñas.
 * Quien lea la base no se lleva credenciales utilizables.
 *
 * Y desde que hay más de un recurso, una tercera: cada token es de un solo
 * alcance, atado a un solo recurso, y cada endpoint mira que sea el suyo. Un
 * token de cursos no administra eventos por MCP, y uno del MCP no entra a
 * cursos. Los tokens sin alcance guardado son anteriores a esta regla y
 * siempre fueron del MCP.
 */
class OAuth
{
    /** Segundos que vive un código de autorización. Se canjea en el acto. */
    const VIDA_CODIGO = 300;

    /** Segundos que vive un token de acceso. */
    const VIDA_TOKEN = 3600;

    /** Administrar los eventos de las páginas propias, por MCP. */
    const SCOPE_EVENTOS = 'eventos';

    /** Ver los cursos propios en cursos.rezon.ar. */
    const SCOPE_CURSOS = 'cursos';

    /** Los alcances que existen. Cada token tiene uno solo. */
    const SCOPES = [self::SCOPE_EVENTOS, self::SCOPE_CURSOS];

    /** El recurso de los cursos (RFC 8707). Es un identificador: no se le pide nada. */
    const RECURSO_CURSOS = 'https://cursos.rezon.ar';

    /**
     * Si el sitio es el de producción. Null: se deduce de FRONTEND_URL. Los
     * tests lo fijan para probar los dos casos.
     *
     * @var bool|null
     */
    public static $produccion = null;

    // ------------------------------------------------------------- clientes

    /**
     * Registro dinámico de un cliente (RFC 7591).
     *
     * Sin esto habría que dar de alta a mano cada programa que quiera
     * conectarse, y un cliente MCP recién instalado no tiene cómo pedirlo.
     * Un cliente registrado así es siempre del MCP: no elige alcances y nunca
     * es de la casa.
     *
     * @return array{ok: bool, cliente?: array, error?: string}
     */
    public static function registrarCliente($db, $nombre, array $redirectUris)
    {
        $uris = array_values(array_filter(array_map('trim', $redirectUris), [self::class, 'redirectAceptable']));

        if (empty($uris)) {
            return ['ok' => false, 'error' => 'Hace falta al menos una redirect_uri válida'];
        }

        $clientId = bin2hex(random_bytes(16));

        $stmt = $db->prepare('INSERT INTO oauth_clients (client_id, nombre, redirect_uris) VALUES (?, ?, ?)');
        $stmt->execute([$clientId, mb_substr(trim($nombre) === '' ? 'Cliente MCP' : $nombre, 0, 120), json_encode($uris)]);

        return ['ok' => true, 'cliente' => ['client_id' => $clientId, 'redirect_uris' => $uris]];
    }

    /**
     * Una redirección aceptable.
     *
     * Se permite http sólo en localhost: es donde corren los clientes de
     * escritorio, que no tienen certificado. Cualquier otro destino sin cifrar
     * expondría el código de autorización en la red.
     */
    public static function redirectAceptable($uri)
    {
        $partes = parse_url((string) $uri);

        if (!$partes || !isset($partes['scheme'])) {
            return false;
        }

        // Los clientes de escritorio usan esquemas propios (claude://…) para
        // que el sistema operativo les devuelva el control.
        if (!in_array($partes['scheme'], ['http', 'https'], true)) {
            return !isset($partes['host']) || $partes['host'] !== '';
        }

        if ($partes['scheme'] === 'https') {
            return true;
        }

        $host = isset($partes['host']) ? $partes['host'] : '';

        return in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    public static function cliente($db, $clientId)
    {
        $stmt = $db->prepare('SELECT * FROM oauth_clients WHERE client_id = ?');
        $stmt->execute([(string) $clientId]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false) {
            return null;
        }

        $fila['redirect_uris'] = json_decode($fila['redirect_uris'], true) ?: [];
        $fila['de_la_casa'] = !empty($fila['de_la_casa']);

        // Sin alcances guardados es un cliente de antes, o uno que se registró
        // solo: los dos son del MCP, y nunca pueden pedir otra cosa.
        $scopes = array_values(array_intersect(
            self::listaDeScopes(isset($fila['scopes']) ? $fila['scopes'] : null),
            self::SCOPES
        ));
        $fila['scopes'] = $scopes === [] ? [self::SCOPE_EVENTOS] : $scopes;

        return $fila;
    }

    /**
     * Si la redirección es una de las del cliente.
     *
     * Comparación exacta, con una excepción: fuera de producción, los clientes
     * de la casa también vuelven a localhost, en cualquier puerto, para poder
     * desarrollar la aplicación sin registrar cada puerto. En producción esa
     * puerta no existe.
     */
    public static function redireccionDelCliente(array $cliente, $redirect)
    {
        if (in_array($redirect, $cliente['redirect_uris'], true)) {
            return true;
        }

        return !empty($cliente['de_la_casa']) && !self::esProduccion() && self::esVueltaLocal($redirect);
    }

    /** http://localhost:<puerto>/auth/vuelta, sin nada más. */
    private static function esVueltaLocal($redirect)
    {
        return is_string($redirect)
            && preg_match('#^http://(localhost|127\.0\.0\.1):\d{2,5}/auth/vuelta$#', $redirect) === 1;
    }

    /**
     * Producción es todo sitio que no corra en la máquina de quien desarrolla.
     * Ante la duda, producción: es el lado que cierra puertas.
     */
    public static function esProduccion()
    {
        if (self::$produccion !== null) {
            return (bool) self::$produccion;
        }

        $host = defined('FRONTEND_URL') ? parse_url(FRONTEND_URL, PHP_URL_HOST) : null;

        return !in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    }

    // ------------------------------------------------------------- alcances

    /** El recurso al que está atado cada alcance. */
    public static function recursoDe($scope)
    {
        if ($scope === self::SCOPE_CURSOS) {
            return self::RECURSO_CURSOS;
        }

        return (defined('FRONTEND_URL') ? rtrim(FRONTEND_URL, '/') : 'https://rezon.ar') . '/mcp';
    }

    /**
     * Si un recurso es el de un alcance.
     *
     * Cursos es estricto: hay un solo recurso y se guarda siempre. Eventos
     * acepta que no venga (los clientes MCP de antes de RFC 8707 no lo
     * mandaban) y no distingue la barra final, el "www." ni mayúsculas en el
     * host, que son la misma dirección escrita distinto.
     */
    public static function recursoDelAlcance($scope, $resource)
    {
        if ($scope === self::SCOPE_CURSOS) {
            return $resource === self::RECURSO_CURSOS;
        }

        if ($scope !== self::SCOPE_EVENTOS) {
            return false;
        }

        if ($resource === null) {
            return true;
        }

        $normalizado = self::normalizarRecurso($resource);

        return $normalizado !== null
            && $normalizado === self::normalizarRecurso(self::recursoDe(self::SCOPE_EVENTOS));
    }

    private static function normalizarRecurso($url)
    {
        $partes = parse_url((string) $url);

        if (!$partes || !isset($partes['scheme'], $partes['host']) || isset($partes['query']) || isset($partes['fragment'])) {
            return null;
        }

        $host = strtolower($partes['host']);
        if (strpos($host, 'www.') === 0) {
            $host = substr($host, 4);
        }

        return strtolower($partes['scheme']) . '://' . $host
            . (isset($partes['port']) ? ':' . $partes['port'] : '')
            . rtrim(isset($partes['path']) ? $partes['path'] : '', '/');
    }

    /**
     * El alcance que se le da a un pedido.
     *
     * Las palabras que no son alcances nuestros se ignoran, como antes de que
     * hubiera más de uno: hay clientes MCP que mandan los suyos. Lo que no se
     * ignora es pedir un alcance nuestro que el cliente no tiene, ni pedir
     * dos: un token es de un solo recurso.
     *
     * @return array{ok: bool, scope?: string, error?: string}
     */
    private static function alcanceDelPedido(array $cliente, $pedido)
    {
        $pedidos = array_values(array_unique(array_intersect(self::listaDeScopes($pedido), self::SCOPES)));

        if ($pedidos === []) {
            // Sin pedir nada, el primero del cliente: para los clientes MCP de
            // siempre, "eventos".
            return ['ok' => true, 'scope' => $cliente['scopes'][0]];
        }

        if (count($pedidos) > 1) {
            return ['ok' => false, 'error' => 'Se puede pedir un solo permiso por vez'];
        }

        if (!in_array($pedidos[0], $cliente['scopes'], true)) {
            return ['ok' => false, 'error' => 'Esta aplicación no puede pedir ese permiso'];
        }

        return ['ok' => true, 'scope' => $pedidos[0]];
    }

    private static function listaDeScopes($valor)
    {
        if (!is_string($valor)) {
            return [];
        }

        return array_values(array_filter(preg_split('/\s+/', trim($valor)), 'strlen'));
    }

    // -------------------------------------------------------------- códigos

    /**
     * Revisa un pedido de autorización antes de mostrarle nada a la persona.
     *
     * Se valida acá y no al canjear porque un redirect_uri que no coincide es
     * el caso peligroso: si se aceptara, el código de una persona terminaría
     * en el servidor de otro.
     *
     * Devuelve, además del cliente, el pedido ya normalizado: es lo único que
     * se usa para emitir el código, así que nada que no se haya revisado acá
     * puede terminar guardado.
     *
     * @return array{ok: bool, cliente?: array, pedido?: array, error?: string}
     */
    public static function revisarPedido($db, array $params)
    {
        $cliente = self::cliente($db, isset($params['client_id']) ? $params['client_id'] : '');

        if ($cliente === null) {
            return ['ok' => false, 'error' => 'No conocemos esa aplicación'];
        }

        $redirect = isset($params['redirect_uri']) ? $params['redirect_uri'] : '';

        if (!self::redireccionDelCliente($cliente, $redirect)) {
            return ['ok' => false, 'error' => 'La dirección de retorno no es una de las registradas'];
        }

        if (isset($params['response_type']) && $params['response_type'] !== 'code') {
            return ['ok' => false, 'error' => 'Sólo se admite response_type=code'];
        }

        // OAuth 2.1: sin PKCE no se emite nada. S256 y no "plain", que no
        // protege de nada si alguien puede leer el pedido.
        if (empty($params['code_challenge']) || !is_string($params['code_challenge'])) {
            return ['ok' => false, 'error' => 'Falta el desafío de PKCE'];
        }

        if (isset($params['code_challenge_method']) && $params['code_challenge_method'] !== 'S256') {
            return ['ok' => false, 'error' => 'El desafío de PKCE tiene que ser S256'];
        }

        $alcance = self::alcanceDelPedido($cliente, isset($params['scope']) ? $params['scope'] : null);

        if (!$alcance['ok']) {
            return ['ok' => false, 'error' => $alcance['error']];
        }

        $scope = $alcance['scope'];
        $resource = isset($params['resource']) && is_string($params['resource']) && $params['resource'] !== ''
            ? $params['resource']
            : null;

        // Cursos no tiene otro recurso que el suyo: si no lo pidieron, es ése.
        if ($resource === null && $scope === self::SCOPE_CURSOS) {
            $resource = self::RECURSO_CURSOS;
        }

        if (!self::recursoDelAlcance($scope, $resource)) {
            return ['ok' => false, 'error' => 'El recurso pedido no corresponde a ese permiso'];
        }

        return [
            'ok' => true,
            'cliente' => $cliente,
            'pedido' => [
                'client_id' => $cliente['client_id'],
                'redirect_uri' => $redirect,
                'code_challenge' => $params['code_challenge'],
                'scope' => $scope,
                'resource' => $resource,
            ],
        ];
    }

    /**
     * Emite el código, ya con la persona habiendo dicho que sí.
     *
     * @param array $pedido El 'pedido' que devolvió revisarPedido, nunca lo
     *                      que llegó del navegador.
     */
    public static function emitirCodigo($db, $userId, array $pedido)
    {
        $codigo = bin2hex(random_bytes(32));

        $stmt = $db->prepare('
            INSERT INTO oauth_codes (code_hash, client_id, user_id, redirect_uri, code_challenge, resource, scope, expira_en)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            self::hash($codigo),
            $pedido['client_id'],
            (int) $userId,
            $pedido['redirect_uri'],
            $pedido['code_challenge'],
            $pedido['resource'],
            $pedido['scope'],
            date('Y-m-d H:i:s', time() + self::VIDA_CODIGO),
        ]);

        return $codigo;
    }

    // --------------------------------------------------------------- tokens

    /**
     * Canjea el código por un token.
     *
     * @return array{ok: bool, token?: array, error?: string}
     */
    public static function canjear($db, array $params)
    {
        $stmt = $db->prepare('SELECT * FROM oauth_codes WHERE code_hash = ?');
        $stmt->execute([self::hash(isset($params['code']) ? $params['code'] : '')]);
        $codigo = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($codigo === false) {
            return ['ok' => false, 'error' => 'invalid_grant'];
        }

        // Un código que ya se usó y vuelve a aparecer significa que alguien lo
        // interceptó. Se anulan los tokens que salieron de él: es preferible
        // desconectar a la persona que dejar viva una sesión robada.
        if ($codigo['usado_en'] !== null) {
            self::revocarDelCliente($db, $codigo['client_id'], (int) $codigo['user_id']);

            return ['ok' => false, 'error' => 'invalid_grant'];
        }

        self::marcarUsado($db, (int) $codigo['id']);

        if (strtotime($codigo['expira_en']) < time()) {
            return ['ok' => false, 'error' => 'invalid_grant'];
        }

        if (!isset($params['client_id']) || $params['client_id'] !== $codigo['client_id']) {
            return ['ok' => false, 'error' => 'invalid_client'];
        }

        if (!isset($params['redirect_uri']) || $params['redirect_uri'] !== $codigo['redirect_uri']) {
            return ['ok' => false, 'error' => 'invalid_grant'];
        }

        if (!self::pkceCoincide(isset($params['code_verifier']) ? $params['code_verifier'] : '', $codigo['code_challenge'])) {
            return ['ok' => false, 'error' => 'invalid_grant'];
        }

        // Cada código abre una familia nueva de tokens: la que se revoca
        // entera si un refresco se usa dos veces.
        return ['ok' => true, 'token' => self::emitirToken(
            $db,
            $codigo['client_id'],
            (int) $codigo['user_id'],
            $codigo['resource'],
            isset($codigo['scope']) ? $codigo['scope'] : null,
            bin2hex(random_bytes(16))
        )];
    }

    /**
     * Renueva un token vencido sin volver a molestar a la persona.
     *
     * El refresco rota: el viejo deja de valer apenas se usa. Si aparece dos
     * veces, es que alguien se lo llevó: no se sabe cuál de las dos copias es
     * la de la persona, así que se revoca la familia entera y la persona
     * vuelve a entrar (RFC 9700, §4.14.2).
     */
    public static function refrescar($db, array $params)
    {
        $token = self::tokenPorRefresco($db, isset($params['refresh_token']) ? $params['refresh_token'] : '');

        if ($token === null) {
            return ['ok' => false, 'error' => 'invalid_grant'];
        }

        if (!isset($params['client_id']) || $params['client_id'] !== $token['client_id']) {
            return ['ok' => false, 'error' => 'invalid_client'];
        }

        if ($token['revocado_en'] !== null) {
            self::revocarFamilia($db, $token);

            return ['ok' => false, 'error' => 'invalid_grant'];
        }

        // Revocar y comprobar en el mismo paso: si dos pedidos llegan juntos
        // con el mismo refresco, sólo uno lo revoca; el otro es un reuso.
        if (!self::revocarSiVigente($db, (int) $token['id'])) {
            self::revocarFamilia($db, $token);

            return ['ok' => false, 'error' => 'invalid_grant'];
        }

        return ['ok' => true, 'token' => self::emitirToken(
            $db,
            $token['client_id'],
            (int) $token['user_id'],
            $token['resource'],
            isset($token['scope']) ? $token['scope'] : null,
            isset($token['familia']) ? $token['familia'] : null
        )];
    }

    /**
     * Revocación pedida por la aplicación (RFC 7009): es su logout.
     *
     * Sirve tanto el token de acceso como el de refresco, y se va la familia
     * entera: cerrar sesión con uno y que el otro siga vivo no sería cerrarla.
     * Un token desconocido, o de otra aplicación, no revoca nada; quien llama
     * igual recibe un 200, como pide el RFC.
     *
     * @return bool true si había algo que revocar.
     */
    public static function revocar($db, $valor, $clientId, $pista = null)
    {
        $valor = (string) $valor;

        // La pista sólo cambia por dónde se empieza a buscar (RFC 7009, §2.1).
        if ($pista === 'refresh_token') {
            $token = self::tokenPorRefresco($db, $valor);
            $token = $token !== null ? $token : self::tokenPorAcceso($db, $valor);
        } else {
            $token = self::tokenPorAcceso($db, $valor);
            $token = $token !== null ? $token : self::tokenPorRefresco($db, $valor);
        }

        if ($token === null || $token['client_id'] !== (string) $clientId) {
            return false;
        }

        self::revocarFamilia($db, $token);

        return true;
    }

    private static function tokenPorRefresco($db, $valor)
    {
        $stmt = $db->prepare('SELECT * FROM oauth_tokens WHERE refresh_hash = ?');
        $stmt->execute([self::hash($valor)]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    private static function tokenPorAcceso($db, $valor)
    {
        $stmt = $db->prepare('SELECT * FROM oauth_tokens WHERE token_hash = ?');
        $stmt->execute([self::hash($valor)]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        return $fila === false ? null : $fila;
    }

    private static function emitirToken($db, $clientId, $userId, $resource, $scope, $familia)
    {
        $acceso = bin2hex(random_bytes(32));
        $refresco = bin2hex(random_bytes(32));

        $stmt = $db->prepare('
            INSERT INTO oauth_tokens (token_hash, refresh_hash, client_id, user_id, resource, scope, familia, expira_en)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ');
        $stmt->execute([
            self::hash($acceso),
            self::hash($refresco),
            $clientId,
            $userId,
            $resource,
            $scope,
            $familia,
            date('Y-m-d H:i:s', time() + self::VIDA_TOKEN),
        ]);

        return [
            'access_token' => $acceso,
            'token_type' => 'Bearer',
            'expires_in' => self::VIDA_TOKEN,
            'refresh_token' => $refresco,
            // Sin alcance guardado es un token de antes: siempre fue del MCP.
            'scope' => $scope === null ? self::SCOPE_EVENTOS : $scope,
        ];
    }

    /**
     * Quién es el dueño de un token de acceso.
     *
     * Misma forma que el payload del JWT y que la sesión por clave de API: lo
     * que ya sabe leer una sesión no tiene que aprender un formato nuevo.
     *
     * El alcance es obligatorio a propósito: quien lee un token tiene que
     * decir para qué lo quiere, y un token de otro alcance no identifica a
     * nadie, aunque sea válido.
     *
     * @param string $scope Uno de self::SCOPES: el del endpoint que pregunta.
     */
    public static function usuario($db, $token, $scope)
    {
        $stmt = $db->prepare('
            SELECT t.id, t.user_id, t.expira_en, t.scope, t.resource, u.email, u.name
            FROM oauth_tokens t
            INNER JOIN users u ON u.id = t.user_id
            WHERE t.token_hash = ? AND t.revocado_en IS NULL
        ');
        $stmt->execute([self::hash($token)]);
        $fila = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($fila === false || strtotime($fila['expira_en']) < time()) {
            return null;
        }

        if (!self::sirvePara($fila, $scope)) {
            return null;
        }

        $stmt = $db->prepare('UPDATE oauth_tokens SET ultimo_uso_en = NOW() WHERE id = ?');
        $stmt->execute([(int) $fila['id']]);

        return [
            'user_id' => (int) $fila['user_id'],
            'email' => $fila['email'],
            'name' => $fila['name'],
            // Sesión que no abrió una persona en el sitio: con ella no se
            // autorizan otras aplicaciones (OAuthHandler::aprobar).
            'por_clave_api' => true,
            'scope' => $scope,
        ];
    }

    /** Si un token es del alcance pedido y está atado a su recurso. */
    private static function sirvePara(array $fila, $scope)
    {
        $suyo = isset($fila['scope']) ? $fila['scope'] : null;
        $resource = isset($fila['resource']) ? $fila['resource'] : null;

        // Los tokens anteriores a los alcances siempre fueron del MCP, y en su
        // recurso se guardaba lo que mandara el cliente. Siguen sirviendo para
        // eso y nada más; nunca si dicen ser de cursos.
        if ($suyo === null) {
            return $scope === self::SCOPE_EVENTOS && $resource !== self::RECURSO_CURSOS;
        }

        return $suyo === $scope && self::recursoDelAlcance($scope, $resource);
    }

    /** Las aplicaciones conectadas de una persona, para poder desconectarlas. */
    public static function conexiones($db, $userId)
    {
        $stmt = $db->prepare('
            SELECT MIN(t.id) AS id, c.nombre, t.client_id,
                   MAX(t.ultimo_uso_en) AS ultimo_uso_en, MIN(t.created_at) AS created_at
            FROM oauth_tokens t
            LEFT JOIN oauth_clients c ON c.client_id = t.client_id
            WHERE t.user_id = ? AND t.revocado_en IS NULL
            GROUP BY t.client_id, c.nombre
            ORDER BY MAX(t.ultimo_uso_en) DESC
        ');
        $stmt->execute([(int) $userId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Desconecta una aplicación: se van todos sus tokens de esta persona. */
    public static function desconectar($db, $userId, $clientId)
    {
        $stmt = $db->prepare('
            UPDATE oauth_tokens SET revocado_en = NOW()
            WHERE user_id = ? AND client_id = ? AND revocado_en IS NULL
        ');
        $stmt->execute([(int) $userId, (string) $clientId]);

        return $stmt->rowCount() > 0;
    }

    // ------------------------------------------------------------- internos

    /** PKCE S256: el verificador hasheado tiene que dar el desafío guardado. */
    public static function pkceCoincide($verificador, $desafio)
    {
        if (!is_string($verificador) || $verificador === '') {
            return false;
        }

        $calculado = rtrim(strtr(base64_encode(hash('sha256', $verificador, true)), '+/', '-_'), '=');

        return hash_equals((string) $desafio, $calculado);
    }

    public static function hash($valor)
    {
        return hash('sha256', (string) $valor);
    }

    private static function marcarUsado($db, $id)
    {
        $stmt = $db->prepare('UPDATE oauth_codes SET usado_en = NOW() WHERE id = ?');
        $stmt->execute([$id]);
    }

    /** Revoca un token si seguía vigente; false si otro pedido lo revocó antes. */
    private static function revocarSiVigente($db, $id)
    {
        $stmt = $db->prepare('UPDATE oauth_tokens SET revocado_en = NOW() WHERE id = ? AND revocado_en IS NULL');
        $stmt->execute([$id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Revoca la cadena de tokens a la que pertenece uno. Los tokens de antes
     * de las familias no saben de cuál vienen: se revoca todo lo de esa
     * aplicación para esa persona, como con un código reusado.
     */
    private static function revocarFamilia($db, array $token)
    {
        if (empty($token['familia'])) {
            self::revocarDelCliente($db, $token['client_id'], (int) $token['user_id']);

            return;
        }

        $stmt = $db->prepare('UPDATE oauth_tokens SET revocado_en = NOW() WHERE familia = ? AND revocado_en IS NULL');
        $stmt->execute([$token['familia']]);
    }

    private static function revocarDelCliente($db, $clientId, $userId)
    {
        $stmt = $db->prepare('
            UPDATE oauth_tokens SET revocado_en = NOW()
            WHERE client_id = ? AND user_id = ? AND revocado_en IS NULL
        ');
        $stmt->execute([$clientId, $userId]);
    }
}
