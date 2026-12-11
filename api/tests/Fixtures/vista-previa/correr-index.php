<?php

/**
 * Corre frontend/public/index.php como si llegara un pedido a la dirección
 * del primer argumento, con el Host del segundo (rezon.ar si no hay). La API
 * a la que consulta sale de API_URL.
 */

$_SERVER['HTTP_HOST'] = isset($argv[2]) ? $argv[2] : 'rezon.ar';
$_SERVER['REQUEST_URI'] = $argv[1];

require __DIR__ . '/../../../../frontend/public/index.php';
