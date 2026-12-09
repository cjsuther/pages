<?php

/**
 * Los links de video de las lecciones: reconocer el servicio, sacar el id
 * normalizado y comprobar por oEmbed que el video existe
 * (docs/ANALISIS-CURSOS.md §6.1–6.2).
 *
 * Nada de lo que devuelve el proveedor se muestra como HTML: de oEmbed se
 * toman sólo el título (texto), la duración (número) y la miniatura si es
 * de un host conocido.
 */
class Videos
{
    /** Segundos máximos para el oEmbed: se espera con el creador guardando. */
    const TIMEOUT = 5;
    const TIMEOUT_CONEXION = 3;

    const LARGO_URL = 500;
    const LARGO_TITULO = 200;

    const PROVEEDORES = [
        'youtube' => VideoYouTube::class,
        'vimeo'   => VideoVimeo::class,
    ];

    /** Hosts de las miniaturas que se guardan (los mismos de img-src en la CSP de cursos). */
    const HOSTS_DE_MINIATURAS = ['i.ytimg.com', 'i.vimeocdn.com'];

    const ERROR_LISTA = 'Pegá el link de un video, no de una lista de reproducción.';
    const ERROR_CANAL = 'Pegá el link de un video, no de un canal o un perfil.';
    const ERROR_SERVICIO = 'Por ahora aceptamos videos de YouTube o de Vimeo.';

    /**
     * Por qué un video no se ve, en castellano. Las claves se guardan en
     * course_lessons.video_error; las que puede informar un reproductor
     * (el del editor o el del alumno) son MOTIVOS_DEL_REPRODUCTOR.
     */
    const MOTIVOS = [
        'no_encontrado'       => 'El video no existe o se borró.',
        'privado'             => 'El video es privado o no se puede insertar en otros sitios.',
        'restringido'         => 'El video está restringido: puede ser privado o estar limitado a otros dominios.',
        'embed_deshabilitado' => 'El video no permite que se lo inserte en otros sitios.',
        'dominio'             => 'El video no permite verse en cursos.rezon.ar.',
        'contrasena'          => 'El video tiene contraseña: así no se puede ver dentro del curso.',
        'reproductor'         => 'El reproductor no pudo cargar el video.',
        'sin_respuesta'       => 'No pudimos comprobar el video: el servicio no respondió.',
    ];

    const MOTIVOS_DEL_REPRODUCTOR = ['no_encontrado', 'privado', 'embed_deshabilitado', 'dominio', 'contrasena', 'reproductor'];

    /**
     * Un link pegado por el creador, normalizado.
     *
     * Acepta el link sin "https://" (como lo copian algunos) y con http://
     * (se guarda como https: el link sólo se usa para mostrarlo de vuelta).
     *
     * @return array{proveedor: string, id: string, hash: string|null, url: string}
     * @throws VideoInvalido
     */
    public static function analizar($texto)
    {
        $url = is_string($texto) ? trim($texto) : '';

        if ($url === '') {
            throw new VideoInvalido('Pegá el link del video.');
        }

        if (strlen($url) > self::LARGO_URL) {
            throw new VideoInvalido('El link es demasiado largo. Copiá el link de "Compartir" del video.');
        }

        if (preg_match('/[\s<>"\'\\\\]/', $url) === 1) {
            throw new VideoInvalido('El link tiene espacios o caracteres raros. Pegá sólo el link del video.');
        }

        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) !== 1) {
            $url = 'https://' . ltrim($url, '/');
        }

        $partes = parse_url($url);
        $esquema = isset($partes['scheme']) ? strtolower($partes['scheme']) : '';

        if ($partes === false || !isset($partes['host']) || ($esquema !== 'https' && $esquema !== 'http')) {
            throw new VideoInvalido('Eso no parece un link. Copiá el link de "Compartir" del video.');
        }

        if (isset($partes['user']) || isset($partes['pass']) || (isset($partes['port']) && (int) $partes['port'] !== 443)) {
            throw new VideoInvalido(self::ERROR_SERVICIO);
        }

        if ($esquema === 'http') {
            $url = 'https://' . substr($url, strlen('http://'));
        }

        $host = rtrim(strtolower($partes['host']), '.');
        $host = strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
        $proveedor = null;

        foreach (array_keys(self::PROVEEDORES) as $nombre) {
            if (self::proveedor($nombre)->reconoceHost($host)) {
                $proveedor = self::proveedor($nombre);
                break;
            }
        }

        if ($proveedor === null) {
            throw new VideoInvalido(self::ERROR_SERVICIO);
        }

        $path = isset($partes['path']) ? preg_replace('#/+#', '/', $partes['path']) : '';
        $query = [];

        if (isset($partes['query'])) {
            parse_str($partes['query'], $query);
        }

        $video = $proveedor->normalizar($host, rtrim((string) $path, '/'), $query);

        return [
            'proveedor' => $proveedor->nombre(),
            'id'        => $video['id'],
            'hash'      => $video['hash'],
            'url'       => $url,
        ];
    }

    /** El servicio por su nombre, o null si no es uno aceptado. */
    public static function proveedor($nombre)
    {
        if (!is_string($nombre) || !isset(self::PROVEEDORES[$nombre])) {
            return null;
        }

        $clase = self::PROVEEDORES[$nombre];

        return new $clase();
    }

    /**
     * Pregunta al oEmbed del servicio si el video existe y se puede insertar.
     *
     * Nunca lanza: si el servicio no contesta (o tarda más de TIMEOUT), el
     * resultado es "sin verificar" y quien llama sigue (guardar la lección no
     * depende de esto).
     *
     * @return array{
     *   estado: string,          ok | no_disponible | sin_verificar
     *   error: string|null,      clave de MOTIVOS
     *   titulo: string|null,
     *   duracion_seg: int|null,
     *   miniatura: string|null,
     *   status: int              lo que contestó el servicio (0 = nada)
     * }
     */
    public static function verificar($proveedor, $id, $hash = null, ?HttpClient $http = null)
    {
        $servicio = self::proveedor($proveedor);
        $resultado = ['estado' => 'sin_verificar', 'error' => 'sin_respuesta', 'titulo' => null,
            'duracion_seg' => null, 'miniatura' => null, 'status' => 0];

        if ($servicio === null || !$servicio->idValido($id, $hash)) {
            return ['error' => 'no_encontrado', 'estado' => 'no_disponible'] + $resultado;
        }

        $http = $http === null ? new HttpClient(self::TIMEOUT, self::TIMEOUT_CONEXION) : $http;

        try {
            $respuesta = $http->get($servicio->urlOEmbed($id, $hash),
                array_merge(['Accept: application/json'], $servicio->cabecerasOEmbed()));
        } catch (Throwable $e) {
            return $resultado;
        }

        $status = isset($respuesta['status']) ? (int) $respuesta['status'] : 0;
        $resultado['status'] = $status;

        if ($status === 200) {
            $datos = json_decode(isset($respuesta['body']) ? (string) $respuesta['body'] : '', true);

            if (!is_array($datos)) {
                return $resultado;
            }

            return [
                'estado'       => 'ok',
                'error'        => null,
                'titulo'       => self::titulo(isset($datos['title']) ? $datos['title'] : null),
                'duracion_seg' => isset($datos['duration']) && is_numeric($datos['duration']) && (int) $datos['duration'] > 0
                    ? min((int) $datos['duration'], 86400) : null,
                'miniatura'    => self::miniatura(isset($datos['thumbnail_url']) ? $datos['thumbnail_url'] : null),
                'status'       => $status,
            ];
        }

        $interpretado = $servicio->interpretarError($status);

        return [
            'estado' => $interpretado['rota'] ? 'no_disponible' : 'sin_verificar',
            'error'  => $interpretado['error'],
        ] + $resultado;
    }

    /** El mensaje para mostrar de una clave de MOTIVOS, o null. */
    public static function mensaje($motivo)
    {
        return is_string($motivo) && isset(self::MOTIVOS[$motivo]) ? self::MOTIVOS[$motivo] : null;
    }

    private static function titulo($valor)
    {
        if (!is_string($valor)) {
            return null;
        }

        $titulo = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', ' ', $valor));

        if ($titulo === '') {
            return null;
        }

        return function_exists('mb_substr') ? mb_substr($titulo, 0, self::LARGO_TITULO, 'UTF-8') : substr($titulo, 0, self::LARGO_TITULO);
    }

    private static function miniatura($valor)
    {
        if (!is_string($valor) || strlen($valor) > self::LARGO_URL || preg_match('#^https://[^\s<>"\']+$#', $valor) !== 1) {
            return null;
        }

        $host = strtolower((string) parse_url($valor, PHP_URL_HOST));

        return in_array($host, self::HOSTS_DE_MINIATURAS, true) ? $valor : null;
    }
}
