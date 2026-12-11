<?php

/**
 * sitemap.xml y llms.txt de rezon.ar (docs/INDEXACION.md).
 *
 * Sólo arma el texto a partir de lo que trajo FichaPublica: no consulta nada,
 * así que se prueba sin base.
 */
class MapaDelSitio
{
    /** URLs por archivo. El protocolo admite 50.000; con menos, cada archivo pesa poco. */
    const POR_ARCHIVO = 10000;

    /** Los tipos de sitemap, en el orden del índice. */
    const TIPOS = ['paginas', 'eventos', 'productos'];

    /** Las pantallas públicas del sitio que no son de una página. */
    const PANTALLAS = ['/', '/artistas', '/asistentes', '/precios'];

    /** Eventos que lista llms.txt (llms-full.txt los lista todos). */
    const EVENTOS_EN_LLMS = 300;

    // --------------------------------------------------------------- sitemap

    /**
     * El índice: un archivo por tipo y por cada tanda de POR_ARCHIVO.
     *
     * @param array $cantidades tipo => cuántas URLs tiene
     */
    public static function indice($base, array $cantidades)
    {
        $base = rtrim($base, '/');
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach (self::TIPOS as $tipo) {
            $cantidad = isset($cantidades[$tipo]) ? (int) $cantidades[$tipo] : 0;

            // Las páginas siempre: llevan también las pantallas del sitio.
            if ($cantidad === 0 && $tipo !== 'paginas') {
                continue;
            }

            $partes = max(1, (int) ceil($cantidad / self::POR_ARCHIVO));

            for ($parte = 1; $parte <= $partes; $parte++) {
                $xml .= '  <sitemap><loc>' . self::x($base . '/' . self::archivo($tipo, $parte)) . '</loc></sitemap>' . "\n";
            }
        }

        return $xml . '</sitemapindex>' . "\n";
    }

    /** sitemap-eventos.xml, sitemap-eventos-2.xml… */
    public static function archivo($tipo, $parte = 1)
    {
        return 'sitemap-' . $tipo . ($parte > 1 ? '-' . (int) $parte : '') . '.xml';
    }

    /**
     * Un sitemap de URLs.
     *
     * @param array $urls cada una ['loc' => string, 'lastmod' => ?string]
     */
    public static function urlset(array $urls)
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($urls as $url) {
            $xml .= '  <url><loc>' . self::x($url['loc']) . '</loc>';
            $dia = self::dia(isset($url['lastmod']) ? $url['lastmod'] : null);
            if ($dia !== null) {
                $xml .= '<lastmod>' . $dia . '</lastmod>';
            }
            $xml .= '</url>' . "\n";
        }

        return $xml . '</urlset>' . "\n";
    }

    public static function urlsDePantallas($base)
    {
        $urls = [];

        foreach (self::PANTALLAS as $pantalla) {
            $urls[] = ['loc' => rtrim($base, '/') . $pantalla, 'lastmod' => null];
        }

        return $urls;
    }

    public static function urlsDePaginas($base, array $paginas)
    {
        return array_map(function ($p) use ($base) {
            return ['loc' => FichaHtml::urlDePagina($base, $p['url_slug']), 'lastmod' => $p['ultimo_cambio']];
        }, $paginas);
    }

    public static function urlsDeEventos($base, array $eventos)
    {
        return array_map(function ($e) use ($base) {
            return ['loc' => FichaHtml::urlDeEvento($base, $e['id']), 'lastmod' => $e['updated_at']];
        }, $eventos);
    }

    public static function urlsDeProductos($base, array $productos)
    {
        return array_map(function ($p) use ($base) {
            return ['loc' => rtrim($base, '/') . '/producto/' . (int) $p['id'], 'lastmod' => $p['updated_at']];
        }, $productos);
    }

    // ------------------------------------------------------------------ llms

    /**
     * llms.txt (https://llmstxt.org): qué es Rezonar y dónde está lo público.
     */
    public static function llms($base, array $paginas, array $eventos)
    {
        $base = rtrim($base, '/');
        $t = self::encabezado($base);

        $t .= "## Próximos eventos\n\n";
        if (!$eventos) {
            $t .= "Por ahora no hay eventos próximos publicados.\n";
        }
        foreach (array_slice($eventos, 0, self::EVENTOS_EN_LLMS) as $e) {
            $t .= '- ' . self::lineaDeEvento($base, $e) . "\n";
        }
        if (count($eventos) > self::EVENTOS_EN_LLMS) {
            $t .= '- [Todos los próximos eventos](' . $base . '/llms-full.txt)' . "\n";
        }

        $t .= "\n## Páginas\n\n";
        foreach ($paginas as $p) {
            $descripcion = FichaHtml::recortar($p['description'], 160);
            $t .= '- [' . self::md(FichaHtml::linea($p['title'])) . '](' . FichaHtml::urlDePagina($base, $p['url_slug']) . ')'
                . ($descripcion !== '' ? ': ' . self::md($descripcion) : '') . "\n";
        }

        $t .= "\n## Optional\n\n"
            . '- [Versión completa, con la descripción de cada página y evento](' . $base . "/llms-full.txt)\n"
            . '- [Sitemap](' . $base . "/sitemap.xml)\n";

        return $t;
    }

    /**
     * llms-full.txt: cada página con su descripción, sus redes y sus próximos
     * eventos, y cada evento con su descripción.
     *
     * @param array $redes page_id => [['red' => , 'url' => ], …]
     */
    public static function llmsCompleto($base, array $paginas, array $eventos, array $redes)
    {
        $base = rtrim($base, '/');
        $t = self::encabezado($base);

        $porPagina = [];
        foreach ($eventos as $e) {
            $porPagina[(int) $e['pagina_id']][] = $e;
        }

        $t .= "## Páginas\n";
        foreach ($paginas as $p) {
            $url = FichaHtml::urlDePagina($base, $p['url_slug']);
            $t .= "\n### " . self::md(FichaHtml::linea($p['title'])) . "\n\n" . 'URL: ' . $url . "\n";

            if (FichaHtml::linea($p['description']) !== '') {
                $t .= "\n" . self::md(FichaHtml::recortar($p['description'], 1500)) . "\n";
            }

            $perfiles = [];
            foreach (isset($redes[(int) $p['id']]) ? $redes[(int) $p['id']] : [] as $red) {
                if (!in_array($red['red'], FichaHtml::REDES_DE_CONTACTO, true) && FichaHtml::esWeb($red['url'])) {
                    $perfiles[] = FichaHtml::nombreDeRed($red['red']) . ': ' . trim($red['url']);
                }
            }
            if ($perfiles) {
                $t .= "\nRedes: " . implode(' · ', $perfiles) . "\n";
            }

            $propios = isset($porPagina[(int) $p['id']]) ? $porPagina[(int) $p['id']] : [];
            if ($propios) {
                $t .= "\nPróximos eventos:\n";
                foreach ($propios as $e) {
                    $t .= '- ' . self::lineaDeEvento($base, $e, false) . "\n";
                }
            }
        }

        $t .= "\n## Próximos eventos\n";
        foreach ($eventos as $e) {
            $t .= "\n### " . self::md(FichaHtml::linea($e['text'])) . "\n\n"
                . self::datosDeEvento($base, $e);
            if (FichaHtml::linea($e['description']) !== '') {
                $t .= "\n" . self::md(FichaHtml::recortar($e['description'], 1500)) . "\n";
            }
        }

        return $t;
    }

    private static function encabezado($base)
    {
        return "# Rezonar\n\n"
            . "> Rezonar (" . preg_replace('#^https?://#', '', $base) . ") es una plataforma argentina donde artistas, salas, "
            . "productoras y organizadores publican su página —links, redes y agenda— y venden entradas para sus eventos.\n\n"
            . "Cada página está en " . $base . "/<nombre> y cada evento en " . $base . "/evento/<id>. "
            . "El HTML de esas direcciones trae el contenido en texto y datos estructurados schema.org (Event, Organization) en JSON-LD. "
            . "Fechas y horas en hora de Argentina (UTC-3); precios en pesos argentinos salvo que se indique otra moneda.\n\n";
    }

    private static function lineaDeEvento($base, array $e, $conPagina = true)
    {
        $partes = array_filter([
            FichaHtml::fechaLegible($e['event_date'], $e['event_time']),
            FichaHtml::linea($e['event_address']),
            $conPagina ? 'organiza ' . FichaHtml::linea($e['pagina_titulo']) : '',
            (string) FichaHtml::precio(isset($e['precio_referencia']) ? $e['precio_referencia'] : null),
        ]);

        return '[' . self::md(FichaHtml::linea($e['text'])) . '](' . FichaHtml::urlDeEvento($base, $e['id']) . ')'
            . ($partes ? ': ' . self::md(implode(' · ', $partes)) : '');
    }

    private static function datosDeEvento($base, array $e)
    {
        $t = 'URL: ' . FichaHtml::urlDeEvento($base, $e['id']) . "\n";
        $cuando = FichaHtml::fechaLegible($e['event_date'], $e['event_time']);
        if ($cuando !== '') {
            $t .= 'Cuándo: ' . $cuando . ' (' . FichaHtml::inicio($e['event_date'], $e['event_time']) . ")\n";
        }
        if (FichaHtml::linea($e['event_address']) !== '') {
            $t .= 'Dónde: ' . self::md(FichaHtml::linea($e['event_address'])) . "\n";
        }
        $t .= 'Organiza: ' . self::md(FichaHtml::linea($e['pagina_titulo'])) . ' (' . FichaHtml::urlDePagina($base, $e['pagina_slug']) . ")\n";
        $precio = FichaHtml::precio(isset($e['precio_referencia']) ? $e['precio_referencia'] : null);
        if ($precio !== null) {
            $t .= 'Entradas: ' . $precio . "\n";
        }

        return $t;
    }

    /** Texto de una línea que no rompa el Markdown de la lista. */
    private static function md($texto)
    {
        return str_replace(['[', ']', "\n", "\r"], ['(', ')', ' ', ' '], (string) $texto);
    }

    private static function x($texto)
    {
        return htmlspecialchars((string) $texto, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function dia($fecha)
    {
        return is_string($fecha) && preg_match('/^(\d{4}-\d{2}-\d{2})/', $fecha, $m) && $m[1] !== '0000-00-00' ? $m[1] : null;
    }
}
