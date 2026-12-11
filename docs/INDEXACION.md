# Indexación: buscadores y asistentes de IA

Objetivo: que lo público de las **páginas** y los **eventos** de rezon.ar se pueda
leer, indexar y citar desde ChatGPT, Claude, Gemini, Perplexity y los buscadores.

## El problema

Antes de este cambio, `robots.txt`, `sitemap.xml` y `llms.txt` no existían: el
`.htaccess` los mandaba al SPA y devolvían su HTML. Y GPTBot, ClaudeBot,
PerplexityBot y compañía **no ejecutan JavaScript**, así que en cualquier
dirección veían el título genérico y un `<div id="root">` vacío.

## Qué hay ahora

| Dirección | Qué es | Dónde está |
|---|---|---|
| `/robots.txt` | Archivo estático. Nombra uno por uno a GPTBot, OAI-SearchBot, ChatGPT-User, ClaudeBot, Claude-User, Claude-SearchBot, anthropic-ai, Google-Extended, Googlebot, Bingbot, PerplexityBot, Perplexity-User, Applebot y Applebot-Extended, y les deja leer todo lo público. Cierra la API (salvo `/api/uploads/`, las imágenes de `og:image`), `/mcp`, `/oauth/`, cuentas, editor, compras, entradas, descargas, puerta, venta compartida y subidas. Declara el sitemap. | `frontend/public/robots.txt` |
| `/sitemap.xml` | Índice: `sitemap-paginas.xml`, `sitemap-eventos.xml` y `sitemap-productos.xml`, partidos en `-2`, `-3`… cada 10.000 URLs. | `IndexacionHandler::sitemap` |
| `/sitemap-paginas.xml` | Las pantallas del sitio (`/`, `/artistas`, `/asistentes`, `/precios`) y todas las páginas, con `lastmod` = último cambio de la página o de sus links. | |
| `/sitemap-eventos.xml` | Eventos de hoy en adelante (hora de Argentina), con `lastmod`. | |
| `/sitemap-productos.xml` | Productos en venta: ni ocultos, ni borrados, ni cursos en borrador. Los cursos publicados entran acá, por su `/producto/<id>` (en cursos.rezon.ar las páginas de curso piden sesión, no hay nada público que indexar). | |
| `/llms.txt` | Qué es Rezonar, los próximos 300 eventos y todas las páginas, en el formato de llmstxt.org. | `IndexacionHandler::llms` |
| `/llms-full.txt` | Cada página con su descripción, redes y próximos eventos, y cada evento con su descripción. | |
| `/<slug>`, `/evento/<id>` | **HTML del servidor**: título y description propios, canonical, Open Graph, JSON-LD de schema.org y el contenido principal en texto dentro de `#root`. | `frontend/public/index.php` → `api/public/ficha.php` |

Las reglas de reescritura están en `frontend/public/.htaccess` (el que se
despliega con `dist/`) y en la copia de la raíz, `.htaccess`, que tienen que
seguir iguales.

### El HTML del servidor

`index.php` ya armaba los meta tags al compartir. Ahora, para una página o un
evento, le pide a la API (`/api/public/ficha.php?slug=…|dominio=…|evento=…`)
una ficha ya armada y la pone en el HTML inicial:

- `<title>`, `description`, `og:*`, `twitter:*` propios.
- `<link rel="canonical">` sin parámetros (`?utm_source=…` no es otra página).
- JSON-LD:
  - **Evento** → `Event` con `startDate` (con huso `-03:00`), `location`
    (`Place` con la dirección y `geo` si hay coordenadas), `organizer` (la
    página y quienes colaboran), `image` y `offers` (precio, moneda, `url` de
    compra: la ficha si vende por Rezonar, si no el link que cargó quien
    organiza; `availability` InStock/SoldOut cuando vende por acá).
  - **Página** → `ProfilePage` + `Organization` (con `sameAs` de sus redes y
    de su dominio propio) + un `Event` por cada próximo evento que muestra.
- Dentro de `#root`: nombre, descripción, fecha, lugar, precio, links,
  eventos y productos, en HTML semántico. React lo **reemplaza** al montarse
  (`createRoot().render` vacía el contenedor), así que la aplicación no cambia.

**No hay cloaking:** el HTML no depende del User-Agent; una persona y GPTBot
reciben exactamente lo mismo (`docs/verificar-indexacion.sh` lo controla).

Además:

- Las pantallas privadas (`/login`, `/page/…`, `/entrada/…`, `/compra/…`,
  `/venta/…`, etc.) llevan `noindex, nofollow` y no se buscan como página
  (antes `/page/12` buscaba una página llamada "12").
- Una página o evento que la API dice que no existe lleva `noindex`. Sólo si
  lo dice la API con su 404 en JSON: un 404 de Apache (API sin desplegar), un
  500 o un timeout no desindexan una página real.

## Privacidad

Todo sale de `api/lib/FichaPublica.php`, que nombra cada columna (nunca
`SELECT *`). No salen: mails de usuarios ni `email_contacto`, el pixel de Meta,
nada de compras ni de compradores, rutas de archivos de productos, productos
ocultos o borrados, cursos sin publicar. De las redes y los links, sólo
direcciones `http(s)`: `mailto:`, `tel:` y las redes `email` y `whatsapp`
(datos de contacto de una persona) no aparecen en el HTML, el JSON-LD ni
`llms-full.txt`. Lo comprueba `api/tests/Integration/IndexacionTest.php`.

En Rezonar no hay páginas ni eventos "privados" u "ocultos": todo lo que está
en un grupo de eventos es público en la página (igual que en `PublicHandler`).
Los eventos pasados conservan su ficha pero salen de los listados.

## Dominios propios

Un dominio propio (`migration_dominio_propio.sql`) muestra la misma página,
con la **canonical en rezon.ar** (`https://rezon.ar/<slug>`) y el dominio en
`sameAs`. Es la opción segura: el dominio se da de alta a mano en hPanel y
puede estar cargado en la base antes de andar; una canonical a un dominio roto
confunde a los buscadores. Si se prefiere que Google indexe el dominio propio,
habría que cambiar la canonical a `https://<dominio>/` sólo para dominios
verificados (decisión de producto: hoy no hay columna que diga "verificado").

El sitemap lista sólo URLs de rezon.ar.

## Pendiente fuera del código (manual)

1. **Desplegar.** Va con el deploy normal: `dist/` lleva `robots.txt` y el
   `.htaccess` nuevo; la API, `ficha.php`, `sitemap.php` y `llms.php`. No hay
   migraciones. Desplegar API y frontend juntos (no `--only frontend`): sin la
   API nueva, `index.php` cae a la vista previa genérica (no rompe nada, pero
   no indexa).
2. **Verificar** con `docs/verificar-indexacion.sh` (abajo).
3. **Google Search Console:** agregar la propiedad de dominio `rezon.ar`
   (verificación por DNS TXT en Hostinger), enviar `https://rezon.ar/sitemap.xml`
   y pedir indexación de un par de páginas. Probar un evento en
   <https://search.google.com/test/rich-results>.
4. **Bing Webmaster Tools:** importar desde Search Console (o verificar por
   DNS) y enviar el sitemap. Bing alimenta a ChatGPT Search y a Copilot.
   Opcional: IndexNow para avisar cambios al instante.
5. **Cloudflare / firewall de Hostinger:** si hay alguna protección anti-bots,
   confirmar que no bloquea a GPTBot, ClaudeBot ni PerplexityBot (el robots.txt
   no sirve de nada si el firewall les da 403).
6. **carcajada.rezon.ar** recibe el mismo `robots.txt` (va en `dist/`), pero su
   `.htaccess` sirve `index.html` y no `index.php`: no tiene HTML del servidor.

## Verificación

```bash
docs/verificar-indexacion.sh                       # contra https://rezon.ar
docs/verificar-indexacion.sh https://rezon.ar la-sala 123
```

Hace sólo GET a direcciones públicas, como GPTBot y como un navegador, y
controla: tipos y contenido de robots/sitemap/llms, título propio, description,
canonical, og:image, JSON-LD, contenido en `#root`, mismo HTML para los dos, y
`noindex` en `/login`. A mano:

```bash
curl -A GPTBot https://rezon.ar/robots.txt
curl -A ClaudeBot https://rezon.ar/llms.txt
curl -A GPTBot -s https://rezon.ar/<slug> | grep -A1 'ld+json'
```

## Tests

- `api/tests/Unit/Lib/FichaHtmlTest.php` — título, descripción, JSON-LD, cuerpo, escapes (`</script>` en el JSON-LD, `javascript:` en links), datos de contacto fuera.
- `api/tests/Unit/Lib/MapaDelSitioTest.php` — sitemap (XML válido, partes, lastmod) y llms.
- `api/tests/Unit/Handlers/IndexacionHandlerTest.php` — endpoints con FakePdo.
- `api/tests/Unit/Frontend/RobotsTest.php` — interpreta `robots.txt` como RFC 9309: bots nombrados, lo público abierto, lo privado cerrado, y **cada ruta nueva de `App.jsx` tiene que ser pública a propósito o estar cerrada**.
- `api/tests/Unit/Frontend/VistaPreviaTest.php` — `index.php`: JSON-LD, canonical, `#root`, `noindex`, dominio propio, API caída.
- `api/tests/Integration/IndexacionTest.php` — contra MariaDB: nada privado en ficha, sitemap ni llms.
