<?php

/**
 * Revisión diaria de los videos de las lecciones (docs/ANALISIS-CURSOS.md §6.5).
 *
 * Le pregunta al oEmbed de YouTube o Vimeo por cada lección con video de los
 * cursos publicados o archivados, en tandas, de la revisada hace más tiempo a
 * la más reciente. Las que el servicio da por borradas o privadas quedan como
 * no disponibles y se le avisa al creador por mail (una vez por lección y por
 * día). Las que vuelven a verse quedan bien solas. Ver VideosDeCursos::revisar.
 *
 *   Por cron:  /opt/alt/php83/usr/bin/php /ruta/api/cursos/revisar-videos.php [--limite=100]
 *   Por web:   /api/cursos/revisar-videos.php?cron_key=<CRON_SECRET_KEY>
 *
 * Va aparte de los otros crons: sale a servicios ajenos y puede tardar.
 */

require_once __DIR__ . '/../bootstrap.php';

$esCli = php_sapi_name() === 'cli';

if (!$esCli) {
    $clave = isset($_GET['cron_key']) ? $_GET['cron_key'] : null;

    if (!defined('CRON_SECRET_KEY') || !is_string($clave) || !hash_equals((string) CRON_SECRET_KEY, $clave)) {
        http_response_code(403);
        echo json_encode(['error' => 'Acceso denegado']);
        exit();
    }
}

$limite = VideosDeCursos::POR_CORRIDA;

if ($esCli) {
    foreach (array_slice($argv, 1) as $argumento) {
        if (preg_match('/^--limite=(\d+)$/', $argumento, $m) === 1) {
            $limite = max(1, min(1000, (int) $m[1]));
        }
    }
}

// Cada oEmbed tiene un tope de Videos::TIMEOUT segundos; cien lecciones, en
// el peor caso, son unos minutos.
set_time_limit(900);

$database = new Database();
$db = $database->connect();

// Un quinto de segundo entre pedidos, para no parecer un ataque a nadie.
$resumen = VideosDeCursos::revisar($db, $limite, null, null, 200000);

if ($esCli) {
    echo "Revisadas:     {$resumen['revisadas']}\n";
    echo "Se ven:        {$resumen['ok']}\n";
    echo "Rotas:         {$resumen['rotas']}\n";
    echo "Sin respuesta: {$resumen['sin_respuesta']}\n";
    echo "Avisos:        {$resumen['avisos']}\n";
    exit(0);
}

header('Content-Type: application/json');
echo json_encode(['success' => true] + $resumen);
