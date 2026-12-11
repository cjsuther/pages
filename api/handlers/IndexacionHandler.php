<?php

/**
 * Lo que hace que las páginas y los eventos se puedan leer sin ejecutar
 * JavaScript: buscadores, GPTBot, ClaudeBot, Gemini, Perplexity
 * (docs/INDEXACION.md).
 *
 *   - ficha:   título, meta, JSON-LD y contenido de una página o un evento,
 *              para que index.php los ponga en el HTML inicial
 *   - sitemap: /sitemap.xml y /sitemap-<tipo>[-<n>].xml (por .htaccess)
 *   - llms:    /llms.txt y /llms-full.txt (por .htaccess)
 *
 * Todo sale de FichaPublica, que es la que decide qué es público.
 */
class IndexacionHandler
{
    /** Lo pueden guardar los proxies y los bots: cambia poco y es público. */
    const CACHE = 'public, max-age=3600';

    // ----------------------------------------------------------------- ficha

    /** ?evento=<id> | ?slug=<slug> | ?dominio=<host> */
    public static function ficha($db, Request $req)
    {
        if ($req->method !== 'GET') {
            return Response::methodNotAllowed();
        }

        $base = self::base();
        $evento = (string) $req->param('evento', '');

        if ($evento !== '') {
            if (!ctype_digit($evento)) {
                return Response::error(400, 'evento tiene que ser un número');
            }

            $datos = FichaPublica::evento($db, (int) $evento);

            return $datos === null
                ? Response::notFound('Evento no encontrado')
                : Response::ok(['ficha' => FichaHtml::evento($datos, $base)]);
        }

        $slug = trim((string) $req->param('slug', ''));
        $dominio = Dominio::normalizar($req->param('dominio'));

        if ($slug === '' && $dominio === null) {
            return Response::error(400, 'Falta evento, slug o dominio');
        }

        $datos = FichaPublica::pagina($db, $slug, $dominio);

        return $datos === null
            ? Response::notFound('Página no encontrada')
            : Response::ok(['ficha' => FichaHtml::pagina($datos, $base)]);
    }

    // --------------------------------------------------------------- sitemap

    /** Sin tipo, el índice; con tipo (y parte), ese archivo. */
    public static function sitemap($db, Request $req)
    {
        if ($req->method !== 'GET' && $req->method !== 'HEAD') {
            return Response::methodNotAllowed();
        }

        $base = self::base();
        $tipo = (string) $req->param('tipo', '');
        $parte = max(1, (int) $req->param('parte', 1));

        if ($tipo === '') {
            return self::xml(MapaDelSitio::indice($base, [
                'paginas' => FichaPublica::cantidadDePaginas($db),
                'eventos' => FichaPublica::cantidadDeEventosProximos($db),
                'productos' => FichaPublica::cantidadDeProductos($db),
            ]));
        }

        if (!in_array($tipo, MapaDelSitio::TIPOS, true)) {
            return Response::raw(404, 'No existe ese sitemap', ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        $desde = ($parte - 1) * MapaDelSitio::POR_ARCHIVO;

        if ($tipo === 'paginas') {
            $urls = MapaDelSitio::urlsDePaginas($base, FichaPublica::paginas($db, MapaDelSitio::POR_ARCHIVO, $desde));
            if ($parte === 1) {
                $urls = array_merge(MapaDelSitio::urlsDePantallas($base), $urls);
            }
        } elseif ($tipo === 'eventos') {
            $urls = MapaDelSitio::urlsDeEventos($base, FichaPublica::eventosProximos($db, MapaDelSitio::POR_ARCHIVO, $desde));
        } else {
            $urls = MapaDelSitio::urlsDeProductos($base, FichaPublica::productos($db, MapaDelSitio::POR_ARCHIVO, $desde));
        }

        // Una parte que ya no existe (el índice cambió) es un 404, no un sitemap vacío.
        if (!$urls && $parte > 1) {
            return Response::raw(404, 'No existe esa parte del sitemap', ['Content-Type' => 'text/plain; charset=UTF-8']);
        }

        return self::xml(MapaDelSitio::urlset($urls));
    }

    // ------------------------------------------------------------------ llms

    /** ?completo=1 es llms-full.txt. */
    public static function llms($db, Request $req)
    {
        if ($req->method !== 'GET' && $req->method !== 'HEAD') {
            return Response::methodNotAllowed();
        }

        $base = self::base();
        $paginas = FichaPublica::paginas($db);
        $eventos = FichaPublica::eventosProximos($db);

        $texto = $req->param('completo')
            ? MapaDelSitio::llmsCompleto($base, $paginas, $eventos, FichaPublica::redesDeTodas($db))
            : MapaDelSitio::llms($base, $paginas, $eventos);

        return Response::raw(200, $texto, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => self::CACHE,
        ]);
    }

    // ------------------------------------------------------------------------

    private static function xml($contenido)
    {
        return Response::raw(200, $contenido, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => self::CACHE,
        ]);
    }

    /** La dirección canónica del sitio: la de FRONTEND_URL, sin importar por qué dominio entraron. */
    private static function base()
    {
        return rtrim(defined('FRONTEND_URL') ? FRONTEND_URL : 'https://rezon.ar', '/');
    }
}
