<?php

/**
 * Router de `php -S` que hace de API para los tests de frontend/public/index.php.
 * Contesta lo mínimo que index.php le pide para armar la vista previa.
 */

$ruta = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$id = isset($_GET['id']) ? $_GET['id'] : null;

header('Content-Type: application/json');

$productos = [
    '400' => [
        'id' => 400, 'text' => "Guía\nde viaje", 'description' => "Todo lo que\n  hay que saber",
        'image_url' => 'https://img.test/tapa.jpg', 'precio' => 2500.0, 'page_title' => 'La Sala',
    ],
    '401' => [
        'id' => 401, 'text' => 'Mapa', 'description' => '', 'image_url' => null,
        'precio' => 2500.5, 'page_title' => 'La Sala',
    ],
    '402' => [
        'id' => 402, 'text' => 'Pack <gratis>', 'description' => null, 'image_url' => 'https://img.test/pack.jpg',
        'precio' => 0, 'page_title' => 'La Sala',
    ],
];

if ($ruta === '/api/public/producto.php') {
    if (isset($productos[$id])) {
        echo json_encode(['producto' => $productos[$id]]);
    } else {
        http_response_code(404);
        echo json_encode(['error' => 'Este producto ya no está disponible.']);
    }
    return;
}

/** Una ficha como la que arma IndexacionHandler::ficha. */
function ficha($titulo, $canonical, array $jsonld, $cuerpo, $slug, $imagen = null, $descripcion = 'De una página') {
    return ['ficha' => [
        'titulo' => $titulo, 'descripcion' => $descripcion, 'canonical' => $canonical, 'imagen' => $imagen,
        'tipo_og' => 'profile', 'jsonld' => $jsonld, 'cuerpo' => $cuerpo, 'slug' => $slug,
    ]];
}

if ($ruta === '/api/public/ficha.php') {
    $slug = isset($_GET['slug']) ? $_GET['slug'] : null;

    if (isset($_GET['evento'])) {
        if ($_GET['evento'] !== '300') {
            http_response_code(404);
            echo json_encode(['error' => 'Evento no encontrado']);
            return;
        }
        echo json_encode(ficha('El show | La Sala', 'https://rezon.ar/evento/300',
            ['@context' => 'https://schema.org', '@type' => 'Event', 'name' => 'El show </script><script>alert(1)</script>'],
            '<main><h1>El show</h1><p>Una noche</p></main>', 'la-sala', 'https://img.test/afiche.jpg', 'Una noche'));
        return;
    }

    if (isset($_GET['dominio'])) {
        echo json_encode(ficha('La Sala | Rezonar', 'https://rezon.ar/la-sala', ['@type' => 'Organization'],
            '<main><h1>La Sala</h1></main>', 'la-sala'));
        return;
    }

    // La API respondió que no existe.
    if ($slug === 'no-existe') {
        http_response_code(404);
        echo json_encode(['error' => 'Página no encontrada']);
        return;
    }

    // Lo que contesta Apache si la API no está: un 404 que no es de la API.
    if ($slug === 'api-rota') {
        http_response_code(404);
        header('Content-Type: text/html');
        echo '<html><body>Not Found</body></html>';
        return;
    }

    // Cualquier otra página existe: si index.php buscara una página donde no
    // debe, se notaría en el título.
    echo json_encode(ficha('Página ' . $slug . ' | Rezonar', 'https://rezon.ar/' . $slug,
        ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'Página ' . $slug],
        '<main><h1>Página ' . htmlspecialchars($slug) . '</h1></main>', $slug));
    return;
}

http_response_code(404);
echo json_encode(['error' => 'No encontrado']);
