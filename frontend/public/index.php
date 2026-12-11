<?php
header('Content-Type: text/html; charset=UTF-8');

$host = isset($_SERVER['HTTP_HOST']) ? strtolower($_SERVER['HTTP_HOST']) : '';
$apiUrl = getenv('API_URL') ?: ($host === 'localhost' ? 'http://localhost:8000' : 'https://' . $host);

// La página que este dominio propio muestra en su raíz. Se le pasa al SPA para
// que no tenga que volver a preguntarlo.
$slugDelDominio = null;

$requestUri = $_SERVER['REQUEST_URI'];
$path = parse_url($requestUri, PHP_URL_PATH);
$pathSegments = array_filter(explode('/', $path));

// Un dominio propio —maxipeque.com— muestra en su raíz la página que lo tenga
// asignado. Se resuelve sólo en la raíz: en el resto de las rutas la dirección
// ya dice qué mostrar, y consultar de nuevo sería una demora al pedo.
$hostPelado = preg_replace('/^www\./', '', explode(':', $host)[0]);
$esDominioPropio = $hostPelado !== '' && $hostPelado !== 'localhost'
    && $hostPelado !== 'rezon.ar' && substr($hostPelado, -strlen('.rezon.ar')) !== '.rezon.ar';

/**
 * Un producto digital de la API, sólo si está en venta: uno oculto, borrado o
 * sin archivo da 404 y la vista previa queda la genérica.
 */
function buscarProducto($apiUrl, $id) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $apiUrl . '/api/public/producto.php?id=' . urlencode($id));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200 && $response) {
        $data = json_decode($response, true);
        if (isset($data['producto'])) {
            return $data['producto'];
        }
    }

    return null;
}

/**
 * El evento detrás de un link de venta compartido.
 *
 * Es lo que hace que mandar el link por WhatsApp muestre el afiche y la fecha
 * en vez de un cuadro vacío. Sólo trae lo que ya es público en la página del
 * evento: la previsualización la ve cualquiera a quien le reenvíen el
 * mensaje, así que por ahí no sale nada de la venta.
 */
function buscarVentaCompartida($apiUrl, $clave) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $apiUrl . '/api/public/venta-preview.php?clave=' . urlencode($clave));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200 && $response) {
        $data = json_decode($response, true);

        if (isset($data['evento'])) {
            return $data['evento'];
        }
    }

    return null;
}

/**
 * La ficha de una página o de un evento (api/handlers/IndexacionHandler.php):
 * título, descripción, canonical, imagen, JSON-LD y el contenido en texto que
 * va dentro de #root. Es lo que leen los buscadores y los bots de IA, que no
 * ejecutan JavaScript; el SPA lo reemplaza al montarse (docs/INDEXACION.md).
 *
 * Devuelve [ficha o null, no existe]. "No existe" sólo cuando la API lo dijo
 * con su propio 404 en JSON: un 404 de Apache (la API sin desplegar), un 500
 * o una demora no pueden marcar una página real como inexistente.
 */
function buscarFicha($apiUrl, array $consulta) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $apiUrl . '/api/public/ficha.php?' . http_build_query($consulta));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $data = $response ? json_decode($response, true) : null;

    if ($httpCode === 200 && is_array($data) && isset($data['ficha']) && is_array($data['ficha'])) {
        return [$data['ficha'], false];
    }

    return [null, $httpCode === 404 && is_array($data) && isset($data['error'])];
}

/**
 * Las pantallas del SPA que no son una página pública: van antes de /:slug en
 * App.jsx. Las privadas (cuentas, compras, accesos con clave) llevan noindex;
 * el robots.txt además les cierra el paso a los bots que lo respetan.
 */
$pantallasPublicas = ['artistas', 'asistentes', 'precios'];
$pantallasPrivadas = ['login', 'register', 'pages', 'my-pages', 'comisiones', 'page', 'entrada', 'compra',
    'descarga', 'baja-de-mails', 'puerta', 'venta', 'oauth', 'subir', 'mcp', 'index.php'];

// Compartir un evento tiene que mostrar el evento, no la marca. Sin esto
// /evento/345 tomaba el "345" como si fuera el nombre de una página, no
// encontraba nada y quien lo pegaba en WhatsApp veía el logo de Rezonar.
//
// array_values porque array_filter conserva las claves originales: sin eso los
// índices no empiezan en cero y la comparación de abajo nunca da.
$segmentos = array_values($pathSegments);
$venta = null;
$producto = null;
$ficha = null;
$noExiste = false;
$esPrivada = isset($segmentos[0]) && in_array($segmentos[0], $pantallasPrivadas, true);
// /producto/<id> se resuelve acá aunque el producto no esté en venta: si no,
// "producto" caería abajo como slug de página. Sin producto queda la vista
// previa genérica.
$esLinkDeProducto = count($segmentos) === 2 && $segmentos[0] === 'producto' && ctype_digit($segmentos[1]);

if (count($segmentos) === 2 && $segmentos[0] === 'evento' && ctype_digit($segmentos[1])) {
    list($ficha, $noExiste) = buscarFicha($apiUrl, ['evento' => $segmentos[1]]);
}

// /producto/<id>: el link que el organizador comparte de un producto digital.
if ($esLinkDeProducto) {
    $producto = buscarProducto($apiUrl, $segmentos[1]);
}

// /venta/<clave>: el link que se comparte para seguir cómo viene la venta.
if (count($segmentos) === 2 && $segmentos[0] === 'venta' && preg_match('/^[a-f0-9]{32}$/', $segmentos[1])) {
    $venta = buscarVentaCompartida($apiUrl, $segmentos[1]);
}

if ($venta || $ficha || $noExiste || $esLinkDeProducto) {
    // Ya se sabe qué mostrar: no hace falta buscar una página.
} elseif ($esDominioPropio && count($segmentos) === 0) {
    list($ficha, $noExiste) = buscarFicha($apiUrl, ['dominio' => $hostPelado]);

    if ($ficha && isset($ficha['slug'])) {
        $slugDelDominio = $ficha['slug'];
    }
} elseif (count($segmentos) === 1 && !$esPrivada && !in_array($segmentos[0], $pantallasPublicas, true)
    && strpos($segmentos[0], '.') === false) {
    // /<slug>: una página pública. Sólo con un segmento: /page/12 o
    // /entrada/ABC no son páginas, y antes se buscaba "12" o "ABC" como slug.
    $slug = rawurldecode($segmentos[0]);
    list($ficha, $noExiste) = buscarFicha($apiUrl, ['slug' => $slug]);
}

/** Una línea: en un meta tag los saltos y los espacios de más no aportan. */
function unaLinea($texto) {
    return trim(preg_replace('/\s+/', ' ', (string) $texto));
}

if ($venta) {
    // Al compartir se ve de qué show se trata y cuándo es; que adentro haya
    // números de venta no cambia lo que se previsualiza.
    $title = htmlspecialchars(unaLinea($venta['text']))
        . (!empty($venta['pagina']) ? ' | ' . htmlspecialchars(unaLinea($venta['pagina'])) : ' | Rezonar');

    $cuando = '';

    if (!empty($venta['event_date'])) {
        $fecha = date_create($venta['event_date']);
        $meses = ['', 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio',
                  'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

        if ($fecha) {
            $cuando = $fecha->format('j') . ' de ' . $meses[(int) $fecha->format('n')];
            $cuando .= !empty($venta['event_time']) ? ' · ' . substr($venta['event_time'], 0, 5) : '';
        }
    }

    $partes = array_filter([$cuando, unaLinea($venta['event_address'])]);
    $description = htmlspecialchars($partes ? 'Cómo viene la venta · ' . implode(' · ', $partes) : 'Cómo viene la venta de entradas.');
    $ogImage = !empty($venta['image_url']) ? htmlspecialchars($venta['image_url']) : '';
} elseif ($ficha) {
    $title = htmlspecialchars($ficha['titulo']);
    $description = htmlspecialchars($ficha['descripcion']);
    $ogImage = !empty($ficha['imagen']) ? htmlspecialchars($ficha['imagen']) : '';
} elseif ($producto) {
    $title = htmlspecialchars(unaLinea($producto['text']))
        . (!empty($producto['page_title']) ? ' | ' . htmlspecialchars(unaLinea($producto['page_title'])) : ' | Rezonar');

    // Sin descripción, el precio: es lo que más dice de un producto. Mismo
    // formato que en la página ("Gratis" o "$ 2.500").
    $precio = isset($producto['precio']) ? (float) $producto['precio'] : 0.0;
    $textoPrecio = $precio > 0
        ? '$ ' . number_format($precio, floor($precio) == $precio ? 0 : 2, ',', '.')
        : 'Gratis';
    $descripcion = unaLinea($producto['description'] ?? '');
    $description = htmlspecialchars($descripcion !== '' ? $descripcion : $textoPrecio);
    $ogImage = !empty($producto['image_url']) ? htmlspecialchars($producto['image_url']) : '';
} else {
    $title = 'Rezonar - Crea tu Espacio, Comparte Eventos, Conecta';
    $description = 'Rezonar te permite centralizar tus enlaces, compartir eventos con ubicación en mapa y conectar con tu comunidad. Crea tu página personalizada gratis.';
    $ogImage = '';
}

// Lo privado y lo que no existe no se indexa. El resto sí, con la dirección
// canónica de la ficha: la de rezon.ar aunque hayan entrado por un dominio
// propio, para que la misma página no compita consigo misma.
$robots = ($esPrivada || $noExiste) ? 'noindex, nofollow' : 'index, follow';
// Sin la consulta (?utm_source=…): la misma pantalla con otros parámetros no
// es otra pantalla. Siempre https, que es como se sirve todo el sitio.
$currentUrl = ($host === 'localhost' || strpos($host, 'localhost:') === 0 ? 'http' : 'https') . '://' . $host . (string) $path;
$canonical = $ficha && !empty($ficha['canonical']) ? $ficha['canonical'] : $currentUrl;

$manifestPath = __DIR__ . '/.vite/manifest.json';
$cssFile = '';
$jsFile = '';

if (file_exists($manifestPath)) {
    $manifest = json_decode(file_get_contents($manifestPath), true);
    if (isset($manifest['index.html'])) {
        $jsFile = '/' . $manifest['index.html']['file'];
        if (isset($manifest['index.html']['css']) && count($manifest['index.html']['css']) > 0) {
            $cssFile = '/' . $manifest['index.html']['css'][0];
        }
    }
}
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">

  <title><?php echo $title; ?></title>
  <meta name="description" content="<?php echo $description; ?>">
  <meta name="keywords" content="páginas personales, enlaces, eventos, mapa, comunidad, linktree, agenda cultural">

  <meta property="og:type" content="<?php echo $ficha && !empty($ficha['tipo_og']) ? htmlspecialchars($ficha['tipo_og']) : 'website'; ?>">
  <meta property="og:title" content="<?php echo $title; ?>">
  <meta property="og:description" content="<?php echo $description; ?>">
  <meta property="og:url" content="<?php echo htmlspecialchars($canonical); ?>">
  <meta property="og:site_name" content="Rezonar">
  <?php if ($ogImage): ?>
  <meta property="og:image" content="<?php echo $ogImage; ?>">
  <?php endif; ?>

  <meta name="twitter:card" content="summary_large_image">
  <meta name="twitter:title" content="<?php echo $title; ?>">
  <meta name="twitter:description" content="<?php echo $description; ?>">
  <?php if ($ogImage): ?>
  <meta name="twitter:image" content="<?php echo $ogImage; ?>">
  <?php endif; ?>


  <!-- PWA: sin manifiesto con display standalone iOS no permite instalar,
       y sin instalar no existe la API de push (GUIA-PUSH-PWA.md §4.2). -->
  <link rel="manifest" href="/manifest.json">
  <link rel="apple-touch-icon" href="/apple-touch-icon.png">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="Rezonar">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="theme-color" content="#000000">

  <meta name="robots" content="<?php echo $robots; ?>">
  <meta name="author" content="Rezonar">
  <?php if (!$esPrivada && !$noExiste): ?>
  <link rel="canonical" href="<?php echo htmlspecialchars($canonical); ?>">
  <?php endif; ?>
  <?php if ($ficha && !empty($ficha['jsonld']) && is_array($ficha['jsonld'])): ?>
  <!-- schema.org: Event / Organization, para buscadores y asistentes de IA. -->
  <script type="application/ld+json"><?php echo json_encode($ficha['jsonld'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP); ?></script>
  <?php endif; ?>
  <link rel="alternate" type="text/plain" title="llms.txt" href="/llms.txt">

  <!-- Google Analytics lo carga la aplicación, en utils/analytics.js: la
       propiedad se declara una sola vez, en VITE_GA_MEASUREMENT_ID. Acá estaba
       en duro, y como esto es una SPA el tag mandaba una sola vista por visita
       —la primera— y la navegación interna no se medía. -->

  <script src="https://maps.googleapis.com/maps/api/js?key=AIzaSyBSRKfHBJK9KscPl89DGBYUMNlDXKJMXOg&libraries=places,marker" async defer></script>
  <script src="https://unpkg.com/@googlemaps/markerclusterer/dist/index.min.js" defer></script>
  <?php if ($jsFile && $cssFile): ?>
  <script type="module" crossorigin src="<?php echo $jsFile; ?>"></script>
  <link rel="stylesheet" crossorigin href="<?php echo $cssFile; ?>">
  <?php else: ?>
  <script type="module" src="/src/main.jsx"></script>
  <?php endif; ?>
</head>
<body>
  <!-- El contenido de la página en texto, para quien no ejecuta JavaScript
       (buscadores, bots de IA). Viene armado y escapado por la API
       (api/lib/FichaHtml.php); React lo reemplaza al montarse. -->
  <div id="root"><?php echo $ficha && isset($ficha['cuerpo']) ? $ficha['cuerpo'] : ''; ?></div>
  <?php if ($slugDelDominio): ?>
  <!-- Este dominio propio muestra esta página en su raíz. Va acá para que el
       SPA no repita la consulta que index.php ya hizo. -->
  <script>window.__PAGINA_DEL_DOMINIO__ = <?php echo json_encode($slugDelDominio); ?>;</script>
  <?php endif; ?>
</body>
</html>
