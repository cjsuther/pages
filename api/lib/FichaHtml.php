<?php

/**
 * Lo que index.php pone en el HTML inicial de una página o de un evento:
 * título, descripción, canonical, imagen, JSON-LD de schema.org y el
 * contenido principal en texto (docs/INDEXACION.md).
 *
 * GPTBot, ClaudeBot, PerplexityBot y compañía no ejecutan JavaScript: sin
 * esto veían en cualquier dirección el título genérico del sitio y un
 * <div id="root"> vacío. El HTML es el mismo para todos —personas y bots, sin
 * mirar el User-Agent— y el SPA lo reemplaza al montarse.
 *
 * Recibe lo que armó FichaPublica (que ya filtró lo privado) y no consulta
 * nada: todo lo de acá se prueba sin base.
 */
class FichaHtml
{
    const SITIO = 'Rezonar';
    const LARGO_DESCRIPCION = 300;
    const ZONA = Fechas::ZONA;

    /** Redes que no se publican como perfiles: son datos de contacto de una persona. */
    const REDES_DE_CONTACTO = ['email', 'whatsapp'];

    private static $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio',
        'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];
    private static $dias = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    // ---------------------------------------------------------------- página

    /**
     * @param array  $p    FichaPublica::pagina()
     * @param string $base https://rezon.ar
     * @return array{titulo: string, descripcion: string, canonical: string, imagen: ?string, tipo_og: string, jsonld: array, cuerpo: string, slug: string}
     */
    public static function pagina(array $p, $base)
    {
        $base = rtrim($base, '/');
        $canonical = self::urlDePagina($base, $p['url_slug']);
        $titulo = self::linea($p['title']);
        $imagen = self::absoluta($base, $p['profile_image'] ?: $p['background_image']);
        $eventos = isset($p['eventos']) ? $p['eventos'] : [];

        $descripcion = self::recortar($p['description']);
        if ($descripcion === '') {
            $descripcion = $eventos
                ? 'Próximos eventos, links y redes de ' . $titulo . ' en Rezonar.'
                : 'Links y redes de ' . $titulo . ' en Rezonar.';
        }

        $organizacion = [
            '@type' => 'Organization',
            '@id' => $canonical . '#organizacion',
            'name' => $titulo,
            'url' => $canonical,
        ];
        if (self::linea($p['description']) !== '') {
            $organizacion['description'] = self::recortar($p['description'], 1000);
        }
        if ($imagen) {
            $organizacion['logo'] = $imagen;
            $organizacion['image'] = $imagen;
        }
        $mismos = self::perfiles(isset($p['redes']) ? $p['redes'] : []);
        if (!empty($p['dominio'])) {
            array_unshift($mismos, 'https://' . $p['dominio'] . '/');
        }
        if ($mismos) {
            $organizacion['sameAs'] = array_values(array_unique($mismos));
        }

        $grafo = [
            [
                '@type' => 'ProfilePage',
                '@id' => $canonical,
                'url' => $canonical,
                'name' => $titulo . ' | ' . self::SITIO,
                'inLanguage' => 'es-AR',
                'isPartOf' => ['@type' => 'WebSite', 'name' => self::SITIO, 'url' => $base . '/'],
                'mainEntity' => ['@id' => $organizacion['@id']],
            ],
            $organizacion,
        ];

        foreach ($eventos as $evento) {
            $grafo[] = self::eventoLd($evento, $base);
        }

        return [
            'titulo' => $titulo . ' | ' . self::SITIO,
            'descripcion' => $descripcion,
            'canonical' => $canonical,
            'imagen' => $imagen,
            'tipo_og' => 'profile',
            'jsonld' => ['@context' => 'https://schema.org', '@graph' => $grafo],
            'cuerpo' => self::cuerpoDePagina($p, $base, $titulo),
            'slug' => $p['url_slug'],
        ];
    }

    private static function cuerpoDePagina(array $p, $base, $titulo)
    {
        $h = '<main class="max-w-2xl mx-auto p-6">';
        $h .= '<h1 class="text-3xl font-bold">' . self::e($titulo) . '</h1>';

        if (self::linea($p['description']) !== '') {
            $h .= self::parrafos($p['description']);
        }

        $redes = [];
        foreach (isset($p['redes']) ? $p['redes'] : [] as $red) {
            if (!in_array($red['red'], self::REDES_DE_CONTACTO, true) && self::esWeb($red['url'])) {
                $redes[] = '<li><a href="' . self::e($red['url']) . '" rel="me noopener">' . self::e(self::nombreDeRed($red['red'])) . '</a></li>';
            }
        }
        if ($redes) {
            $h .= '<nav aria-label="Redes"><ul>' . implode('', $redes) . '</ul></nav>';
        }

        $eventos = isset($p['eventos']) ? $p['eventos'] : [];
        if ($eventos) {
            $h .= '<section><h2 class="text-xl font-bold">Próximos eventos</h2><ul>';
            foreach ($eventos as $evento) {
                $h .= '<li>' . self::resumenDeEvento($evento, $base, $p['url_slug']) . '</li>';
            }
            $h .= '</ul></section>';
        }

        $links = [];
        foreach (isset($p['links']) ? $p['links'] : [] as $link) {
            // Sólo direcciones web: mailto: y tel: son datos de contacto, y
            // javascript: no puede llegar a un href.
            if (self::esWeb($link['url']) && self::linea($link['text']) !== '') {
                $links[] = '<li><a href="' . self::e($link['url']) . '" rel="noopener ugc">' . self::e(self::linea($link['text'])) . '</a></li>';
            }
        }
        if ($links) {
            $h .= '<section><h2 class="text-xl font-bold">Links</h2><ul>' . implode('', $links) . '</ul></section>';
        }

        $productos = isset($p['productos']) ? $p['productos'] : [];
        if ($productos) {
            $h .= '<section><h2 class="text-xl font-bold">Productos</h2><ul>';
            foreach ($productos as $producto) {
                $h .= '<li><a href="' . self::e($base . '/producto/' . (int) $producto['id']) . '">' . self::e(self::linea($producto['text'])) . '</a>'
                    . ' · ' . self::e(self::precio($producto['precio'], false)) . '</li>';
            }
            $h .= '</ul></section>';
        }

        $h .= '<footer><p>Página en <a href="' . self::e($base . '/') . '">' . self::SITIO . '</a>.</p></footer>';

        return $h . '</main>';
    }

    /** Una línea de la lista de eventos: nombre con link, cuándo, dónde, precio. */
    private static function resumenDeEvento(array $evento, $base, $slugDeLaPagina = null)
    {
        $partes = [];
        $cuando = self::fechaLegible($evento['event_date'], $evento['event_time']);
        if ($cuando !== '') {
            $partes[] = '<time datetime="' . self::e(self::inicio($evento['event_date'], $evento['event_time'])) . '">' . self::e($cuando) . '</time>';
        }
        if (self::linea($evento['event_address']) !== '') {
            $partes[] = self::e(self::linea($evento['event_address']));
        }
        $precio = self::precio(isset($evento['precio_referencia']) ? $evento['precio_referencia'] : null);
        if ($precio !== null) {
            $partes[] = self::e($precio);
        }
        if (!empty($evento['pagina_slug']) && $evento['pagina_slug'] !== $slugDeLaPagina) {
            $partes[] = 'organiza <a href="' . self::e(self::urlDePagina($base, $evento['pagina_slug'])) . '">' . self::e(self::linea($evento['pagina_titulo'])) . '</a>';
        }

        return '<a href="' . self::e(self::urlDeEvento($base, $evento['id'])) . '">' . self::e(self::linea($evento['text'])) . '</a>'
            . ($partes ? ' — ' . implode(' · ', $partes) : '');
    }

    // ---------------------------------------------------------------- evento

    /**
     * @param array  $e    FichaPublica::evento()
     * @param string $base https://rezon.ar
     */
    public static function evento(array $e, $base)
    {
        $base = rtrim($base, '/');
        $canonical = self::urlDeEvento($base, $e['id']);
        $nombre = self::linea($e['text']);
        $pagina = self::linea($e['pagina_titulo']);
        $imagen = self::absoluta($base, $e['image_url'] ?: (isset($e['pagina_imagen']) ? $e['pagina_imagen'] : null));

        $descripcion = self::recortar($e['description']);
        if ($descripcion === '') {
            $descripcion = implode(' · ', array_filter([
                self::fechaLegible($e['event_date'], $e['event_time']),
                self::linea($e['event_address']),
                $pagina !== '' ? 'Organiza ' . $pagina : '',
            ]));
        }
        if ($descripcion === '') {
            $descripcion = 'Mirá los detalles y reservá tu lugar.';
        }

        $ld = ['@context' => 'https://schema.org'] + self::eventoLd($e, $base);

        return [
            'titulo' => $nombre . ($pagina !== '' ? ' | ' . $pagina : ' | ' . self::SITIO),
            'descripcion' => $descripcion,
            'canonical' => $canonical,
            'imagen' => $imagen,
            'tipo_og' => 'website',
            'jsonld' => $ld,
            'cuerpo' => self::cuerpoDeEvento($e, $base, $nombre, $pagina),
            'slug' => $e['pagina_slug'],
        ];
    }

    private static function cuerpoDeEvento(array $e, $base, $nombre, $pagina)
    {
        $urlPagina = self::urlDePagina($base, $e['pagina_slug']);

        $h = '<main class="max-w-2xl mx-auto p-6"><article>';
        $h .= '<h1 class="text-3xl font-bold">' . self::e($nombre) . '</h1>';

        $organizan = ['<a href="' . self::e($urlPagina) . '">' . self::e($pagina) . '</a>'];
        foreach (isset($e['colaboradores']) ? $e['colaboradores'] : [] as $c) {
            $organizan[] = '<a href="' . self::e(self::urlDePagina($base, $c['pagina_slug'])) . '">' . self::e(self::linea($c['pagina_titulo'])) . '</a>';
        }
        $h .= '<p>Organiza ' . implode(', ', $organizan) . '</p>';

        $h .= '<dl>';
        $cuando = self::fechaLegible($e['event_date'], $e['event_time']);
        if ($cuando !== '') {
            $h .= '<dt>Cuándo</dt><dd><time datetime="' . self::e(self::inicio($e['event_date'], $e['event_time'])) . '">' . self::e($cuando) . '</time></dd>';
        }
        if (self::linea($e['event_address']) !== '') {
            $h .= '<dt>Dónde</dt><dd>' . self::e(self::linea($e['event_address']));
            $mapa = self::urlDelMapa($e);
            if ($mapa) {
                $h .= ' (<a href="' . self::e($mapa) . '" rel="noopener">ver en el mapa</a>)';
            }
            $h .= '</dd>';
        }
        $precio = self::precio($e['precio_referencia']);
        if ($precio !== null || !empty($e['vende_entradas'])) {
            $h .= '<dt>Entradas</dt><dd>' . self::e($precio !== null ? $precio : 'En venta en Rezonar')
                . (!empty($e['agotado']) ? ' · Agotadas' : '') . '</dd>';
        }
        $h .= '</dl>';

        if (self::linea($e['description']) !== '') {
            $h .= self::parrafos($e['description']);
        }

        if (empty($e['vende_entradas']) && self::esWeb($e['url'])) {
            $texto = self::linea(isset($e['url_text']) ? $e['url_text'] : '');
            $h .= '<p><a href="' . self::e($e['url']) . '" rel="noopener ugc">' . self::e($texto !== '' ? $texto : 'Más información') . '</a></p>';
        }

        $h .= '<p><a href="' . self::e($urlPagina) . '">Más fechas de ' . self::e($pagina) . '</a></p>';

        return $h . '</article></main>';
    }

    /** El Event de schema.org. Sirve para la ficha del evento y para la lista de la página. */
    private static function eventoLd(array $e, $base)
    {
        $url = self::urlDeEvento($base, $e['id']);

        $ld = [
            '@type' => 'Event',
            '@id' => $url,
            'name' => self::linea($e['text']),
            'url' => $url,
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode',
        ];

        if (!empty($e['event_date'])) {
            $ld['startDate'] = self::inicio($e['event_date'], $e['event_time']);
        }
        if (self::linea($e['description']) !== '') {
            $ld['description'] = self::recortar($e['description'], 1000);
        }
        $imagen = self::absoluta($base, isset($e['image_url']) ? $e['image_url'] : null);
        if ($imagen) {
            $ld['image'] = [$imagen];
        }

        $direccion = self::linea($e['event_address']);
        if ($direccion !== '') {
            // El primer tramo suele ser el nombre de la sala ("Niceto Club,
            // Niceto Vega 5510, CABA"); si no, es la calle y no molesta.
            $lugar = [
                '@type' => 'Place',
                'name' => trim(explode(',', $direccion)[0]),
                'address' => ['@type' => 'PostalAddress', 'streetAddress' => $direccion],
            ];
            if (is_numeric($e['event_latitude']) && is_numeric($e['event_longitude'])) {
                $lugar['geo'] = [
                    '@type' => 'GeoCoordinates',
                    'latitude' => (float) $e['event_latitude'],
                    'longitude' => (float) $e['event_longitude'],
                ];
            }
            $ld['location'] = $lugar;
        }

        $organizadores = [];
        if (!empty($e['pagina_slug'])) {
            $organizadores[] = self::organizacionLd($base, $e['pagina_slug'], $e['pagina_titulo']);
        }
        foreach (isset($e['colaboradores']) ? $e['colaboradores'] : [] as $c) {
            $organizadores[] = self::organizacionLd($base, $c['pagina_slug'], $c['pagina_titulo']);
        }
        if ($organizadores) {
            $ld['organizer'] = count($organizadores) === 1 ? $organizadores[0] : $organizadores;
        }

        $precio = isset($e['precio_referencia']) ? $e['precio_referencia'] : null;
        $vende = !empty($e['vende_entradas']);
        if ($vende || $precio !== null) {
            $oferta = [
                '@type' => 'Offer',
                // Si vende por acá, la compra es en la ficha; si no, en el
                // link que cargó quien organiza.
                'url' => $vende || !self::esWeb($e['url']) ? $url : $e['url'],
                'priceCurrency' => isset($e['moneda']) ? $e['moneda'] : 'ARS',
            ];
            if ($precio !== null) {
                $oferta['price'] = $precio;
            }
            if ($vende) {
                $oferta['availability'] = !empty($e['agotado']) ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock';
            }
            $ld['offers'] = $oferta;
        }

        return $ld;
    }

    private static function organizacionLd($base, $slug, $titulo)
    {
        $url = self::urlDePagina($base, $slug);

        return ['@type' => 'Organization', '@id' => $url . '#organizacion', 'name' => self::linea($titulo), 'url' => $url];
    }

    // ------------------------------------------------------------ utilidades

    /** El JSON-LD listo para ir dentro de <script>: con < y > escapados no puede cerrar el script. */
    public static function jsonLd(array $datos)
    {
        return json_encode($datos, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
    }

    public static function urlDePagina($base, $slug)
    {
        return rtrim($base, '/') . '/' . rawurlencode((string) $slug);
    }

    public static function urlDeEvento($base, $id)
    {
        return rtrim($base, '/') . '/evento/' . (int) $id;
    }

    /** Una línea, sin saltos ni espacios de más. */
    public static function linea($texto)
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $texto));
    }

    /** Una línea de hasta $largo caracteres, cortada en un espacio y con "…". */
    public static function recortar($texto, $largo = self::LARGO_DESCRIPCION)
    {
        $texto = self::linea($texto);

        if (mb_strlen($texto, 'UTF-8') <= $largo) {
            return $texto;
        }

        $corte = mb_substr($texto, 0, $largo - 1, 'UTF-8');
        $espacio = mb_strrpos($corte, ' ', 0, 'UTF-8');

        if ($espacio !== false && $espacio > $largo / 2) {
            $corte = mb_substr($corte, 0, $espacio, 'UTF-8');
        }

        return rtrim($corte, " ,.;:-") . '…';
    }

    /** "sábado 12 de diciembre de 2026, 21:00 h", o "" sin fecha. */
    public static function fechaLegible($fecha, $hora = null)
    {
        $dia = self::dia($fecha);

        if ($dia === null) {
            return '';
        }

        $texto = self::$dias[(int) $dia->format('w')] . ' ' . $dia->format('j') . ' de '
            . self::$meses[(int) $dia->format('n')] . ' de ' . $dia->format('Y');

        return preg_match('/^\d{2}:\d{2}/', (string) $hora) ? $texto . ', ' . substr($hora, 0, 5) . ' h' : $texto;
    }

    /** ISO 8601: con hora, con el huso de Argentina; sin hora, sólo el día. */
    public static function inicio($fecha, $hora = null)
    {
        $dia = self::dia($fecha);

        if ($dia === null) {
            return '';
        }

        if (!preg_match('/^(\d{2}):(\d{2})/', (string) $hora, $m)) {
            return $dia->format('Y-m-d');
        }

        $momento = new DateTime($dia->format('Y-m-d') . ' ' . $m[1] . ':' . $m[2] . ':00', new DateTimeZone(self::ZONA));

        return $momento->format('Y-m-d\TH:i:sP');
    }

    /** "Gratis", "Desde $ 2.500" o null si no se sabe. */
    public static function precio($precio, $desde = true)
    {
        if ($precio === null || $precio === '' || !is_numeric($precio)) {
            return null;
        }

        $precio = (float) $precio;

        if ($precio <= 0) {
            return 'Gratis';
        }

        $texto = '$ ' . number_format($precio, floor($precio) == $precio ? 0 : 2, ',', '.');

        return $desde ? 'Desde ' . $texto : $texto;
    }

    /** Una dirección de imagen absoluta, o null. */
    public static function absoluta($base, $url)
    {
        $url = trim((string) $url);

        if ($url === '') {
            return null;
        }
        if (self::esWeb($url)) {
            return $url;
        }
        if ($url[0] === '/' && (strlen($url) < 2 || $url[1] !== '/')) {
            return rtrim($base, '/') . $url;
        }

        return null;
    }

    public static function esWeb($url)
    {
        return is_string($url) && (bool) preg_match('#^https?://[^\s<>"]+$#i', trim($url));
    }

    /** Las redes que son perfiles públicos (sameAs), sin datos de contacto. */
    private static function perfiles(array $redes)
    {
        $urls = [];

        foreach ($redes as $red) {
            if (!in_array($red['red'], self::REDES_DE_CONTACTO, true) && self::esWeb($red['url'])) {
                $urls[] = trim($red['url']);
            }
        }

        return $urls;
    }

    public static function nombreDeRed($red)
    {
        $nombres = ['x' => 'X (Twitter)', 'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'linkedin' => 'LinkedIn', 'web' => 'Sitio web'];

        return isset($nombres[$red]) ? $nombres[$red] : ucfirst((string) $red);
    }

    private static function urlDelMapa(array $e)
    {
        if (!empty($e['event_maps_url']) && self::esWeb($e['event_maps_url'])) {
            return $e['event_maps_url'];
        }
        if (is_numeric($e['event_latitude']) && is_numeric($e['event_longitude'])) {
            return 'https://www.google.com/maps/search/?api=1&query=' . (float) $e['event_latitude'] . ',' . (float) $e['event_longitude'];
        }

        return null;
    }

    private static function dia($fecha)
    {
        if (!is_string($fecha) || !preg_match('/^\d{4}-\d{2}-\d{2}/', $fecha)) {
            return null;
        }

        $dia = DateTime::createFromFormat('!Y-m-d', substr($fecha, 0, 10), new DateTimeZone(self::ZONA));

        return $dia ?: null;
    }

    /** Párrafos escapados, uno por bloque separado por una línea en blanco. */
    private static function parrafos($texto)
    {
        $html = '';

        foreach (preg_split('/\R\s*\R/u', trim((string) $texto)) as $bloque) {
            $bloque = trim($bloque);
            if ($bloque !== '') {
                $html .= '<p>' . nl2br(self::e($bloque), false) . '</p>';
            }
        }

        return $html;
    }

    public static function e($texto)
    {
        return htmlspecialchars((string) $texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
