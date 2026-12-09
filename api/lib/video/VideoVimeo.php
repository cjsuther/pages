<?php

/**
 * Vimeo: vimeo.com/<id>, vimeo.com/<id>/<hash> (los no listados), el
 * reproductor player.vimeo.com/video/<id>?h=<hash>, y los caminos de canales,
 * grupos, showcases y la biblioteca (vimeo.com/manage/videos/<id>).
 *
 * El hash hace falta para insertar un video no listado: sin él, el
 * reproductor dice que es privado.
 *
 * oEmbed: https://vimeo.com/api/oembed.json. Un video restringido a ciertos
 * dominios contesta 403 si el pedido no dice venir de uno de ellos, por eso
 * va el Referer de cursos.rezon.ar; aun así, qué contesta en cada caso no
 * está confirmado (docs/ANALISIS-CURSOS.md §6.2), así que un 401/403 no
 * marca la lección como rota: lo confirma el reproductor.
 */
class VideoVimeo implements ProveedorDeVideo
{
    const ID = '/^[0-9]{1,15}$/';

    const HASH = '/^[A-Za-z0-9]{1,64}$/';

    const HOSTS = ['vimeo.com', 'player.vimeo.com'];

    /** Caminos que son una colección de videos si no siguen con /video/<id>. */
    const LISTAS = ['showcase', 'album'];

    public function nombre()
    {
        return 'vimeo';
    }

    public function reconoceHost($host)
    {
        return in_array($host, self::HOSTS, true);
    }

    public function normalizar($host, $path, array $query)
    {
        $tramos = $path === '' ? [] : explode('/', trim($path, '/'));
        $h = isset($query['h']) && is_string($query['h']) ? $query['h'] : null;

        if ($host === 'player.vimeo.com') {
            if ((isset($tramos[0]) ? $tramos[0] : '') !== 'video') {
                throw new VideoInvalido(self::errorGenerico());
            }

            return $this->conId(isset($tramos[1]) ? $tramos[1] : '', $h);
        }

        $primero = isset($tramos[0]) ? $tramos[0] : '';

        // vimeo.com/123456789 y vimeo.com/123456789/abcdef1234
        if (preg_match(self::ID, $primero) === 1) {
            return $this->conId($primero, isset($tramos[1]) ? $tramos[1] : $h);
        }

        // vimeo.com/channels/<canal>/<id>
        if ($primero === 'channels' && isset($tramos[2])) {
            return $this->conId($tramos[2], isset($tramos[3]) ? $tramos[3] : $h);
        }

        // vimeo.com/groups/<grupo>/videos/<id>
        if ($primero === 'groups' && isset($tramos[2]) && $tramos[2] === 'videos' && isset($tramos[3])) {
            return $this->conId($tramos[3], $h);
        }

        // vimeo.com/showcase/<n>/video/<id> y vimeo.com/album/<n>/video/<id>
        if (in_array($primero, self::LISTAS, true)) {
            if (isset($tramos[2]) && $tramos[2] === 'video' && isset($tramos[3])) {
                return $this->conId($tramos[3], $h);
            }

            throw new VideoInvalido(Videos::ERROR_LISTA);
        }

        // vimeo.com/manage/videos/<id> (lo que se copia de la biblioteca)
        if ($primero === 'manage' && isset($tramos[1]) && $tramos[1] === 'videos' && isset($tramos[2])) {
            return $this->conId($tramos[2], isset($tramos[3]) ? $tramos[3] : $h);
        }

        if ($primero === 'channels' || $primero === 'groups' || ($primero !== '' && count($tramos) === 1)) {
            throw new VideoInvalido(Videos::ERROR_CANAL);
        }

        throw new VideoInvalido(self::errorGenerico());
    }

    public function idValido($id, $hash = null)
    {
        return is_string($id) && preg_match(self::ID, $id) === 1
            && ($hash === null || $hash === '' || (is_string($hash) && preg_match(self::HASH, $hash) === 1));
    }

    public function urlCanonica($id, $hash = null)
    {
        return 'https://vimeo.com/' . $id . ($hash === null || $hash === '' ? '' : '/' . $hash);
    }

    public function urlOEmbed($id, $hash = null)
    {
        return 'https://vimeo.com/api/oembed.json?url=' . rawurlencode($this->urlCanonica($id, $hash));
    }

    public function cabecerasOEmbed()
    {
        return ['Referer: ' . rtrim(OAuth::RECURSO_CURSOS, '/') . '/'];
    }

    public function interpretarError($status)
    {
        if ($status === 404) {
            return ['rota' => true, 'error' => 'no_encontrado'];
        }

        if ($status === 401 || $status === 403) {
            return ['rota' => false, 'error' => 'restringido'];
        }

        return ['rota' => false, 'error' => 'sin_respuesta'];
    }

    private function conId($id, $hash)
    {
        if (preg_match(self::ID, (string) $id) !== 1) {
            throw new VideoInvalido(self::errorGenerico());
        }

        if ($hash !== null && $hash !== '' && preg_match(self::HASH, (string) $hash) !== 1) {
            throw new VideoInvalido('El link de Vimeo está incompleto o tiene algo de más. Copialo de nuevo desde "Compartir".');
        }

        return ['id' => $id, 'hash' => $hash === null || $hash === '' ? null : $hash];
    }

    private static function errorGenerico()
    {
        return 'No reconocemos ese link de Vimeo. Abrí el video y copiá el link de "Compartir".';
    }
}
