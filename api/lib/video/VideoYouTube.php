<?php

/**
 * YouTube: watch?v=, youtu.be/, /embed/, /shorts/, /live/, /v/ y el dominio
 * youtube-nocookie.com. El id son siempre 11 caracteres [A-Za-z0-9_-].
 *
 * oEmbed: https://www.youtube.com/oembed (ejemplo de oembed.com). Para un
 * video privado o que no se deja insertar en otros sitios contesta 401, y
 * para uno que no existe 404 (o 400 si el id está mal formado): en los dos
 * casos tampoco se va a poder ver embebido en cursos.rezon.ar.
 */
class VideoYouTube implements ProveedorDeVideo
{
    const ID = '/^[A-Za-z0-9_-]{11}$/';

    const HOSTS = ['youtube.com', 'm.youtube.com', 'music.youtube.com', 'youtu.be', 'youtube-nocookie.com'];

    /** Caminos de youtube.com que llevan el id en el segundo tramo. */
    const CON_ID = ['embed', 'shorts', 'live', 'v', 'e'];

    /** Caminos que son de un canal o una persona, no de un video. */
    const DE_CANAL = ['channel', 'c', 'user'];

    public function nombre()
    {
        return 'youtube';
    }

    public function reconoceHost($host)
    {
        return in_array($host, self::HOSTS, true);
    }

    public function normalizar($host, $path, array $query)
    {
        $tramos = $path === '' ? [] : explode('/', trim($path, '/'));

        if ($host === 'youtu.be') {
            return $this->conId(isset($tramos[0]) ? $tramos[0] : '');
        }

        $primero = isset($tramos[0]) ? $tramos[0] : '';

        if ($primero === 'watch') {
            $v = isset($query['v']) && is_string($query['v']) ? $query['v'] : '';

            if ($v === '' && isset($query['list'])) {
                throw new VideoInvalido(Videos::ERROR_LISTA);
            }

            return $this->conId($v);
        }

        if ($primero === 'playlist') {
            throw new VideoInvalido(Videos::ERROR_LISTA);
        }

        if (in_array($primero, self::CON_ID, true)) {
            $id = isset($tramos[1]) ? $tramos[1] : '';

            if ($id === 'videoseries') {
                throw new VideoInvalido(Videos::ERROR_LISTA);
            }

            return $this->conId($id);
        }

        if (in_array($primero, self::DE_CANAL, true) || ($primero !== '' && $primero[0] === '@')) {
            throw new VideoInvalido(Videos::ERROR_CANAL);
        }

        throw new VideoInvalido('No reconocemos ese link de YouTube. Abrí el video y copiá el link de "Compartir".');
    }

    public function idValido($id, $hash = null)
    {
        return is_string($id) && preg_match(self::ID, $id) === 1 && ($hash === null || $hash === '');
    }

    public function urlCanonica($id, $hash = null)
    {
        return 'https://www.youtube.com/watch?v=' . $id;
    }

    public function urlOEmbed($id, $hash = null)
    {
        return 'https://www.youtube.com/oembed?format=json&url=' . rawurlencode($this->urlCanonica($id));
    }

    public function cabecerasOEmbed()
    {
        return [];
    }

    public function interpretarError($status)
    {
        if ($status === 401 || $status === 403) {
            return ['rota' => true, 'error' => 'privado'];
        }

        if ($status === 400 || $status === 404) {
            return ['rota' => true, 'error' => 'no_encontrado'];
        }

        return ['rota' => false, 'error' => 'sin_respuesta'];
    }

    private function conId($id)
    {
        if (preg_match(self::ID, (string) $id) !== 1) {
            throw new VideoInvalido('Ese link de YouTube no tiene un video válido. Copiá el link de "Compartir" del video.');
        }

        return ['id' => $id, 'hash' => null];
    }
}
