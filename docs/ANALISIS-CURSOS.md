# Análisis: plataforma de cursos online de Rezon.ar

> Estado: **análisis, sin implementar**. Base: `origin/main` en `74e4ef4` (27/11/2026).
> Nada de lo que sigue cambió código, tocó producción ni creó cuentas en servicios externos.
> Los precios de terceros están citados con su URL; lo que no se pudo confirmar en una página oficial está marcado **[SIN CONFIRMAR]**.
> **Actualizado el 07/12/2026**: el video pasa a estar en la cuenta propia de cada creador (YouTube, Vimeo…), sin proveedor pago de Rezon (§6). Cambian el resumen, el modelo de datos, las fases, el esfuerzo, los riesgos y las decisiones.

## 0. Resumen ejecutivo

| Tema | Recomendación |
|---|---|
| Login único | **rezon.ar como proveedor OAuth 2.1 (código + PKCE)** reusando el servidor OAuth que ya existe para el MCP (`api/lib/OAuth.php`). `cursos.rezon.ar` es un cliente "de la casa" (sin pantalla de consentimiento) que recibe un token **corto y limitado a cursos**. No una cookie en `.rezon.ar`, no copiar el JWT de un año. |
| Venta | Un curso es un **producto** más (`digital_products.tipo = 'curso'`): mismo checkout (`CompraProductoHandler::comprar`), misma preferencia de Mercado Pago, mismo `marketplace_fee` (`Comision::sobre`), mismo aviso y conciliación. Al acreditarse el pago se crea el **acceso** en la misma transacción. Para comprar un curso **hay que estar logueado**. |
| Devoluciones y contracargos | Hoy **no se detectan** ni para productos ni para entradas hechas por fuera (`docs/ANALISIS-DEVOLUCIONES.md`). Para cursos es **requisito del MVP**: aviso + conciliación revisan órdenes ya pagadas y, con `refunded`/`charged_back`, revocan el acceso. |
| Backend | **Dentro de `api/`**, misma base. En Hostinger compartido no hay dónde correr otro servicio, y la venta y el acceso tienen que ser una sola transacción. |
| Frontend | **App aparte en `cursos/`** (React 18 + Vite 6 + Tailwind 3, mismas versiones), build propio, desplegada a `public_html/cursos`. Código compartido mínimo por alias de Vite; sin monorepo con workspaces en la primera fase. |
| Video | **Cada creador lo sube a su propia cuenta** (YouTube, Vimeo u otro) y en Rezon pega el link de cada lección. Rezon **no paga proveedor de video** (USD 0), no recibe archivos, no tiene webhooks de codificación ni URLs firmadas. El backend valida y normaliza links de YouTube y Vimeo (oEmbed para verificarlos; otros servicios se pueden sumar después); el frontend usa la **IFrame API de YouTube** y el **Player SDK de Vimeo** para medir el progreso (y, en la fase 2, pausar en minutos fijos para hacer preguntas). Rezon controla quién entra a la página del curso; que el video no se vea fuera de Rezon depende del creador: sólo **Vimeo Core o superior con dominio restringido** lo garantiza, y **YouTube no permite cobrar por ver sus videos embebidos**. Guía para el creador en §6.6. |
| Esfuerzo MVP | ~**22–28 días** de desarrollo (fases 0 a 4, §8); antes, con proveedor pago, 24–32. |

---

## 1. Cómo es hoy el login

### 1.1 Lo que hay

| Pieza | Dónde | Cómo funciona |
|---|---|---|
| JWT propio HS256 | `api/JWT.php` | `JWT::encode(['user_id','email'], JWT_SECRET)`. Si el payload no trae `exp`, dura `JWT_EXPIRATION`, que en `api/config.example.php:18` es **31.536.000 s (un año)**. No hay `aud`, `iss`, `jti`, alcance ni revocación: un token emitido vale para todo durante un año. |
| Transporte | `JWT::getUserFromHeaders` | Sólo cabecera `Authorization: Bearer …`. **No hay cookies de sesión** en ningún lado: no existe dominio de cookie que configurar hoy. |
| Guardado en el navegador | `frontend/src/App.jsx:44,73,80` | `localStorage.getItem('token')`. El logout sólo borra el localStorage; el token sigue siendo válido en el servidor. |
| Email y contraseña | `api/handlers/AuthHandler.php:22` (`login`), `:59` (`register`) | `password_verify` / `password_hash(BCRYPT)`. **No hay verificación de email** (la tabla `users` de `database.sql:9` no tiene columna para eso). |
| Google y Apple | `api/auth/google-*.php`, `apple-*.php`, `AuthHandler::googleCallback/appleCallback` | Al volver, `redirigirConSesion()` (`AuthHandler.php:334`) redirige a `<origen>/login?token=<JWT>&user=…`: **el token viaja en la URL**. |
| Subdominios en el login social | `AuthHandler::estadoDeVuelta/vuelta/origenPermitido` (`:376–433`) | El origen va firmado con HMAC en el `state`, y sólo se aceptan `https://` de `rezon.ar` o `*.rezon.ar`. Es lo que hoy permite a Carcajada volver a su subdominio. |
| CORS | `api/config.example.php:168–170` | `Access-Control-Allow-Origin: *`, cabeceras `Authorization, Content-Type`. Funciona porque no hay cookies: con Bearer no hay CSRF. |
| Servidor OAuth 2.1 | `api/lib/OAuth.php`, `api/handlers/OAuthHandler.php`, `api/oauth/*.php`, `migration_oauth.sql`, pantalla `frontend/src/pages/Autorizar.jsx` (ruta `/oauth/authorize`, `App.jsx:139`) | Hecho para el MCP. Registro dinámico (RFC 7591), código de autorización con **PKCE S256 obligatorio**, códigos y tokens guardados **sólo como hash**, token de acceso de **1 h** (`VIDA_TOKEN`), refresh con rotación (`refrescar` revoca el anterior), `resource` por token, metadata RFC 8414/9728, desconexión desde el panel (`conexiones`). Alcance único `eventos`. |
| Claves API | `api/lib/ClavesApi.php`, `migration_claves_api.sql` | Para el MCP; `aprobar` rechaza sesiones abiertas con clave API (`OAuthHandler.php:136`). |

### 1.2 Cómo lo resuelve Carcajada (el precedente)

`carcajada.rezon.ar` **no es un sitio aparte**: es el mismo bundle de `frontend/` copiado a `public_html/carcajada` (`deploy.sh:31–33, 269–280`), que decide qué rutas mostrar mirando el host (`frontend/src/utils/carcajada.js`). Llama a la misma API (`rezon.ar/api`, ver el comentario de `carcajada-publico/.htaccess`). El login es "mismas credenciales" pero **sesión separada**: el localStorage de `carcajada.rezon.ar` es otro que el de `rezon.ar`, así que la persona se loguea de nuevo (o vuelve de Google con el token en la URL). Para cursos se pide lo contrario: bundle propio y, idealmente, entrar sin volver a escribir la contraseña.

### 1.3 Opciones para compartir la sesión con `cursos.rezon.ar`

**A. Cookie de sesión en `.rezon.ar`**
- Cómo: la API emite una cookie `HttpOnly; Secure; SameSite=Lax; Domain=.rezon.ar` y deja de usarse el Bearer de localStorage.
- Ventajas: SSO "invisible"; el token deja de ser legible por JavaScript (una XSS no lo puede robar, sólo usar mientras la víctima tiene la página abierta).
- Riesgos y costos:
  - **Cambia la autenticación de todo Rezon.ar** (zona sensible JWT), no sólo de cursos: todos los `fetch` del frontend, `JWT::getUserFromHeaders`, el MCP y el CORS `*` (con cookies no se puede usar `*`; hay que listar orígenes y `Allow-Credentials`).
  - **Aparece CSRF**, que hoy no existe. Y `SameSite` **no protege entre subdominios**: `cursos.rezon.ar`, `carcajada.rezon.ar` y `rezon.ar` son el mismo *site* (mismo dominio registrable), así que un subdominio comprometido manda pedidos con la cookie. Hace falta token anti-CSRF o chequeo estricto de `Origin`.
  - **Cookie tossing**: cualquier subdominio puede plantar una cookie para `.rezon.ar` que pise o fije la sesión. Mitigable con prefijo `__Host-`, pero `__Host-` prohíbe `Domain=`, que es justo lo que se quería.
  - Las páginas con **dominio propio** (`api/lib/Dominio.php`) no reciben esa cookie: el modelo no generaliza.
  - Superficie: cualquier subdominio (hoy Carcajada, mañana otros) pasa a tener la llave del panel de administración.
- Veredicto: **no** para esta etapa.

**B. Igual que Carcajada: mismo login contra la misma API, sesión propia en el subdominio**
- Cómo: `cursos.rezon.ar/login` llama a `api/auth/login.php` o va a Google/Apple con `origen=https://cursos.rezon.ar`; guarda el JWT en su localStorage.
- Ventajas: **cero cambios en el backend de autenticación**; se puede tener en un día.
- Riesgos: el token que queda en `cursos.rezon.ar` es el **JWT de un año, sin alcance**: una XSS en la app de cursos (que va a tener contenido cargado por creadores: descripciones, materiales) se lleva una sesión que administra páginas, conexiones de Mercado Pago y devoluciones. El token pasa por la URL al volver de Google. No es SSO: hay que loguearse otra vez.
- Veredicto: aceptable **sólo como puente** si se quiere salir muy rápido, y con un JWT de alcance reducido (ver C, paso 4).

**C. rezon.ar como proveedor OAuth 2.1 / OIDC-lite (recomendada)**
- Cómo (reusa ~80 % de lo que ya está en `api/lib/OAuth.php`):
  1. Un cliente **pre-registrado** `cursos` (fila fija en `oauth_clients`, `redirect_uris = ["https://cursos.rezon.ar/auth/vuelta"]`), con una marca `de_la_casa = 1` para **saltear la pantalla de consentimiento** (`Autorizar.jsx` aprueba sola si la persona ya está logueada en rezon.ar; si no, primero muestra el login de rezon.ar, con Google/Apple incluidos).
  2. `cursos.rezon.ar` arranca el flujo con PKCE: `rezon.ar/oauth/authorize?client_id=cursos&code_challenge=…&resource=https://cursos.rezon.ar&scope=cursos&state=…`.
  3. Vuelve con `?code=…` (nunca con el token en la URL) y lo canjea en `api/oauth/token.php`.
  4. Recibe un **token de acceso de 1 h con `resource`/alcance `cursos`** y un refresh token rotativo. Los endpoints de cursos sólo aceptan tokens de ese recurso; los de administración siguen aceptando sólo el JWT de rezon.ar. Así **una XSS en cursos no puede administrar páginas ni tocar plata**.
  5. Logout: endpoint de revocación (RFC 7009) que reusa `OAuth::revocarPorId` (hoy privado, `OAuth.php:352`); "cerrar sesión en todos lados" se hace revocando por usuario.
- Cambios necesarios (estimados en §8):
  - `oauth_clients`: columnas `de_la_casa` y `scopes` (migración aditiva). `oauth_tokens`: columna `scope`.
  - `OAuth::SCOPE` pasa a una lista (`eventos`, `cursos`) y el token valida `resource` contra el endpoint que lo recibe. **Hoy `OAuth::usuario()` (`OAuth.php:~270`) no mira `resource`, y `McpHandler.php:176` lo usa así**: sin este cambio, un token emitido para cursos serviría también para el MCP (que administra eventos). Es el cambio más importante de esta lista.
  - Detección de **reuso de refresh token**: si llega uno ya revocado, revocar toda la familia (hoy `refrescar` sólo devuelve error, `OAuth.php:220–236`).
  - Un `Request::usuarioDeCursos()` (o un `Api::run` con modo de auth) que resuelve el Bearer con `OAuth::usuario()` en vez de `JWT::getUserFromToken()` (`api/lib/Api.php:27`).
  - Opcional: `id_token`/`userinfo` (OIDC) con nombre y avatar para que cursos no tenga que pedir `/users/me` aparte. No es imprescindible.
- Ventajas: SSO real (si ya entró a rezon.ar, a cursos entra con un rebote), tokens cortos y con alcance, revocables, auditable en "conexiones"; **no cambia** cómo se loguea nadie en rezon.ar ni en Carcajada; CORS `*` sigue sirviendo (no hay cookies, no hay CSRF); funciona igual mañana para otros subdominios o para una app móvil.
- Riesgos: es zona sensible (OAuth/JWT) → tests de cada camino (cliente de la casa sin consentimiento, `resource` equivocado, refresh reusado). El SSO depende de que la persona tenga el token en el localStorage de `rezon.ar`; si no, ve el login de rezon.ar una vez.
- Dónde guardar los tokens en cursos: access token **en memoria**; refresh token en `localStorage` del subdominio (rotativo + detección de reuso). Es el compromiso estándar de una SPA sin backend propio. La alternativa más fuerte (refresh en cookie `HttpOnly` *host-only* de `cursos.rezon.ar` servida por un proxy PHP en `cursos.rezon.ar/api`) se puede dejar para después.
- Defensa contra XSS en la app de cursos, que es lo que más importa en cualquiera de las tres: **CSP estricta** en `cursos-publico/.htaccess` (`script-src 'self'` más la IFrame API de YouTube, `frame-src` sólo los reproductores de YouTube y Vimeo, §6.3), nada de `dangerouslySetInnerHTML` con texto de creadores (si hace falta formato, Markdown sanitizado), y el video en un iframe de otro origen.

**Recomendación:** **C**. Si hay apuro por lanzar, **B con un JWT de alcance `cursos` y vida corta** como puente de una semana, sabiendo que después se migra a C.

---

## 2. Cómo encaja la venta

### 2.1 Lo que se reusa tal cual

El circuito de productos ya tiene todo lo que pide un curso pago:

- Producto en la página/linktree: fila de `links` dentro de un grupo `productos`, con su fila en `digital_products` (`migration_productos_digitales.sql`, `api/lib/ProductosDigitales.php`).
- Checkout: `api/public/comprar-producto.php` → `CompraProductoHandler::comprar` (`api/handlers/CompraProductoHandler.php:32`): crea la orden (`OrdenesDeProductos::crear`), pide el token OAuth del vendedor (`Cobros::tokenDelEvento`), calcula la comisión de Rezon (`Comision::sobre`, sólo si la página admite split) y crea la preferencia (`MercadoPago::crearPreferencia` con `comision` = `marketplace_fee`). **Mismas comisiones, mismo circuito**, como pide Cristian.
- Aviso de pago: `api/public/aviso-pago-producto.php` → `CompraProductoHandler::aviso` → `OrdenesDeProductos::acreditarPago` (`api/lib/OrdenesDeProductos.php:708`), idempotente por `mp_payment_id` único.
- Conciliación por cron de los avisos perdidos (`OrdenesDeProductos::sinConciliar`, `api/entradas/conciliar.php`).
- Panel de ventas del organizador (`OrdenesDeProductos::ventas`, `api/productos/ventas.php`), Excel, mails (`CorreoProductos`).
- Cargos al comprador: hoy `CargosAlComprador` sólo se aplica a entradas (`migration_cargos_al_comprador.sql` toca `event_ticketing` y `ticket_orders`). Si se quiere para cursos, es la misma decisión que para productos (§10).

### 2.2 Lo que hay que agregar

1. **Tipo `curso`** en `digital_products.tipo` (`ENUM('digital','fisico')` → `ENUM('digital','fisico','curso')`, `MODIFY` idempotente). Un curso no tiene archivo: hay que ajustar `ProductosDigitales::CONDICION_EN_VENTA` (hoy exige `archivo_ruta` a todo lo que no sea físico) y **auditar cada `tipo !== 'fisico'`** (p. ej. `OrdenesDeProductos::ventas`, `:456`, que separa digitales de físicos) para que un curso no termine tratado como descarga.
2. **Comprar logueado.** `product_orders` identifica a quien compra por email, sin `user_id`, y Rezon no verifica emails: si el acceso se diera "al usuario con ese email", cualquiera podría registrarse con el email de otra persona y quedarse con su curso. Propuesta:
   - En la página pública, el botón "Comprar curso" exige sesión de rezon.ar (si no hay, login/registro y vuelve).
   - `product_orders.user_id` (nueva, NULL para todo lo que ya existe). El checkout lo completa desde el JWT, **no desde el cuerpo del pedido**.
   - Respaldo: el mail de compra trae el link con el token de la orden (ya existe: `token_hash`/`token_cifrado`); abrirlo logueado **vincula** el acceso a esa cuenta (el mail prueba la casilla). Sirve también para regalar un curso.
3. **Otorgar el acceso al acreditar.** En `OrdenesDeProductos::acreditarPago`, dentro de la transacción que ya existe (como hoy se descuenta el stock de un físico, `:719–735`): si el producto es un curso, `INSERT … ON DUPLICATE KEY` en `course_access` con `origen='compra'`, `product_order_id`, `vence_en` según la política del curso. Idempotente por `product_order_id` único. Cursos gratis: el mismo acceso sin pago (ya existe `pedirGratis`, con su límite por IP/email).
4. **Entrar al curso**: la página de "gracias" de Rezon y el mail llevan a `https://cursos.rezon.ar/c/<slug>`; ahí el SSO (§1.3 C) identifica a la persona y la API de cursos mira `course_access`.

### 2.3 Devoluciones y contracargos: quitar el acceso

Estado actual, que importa más para cursos que para entradas:
- `Devoluciones` (`api/lib/Devoluciones.php`, `migration_devoluciones.sql`) sólo existe para **entradas** (`ticket_orders`), detrás de `DEVOLUCIONES_HABILITADAS`. Los productos no tienen devolución desde el panel.
- **Nadie detecta** una devolución hecha desde el panel de Mercado Pago ni un contracargo: `registrarPago` corta con "ya estaba pagada" y el aviso se ignora (`OrdenesDeProductos.php:760`; lo mismo documentado en `docs/ANALISIS-DEVOLUCIONES.md:26,151`). Para un curso eso significa: **el alumno recupera la plata y conserva el acceso**.

Propuesta (MVP):
1. Aviso y conciliación de productos también procesan órdenes `pagada`: si Mercado Pago informa `status = refunded`, `charged_back` o `transaction_amount_refunded > 0` (`MercadoPago.php:284` ya lo lee), se registra en la orden (`product_orders.mp_estado`, `devuelto`) y se **revoca** el acceso (`course_access.revocado_en`, `motivo_revocacion`). Nunca se borra la fila.
2. Conciliación periódica de órdenes de cursos pagadas en los últimos 180 días (el plazo de devolución de MP según `Devoluciones::DIAS_MAXIMOS`), en tandas chicas para no castigar el cron.
3. `in_mediation` (reclamo abierto): **decisión de Cristian** (§10) si se suspende el acceso o sólo se avisa.
4. Devolución pedida desde el panel de Rezon para cursos: reusar el diseño de `Devoluciones` (reembolso con el token del vendedor, tope en el neto) en una fase posterior; al aprobarse, la misma revocación.
5. Aviso al organizador (mail/push) cuando se revoca un acceso por contracargo.

Con el acceso revocado, la API deja de devolverle las lecciones y los materiales (§6.7): lo ya visto no se puede "devolver". Ojo: si el creador usa YouTube no listado o Vimeo Free, quien guardó el link del video lo sigue pudiendo ver fuera de Rezon; con Vimeo restringido a `cursos.rezon.ar`, no.

Riesgo legal a revisar (no es técnico): el **derecho de arrepentimiento** de compras a distancia (Ley 24.240, art. 34; "botón de arrepentimiento", Res. SCI 424/2020) y cómo aplica a contenido digital ya consumido. **[SIN CONFIRMAR]**: consultar con quien asesore a Rezon y reflejarlo en los términos del curso.

---

## 3. Backend: dentro de `api/` o un servicio aparte

**Recomendación: dentro de `api/`, misma base MariaDB.** Motivos:

- **Hostinger compartido** no permite correr un proceso propio (Node, un PHP-FPM aparte, colas). Un "servicio aparte" sería, en la práctica, otra carpeta PHP en el mismo hosting con otra base: misma infraestructura, el doble de mantenimiento.
- **Transacción única**: el pago se acredita y el acceso se otorga en la misma transacción (§2.2.3). Con dos bases eso se convierte en un sistema distribuido (reintentos, duplicados, accesos huérfanos), justo en el circuito del dinero.
- Se reusan `MercadoPago`, `Cobros`, `Comision`, `Mailer`/`CorreoProductos`, `PageAccess` (quién administra la página creadora), `OAuth`, `FakePdo`, `IntegracionTestCase`, la verificación de esquema de `deploy.sh` y el CI.
- "No sobrecargar rezon.ar" se resuelve en el **frontend** (bundle propio) y en el **video** (en la cuenta de cada creador, nunca en Hostinger). La API de cursos son pedidos JSON chicos; lo pesado nunca pasa por PHP.

Organización propuesta, siguiendo el patrón actual (`Api::run([...])`):
```
api/cursos/                 endpoints del alumno (token OAuth con alcance 'cursos')
  mis-cursos.php  curso.php  leccion.php  progreso.php  material.php  video-roto.php
api/cursos/admin/           endpoints del creador (JWT de rezon.ar + PageAccess)
  cursos.php  modulos.php  lecciones.php  verificar-video.php  alumnos.php
api/cursos/revisar-videos.php  cron diario: oEmbed de las lecciones publicadas (§6.5)
api/handlers/CursosHandler.php, CursosAdminHandler.php
api/lib/Cursos.php, AccesosACursos.php, ProgresoDeCursos.php
api/lib/Video/ProveedorDeVideo.php, YouTube.php, Vimeo.php   (validar, normalizar, verificar; §6.2)
api/tests/Unit/Cursos*Test.php, api/tests/Integration/Cursos*Test.php
```
El editor del curso (crear módulos, pegar los links de los videos y probarlos) conviene que viva en **cursos.rezon.ar/admin**, no en el panel de rezon.ar, para que el bundle de rezon.ar no crezca; desde el panel de Rezon sólo se crea el producto "curso" y un link "Editar contenido".

Si algún día hace falta separar (por carga), el corte natural es mover `api/cursos/` a otro hosting manteniendo la base; nada del diseño lo impide.

---

## 4. Frontend de cursos

### 4.1 Stack
React 18 + React Router 7 + Vite 6 + Tailwind 3 + lucide-react, **las mismas versiones** que `frontend/package.json`, para que mover código entre las dos apps sea copiar. Reproductor: los embebidos oficiales de YouTube (IFrame API, cargada por `<script>`, sin npm) y Vimeo (paquete `@vimeo/player`, **única dependencia nueva**, a justificar en su PR; alternativa sin npm: cargar su script), detrás de un componente `Reproductor` con dos adaptadores (§6.3). Tests con Vitest + Testing Library como en `frontend/`.

### 4.2 Estructura
```
cursos/                       app nueva, package.json y package-lock propios
  index.html  vite.config.js  tailwind.config.js  .env.example  .env.production.example
  src/
    main.jsx  App.jsx
    auth/        PKCE, vuelta del OAuth, refresh, logout
    api/         cliente fetch (Bearer, reintento con refresh)
    pages/       MisCursos, Curso, Leccion, Admin/*
    components/  Reproductor, Temario, BarraDeProgreso, Materiales
  tests/
cursos-publico/.htaccess      rewrite SPA, cache de assets, CSP estricta (como carcajada-publico/)
compartido/                   (opcional) preset de Tailwind con colores/fuentes de Rezon, utilidades sin dependencias
```
**¿Monorepo con workspaces?** No en la primera fase. Convertir el repo a npm workspaces cambia el `package-lock`, el `npm ci` del CI y de `deploy.sh`, y mueve dependencias del frontend que hoy anda: mucho riesgo para poco beneficio. Alcanza con una carpeta `compartido/` importada por alias (`resolve.alias` + `server.fs.allow` en cada `vite.config.js`): cada build sólo empaqueta lo que importa, así que **no engorda el bundle de rezon.ar**. Si `compartido/` crece (componentes de UI, cliente de auth), ahí sí pasar a workspaces.

### 4.3 Build y deploy al subdominio
Pasos que **no se pueden hacer desde el repo** (los hace Cristian en hPanel, antes de mergear):
1. Crear el subdominio `cursos.rezon.ar` con raíz en `public_html/cursos` (igual que Carcajada) y su SSL. **[SIN CONFIRMAR]**: verificar en hPanel cuál es la carpeta real de Carcajada.
2. Registrar `https://cursos.rezon.ar/auth/vuelta` como cliente OAuth (lo hace la migración).

Cambios en `deploy.sh` (que no rompen el deploy actual):
- Variable `REMOTE_CURSOS="$REMOTE_ROOT/cursos"` y `CURSOS_DIR="$PROJECT_DIR/cursos"`.
- `--only` acepta `cursos`; `hacer_cursos()` es verdadero sin `--only` **y sólo si existe `cursos/`** (así el script sigue igual hasta que la app exista).
- Tests: `( cd cursos && npm test --silent )` en el bloque de tests, con la misma regla que el frontend.
- Build: `npm run build` en `cursos/`, con la misma salvaguarda de `localhost:8000` en el bundle.
- Backup: agregar `cursos` al `tar` del predeploy.
- Rsync de `cursos/dist/` a `$REMOTE_CURSOS/` **con `--delete`** (la carpeta es sólo del build, a diferencia de la raíz) + `cursos-publico/.htaccess`.
- Limpieza de bundles viejos: el bloque actual sólo mira `$REMOTE_ROOT/assets`; con `--delete` en cursos no hace falta otro.
- Verificación: `comprobar "cursos" "https://cursos.rezon.ar/" 200`. **Agregarla recién cuando el subdominio exista**, si no, el deploy termina en error.
- `public_html/cursos` también queda accesible como `rezon.ar/cursos/`: en el `.htaccess` de la raíz conviene redirigirlo al subdominio (o dejarlo, es inofensivo).
- CI (`.github/workflows/ci.yml`): un job `cursos` igual al de `frontend`, con su propio umbral de cobertura.
- `deploy-auto.sh` no cambia: sigue llamando a `deploy.sh`.

---

## 5. Modelo de datos

### 5.1 Entidades
- **Curso** (`courses`): pertenece a una **página** (`page_id`, el creador es la página, igual que productos y eventos; quién lo puede editar lo dice `PageAccess::canManage`), se vende con un **producto** (`product_id` → `digital_products.id`, uno a uno; NULL mientras es borrador). Política de vencimiento: `acceso_dias` (NULL = de por vida).
- **Módulo** (`course_modules`) → **Lección** (`course_lessons`): tipo `video` / `texto` / `archivo`; `vista_previa` (gratis para quien no compró); el video se guarda como **servicio + id normalizado** (+ el `hash` de Vimeo y el link original), con su estado de verificación (§6.1). Rezon nunca guarda el archivo ni HTML del proveedor.
- **Material** (`course_materials`): archivos descargables por lección o por curso, guardados como los productos digitales (`uploads/privado/…`, `ProductosDigitales::prepararCarpeta`) y servidos sólo con acceso vigente.
- **Acceso** (`course_access`): usuario × curso, origen (`compra`, `gratis`, `regalo`, `manual`), orden que lo originó, `vence_en`, `revocado_en`.
- **Progreso** (`course_progress`): usuario × lección, segundos vistos, completada.
- **Certificado** (`course_certificates`, opcional, fase 2): código verificable público.

### 5.2 Migración propuesta (aditiva e idempotente)
Archivo `migration_cursos.sql` en la raíz, al final de `migraciones.txt`, y `cd api && php tests/esquema.php generar`. **Hay que aplicarla en producción antes de mergear** (si no, `deploy.sh` frena el deploy, `deploy.sh:111–133`).

```sql
-- migration_cursos.sql (BORRADOR: no está en migraciones.txt)

-- 1. Productos: el tipo curso, y quién compró con su cuenta
ALTER TABLE digital_products
    MODIFY COLUMN tipo ENUM('digital', 'fisico', 'curso') NOT NULL DEFAULT 'digital';

ALTER TABLE product_orders
    ADD COLUMN IF NOT EXISTS user_id INT NULL DEFAULT NULL AFTER product_id,
    -- Lo último que informó Mercado Pago de un pago ya acreditado: refunded, charged_back, in_mediation…
    ADD COLUMN IF NOT EXISTS mp_estado VARCHAR(30) NULL DEFAULT NULL AFTER mp_payment_id,
    ADD COLUMN IF NOT EXISTS devuelto DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER mp_estado,
    ADD KEY IF NOT EXISTS idx_producto_orden_usuario (user_id);
-- (FK a users con ON DELETE SET NULL, en un ALTER aparte con DROP FOREIGN KEY IF EXISTS antes, como en migration_ordenes_de_productos.sql)

-- 2. Cursos
CREATE TABLE IF NOT EXISTS courses (
    id             INT AUTO_INCREMENT PRIMARY KEY,
    page_id        INT NOT NULL,
    product_id     INT NULL DEFAULT NULL,
    slug           VARCHAR(120) NOT NULL,
    titulo         VARCHAR(200) NOT NULL,
    descripcion    TEXT NULL,
    portada_url    VARCHAR(500) NULL DEFAULT NULL,
    estado         ENUM('borrador', 'publicado', 'archivado') NOT NULL DEFAULT 'borrador',
    acceso_dias    INT NULL DEFAULT NULL,          -- NULL: de por vida
    certificado    TINYINT(1) NOT NULL DEFAULT 0,
    creado_en      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    borrado_en     TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uniq_curso_slug (slug),
    UNIQUE KEY uniq_curso_producto (product_id),
    KEY idx_curso_pagina (page_id, estado),
    CONSTRAINT fk_curso_pagina FOREIGN KEY (page_id) REFERENCES pages(id),
    CONSTRAINT fk_curso_producto FOREIGN KEY (product_id) REFERENCES digital_products(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_modules (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    course_id  INT NOT NULL,
    titulo     VARCHAR(200) NOT NULL,
    orden      INT NOT NULL DEFAULT 0,
    KEY idx_modulo_curso (course_id, orden),
    CONSTRAINT fk_modulo_curso FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_lessons (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    module_id        INT NOT NULL,
    titulo           VARCHAR(200) NOT NULL,
    tipo             ENUM('video', 'texto', 'archivo') NOT NULL DEFAULT 'video',
    contenido        MEDIUMTEXT NULL,               -- Markdown; se sanea al mostrar
    orden            INT NOT NULL DEFAULT 0,
    vista_previa     TINYINT(1) NOT NULL DEFAULT 0,
    video_proveedor  VARCHAR(20) NULL DEFAULT NULL, -- 'youtube', 'vimeo' (VARCHAR para sumar otros sin migrar)
    video_id         VARCHAR(64) NULL DEFAULT NULL,  -- id normalizado por el backend
    video_hash       VARCHAR(64) NULL DEFAULT NULL,  -- Vimeo: el h= de los links privados/no listados
    video_url        VARCHAR(500) NULL DEFAULT NULL, -- el link como lo pegó el creador
    video_estado     ENUM('sin_verificar', 'ok', 'no_disponible') NULL DEFAULT NULL,
    video_verificado_en TIMESTAMP NULL DEFAULT NULL,
    video_error      VARCHAR(100) NULL DEFAULT NULL, -- último motivo: privado, borrado, dominio…
    duracion_seg     INT NULL DEFAULT NULL,
    KEY idx_leccion_modulo (module_id, orden),
    KEY idx_leccion_video (video_estado, video_verificado_en),  -- para el cron de revisión
    CONSTRAINT fk_leccion_modulo FOREIGN KEY (module_id) REFERENCES course_modules(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_materials (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    course_id       INT NOT NULL,
    lesson_id       INT NULL DEFAULT NULL,
    archivo_ruta    VARCHAR(255) NOT NULL,          -- uploads/privado/cursos/…, sin extensión
    archivo_nombre  VARCHAR(255) NOT NULL,
    archivo_bytes   BIGINT UNSIGNED NOT NULL,
    archivo_tipo    VARCHAR(255) NULL DEFAULT NULL,
    creado_en       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_material_curso (course_id, lesson_id),
    CONSTRAINT fk_material_curso FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    CONSTRAINT fk_material_leccion FOREIGN KEY (lesson_id) REFERENCES course_lessons(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. Accesos y progreso
CREATE TABLE IF NOT EXISTS course_access (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    course_id          INT NOT NULL,
    user_id            INT NOT NULL,
    origen             ENUM('compra', 'gratis', 'regalo', 'manual') NOT NULL,
    product_order_id   INT NULL DEFAULT NULL,
    otorgado_en        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    vence_en           TIMESTAMP NULL DEFAULT NULL,
    revocado_en        TIMESTAMP NULL DEFAULT NULL,
    motivo_revocacion  VARCHAR(30) NULL DEFAULT NULL, -- devolucion, contracargo, manual
    UNIQUE KEY uniq_acceso_orden (product_order_id),
    KEY idx_acceso_usuario (user_id, course_id),
    KEY idx_acceso_curso (course_id, revocado_en),
    CONSTRAINT fk_acceso_curso FOREIGN KEY (course_id) REFERENCES courses(id),
    CONSTRAINT fk_acceso_usuario FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_acceso_orden FOREIGN KEY (product_order_id) REFERENCES product_orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_progress (
    user_id         INT NOT NULL,
    lesson_id       INT NOT NULL,
    segundos_vistos INT NOT NULL DEFAULT 0,
    completada_en   TIMESTAMP NULL DEFAULT NULL,
    actualizado_en  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, lesson_id),
    CONSTRAINT fk_progreso_usuario FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_progreso_leccion FOREIGN KEY (lesson_id) REFERENCES course_lessons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. OAuth: cliente de la casa y alcances
ALTER TABLE oauth_clients
    ADD COLUMN IF NOT EXISTS de_la_casa TINYINT(1) NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS scopes VARCHAR(255) NULL DEFAULT NULL;
ALTER TABLE oauth_tokens
    ADD COLUMN IF NOT EXISTS scope VARCHAR(255) NULL DEFAULT NULL AFTER resource;
-- El cliente 'cursos' con su redirect_uri: INSERT IGNORE.

-- 5. Fase 2: certificados y preguntas en el video (§6.9), en su propia migración
-- CREATE TABLE IF NOT EXISTS course_certificates (id, course_id, user_id, codigo CHAR(16) UNIQUE, emitido_en, …)
-- CREATE TABLE IF NOT EXISTS course_questions (id, lesson_id, segundo, tipo, enunciado, opciones JSON, correcta, explicacion, obligatoria, origen, aprobada)
-- CREATE TABLE IF NOT EXISTS course_answers (user_id, question_id, respuesta, correcta, respondida_en)
```
Notas:
- El `MODIFY` del ENUM es seguro (agrega un valor al final) e idempotente; es el único cambio no puramente aditivo. Reversible mientras no haya filas `curso`.
- "Acceso vigente" = `revocado_en IS NULL AND (vence_en IS NULL OR vence_en > NOW())`.
- `course_lessons` ya no tiene UNIQUE por video: el mismo video puede usarse en dos cursos del creador (por ejemplo, una clase de muestra).
- `course_access` no tiene UNIQUE (curso, usuario) a propósito: una persona puede tener una compra revocada y otra vigente (volvió a comprar). La vigencia se calcula sobre todas sus filas.

---

## 6. Video: lo sube cada creador a su propia cuenta

> **Decisión de Cristian (07/12/2026):** Rezon.ar **no contrata ni paga ningún proveedor de video**. Cada creador usa **su propia cuenta** del servicio que prefiera (YouTube, Vimeo…), sube ahí sus videos y en el editor del curso pega el link de cada lección. Rezon sólo **muestra el video embebido** en `cursos.rezon.ar` y **controla quién puede entrar a la página del curso**. Con esto se descartan la subida de archivos a Rezon, los webhooks de codificación y las URLs firmadas. El relevamiento anterior de proveedores pagos (Mux, Bunny Stream, Cloudflare Stream, Hostinger directo) se puede consultar en el historial de git de este archivo (commit `ee7220e`).

Convenciones: **[CONF]** = visto en la página oficial citada; **[EST]** = estimación propia; **[SIN CONFIRMAR]** = no se pudo verificar en una fuente oficial. Páginas consultadas el 07/12/2026. No se creó ninguna cuenta.

### 6.1 Qué guarda Rezon de cada lección

- `video_proveedor`: `youtube` o `vimeo` (más adelante, otros; ver 6.3).
- `video_id`: el id normalizado (YouTube: 11 caracteres `[A-Za-z0-9_-]`; Vimeo: el número).
- `video_hash`: sólo Vimeo, el `h=` de los links privados/no listados (`vimeo.com/123456/abcdef` o `player.vimeo.com/video/123456?h=abcdef`), que hace falta para embeberlos.
- `video_url`: el link tal como lo pegó el creador, para mostrárselo de vuelta.
- `video_estado` (`sin_verificar`, `ok`, `no_disponible`), `video_verificado_en`, `video_error` (último motivo) y `duracion_seg`.

**Nunca** se guarda ni se muestra HTML que venga del proveedor: el `<iframe>` lo arma siempre el frontend a partir de `proveedor + id (+ hash)`, con un `src` de una lista fija de hosts. Así un link malicioso no puede meter código en `cursos.rezon.ar`.

### 6.2 Backend: validar y normalizar el link

`api/lib/Video/ProveedorDeVideo.php` (interfaz) con una clase por servicio (`YouTube.php`, `Vimeo.php`):

| Método | Qué hace |
|---|---|
| `reconoce(string $url): bool` | Sólo `https://`, host exacto de una lista (`youtube.com`, `www.youtube.com`, `m.youtube.com`, `youtu.be`, `youtube-nocookie.com`; `vimeo.com`, `player.vimeo.com`). Nada de comparar con `str_contains`. |
| `normalizar(string $url): array` | Devuelve `['id' => …, 'hash' => …]` o lanza error de validación. YouTube: `watch?v=`, `youtu.be/<id>`, `/embed/<id>`, `/shorts/<id>`, `/live/<id>`. Vimeo: `vimeo.com/<id>`, `vimeo.com/<id>/<hash>`, `player.vimeo.com/video/<id>?h=<hash>`, `vimeo.com/channels/<canal>/<id>`. Listas de reproducción y canales enteros: error con mensaje claro ("pegá el link de un video, no de una lista"). |
| `verificar(id, hash)` | Pide el oEmbed del proveedor desde el servidor (`https://www.youtube.com/oembed?url=…&format=json`, ejemplo citado en [oembed.com](https://oembed.com/) [CONF]; Vimeo `https://vimeo.com/api/oembed.json?url=…` **[SIN CONFIRMAR]**: la página de Vimeo no se pudo leer). Guarda título, miniatura y, si viene, duración. Según la especificación oEmbed, `404` = el proveedor no tiene ese recurso y `401` = es privado [CONF, oembed.com]; qué código devuelve cada proveedor para un video borrado, privado o restringido por dominio está **[SIN CONFIRMAR]**, y Vimeo podría exigir la cabecera `Referer` para videos restringidos a un dominio **[SIN CONFIRMAR]**. Por eso un fallo de oEmbed **no bloquea** guardar la lección: queda `sin_verificar` y la prueba definitiva es la del navegador (6.4). |
| `urlEmbed(id, hash)` | Sólo para el frontend: el `src` canónico (`https://www.youtube-nocookie.com/embed/<id>` o `https://player.vimeo.com/video/<id>?h=<hash>`). |

Las llamadas a oEmbed usan el mismo cliente HTTP con tiempo de espera corto que ya usan los importadores, y nunca se hacen en el pedido del alumno: sólo al guardar la lección y en la revisión periódica (6.5).

**Otros servicios por oEmbed (puerta abierta):** agregar uno es una clase más que implemente la interfaz + su host en la CSP (`frame-src`). Se aceptan sólo los que tienen un patrón de URL de embed conocido, para seguir armando el iframe nosotros; el registro de [oembed.com](https://oembed.com/providers.json) sirve para encontrar el endpoint [CONF], pero **no** se acepta "cualquier proveedor de la lista" porque obligaría a insertar el HTML que devuelven. No entra en el MVP.

### 6.3 Frontend: reproductor con las APIs oficiales

Un componente `Reproductor` con dos adaptadores que exponen lo mismo (`pausar()`, `tiempoActual()`, `irA(seg)`, `onProgreso`, `onFin`, `onError`):

- **YouTube — [IFrame Player API](https://developers.google.com/youtube/iframe_api_reference)** [CONF]: se carga `https://www.youtube.com/iframe_api` (sin dependencia npm). Métodos `pauseVideo()`, `seekTo(seconds, allowSeekAhead)`, `getCurrentTime()`; eventos `onReady`, `onStateChange`, `onError`. **No hay evento de avance de tiempo**: mientras el estado es "reproduciendo" se consulta `getCurrentTime()` cada ~500 ms. El reproductor tiene que medir **al menos 200 × 200 px** (se recomienda 480 × 270 para 16:9) [CONF]. Host `youtube-nocookie.com` (modo de privacidad mejorada).
- **Vimeo — [Player SDK](https://github.com/vimeo/player.js)** [CONF, README oficial]: eventos `timeupdate` ("generalmente cada 250 ms"), `ended`, `error`, `cuepoint`; métodos `pause()`, `getCurrentTime()`, `setCurrentTime()`, `addCuePoint(time, data)` (precisión "de una décima de segundo"; el README no menciona restricciones por plan). Errores `PrivacyError` / `PasswordError` para videos privados. Se puede usar el paquete npm `@vimeo/player` (oficial, **dependencia nueva a justificar**) o cargar `https://player.vimeo.com/api/player.js`; recomiendo el paquete npm porque se puede simular en Vitest.

**Progreso:** el adaptador informa la posición; la app manda a `api/cursos/progreso.php` cada ~15 s, al pausar y al terminar, guardando la **posición máxima** vista (`course_progress.segundos_vistos`). Lección "completada" al llegar al 95 % o al evento de fin (era 90 %; pedido de Cristian del 10/12/2026). Salvo que el curso lo permita (`courses.permitir_adelantar`), el alumno no puede saltar hacia adelante en una lección que no completó: el reproductor lleva el segundo máximo visto y vuelve a él si aparece más adelante (`cursos/src/video/adelanto.js`); volver atrás, sí. Sirve para "reanudar" y para la barra de avance; **no es una medición a prueba de trampas** (lo informa el navegador), así que no alcanza para un certificado "oficial".

**CSP** de `cursos-publico/.htaccess`: `frame-src https://www.youtube-nocookie.com https://www.youtube.com https://player.vimeo.com`; `script-src 'self' https://www.youtube.com` (más el host del SDK de Vimeo si no se usa el paquete npm). Los hosts exactos que carga la IFrame API además de `www.youtube.com` están **[SIN CONFIRMAR]**: se ajustan mirando la consola con la CSP en modo `Report-Only` antes de activarla.

### 6.4 Prueba en el editor

Al pegar el link, el editor (que vive en `cursos.rezon.ar/admin`, el mismo dominio donde lo van a ver los alumnos) carga el reproductor **ahí mismo**. Si carga y se puede reproducir, la lección queda `ok` y se guarda la duración que informa el reproductor; si da error (privado, borrado, embed deshabilitado, dominio no permitido), se muestra el motivo en castellano y el link a la guía (6.6). Esta prueba es más confiable que el oEmbed del servidor porque pasa por el mismo camino que el alumno.

### 6.5 Lecciones rotas: detectarlas y avisar

Un video puede dejar de verse porque el creador lo borró, lo hizo privado, deshabilitó el embed o cambió los dominios permitidos. Rezon no se entera solo. Dos fuentes:

1. **El reproductor del alumno**: ante `onError` (YouTube) o `error`/`PrivacyError` (Vimeo), el frontend avisa a `api/cursos/video-roto.php` (con el token de cursos, limitado por usuario y lección para que no se use para spamear). La lección pasa a `no_disponible`, el alumno ve "Este video no está disponible por ahora; ya le avisamos al creador" y se sigue el curso.
2. **Revisión periódica** por cron (`api/cursos/revisar-videos.php`, una vez por día, en tandas chicas): oEmbed de cada lección publicada. Como el resultado de oEmbed para videos restringidos por dominio está sin confirmar, un fallo del cron sólo marca `sin_verificar` y **no** dispara aviso por sí solo; el aviso sale cuando lo confirma un reproductor real (punto 1) o la prueba del editor.

Al pasar a `no_disponible`: mail y aviso en el panel al creador (una vez por lección y día), y un indicador en el editor. Cuando el creador arregla el link o el video vuelve a cargar, la lección vuelve a `ok` sola.

### 6.6 Guía para el creador (texto para mostrar en el editor del curso)

> **¿Dónde subo mis videos?**
>
> Rezon no guarda tus videos: los subís a tu propia cuenta de YouTube o Vimeo y acá pegás el link de cada clase. Nosotros los mostramos dentro de tu curso y sólo dejamos entrar a quien lo compró. Elegí según lo que necesites:
>
> **YouTube, como "no listado"** — Gratis.
> - El video no aparece en búsquedas, pero **cualquiera que tenga el link lo puede ver y pasárselo a otros**. Rezon no puede evitarlo.
> - Las reglas de YouTube para sitios que muestran sus videos dicen que **no se puede cobrar por ver un video de YouTube dentro de otra página** ([políticas para desarrolladores de YouTube, §III.F.3](https://developers.google.com/youtube/terms/developer-policies)). Por eso **usalo para cursos gratis o para las clases de muestra**, no para las clases de un curso pago.
> - Cómo: al subirlo, en "Visibilidad", elegí **No listado** y dejá activada la opción de permitir que se inserte en otros sitios.
>
> **Vimeo gratis (Free)** — Gratis.
> - Tenés **3 GB** para videos privados o para mostrar en otras páginas, y **1 TB por mes** de reproducción (más o menos 900 horas de video vistas por mes entre todos tus alumnos).
> - **No permite elegir en qué sitios se puede ver** tu video: igual que en YouTube, quien consiga el link lo puede ver.
> - Si Vimeo permite usarlo para un curso que se vende: **no lo pudimos confirmar**. Revisá las condiciones de Vimeo antes de usarlo para un curso pago.
> - ([Planes de Vimeo](https://help.vimeo.com/hc/en-us/articles/12425432033937-About-Vimeo-plans), consultado el 07/12/2026.)
>
> **Vimeo Core o superior — recomendado para cursos pagos**
> - Te deja decir que **tu video sólo se vea dentro de cursos.rezon.ar**: si alguien copia el link y lo abre en otro lado, no se reproduce.
> - Precios con pago anual (Vimeo, 28/10/2026): Creator USD 9 por mes (no tiene esta opción), **Core USD 24,50 por mes** (500 GB, 2 TB por mes de reproducción), Professional USD 71 por mes (7 TB, 2 TB por mes). Pagando mes a mes, el precio no lo pudimos confirmar.
> - Cómo dejar tu video sólo para Rezon:
>   1. Entrá a tu **Biblioteca** en Vimeo, abrí el video y tocá **Compartir**.
>   2. En **Privacidad**, fijate que esté activado **"Embeddable"** (que se pueda insertar).
>   3. Abajo, entrá a **Insertar (Embed)**.
>   4. En **"¿Dónde se puede insertar?"** elegí **Dominios específicos** y escribí `cursos.rezon.ar`; tocá **+**. Se guarda solo.
>   5. Volvé acá y pegá el link del video. Si en la vista previa se reproduce, está todo bien.
>
> **Para tener en cuenta, uses lo que uses**
> - **No borres ni hagas privado** un video que está en un curso: tus alumnos dejan de verlo. Si pasa, te avisamos por mail.
> - Si cambiás la privacidad o los dominios permitidos en Vimeo, volvé a abrir la lección acá para comprobar que se sigue viendo.
> - Ningún servicio evita que alguien grabe la pantalla.

Fuentes de la guía y su nivel de confirmación: YouTube §III.F.3 [CONF en el relevamiento del 27/11/2026, mismo enlace]. Vimeo Free 3 GB / 1 TB y "sin privacidad por dominio" [CONF] ([About Vimeo plans](https://help.vimeo.com/hc/en-us/articles/12425432033937-About-Vimeo-plans)). Precios [CONF, pago anual] ([blog de Vimeo, 28/10/2026, act. 06/11/2026](https://vimeo.com/blog/post/update-on-vimeo-plans)); pago mensual **[SIN CONFIRMAR]**. Paso a paso y "Specific domains (available on Core, Professional, Studio, and Enterprise plans)", hasta 50 dominios, sin comodines [CONF] ([How to embed my video](https://help.vimeo.com/hc/en-us/articles/12426259908881-How-to-embed-my-video)); los nombres de los botones en la interfaz en castellano **[SIN CONFIRMAR]** (la ayuda está en inglés). Uso comercial en Free **[SIN CONFIRMAR]**: los términos no lo prohíben expresamente en lo leído, pero la [política de uso de planes](https://vimeo.com/legal/policies/plan-usage) dice que las cuentas usadas por una empresa u organización deben usar un plan "de empresa", y el blog dice que esas cuentas pasan a Studio; si un creador individual que vende un curso entra en esa categoría no está claro. 1 TB ≈ 900 h vistas es [EST] (~1,1 GB por hora a ~2,5 Mbps). "1 TB/mo managed" se mide sobre videos embebibles y no públicos [CONF].

### 6.7 Cómo queda la protección

- Rezon controla **la página del curso**: la API sólo devuelve `proveedor + id (+ hash)` de una lección si el acceso está vigente (o si la lección es de vista previa). Con el acceso revocado o vencido, la página no carga.
- **Límite real**: el id del video llega al navegador del alumno (no hay forma de embeber sin eso). Con **YouTube no listado o Vimeo Free**, quien tenga el link lo ve fuera de Rezon y lo puede compartir, aunque se le revoque el acceso. Con **Vimeo Core+ y dominio restringido**, el link no se reproduce fuera de `cursos.rezon.ar`, que sí controla quién entra.
- La protección depende de cómo configure el creador su cuenta: Rezon no la puede forzar, sólo comprobarla (6.4) y explicarla (6.6).
- Marca de agua sobre el reproductor: **se descarta**; tapar el reproductor de YouTube choca con sus políticas (ver §9) y en Vimeo dependería del plan del creador.
- Ninguna opción evita una grabación de pantalla.

### 6.8 Costo para Rezon

**USD 0 de video** [EST]: almacenamiento, codificación y ancho de banda los paga (o no) cada creador en su cuenta. Lo único nuevo del lado de Rezon son pedidos JSON chicos (progreso cada ~15 s por alumno mirando) y el cron de revisión diario. En el escenario de 500 alumnos × 10 h/mes y ~7 viendo a la vez (pico ~35), son del orden de 0,5–2,5 pedidos por segundo al progreso [EST]: nada para Hostinger.

### 6.9 Preguntas dentro del video (fase 2)

**Quiz en minutos fijos** (sin IA). El creador marca en el editor "en el minuto 3:20, esta pregunta" (opción múltiple o verdadero/falso, con explicación y si es obligatoria). En la clase:

1. **Vimeo**: `addCuePoint(segundo, {pregunta: id})` y el evento `cuepoint` [CONF, README de player.js]; `timeupdate` como respaldo.
2. **YouTube**: no hay *cue points* en la IFrame API; se usa la consulta periódica de `getCurrentTime()` (6.3) y se dispara al cruzar el segundo (±0,5 s).
3. Al llegar: `pause()` / `pauseVideo()`, se muestra la pregunta **al lado o debajo del reproductor** (no encima: ver el riesgo de YouTube en §9), se responde, se muestra la explicación y se reanuda. Si el alumno adelanta más allá de una pregunta obligatoria sin responder, `setCurrentTime` lo vuelve al punto de la pregunta. **Sólo en Vimeo**: en YouTube las preguntas son siempre opcionales (se pueden saltear), para no condicionar la reproducción a algo más que tocar "play" (§9).
4. La corrección se hace en el backend (`api/cursos/respuesta.php`), así la respuesta correcta no viaja al navegador antes de contestar; se guarda en `course_answers` y suma al avance del curso (y, si se quiere, a la condición para el certificado).

Tablas (fase 2, no van en `migration_cursos.sql` del MVP): `course_questions (id, lesson_id, segundo, tipo, enunciado, opciones JSON, correcta, explicacion, obligatoria, origen ENUM('manual','ia'), aprobada)` y `course_answers (user_id, question_id, respuesta, correcta, respondida_en)`.

> **Implementado (10/12/2026), pedido de Cristian** — `migration_cursos_evaluaciones.sql`, `api/lib/Evaluaciones.php`, `api/handlers/EvaluacionesHandler.php`, `cursos/src/video/placas.js`, `cursos/src/components/alumno/Cuestionario.jsx`, `cursos/src/pages/admin/EditorDePreguntas.jsx`. Diferencias con lo de arriba:
> - La placa aparece en un **panel debajo del reproductor, nunca encima** (decisión de Cristian, 10/12/2026, por los términos de YouTube): el video se pausa con la API en el minuto configurado, el panel aparece debajo, la página se desplaza suave hasta la pregunta y le pasa el foco, y al contestar el video sigue. Vale igual para **Vimeo** (mismo panel en los dos servicios: una sola forma de hacerlo, se ve igual, y no hay que resolver la placa encima en pantalla completa). Se pidió "al lado en escritorio", pero la columna de la lección mide ~615 px (el temario va a la derecha) y con un panel de ~350 px al costado el video quedaba de ~250 px: va debajo en todos los anchos. Verificado en Chromium headless a 360, 390 y 1440 px: sin scroll horizontal, sin pisar el video, la pregunta a la vista al pausar y todo lo que se toca mide al menos 44 px.
> - La placa sigue siendo obligatoria **también en YouTube** (el alumno no la puede saltear adelantando): es lo que pidió Cristian, y es el riesgo que queda abierto en §9.
> - Se detecta con la posición que ya informan los adaptadores (consulta cada 500 ms en YouTube, `timeupdate` en Vimeo): no se usa `addCuePoint`.
> - Además de las preguntas sueltas hay **evaluaciones** (varias preguntas, % mínimo —por defecto 70 %— y cantidad de intentos), como placa obligatoria dentro de un video o como **lección de tipo `evaluacion`**. Sin aprobarla no se abre lo que sigue ni se completa la lección (lo controla la API).
> - **Intentos** (decisión de Cristian, 10/12/2026): se configuran por evaluación; **si el creador no pone cantidad son ilimitados** y el alumno intenta hasta aprobar. Se guarda cada intento y, por alumno, el **mejor puntaje y los intentos usados**, que es lo que ve el creador en la lista de alumnos. Si hay tope y se agota sin aprobar, el creador lo ve ahí y le puede habilitar un intento más. En la base se guarda como `course_quizzes.reintentos` (intentos − 1; `NULL` = ilimitados): la API siempre lo escribe, así que el `DEFAULT 3` de la migración ya aplicada no se usa y no hizo falta cambiarla.
> - **Mostrar la respuesta correcta es una opción de cada pregunta** (decisión de Cristian, 10/12/2026; por defecto, sí): al terminar un intento el alumno ve si acertó, la correcta y la explicación sólo de las preguntas que la tienen activada; el resto sólo cuenta para el puntaje. Es la columna `course_questions.mostrar_correcta`, en `migration_cursos_evaluaciones_2.sql` (la primera migración ya estaba aplicada en producción y no se toca).
> - Tablas: `course_quizzes` (el cuestionario: placa o evaluación), `course_questions`, `course_quiz_attempts` (cada intento con sus respuestas y puntaje) y `course_quiz_extra_attempts`. El tipo de pregunta es `VARCHAR`: sumar uno no pide migración.

**Preguntas generadas con IA sobre la transcripción (opcional).**
- **Origen del texto**: el creador sube el archivo de subtítulos de su video (`.vtt` o `.srt`), que YouTube Studio y Vimeo permiten descargar **[SIN CONFIRMAR el paso a paso de cada uno]**, o lo pega. Rezon **no** descarga el video (no lo tiene) ni transcribe audio: eso requeriría otro servicio pago y queda afuera.
- **Proceso**: el backend manda la transcripción con sus marcas de tiempo a la API de Claude y pide N preguntas con el segundo en que conviene hacerlas (salida estructurada). Las propuestas quedan como **borrador**: el creador las revisa, edita y aprueba; nunca se publican solas.
- **Costo por uso** [EST, con los precios de lista de la API de Anthropic, [pricing](https://platform.claude.com/docs/en/about-claude/pricing), por millón de tokens]: una hora de clase hablada ≈ 9.000–10.000 palabras ≈ **~13.000 tokens de entrada**; 8–10 preguntas ≈ **~1.500 tokens de salida**.
  - Claude Sonnet 5.5 (USD 2 entrada / USD 10 salida): ≈ 0,026 + 0,015 = **~USD 0,04 por hora de video**.
  - Claude Haiku 5.5 (USD 0,10 / USD 0,50): **~USD 0,002 por hora de video**.
  - Los 50 h del escenario de ejemplo: **~USD 2** con Sonnet, una sola vez (más lo que cueste regenerar). Conviene un tope de generaciones por curso y por día.
- Requiere una clave de la API de Anthropic en `api/config.php` (nunca en el repo), con su cuenta y límite de gasto: es una **decisión de Cristian** (§10) porque es un costo de Rezon, aunque chico.

### 6.10 Fuentes

https://developers.google.com/youtube/terms/developer-policies · https://developers.google.com/youtube/iframe_api_reference · https://github.com/vimeo/player.js (README oficial del Player SDK) · https://help.vimeo.com/hc/en-us/articles/12425432033937-About-Vimeo-plans · https://vimeo.com/blog/post/update-on-vimeo-plans · https://help.vimeo.com/hc/en-us/articles/12426259908881-How-to-embed-my-video · https://help.vimeo.com/hc/en-us/articles/12426275096337-Embedding-features-by-plan-type · https://help.vimeo.com/hc/en-us/articles/12426275404305-Bandwidth-on-Vimeo · https://vimeo.com/legal/policies/plan-usage · https://vimeo.com/terms · https://oembed.com/ · https://platform.claude.com/docs/en/about-claude/pricing. No se pudieron leer (la página sólo se arma con JavaScript): https://developer.vimeo.com/player/sdk/reference y https://developer.vimeo.com/api/oembed/videos.

---

## 7. MVP y lo de después

**MVP (lo mínimo para vender un curso con video):**
- Producto tipo curso en la página/linktree, compra logueada, mismo checkout y comisión.
- Acceso al acreditar; revocación por devolución o contracargo detectados (aviso + conciliación).
- SSO OAuth (§1.3 C) y logout.
- `cursos.rezon.ar`: mis cursos, temario, lección con video embebido de YouTube o Vimeo, lecciones de texto, materiales descargables, progreso por lección medido con las APIs de los reproductores (reanudar, completada al 95 %, sin adelantar).
- Editor para el creador en `cursos.rezon.ar/admin`: curso → módulos → lecciones, ordenar, pegar el link del video (validado, normalizado y probado en el mismo editor), guía de YouTube/Vimeo (§6.6), vista previa gratuita, publicar.
- Lecciones rotas: aviso desde el reproductor + revisión diaria por oEmbed, mail al creador (§6.5).
- Límite de tamaño en los materiales descargables, para que nadie suba los videos como "material" a Hostinger.
- Lista de alumnos del curso para el creador (con export, reusando `Excel`).
- Mails: "ya tenés tu curso" con el link (reusa `CorreoProductos`/`Mailer`).
- Vencimiento del acceso (`acceso_dias`) — sale casi gratis con el modelo.

**Fase 2:** preguntas dentro del video en minutos fijos (pausa, pregunta, sigue; §6.9), que pueden ser requisito para el certificado; certificados PDF con código verificable; comentarios/preguntas por lección con moderación del creador; cupones (sirven también para entradas y productos: conviene diseñarlos genéricos); devoluciones desde el panel para cursos; métricas de avance para el creador. **Opcional:** propuestas de preguntas generadas con IA sobre la transcripción que sube el creador (~USD 0,04 por hora de video con Claude Sonnet 5.5, §6.9). Se descarta la marca de agua sobre el reproductor (§6.7).

**Fase 3:** suscripción (acceso a todos los cursos de una página por mes: Mercado Pago tiene suscripciones —*preapproval*— pero hay que confirmar si admite `marketplace_fee` en el modelo marketplace **[SIN CONFIRMAR]**); bundles de cursos; drip (lecciones que se liberan por fecha); clases en vivo; más servicios de video por oEmbed (§6.2).

---

## 8. Esfuerzo estimado por fase

Días de desarrollo de una persona con este repo, incluidos tests unitarios + integración (definición de "hecho" de `CLAUDE.md`). No incluye la prueba en sandbox de Mercado Pago ni la carga de contenido.

| Fase | Contenido | Días |
|---|---|---|
| 0. Preparación | Decisiones de §10, subdominio + SSL en hPanel, esqueleto de `cursos/` y cambios de `deploy.sh`/CI con un "hola mundo" desplegado (ya no hay cuenta de proveedor de video que abrir) | 2 |
| 1. SSO | Cliente de la casa, alcances y `resource`, revocación, reuso de refresh, auth en cursos (PKCE), tests de cada camino | 4–5 |
| 2. Modelo y venta | Migración, tipo curso en productos (y auditoría de `tipo !== 'fisico'`), compra logueada, `user_id`, acceso al acreditar, vínculo por mail, detección de devoluciones/contracargos y revocación, tests de integración del circuito | 6–8 |
| 3. Video y editor | Validación y normalización de links YouTube/Vimeo con tests de cada formato (1–1,5), verificación por oEmbed + cron de revisión + aviso de lección rota (1,5–2), editor de curso/módulos/lecciones con prueba del video y la guía (2–2,5), materiales con límite de tamaño (0,5) | 5–6 |
| 4. App del alumno | Mis cursos, temario, `Reproductor` con adaptadores YouTube/Vimeo y sus tests, progreso, materiales, CSP (probada en `Report-Only`), mails | 5–7 |
| **MVP** | | **22–28** |
| 5. Fase 2 | Preguntas en minutos fijos con las dos APIs (4–5), certificados (2–3), comentarios (3–4), cupones genéricos (3–4), devoluciones de cursos (3); opcional: preguntas con IA sobre la transcripción (3–4) | 15–19 (+3–4) |
| 6. Fase 3 | Suscripciones (6–10, depende de lo que confirme Mercado Pago), drip (2), bundles (2–3) | 10–15 |

De dónde sale la baja del MVP: la fase 3 pasa de 7–9 a 5–6 días porque desaparecen la subida directa al proveedor, el webhook de codificación y las URLs firmadas; queda validar links, verificarlos y avisar cuando se rompen. La fase 0 pierde la cuenta del proveedor. La fase 4 no cambia: lo que se ahorra en firmar URLs se gasta en manejar dos reproductores.

---

## 9. Riesgos

| Riesgo | Impacto | Mitigación |
|---|---|---|
| Acceso que sobrevive a una devolución/contracargo | El alumno recupera la plata y sigue viendo el curso; el organizador pierde | Detección en aviso + conciliación es parte del MVP (§2.3) |
| Curso entregado a quien no lo pagó (email sin verificar) | Robo de un curso pago | Compra logueada + vínculo por link del mail (§2.2.2) |
| XSS en cursos.rezon.ar | Con la opción B o A, toma de la cuenta de Rezon | Opción C (token con alcance), CSP, sin HTML de creadores sin sanear |
| **Términos de YouTube sobre contenido pago embebido** (§III.F.3: no cobrar por ver un video en un reproductor embebido; y, según la lectura del 07/12, tampoco condicionar la reproducción a algo más que tocar "play" ni tapar o modificar el reproductor, **[SIN CONFIRMAR el texto exacto]**) | Google puede bloquear los embeds en `cursos.rezon.ar`; reclamo por usar su reproductor en un producto pago | Guía que dice "YouTube sólo para cursos gratis o clases de muestra" (§6.6); **propuesta**: el editor no acepta links de YouTube en lecciones de cursos pagos que no sean de vista previa (decisión de Cristian, §10); las preguntas sobre el video (implementadas el 10/12/2026, §6.9) se muestran en un panel **debajo del reproductor, nunca encima** (decisión de Cristian), así que no se tapa ni se modifica el reproductor de YouTube. **Sigue abierto**: por pedido de Cristian también son obligatorias en YouTube (el video se pausa con la API y no se puede adelantar más allá de una pregunta sin contestar), lo que puede leerse como condicionar la reproducción. Si la revisión legal lo objeta, la salida es hacerlas opcionales sólo en YouTube (un cambio acotado en el vigilante de `placas.js`). Revisión legal de los términos |
| **Video borrado o hecho privado por el creador** | Lección rota: el alumno pagó y no puede ver la clase | Aviso desde el reproductor + revisión diaria por oEmbed; mensaje al alumno y mail al creador (§6.5) |
| **El creador cambia la privacidad del video** (embed deshabilitado, otro dominio, o de "sólo Rezon" a público) | Lección rota, o el curso queda visible fuera de Rezon sin que Rezon se entere | La lección rota se detecta igual que un video borrado; la apertura a público **no** se puede detectar con certeza: se explica en la guía y en los términos del curso que la privacidad del video es responsabilidad del creador |
| **Links compartidos fuera de la plataforma** | Con YouTube no listado o Vimeo Free, quien tiene el link ve el curso sin pagar (también después de una devolución) | Recomendar Vimeo Core+ con dominio restringido para cursos pagos y comprobarlo en el editor (§6.4); términos que lo dejan claro al creador; ninguna opción evita una grabación de pantalla |
| El creador excede el ancho de banda de su plan de Vimeo | Vimeo avisa y, si se repite, puede suspender la cuenta: **los videos dejan de verse en todos los embeds** ([ancho de banda](https://help.vimeo.com/hc/en-us/articles/12426275404305-Bandwidth-on-Vimeo)) | Mencionarlo en la guía (1 TB ≈ 900 h vistas/mes); las lecciones caídas se detectan como rotas |
| XSS por un link o una respuesta de oEmbed | Toma de la sesión de cursos | Validación por host exacto, el iframe lo arma Rezon, nunca se inserta HTML del proveedor (§6.1); CSP con `frame-src` cerrado |
| Video subido a Hostinger como "material" | Disco y ancho de banda de rezon.ar | Límite de tamaño y de tipos en los materiales |
| Migración no aplicada antes de mergear | Deploy frenado (o, peor, código que usa tablas inexistentes) | Aplicarla en producción antes del merge (regla de `CLAUDE.md` y `memory`) |
| Deploy del subdominio antes de crearlo | El post-deploy da error | Agregar la verificación de cursos a `deploy.sh` recién con el subdominio creado |
| Mercado Pago y el `marketplace_fee` en suscripciones | La fase 3 podría no tener comisión automática | Confirmar con la documentación / soporte antes de comprometerla |
| Reembolso proporcional al `marketplace_fee` (riesgo ya conocido de `Devoluciones`) | Rezon devuelve parte de su comisión | Mismo tratamiento que en entradas; medirlo en sandbox (`docs/PRUEBA-DEVOLUCIONES-SANDBOX.md`) |
| Zonas sensibles tocadas | Pagos, OAuth/JWT | Cada PR chico, con tests y revisión explícita |

---

## 10. Decisiones que tiene que tomar Cristian

**Decidido por Cristian (07/12/2026, 09:05):**
- **YouTube en cursos pagos:** se permite. La responsabilidad sobre los términos de YouTube y la privacidad de los videos es del creador; el editor muestra una advertencia y recomienda Vimeo como alternativa.
- **Vencimiento del acceso:** lo elige cada creador por curso; de por vida si no elige (confirmado).
- **Subdominio:** `cursos.rezon.ar` (confirmado).
- **Quién crea cursos:** cualquier página, sin habilitación previa.
- **Comisión de Rezon en cursos:** 2 % (distinta del `PLATFORM_FEE_PERCENT` de entradas), con la opción de **cargos al comprador** igual que en entradas (`CargosAlComprador`): el creador elige si la absorbe o la paga quien compra.

**Decidido por Cristian (09/12/2026):** la **portada** de un curso se sube sí o sí a rezon.ar; no se aceptan links a imágenes de otros sitios. El editor la sube con `api/cursos/admin/portada.php` (misma validación que el resto de las subidas, `UploadHandler`: tipo real por los bytes, imagen entera, hasta 600 KB porque también es la imagen del link y de la vista previa al compartir) y `Cursos::portadaPropia` rechaza al guardar —y oculta al mostrar— cualquier dirección que no sea `UPLOAD_URL/uploads/<archivo>`. Así la CSP de `cursos.rezon.ar` deja `img-src` en rezon.ar (más las miniaturas de YouTube y Vimeo). La limpieza de imágenes huérfanas cuenta `courses.portada_url`.

**Ya decidido (07/12/2026):** el video lo aloja cada creador en su propia cuenta; Rezon no contrata ni paga proveedor de video (§6). Con eso desaparecen las decisiones de proveedor, DRM y límites de horas de video por creador.

**Propuestas por defecto (propuesta, a confirmar):**
1. **Vencimiento del acceso**: lo elige cada creador por curso (`courses.acceso_dias`); **de por vida si no elige**. *Propuesta, a confirmar.*
2. **Subdominio**: `cursos.rezon.ar`. *Propuesta, a confirmar.*

**Las que cuestan plata:**
3. ¿**Cargos al comprador** también en cursos (`CargosAlComprador`)? ¿Misma comisión (`PLATFORM_FEE_PERCENT`, hoy 1,5 % en el ejemplo) o una distinta para cursos?
4. Fase 2, opcional: ¿preguntas con IA? Es el único costo variable que queda del lado de Rezon (~USD 0,04 por hora de video con Claude Sonnet 5.5, §6.9); requiere abrir la cuenta de la API y fijarle un límite de gasto.

**De producto:**
5. **YouTube en cursos pagos**: ¿el editor lo rechaza en lecciones pagas (recomendado, por sus términos, §9) o lo permite con una advertencia y la responsabilidad en el creador?
6. Login: ¿opción C (recomendada) o B como puente para salir antes?
7. ¿Comprar un curso exige cuenta? (Recomendación: sí.)
8. `in_mediation` (reclamo abierto en MP): ¿se suspende el acceso o sólo se avisa al organizador? ¿Devolución parcial = revocar o no?
9. ¿Quién puede crear cursos? ¿Cualquier página o se habilita por página (como hoy otras funciones)?
10. Revisión legal: derecho de arrepentimiento, términos del curso (incluida la responsabilidad del creador sobre la privacidad de sus videos) y los términos de YouTube y Vimeo.
11. ¿Editor en `cursos.rezon.ar/admin` (recomendado, no engorda rezon.ar) o en el panel actual?

---

## Anexo: archivos del repo consultados
`api/JWT.php`, `api/lib/Api.php`, `api/lib/Request.php`, `api/handlers/AuthHandler.php`, `api/lib/OAuth.php`, `api/handlers/OAuthHandler.php`, `migration_oauth.sql`, `api/config.example.php`, `frontend/src/App.jsx`, `frontend/src/utils/carcajada.js`, `carcajada-publico/.htaccess`, `deploy.sh`, `deploy-auto.sh`, `.github/workflows/ci.yml`, `api/lib/ProductosDigitales.php`, `api/lib/OrdenesDeProductos.php`, `api/handlers/CompraProductoHandler.php`, `api/lib/Cobros.php`, `api/lib/MercadoPago.php`, `api/lib/Devoluciones.php`, `migration_productos_digitales.sql`, `migration_ordenes_de_productos.sql`, `migration_productos_fisicos.sql`, `migration_devoluciones.sql`, `migration_cargos_al_comprador.sql`, `database.sql`, `api/lib/Dominio.php`, `api/PageAccess.php`, `docs/ANALISIS-DEVOLUCIONES.md`, `api/lib/importadores/` (cliente HTTP con tiempo de espera, para reusar en oEmbed).
