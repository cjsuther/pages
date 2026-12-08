<?php

define('DB_HOST', 'localhost');
define('DB_NAME', 'personal_pages');
define('DB_USER', 'root');
define('DB_PASS', '');
// Este valor es público: está en el repositorio. Con él, cualquiera puede
// firmar un token válido para cualquier usuario. `composer install` genera uno
// aleatorio al crear config.php; si copiás este archivo a mano, reemplazalo:
//     php -r "echo bin2hex(random_bytes(32));"
define('JWT_SECRET', 'CAMBIA_ESTO_POR_UNA_CLAVE_SEGURA_ALEATORIA');
// Cuánto dura la sesión. Es el vencimiento por defecto: los tokens de un solo
// uso —como el estado del OAuth de Mercado Pago— fijan el suyo y no lo usan.
//
// Un año. El token vive en el localStorage del navegador y no hay lista de
// revocación: para invalidar uno filtrado hay que cambiar JWT_SECRET, y eso
// cierra la sesión de todo el mundo. Por eso tiene un tope, aunque sea lejano.
define('JWT_EXPIRATION', 31536000);

// Quiénes administran la plataforma: pueden entrar a editar cualquier página
// del sistema, para dar soporte sin pedirle la contraseña a nadie.
//
// Es "editar", no "es dueño": borrar una página y repartir sus administradores
// siguen siendo del dueño real. Dejar la lista vacía apaga la función.
define('SUPERADMIN_EMAILS', ['cjsuther@gmail.com']);

define('FRONTEND_URL', 'http://localhost:5173');
define('UPLOAD_URL', 'http://localhost:8000');

define('GOOGLE_CLIENT_ID', 'TU_GOOGLE_CLIENT_ID.apps.googleusercontent.com');
define('GOOGLE_CLIENT_SECRET', 'TU_GOOGLE_CLIENT_SECRET');
define('GOOGLE_REDIRECT_URI', 'http://localhost:8000/auth/google-callback.php');

define('APPLE_CLIENT_ID', 'com.tudominio.serviceid');
define('APPLE_TEAM_ID', 'TU_TEAM_ID');
define('APPLE_KEY_ID', 'TU_KEY_ID');
define('APPLE_REDIRECT_URI', 'http://localhost:8000/auth/apple-callback.php');
define('APPLE_PRIVATE_KEY', <<<EOD
-----BEGIN PRIVATE KEY-----
TU_CLAVE_PRIVADA_AQUI
-----END PRIVATE KEY-----
EOD
);

define('VAPID_PUBLIC_KEY', 'TU_CLAVE_PUBLICA_VAPID_BASE64');
define('VAPID_PRIVATE_KEY', 'TU_CLAVE_PRIVADA_VAPID_BASE64');
define('VAPID_SUBJECT', 'mailto:tu-email@ejemplo.com');

define('CRON_SECRET_KEY', 'CAMBIA_ESTO_POR_UNA_CLAVE_SEGURA_PARA_CRON');

// Cifra las credenciales de cobro de terceros (Mercado Pago) guardadas en la
// base. Si se cambia, las credenciales ya guardadas dejan de poder leerse y
// cada dueño tiene que volver a cargarlas.
define('PAYMENTS_ENCRYPTION_KEY', 'CAMBIA_ESTO_POR_UNA_CLAVE_LARGA_Y_ALEATORIA');

// --------------------------------------------------------------------- Cobros
// Porcentaje que la plataforma se queda de cada venta de entradas. Mercado Pago
// lo descuenta solo, en la misma operación: el comprador paga una vez y el
// reparto lo hace Mercado Pago.
//
// Sólo se aplica a las páginas que conectaron su cuenta por OAuth. Con un
// access token pegado a mano la comisión se ignora, así que el alta manual
// quedó deshabilitada.
define('PLATFORM_FEE_PERCENT', 1.5);

// Comisión de Rezonar en la venta de cursos (cursos.rezon.ar), aparte de la
// de entradas. Si no se define, el código usa 2 (Comision::CURSOS_POR_DEFECTO).
define('COURSE_FEE_PERCENT', 2);

// Lo que cobra Mercado Pago por procesar el pago, aparte de lo nuestro. No se
// calcula ni se cobra acá: Mercado Pago lo descuenta solo. Está para poder
// mostrárselo al dueño de la página cuando pone un precio, así hace la cuenta
// con los dos descuentos y no sólo con el nuestro.
//
// Los dos valores van juntos porque en Mercado Pago uno depende del otro: el
// porcentaje cambia según el plazo de acreditación que tenga elegido la cuenta.
// Se ven en Mercado Pago -> Costos. Si se borra cualquiera de los dos, la
// pantalla no dice nada de Mercado Pago, que es mejor que decir un número
// viejo.
define('MP_FEE_PERCENT', 4.39);
define('MP_RELEASE_DAYS', 10);

// ------------------------------------------- Comisiones a cargo del comprador
// Con esto encendido, quien compra paga aparte la comisión de Mercado Pago y la
// de Rezonar, y el organizador recibe el precio que cargó. La cuenta está
// explicada en lib/CargosAlComprador.php.
//
// Hacen falta dos llaves: esta (global) y la de cada evento, que el organizador
// ve en la configuración de sus entradas. Mientras esta esté en false nada
// cambia para nadie: ni se ofrece la opción ni se le suma nada a ningún precio.
// Con esta en true, los eventos que configuren entradas por primera vez
// arrancan con su llave prendida (el organizador la puede apagar); los que ya
// estaban configurados siguen en 0 hasta que su organizador la prenda.
define('CARGOS_AL_COMPRADOR', false);

// Para sumar lo de Mercado Pago se usa MP_FEE_PERCENT (arriba). OJO: ese
// porcentaje depende del plazo de acreditación que tenga elegido CADA cuenta
// de vendedor (Mercado Pago -> Tu negocio -> Costos; en Checkout Pro va de
// ~6,29% en el momento a ~1,49% a 35 días, más IVA) y acá hay uno solo para
// todos. Si un organizador cobra en un plazo más caro que el configurado,
// recibe un poco menos que su precio; si es más barato, un poco más.
// PLACEHOLDERS: confirmar con la tabla de costos vigente de Mercado Pago.
//
// Monto fijo por operación que cobre Mercado Pago, en pesos (0 si no hay).
define('MP_FEE_FIXED', 0);
// IVA que Mercado Pago le suma a su comisión. Sus tasas publicadas son "+ IVA".
define('MP_FEE_IVA_PERCENT', 21);
// IVA sobre la comisión de Rezonar (PLATFORM_FEE_PERCENT, arriba). 0 si la
// comisión ya lo incluye o si no corresponde facturarlo aparte.
define('PLATFORM_FEE_IVA_PERCENT', 0);

// ------------------------------------------------- Devoluciones a compradores
// Con esto en true, quien administra una página puede devolverle a quien
// compró lo que le llegó por esa compra a su cuenta de Mercado Pago (el neto:
// sin las comisiones de Mercado Pago ni de Rezonar), como reembolso de Mercado
// Pago. La lógica y los riesgos están en lib/Devoluciones.php; antes de
// prenderlo, hacer la prueba de docs/PRUEBA-DEVOLUCIONES-SANDBOX.md.
// Si no está definido, está apagado.
define('DEVOLUCIONES_HABILITADAS', false);

// Aplicación de marketplace, desde Mercado Pago -> Tus integraciones. Es la
// cuenta a la que llega la comisión.
define('MP_APP_ID', 'TU_CLIENT_ID_DE_MERCADO_PAGO');
define('MP_APP_SECRET', 'TU_CLIENT_SECRET_DE_MERCADO_PAGO');
define('MP_OAUTH_REDIRECT_URI', 'https://tu-dominio.com/api/entradas/oauth-callback.php');

// ---------------------------------------------------------------------- Mail
// Casilla desde la que salen las entradas. El SPF del dominio autoriza a los
// servidores de Hostinger, así que conviene que sea una casilla del dominio y
// no una de Gmail: si el remitente no coincide, el mail termina en spam.
define('SMTP_HOST', 'smtp.hostinger.com');
define('SMTP_PORT', 465);
define('SMTP_USER', 'entradas@tu-dominio.com');
define('SMTP_PASS', 'TU_CLAVE_DE_LA_CASILLA');
define('MAIL_FROM_NAME', 'Rezonar');

// Cifra las contraseñas SMTP que cada página carga para mandar mails desde su
// propia casilla (Configuración → Email). Si falta, esa solapa avisa que el
// envío por SMTP no está disponible. Si se cambia, las contraseñas guardadas
// dejan de poder leerse y cada página tiene que volver a cargar la suya.
// `composer install` genera una aleatoria; a mano:
//     php -r "echo bin2hex(random_bytes(32));"
define('CLAVE_CIFRADO', 'CAMBIA_ESTO_POR_UNA_CLAVE_LARGA_Y_ALEATORIA');

// -------------------------------------------------------------- Importador
// Token privado de Eventbrite (Cuenta → Developer → API keys). Sirve para
// consultar la ficha de un evento público por id; la búsqueda de eventos de
// la API pública ya no existe, así que el listado se sigue leyendo del sitio.
// Vacío desactiva la consulta a la API: el importador sigue funcionando.
define('EVENTBRITE_TOKEN', '');

// ------------------------------------------------- Métricas de cada página
// Los informes por página salen de Google Analytics, filtrados por su ruta.
// Hacen falta dos cosas, y las dos se hacen una sola vez:
//
// 1. El número de la propiedad. Está en Google Analytics, en Administrar →
//    Configuración de la propiedad. Es un número: el G-XXXXXXXX que va en el
//    sitio es otra cosa y acá no sirve.
// 2. Una cuenta de servicio de Google Cloud con la API "Google Analytics
//    Data" habilitada. Se descarga su JSON, se deja fuera del directorio
//    público, y a esa dirección de correo se le da permiso de Lector sobre la
//    propiedad, en Administrar → Accesos a la propiedad.
//
// Vacíos, el panel de métricas explica que falta configurarlo. No se rompe
// nada más.
define('GA_PROPERTY_ID', '');
define('GA_SERVICE_ACCOUNT', '');

// En CLI (el cron) no hay request HTTP: ni las cabeceras ni el preflight
// tienen sentido, y tocar REQUEST_METHOD ahí sólo genera warnings.
if (php_sapi_name() !== 'cli') {
    header('Access-Control-Allow-Origin: *');
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, Authorization');
    header('Content-Type: application/json');

    if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
        http_response_code(200);
        exit();
    }
}
