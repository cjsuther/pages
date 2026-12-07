#!/bin/bash
#
# Prueba que los rsync de deploy.sh no puedan borrar las carpetas de los
# subdominios que viven dentro de public_html (cursos/, carcajada/).
#
# No toca ningún servidor: arma un "public_html" de mentira en una carpeta
# temporal y le corre rsync local con los mismos flags y filtros que usa
# deploy.sh (deploy-rsync.sh). Además revisa deploy.sh para que todo rsync
# a la raíz siga pasando por FILTROS_RAIZ.
#
#   bash tests/deploy-rsync.sh
#
# Lo corren el CI (job "Deploy") y deploy.sh antes de desplegar.

set -uo pipefail

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# shellcheck source=../deploy-rsync.sh
source "$RAIZ/deploy-rsync.sh"

command -v rsync >/dev/null || { echo "falta rsync"; exit 1; }

TMP=$(mktemp -d "${TMPDIR:-/tmp}/deploy-rsync.XXXXXX")
trap 'rm -rf "$TMP"' EXIT

FALLOS=0
bien()  { echo "  ok  $1"; }
mal()   { echo "  MAL $1"; FALLOS=$((FALLOS+1)); }
existe()   { if [ -e "$1" ]; then bien "$2"; else mal "$2 (no está $1)"; fi; }
no_existe(){ if [ ! -e "$1" ]; then bien "$2"; else mal "$2 (sigue $1)"; fi; }

# Los flags de los rsync de deploy.sh: la raíz va sin --delete (local_flags)
# y sincronizar() con --delete.
FLAGS_RAIZ=(-a --omit-dir-times --no-perms)
FLAGS_SINCRONIZAR=(-a --delete --omit-dir-times --no-perms)

# ------------------------------------------------- un public_html de mentira
armar_servidor() {
  rm -rf "$TMP/public_html" "$TMP/dist" "$TMP/cursos-dist"
  mkdir -p "$TMP/public_html/assets" "$TMP/public_html/api" \
           "$TMP/public_html/cursos/assets" "$TMP/public_html/cursos/.well-known/acme-challenge" \
           "$TMP/public_html/carcajada/assets" "$TMP/public_html/social"
  echo "index de un build anterior" > "$TMP/public_html/index.html"
  echo api     > "$TMP/public_html/api/index.php"
  echo social  > "$TMP/public_html/social/x.png"
  echo cursos  > "$TMP/public_html/cursos/index.html"
  echo salud   > "$TMP/public_html/cursos/salud.json"
  echo viejo   > "$TMP/public_html/cursos/assets/index-viejo.js"
  echo acme    > "$TMP/public_html/cursos/.well-known/acme-challenge/token"
  echo carca   > "$TMP/public_html/carcajada/index.html"
  echo carca   > "$TMP/public_html/carcajada/.htaccess"

  # Lo que genera `npm run build` en frontend/
  mkdir -p "$TMP/dist/assets"
  echo nuevo > "$TMP/dist/index.html"
  echo js    > "$TMP/dist/assets/main-nuevo.js"

  # Lo que deja deploy.sh en cursos/dist (build + .htaccess)
  mkdir -p "$TMP/cursos-dist/assets"
  echo cursos-nuevo > "$TMP/cursos-dist/index.html"
  echo salud        > "$TMP/cursos-dist/salud.json"
  echo js           > "$TMP/cursos-dist/assets/index-nuevo.js"
  echo csp          > "$TMP/cursos-dist/.htaccess"
}

subdominios_intactos() {
  local caso="$1"
  existe "$TMP/public_html/cursos/index.html"     "$caso: cursos/index.html sigue"
  existe "$TMP/public_html/cursos/salud.json"     "$caso: cursos/salud.json sigue"
  existe "$TMP/public_html/carcajada/index.html"  "$caso: carcajada/index.html sigue"
  existe "$TMP/public_html/carcajada/.htaccess"   "$caso: carcajada/.htaccess sigue"
}

echo "frontend -> public_html, como lo hace deploy.sh"
armar_servidor
rsync "${FLAGS_RAIZ[@]}" "${FILTROS_RAIZ[@]}" "$TMP/dist/" "$TMP/public_html/" || mal "rsync falló"
subdominios_intactos "sin --delete"
grep -q nuevo "$TMP/public_html/index.html" && bien "el index de la raíz se actualizó" || mal "el index de la raíz no se actualizó"

echo "frontend -> public_html, si alguien le agrega --delete"
armar_servidor
rsync "${FLAGS_RAIZ[@]}" --delete "${FILTROS_RAIZ[@]}" "$TMP/dist/" "$TMP/public_html/" || mal "rsync falló"
subdominios_intactos "con --delete"

echo "frontend -> public_html, con --delete --delete-excluded (el peor caso)"
armar_servidor
rsync "${FLAGS_RAIZ[@]}" --delete --delete-excluded "${FILTROS_RAIZ[@]}" "$TMP/dist/" "$TMP/public_html/" || mal "rsync falló"
subdominios_intactos "con --delete-excluded"

echo "control: sin FILTROS_RAIZ, --delete sí se lleva cursos/ (el test detecta el problema)"
armar_servidor
rsync "${FLAGS_RAIZ[@]}" --delete "$TMP/dist/" "$TMP/public_html/" || mal "rsync falló"
no_existe "$TMP/public_html/cursos" "sin filtros, cursos/ desaparece"

echo "cursos/dist -> public_html/cursos, con --delete"
armar_servidor
rsync "${FLAGS_SINCRONIZAR[@]}" "${FILTROS_CURSOS[@]}" "$TMP/cursos-dist/" "$TMP/public_html/cursos/" || mal "rsync falló"
existe    "$TMP/public_html/cursos/assets/index-nuevo.js"            "cursos: el bundle nuevo llegó"
no_existe "$TMP/public_html/cursos/assets/index-viejo.js"            "cursos: el bundle viejo se borró"
existe    "$TMP/public_html/cursos/.htaccess"                         "cursos: el .htaccess llegó con el build"
existe    "$TMP/public_html/cursos/.well-known/acme-challenge/token"  "cursos: .well-known (SSL) sigue"
existe    "$TMP/public_html/carcajada/index.html"                     "cursos: carcajada/ no se tocó"
existe    "$TMP/public_html/index.html"                               "cursos: la raíz no se tocó"

# --------------------------------------------------- deploy.sh usa los filtros
echo "deploy.sh"
DEPLOY="$RAIZ/deploy.sh"

grep -q 'source "$PROJECT_DIR/deploy-rsync.sh"' "$DEPLOY" \
  && bien "incluye deploy-rsync.sh" || mal "deploy.sh no incluye deploy-rsync.sh"

for c in cursos carcajada; do
  printf '%s\n' "${FILTROS_RAIZ[@]}" | grep -qx "P /$c/" \
    && bien "FILTROS_RAIZ protege $c/" || mal "FILTROS_RAIZ no protege $c/"
done

# Cada comando de deploy.sh (juntando las líneas que siguen con \) que
# sincroniza a la raíz de public_html tiene que llevar FILTROS_RAIZ.
COMANDOS=$(awk '
  { linea = $0; sub(/^[ \t]+/, "", linea) }
  /\\$/ { actual = actual " " substr(linea, 1, length(linea) - 1); next }
  { print actual " " linea; actual = "" }
' "$DEPLOY")
A_LA_RAIZ=$(echo "$COMANDOS" | grep -E '^ *(rsync|sincronizar) ' | grep -F '$REMOTE_ROOT/"')
if [ -z "$A_LA_RAIZ" ]; then
  mal "no encontré el rsync a la raíz en deploy.sh (¿cambió? actualizá este test)"
else
  SIN_FILTRO=$(echo "$A_LA_RAIZ" | grep -vF '"${FILTROS_RAIZ[@]}"')
  [ -z "$SIN_FILTRO" ] && bien "todo rsync a public_html/ usa FILTROS_RAIZ" \
    || mal "rsync a public_html/ sin FILTROS_RAIZ: $SIN_FILTRO"
fi

echo "$COMANDOS" | grep -E '^ *sincronizar ' | grep -F '$REMOTE_CURSOS/"' | grep -qF '"${FILTROS_CURSOS[@]}"' \
  && bien "el rsync de cursos usa FILTROS_CURSOS" || mal "el rsync de cursos no usa FILTROS_CURSOS"

echo
if [ "$FALLOS" -eq 0 ]; then
  echo "deploy-rsync: todo bien"
  exit 0
fi
echo "deploy-rsync: $FALLOS problema(s)"
exit 1
