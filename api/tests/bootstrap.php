<?php

/**
 * Bootstrap de los tests.
 *
 * Deliberadamente NO carga config.php: ese archivo emite cabeceras HTTP y
 * contiene credenciales reales. Aquí se definen las mismas constantes con
 * valores de test, de modo que la suite jamás pueda hablar con la base de
 * datos de producción.
 */

require_once __DIR__ . '/../vendor/autoload.php';

// --- Base de datos: valores imposibles a propósito. Los tests unitarios usan
// --- FakePdo; si algún handler intentara conectarse de verdad, fallaría acá.
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'rezonar_test');
define('DB_USER', 'rezonar_test');
define('DB_PASS', 'rezonar_test');

define('JWT_SECRET', 'test-secret-no-usar-en-produccion');
define('JWT_EXPIRATION', 86400);

// Un correo que ningún usuario de prueba tiene: así los tests que no hablan de
// la plataforma siguen viendo exactamente los permisos de antes, y los que sí
// pueden devolverlo desde `SELECT email FROM users` para activarla.
define('SUPERADMIN_EMAILS', ['plataforma@test']);

define('FRONTEND_URL', 'https://frontend.test');
// Con la misma forma que en producción: UPLOAD_URL es la base de la API y la
// API cuelga de /api. Con el valor de antes —sin sufijo— no había forma de que
// un test notara que la URL del aviso de pago se armaba con un /api de más.
define('UPLOAD_URL', 'https://rezonar.test/api');

define('GOOGLE_CLIENT_ID', 'test-google-client-id.apps.googleusercontent.com');
define('GOOGLE_CLIENT_SECRET', 'test-google-client-secret');
define('GOOGLE_REDIRECT_URI', 'https://api.test/auth/google-callback.php');

define('APPLE_CLIENT_ID', 'com.test.serviceid');
define('APPLE_TEAM_ID', 'TESTTEAMID');
define('APPLE_KEY_ID', 'TESTKEYID');
define('APPLE_REDIRECT_URI', 'https://api.test/auth/apple-callback.php');

// Apple firma su client secret con ES256, así que hace falta una clave EC de
// verdad. Se genera al vuelo: la suite no depende de ningún archivo externo ni
// de la clave real de producción.
$clavePrueba = openssl_pkey_new([
    'private_key_type' => OPENSSL_KEYTYPE_EC,
    'curve_name' => 'prime256v1',
]);
openssl_pkey_export($clavePrueba, $clavePruebaPem);
define('APPLE_PRIVATE_KEY', $clavePruebaPem);
unset($clavePrueba, $clavePruebaPem);

// Los informes por página se piden a Google firmando un JWT con la clave de
// una cuenta de servicio, así que hace falta una clave RSA de verdad. Se genera
// al vuelo y el JSON va a un archivo temporal: la suite no depende de la cuenta
// real ni de ningún archivo del repositorio.
define('GA_PROPERTY_ID', '123456789');

$claveGa = openssl_pkey_new([
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
    'private_key_bits' => 2048,
]);
openssl_pkey_export($claveGa, $claveGaPem);

$rutaGa = sys_get_temp_dir() . '/rezonar-ga-test.json';
file_put_contents($rutaGa, json_encode([
    'client_email' => 'informes@test.iam.gserviceaccount.com',
    'private_key' => $claveGaPem,
]));
define('GA_SERVICE_ACCOUNT', $rutaGa);
unset($claveGa, $claveGaPem, $rutaGa);

define('VAPID_PUBLIC_KEY', 'test-vapid-public');
define('VAPID_PRIVATE_KEY', 'test-vapid-private');
define('VAPID_SUBJECT', 'mailto:test@test.local');

define('PAYMENTS_ENCRYPTION_KEY', 'clave-de-prueba-para-cifrar-credenciales-de-cobro');

define('PLATFORM_FEE_PERCENT', 10);
// Distinto del de producción (2) y del de entradas, por el mismo motivo.
define('COURSE_FEE_PERCENT', 4);
// A propósito distintos de los de producción (4.39 y 10): así un test
// que pase sólo porque el número está escrito en el código se cae.
define('MP_FEE_PERCENT', 7.25);
define('MP_RELEASE_DAYS', 3);
define('MP_APP_ID', '1234567890123456');
define('MP_APP_SECRET', 'secreto-de-prueba-de-la-aplicacion');
define('MP_OAUTH_REDIRECT_URI', 'https://api.test/api/entradas/oauth-callback.php');

define('SMTP_HOST', 'smtp.test');
define('SMTP_PORT', 465);
define('SMTP_USER', 'entradas@test.local');
define('SMTP_PASS', 'clave-de-prueba');
define('MAIL_FROM_NAME', 'Rezonar');

define('CLAVE_CIFRADO', 'clave-de-prueba-para-cifrar-las-contrasenas-smtp');

define('CRON_SECRET_KEY', 'test-cron-secret');

// Clases del dominio y autoload de lib/ + handlers/.
// Se usa realpath() para que las rutas queden canónicas y el reporte de
// cobertura pueda asociarlas con los archivos del proyecto.
require_once realpath(__DIR__ . '/../JWT.php');
require_once realpath(__DIR__ . '/../PageAccess.php');
require_once realpath(__DIR__ . '/../lib/autoload.php');

// Dobles de test
require_once __DIR__ . '/Support/FakePdo.php';
require_once __DIR__ . '/Support/FakeStatement.php';
require_once __DIR__ . '/Support/FakeHttpClient.php';
require_once __DIR__ . '/Support/FakePushSender.php';
require_once __DIR__ . '/Support/FakeMailer.php';
require_once __DIR__ . '/Support/FakeDisco.php';
require_once __DIR__ . '/Support/FakeDiscoDeImagenes.php';
require_once __DIR__ . '/Support/Dias.php';
require_once __DIR__ . '/Support/SinDatosPersonales.php';
require_once __DIR__ . '/Support/HandlerTestCase.php';
require_once __DIR__ . '/Support/BaseDescartable.php';
require_once __DIR__ . '/Support/Esquema.php';
require_once __DIR__ . '/Support/IntegracionTestCase.php';
