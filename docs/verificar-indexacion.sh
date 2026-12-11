#!/bin/bash
# Verifica, como lo vería un bot que no ejecuta JavaScript, que rezon.ar
# expone lo público para buscadores e IA (docs/INDEXACION.md).
#
#   docs/verificar-indexacion.sh                         # contra https://rezon.ar
#   docs/verificar-indexacion.sh https://rezon.ar la-sala 123
#   docs/verificar-indexacion.sh http://localhost:8080   # un entorno local
#
# Sólo hace GET de direcciones públicas. Sin slug ni evento, toma el primero
# de cada sitemap. Sale con 1 si algo falla.

set -u
BASE="${1:-https://rezon.ar}"
BASE="${BASE%/}"
SLUG="${2:-}"
EVENTO="${3:-}"
NAVEGADOR='Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126 Safari/537.36'
TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
FALLOS=0

ok()    { printf '  \033[32m✓\033[0m %s\n' "$1"; }
falla() { printf '  \033[31m✗\033[0m %s\n' "$1"; FALLOS=$((FALLOS + 1)); }

# pedir <user-agent> <ruta> <archivo>  → imprime "código content-type"
pedir() {
  curl -s -L --max-time 20 -A "$1" -o "$3" -w '%{http_code} %{content_type}' "$BASE$2"
}

# esperar <descripción> <archivo> <patrón grep -E>
esperar()    { if grep -Eq -- "$3" "$2"; then ok "$1"; else falla "$1"; fi; }
no_esperar() { if grep -Eq -- "$3" "$2"; then falla "$1"; else ok "$1"; fi; }

archivo() {   # archivo <ruta> <content-type esperado> <patrón del comienzo>
  local r; r=$(pedir GPTBot "$1" "$TMP/a")
  case "$r" in
    "200 $2"*) ok "$1 → $r" ;;
    *)         falla "$1 → $r (se esperaba 200 $2)" ;;
  esac
  esperar "$1 empieza bien" "$TMP/a" "$3"
  no_esperar "$1 no es el HTML del SPA" "$TMP/a" '<div id="root"'
}

echo "→ $BASE"
echo
echo "robots.txt, sitemap y llms.txt"
archivo /robots.txt            text/plain       '^# robots.txt de Rezonar'
for bot in GPTBot OAI-SearchBot ClaudeBot Claude-SearchBot PerplexityBot Google-Extended Bingbot; do
  esperar "robots.txt nombra a $bot" "$TMP/a" "^User-agent: $bot\$"
done
esperar "robots.txt declara el sitemap" "$TMP/a" '^Sitemap: https://'
archivo /sitemap.xml           application/xml  '<sitemapindex'
archivo /sitemap-paginas.xml   application/xml  '<urlset'
[ -z "$SLUG" ] && SLUG=$(grep -o '<loc>[^<]*</loc>' "$TMP/a" | sed 's#<loc>##;s#</loc>##' | grep -Ev '/(artistas|asistentes|precios)?$' | head -1 | sed 's#.*/##')
archivo /sitemap-eventos.xml   application/xml  '<urlset'
[ -z "$EVENTO" ] && EVENTO=$(grep -o '/evento/[0-9]*<' "$TMP/a" | head -1 | tr -dc '0-9')
archivo /llms.txt              text/plain       '^# Rezonar'
archivo /llms-full.txt         text/plain       '^# Rezonar'

ficha() {   # ficha <ruta> <tipo schema.org>
  echo
  echo "$1 (como GPTBot)"
  local r; r=$(pedir GPTBot "$1" "$TMP/b")
  case "$r" in 200*) ok "código $r" ;; *) falla "código $r" ;; esac
  no_esperar "título propio (no el genérico)" "$TMP/b" '<title>Rezonar - Crea tu Espacio'
  esperar "meta description" "$TMP/b" '<meta name="description" content="[^"]+'
  esperar "canonical" "$TMP/b" '<link rel="canonical" href="https://'
  esperar "og:image" "$TMP/b" '<meta property="og:image"'
  esperar "JSON-LD $2" "$TMP/b" "\"@type\":\"$2\""
  esperar "contenido en texto dentro de #root" "$TMP/b" '<div id="root"><main'
  esperar "indexable" "$TMP/b" '<meta name="robots" content="index, follow">'

  # Mismo HTML para un navegador: nada de cloaking.
  pedir "$NAVEGADOR" "$1" "$TMP/c" >/dev/null
  if cmp -s "$TMP/b" "$TMP/c"; then ok "un navegador recibe el mismo HTML"; else falla "un navegador recibe otro HTML"; fi
}

if [ -n "$SLUG" ]; then ficha "/$SLUG" Organization; else falla "no hay páginas en el sitemap para probar"; fi
if [ -n "$EVENTO" ]; then ficha "/evento/$EVENTO" Event; else echo; echo "  (no hay eventos próximos en el sitemap; se saltea la ficha de evento)"; fi

echo
echo "Pantallas privadas"
pedir GPTBot /login "$TMP/d" >/dev/null
esperar "/login lleva noindex" "$TMP/d" '<meta name="robots" content="noindex, nofollow">'

echo
if [ "$FALLOS" -eq 0 ]; then echo "Todo bien."; else echo "$FALLOS chequeo(s) fallaron."; exit 1; fi
