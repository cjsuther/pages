#!/bin/bash
#
# Deployment a producción (rezon.ar, Hostinger).
#
#   ./deploy.sh                 despliega API + frontend + cursos
#   ./deploy.sh --dry-run       muestra qué haría, sin tocar el servidor
#   ./deploy.sh --only api      sólo el backend
#   ./deploy.sh --only frontend sólo el frontend (rezon.ar y Carcajada)
#   ./deploy.sh --only cursos   sólo cursos.rezon.ar
#   ./deploy.sh --skip-tests    omite la suite (no recomendado)
#
# Siempre, con cualquier opción, compara la base de producción con el esquema
# que arman las migraciones (api/tests/esquema-esperado.json) y no despliega
# si a producción le falta una tabla o una columna.
#
# Qué NO toca nunca en el servidor:
#   - api/config.php   credenciales de producción
#   - api/uploads/*    imágenes subidas por los usuarios
#   - public_html/cursos y public_html/carcajada desde el rsync de la raíz:
#     son de sus subdominios (deploy-rsync.sh, probado por tests/deploy-rsync.sh)
#
set -uo pipefail

# ----------------------------------------------------------------- parámetros

SSH_HOST="u414051709@195.35.33.1"
SSH_PORT="65002"
# La misma cuenta de Hostinger aloja masrosas; se usa su clave de deploy.
SSH_KEY="$HOME/.ssh/masrosas_deploy"
# Opciones comunes a ssh, rsync y scp. IdentitiesOnly evita que ssh pruebe
# otras claves del agente y el servidor corte por demasiados intentos.
SSH_OPTS="-i $SSH_KEY -o IdentitiesOnly=yes -o BatchMode=yes"
REMOTE_ROOT="/home/u414051709/domains/rezon.ar/public_html"
# Carcajada corre la misma aplicación en su propio subdominio: se le copia el
# mismo build, con su .htaccess.
REMOTE_CARCAJADA="/home/u414051709/domains/rezon.ar/public_html/carcajada"
# cursos.rezon.ar: app aparte (cursos/), con su propio build y su .htaccess.
REMOTE_CURSOS="/home/u414051709/domains/rezon.ar/public_html/cursos"
CURSOS_URL="https://cursos.rezon.ar"
REMOTE_BACKUPS="/home/u414051709/backups"
SITE_URL="https://rezon.ar"

# El `php` por defecto del servidor es 7.2, pero las dependencias piden >=8.1.
REMOTE_PHP="/opt/alt/php83/usr/bin/php"

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
API_DIR="$PROJECT_DIR/api"
FRONTEND_DIR="$PROJECT_DIR/frontend"
CURSOS_DIR="$PROJECT_DIR/cursos"

# FILTROS_RAIZ y FILTROS_CURSOS: qué no puede borrar ni pisar cada rsync.
# shellcheck source=deploy-rsync.sh
source "$PROJECT_DIR/deploy-rsync.sh"

DRY_RUN=0
SKIP_TESTS=0
ONLY=""
# Problemas detectados antes de la verificación final (p. ej. composer).
FALLOS_PREVIOS=0

while [ $# -gt 0 ]; do
  case "$1" in
    --dry-run)    DRY_RUN=1 ;;
    --skip-tests) SKIP_TESTS=1 ;;
    --only)       ONLY="${2:-}"; shift ;;
    -h|--help)    sed -n '2,22p' "$0"; exit 0 ;;
    *)            echo "Opción desconocida: $1"; exit 1 ;;
  esac
  shift
done

if [ -n "$ONLY" ] && [ "$ONLY" != "api" ] && [ "$ONLY" != "frontend" ] && [ "$ONLY" != "cursos" ]; then
  echo "--only acepta 'api', 'frontend' o 'cursos'"; exit 1
fi

hacer_api()      { [ -z "$ONLY" ] || [ "$ONLY" = "api" ]; }
hacer_frontend() { [ -z "$ONLY" ] || [ "$ONLY" = "frontend" ]; }
hacer_cursos()   { [ -d "$CURSOS_DIR" ] && { [ -z "$ONLY" ] || [ "$ONLY" = "cursos" ]; }; }

# ------------------------------------------------------------------- utilidades

VERDE='\033[0;32m'; ROJO='\033[0;31m'; AMARILLO='\033[0;33m'; AZUL='\033[0;34m'; NC='\033[0m'

titulo() { printf "\n${AZUL}=== %s ===${NC}\n" "$1"; }
ok()     { printf "  ${VERDE}✓${NC} %s\n" "$1"; }
aviso()  { printf "  ${AMARILLO}!${NC} %s\n" "$1"; }
morir()  { printf "\n${ROJO}✗ %s${NC}\n" "$1"; exit 1; }

ssh_remoto() { ssh $SSH_OPTS -p "$SSH_PORT" -o ConnectTimeout=15 "$SSH_HOST" "$@"; }

# rsync con las exclusiones comunes. En dry-run agrega -n.
sincronizar() {
  local origen="$1" destino="$2"; shift 2
  local flags=(-az --delete --omit-dir-times --no-perms)
  [ "$DRY_RUN" -eq 1 ] && flags+=(-n -v)
  rsync "${flags[@]}" "$@" -e "ssh $SSH_OPTS -p $SSH_PORT" "$origen" "$SSH_HOST:$destino"
}

# ------------------------------------------------------------------ preliminares

titulo "Preliminares"

[ "$DRY_RUN" -eq 1 ] && aviso "MODO DRY-RUN: no se modifica nada en el servidor"

command -v rsync >/dev/null || morir "falta rsync"
command -v npm   >/dev/null || morir "falta npm"
command -v php   >/dev/null || morir "falta php"
[ -f "$SSH_KEY" ] || morir "falta la clave SSH $SSH_KEY"

ssh_remoto 'echo ok' >/dev/null 2>&1 || morir "no se puede conectar por SSH a $SSH_HOST:$SSH_PORT"
ok "conexión SSH"

RAMA=$(git -C "$PROJECT_DIR" rev-parse --abbrev-ref HEAD 2>/dev/null)
COMMIT=$(git -C "$PROJECT_DIR" rev-parse --short HEAD 2>/dev/null)
ok "rama $RAMA ($COMMIT)"

if [ -n "$(git -C "$PROJECT_DIR" status --porcelain 2>/dev/null)" ]; then
  aviso "hay cambios sin commitear: se desplegará el working tree tal como está"
fi

[ -f "$API_DIR/config.php" ] || morir "falta api/config.php (copiá config.example.php)"

# Antes de tocar nada: que el rsync de la raíz no pueda borrar las carpetas de
# los subdominios (cursos/, carcajada/). Es rsync local contra carpetas
# temporales; corre siempre, también con --skip-tests.
bash "$PROJECT_DIR/tests/deploy-rsync.sh" >/dev/null \
  || morir "tests/deploy-rsync.sh falló: el deploy podría borrar un subdominio"
ok "el rsync de la raíz no toca cursos/ ni carcajada/"

# --------------------------------------------------------- esquema de la base
#
# El 29/9 se subió código que usaba event_records sin haber corrido la
# migración que la crea, y durante 16 horas no se pudo reservar. Los tests no
# lo podían ver: miran el repositorio, no la base de producción. Esto sí.
# No depende de --skip-tests ni de --only: el frontend nuevo también llama a
# la API que ya está arriba.

titulo "Esquema de la base de producción"

ESQUEMA_REAL=$(ssh_remoto "$REMOTE_PHP -- $REMOTE_ROOT" < "$API_DIR/tests/esquema-real.php" 2>/dev/null)
[ -n "$ESQUEMA_REAL" ] || morir "no se pudo leer el esquema de producción"

FALTANTES=$(echo "$ESQUEMA_REAL" | php "$API_DIR/tests/esquema.php" faltantes)
case $? in
  0) ok "producción tiene todas las tablas y columnas que usan las migraciones" ;;
  1) printf "\n${ROJO}  A la base de producción le falta:${NC}\n"
     echo "$FALTANTES" | sed 's/^/    /'
     echo
     echo "  Aplicá esas migraciones (con un backup antes) y volvé a desplegar."
     morir "esquema de producción incompleto; no se despliega" ;;
  *) morir "no se pudo comparar el esquema de producción" ;;
esac

# ------------------------------------------------------------------------ tests

if [ "$SKIP_TESTS" -eq 1 ]; then
  titulo "Tests"
  aviso "omitidos por --skip-tests"
else
  titulo "Tests del backend"
  if [ -x "$API_DIR/vendor/bin/phpunit" ]; then
    # RZ_EXIGIR_BASE: sin MariaDB los tests de integración fallan en vez de
    # saltearse, así un deploy no pasa sin haber probado contra una base real.
    ( cd "$API_DIR" && RZ_EXIGIR_BASE=1 ./vendor/bin/phpunit --no-coverage ) || morir "fallaron los tests de PHP; no se despliega"
    ok "PHPUnit en verde"
  else
    aviso "PHPUnit no instalado (composer install en api/); se omite"
  fi

  titulo "Tests del frontend"
  if [ -d "$FRONTEND_DIR/node_modules" ]; then
    ( cd "$FRONTEND_DIR" && npm test --silent ) || morir "fallaron los tests del frontend; no se despliega"
    ok "Vitest en verde"
  else
    aviso "node_modules ausente (npm install en frontend/); se omite"
  fi

  if hacer_cursos; then
    titulo "Tests de cursos"
    if [ -d "$CURSOS_DIR/node_modules" ]; then
      ( cd "$CURSOS_DIR" && npm test --silent ) || morir "fallaron los tests de cursos; no se despliega"
      ok "Vitest de cursos en verde"
    else
      aviso "node_modules ausente (npm ci en cursos/); se omite"
    fi
  fi
fi

# ------------------------------------------------------------------------ build

if hacer_frontend; then
  titulo "Build del frontend"
  ( cd "$FRONTEND_DIR" && npm run build ) >/dev/null 2>&1 || morir "falló el build"

  [ -f "$FRONTEND_DIR/dist/index.html" ] || morir "el build no generó dist/index.html"

  BUNDLE=$(ls "$FRONTEND_DIR/dist/assets/"*.js 2>/dev/null | head -1)
  [ -n "$BUNDLE" ] || morir "el build no generó ningún bundle JS"

  # Salvaguarda: un bundle apuntando a localhost significa que faltó
  # .env.production y rompería el sitio en producción.
  if grep -q "localhost:8000" "$BUNDLE"; then
    morir "el bundle apunta a localhost: revisá frontend/.env.production"
  fi
  ok "build OK ($(basename "$BUNDLE"))"
fi

if hacer_cursos; then
  titulo "Build de cursos"
  [ -d "$CURSOS_DIR/node_modules" ] || morir "falta cursos/node_modules (npm ci en cursos/)"
  ( cd "$CURSOS_DIR" && npm run build ) >/dev/null 2>&1 || morir "falló el build de cursos"

  [ -f "$CURSOS_DIR/dist/index.html" ] || morir "el build de cursos no generó dist/index.html"
  [ -f "$CURSOS_DIR/dist/salud.json" ] || morir "el build de cursos no incluye salud.json"

  BUNDLE_CURSOS=$(ls "$CURSOS_DIR/dist/assets/"*.js 2>/dev/null | head -1)
  [ -n "$BUNDLE_CURSOS" ] || morir "el build de cursos no generó ningún bundle JS"
  if grep -q "localhost:" "$CURSOS_DIR/dist/assets/"*.js; then
    morir "el bundle de cursos apunta a localhost: revisá cursos/.env.production"
  fi

  # El .htaccess (SPA, CSP y headers) viaja dentro de dist/: así el rsync con
  # --delete lo deja en su lugar en la misma pasada, sin un instante en que el
  # subdominio quede sin CSP.
  cp "$PROJECT_DIR/cursos-publico/.htaccess" "$CURSOS_DIR/dist/.htaccess" \
    || morir "no se pudo copiar cursos-publico/.htaccess"
  ok "build de cursos OK ($(basename "$BUNDLE_CURSOS"))"
fi

# ----------------------------------------------------------------------- backup

if [ "$DRY_RUN" -eq 0 ]; then
  titulo "Backup en el servidor"
  STAMP=$(date +%Y%m%d-%H%M%S)
  ssh_remoto "mkdir -p $REMOTE_BACKUPS && cd $REMOTE_ROOT && tar czf $REMOTE_BACKUPS/rezonar-predeploy-$STAMP.tar.gz \
      --exclude='api/uploads' --exclude='api/vendor' \
      api index.html index.php .vite .htaccess sw.js \$(ls -d cursos 2>/dev/null) 2>/dev/null" \
    && ok "rezonar-predeploy-$STAMP.tar.gz" \
    || morir "no se pudo crear el backup; se aborta"
fi

# -------------------------------------------------------------------------- API

if hacer_api; then
  titulo "Desplegando API"

  # config.php y uploads/ quedan fuera: son estado del servidor.
  # tests/, phpunit.xml y vendor/ no van a producción.
  #
  # Las exclusiones de config van ancladas con /: sin la barra inicial rsync
  # las aplica en cualquier nivel, y se llevó puesto api/entradas/config.php.
  sincronizar "$API_DIR/" "$REMOTE_ROOT/api/" \
    --exclude '/config.php' \
    --exclude '/config_prod.php' \
    --exclude 'uploads/' \
    --exclude 'tests/' \
    --exclude 'phpunit.xml' \
    --exclude '.phpunit.cache/' \
    --exclude 'vendor/' \
    --exclude '.DS_Store' \
    || morir "falló el rsync de la API"
  ok "archivos de la API sincronizados"

  # El .htaccess de uploads sí se despliega (uploads/ está excluido, pero este
  # archivo es configuración nuestra, no contenido del usuario).
  if [ -f "$API_DIR/uploads/.htaccess" ] && [ "$DRY_RUN" -eq 0 ]; then
    scp -q $SSH_OPTS -P "$SSH_PORT" "$API_DIR/uploads/.htaccess" \
      "$SSH_HOST:$REMOTE_ROOT/api/uploads/.htaccess" && ok "endurecido api/uploads/.htaccess"
  fi

  # Dependencias de producción. vendor/ no se sincroniza (vive sólo en el
  # servidor), así que sólo hace falta tocarlo cuando cambió composer.lock.
  #
  # El php de la línea de comandos del servidor es 7.2 y los paquetes piden
  # >=8.1: hay que invocar composer con un binario moderno o falla entero.
  if [ "$DRY_RUN" -eq 0 ]; then
    LOCK_LOCAL=$(md5 -q "$API_DIR/composer.lock" 2>/dev/null || md5sum "$API_DIR/composer.lock" | cut -d' ' -f1)

    # Contra una marca que se escribe recién cuando composer termina bien, y no
    # contra el composer.lock del servidor: ese archivo lo acaba de pisar el
    # rsync de arriba, así que comparado con el local siempre da idéntico y
    # composer no se ejecutaba nunca. Además, si vendor/ desaparece, la marca
    # se va con él y las dependencias se reinstalan solas.
    LOCK_INSTALADO=$(ssh_remoto "cat $REMOTE_ROOT/api/vendor/.composer-lock-md5 2>/dev/null")

    if [ "$LOCK_LOCAL" = "$LOCK_INSTALADO" ]; then
      ok "dependencias sin cambios (composer.lock idéntico)"
    else
      COMPOSER_SALIDA=$(ssh_remoto "cd $REMOTE_ROOT/api && $REMOTE_PHP \$(command -v composer) install --no-dev --optimize-autoloader --no-interaction 2>&1")
      # Sin el $? directo: una tubería devolvería el estado del último comando.
      if [ $? -eq 0 ]; then
        ssh_remoto "echo '$LOCK_LOCAL' > $REMOTE_ROOT/api/vendor/.composer-lock-md5"
        ok "composer install --no-dev"
      else
        aviso "composer falló; vendor/ quedó como estaba:"
        echo "$COMPOSER_SALIDA" | tail -5 | sed 's/^/      /'
        FALLOS_PREVIOS=1
      fi
    fi
  fi
fi

# --------------------------------------------------------------------- frontend

if hacer_frontend; then
  titulo "Desplegando frontend"

  # Sin --delete aquí: en la raíz conviven directorios que no maneja el build
  # (social/, uploads de otras secciones, etc.).
  local_flags=(-az --omit-dir-times --no-perms)
  [ "$DRY_RUN" -eq 1 ] && local_flags+=(-n -v)

  # FILTROS_RAIZ (deploy-rsync.sh) deja afuera las carpetas de los
  # subdominios: public_html/cursos y public_html/carcajada no se tocan acá.
  rsync "${local_flags[@]}" \
    "${FILTROS_RAIZ[@]}" \
    -e "ssh $SSH_OPTS -p $SSH_PORT" \
    "$FRONTEND_DIR/dist/" "$SSH_HOST:$REMOTE_ROOT/" \
    || morir "falló el rsync del frontend"
  ok "dist/ sincronizado"

  # --- Carcajada, el mismo build en su subdominio.
  rsync "${local_flags[@]}" \
    --exclude '.DS_Store' \
    -e "ssh $SSH_OPTS -p $SSH_PORT" \
    "$FRONTEND_DIR/dist/" "$SSH_HOST:$REMOTE_CARCAJADA/" \
    || morir "falló el rsync de Carcajada"

  rsync "${local_flags[@]}" \
    -e "ssh $SSH_OPTS -p $SSH_PORT" \
    "$PROJECT_DIR/carcajada-publico/.htaccess" "$SSH_HOST:$REMOTE_CARCAJADA/.htaccess" \
    || morir "falló el .htaccess de Carcajada"
  ok "carcajada.rezon.ar sincronizado"

  # Los bundles llevan hash en el nombre: los de builds viejos quedan huérfanos.
  if [ "$DRY_RUN" -eq 0 ]; then
    VIGENTES=$(cd "$FRONTEND_DIR/dist/assets" && ls | tr '\n' '|' | sed 's/|$//')
    ssh_remoto "cd $REMOTE_ROOT/assets 2>/dev/null && ls | grep -Ev '^($VIGENTES)$' | xargs -r rm -f" \
      && ok "bundles de builds anteriores eliminados"
  fi
fi

# ----------------------------------------------------------------------- cursos

if hacer_cursos; then
  titulo "Desplegando cursos"

  # Con --delete (sincronizar): public_html/cursos es sólo de este build, así
  # que los bundles viejos se van solos. FILTROS_CURSOS preserva .well-known/.
  sincronizar "$CURSOS_DIR/dist/" "$REMOTE_CURSOS/" "${FILTROS_CURSOS[@]}" \
    || morir "falló el rsync de cursos"
  ok "cursos.rezon.ar sincronizado"
fi

# ----------------------------------------------------------------- verificación

if [ "$DRY_RUN" -eq 1 ]; then
  titulo "Dry-run terminado"
  echo "  No se modificó nada. Quitá --dry-run para desplegar de verdad."
  exit 0
fi

titulo "Verificación post-deploy"

FALLOS=$FALLOS_PREVIOS
comprobar() { # descripción, url, código esperado
  local codigo
  codigo=$(curl -s -o /dev/null -w "%{http_code}" --max-time 20 "$2")
  if [ "$codigo" = "$3" ]; then
    ok "$1 ($codigo)"
  else
    printf "  ${ROJO}✗${NC} %s: esperaba %s, obtuvo %s\n" "$1" "$3" "$codigo"
    FALLOS=$((FALLOS+1))
  fi
}

comprobar "home"                  "$SITE_URL/"                              200
comprobar "páginas recientes"     "$SITE_URL/api/public/recent-pages.php"   200
comprobar "eventos recientes"     "$SITE_URL/api/public/recent-events.php"  200
comprobar "buscador"              "$SITE_URL/api/public/search.php?q=ab"    200
comprobar "página sin slug (400)" "$SITE_URL/api/public/page.php"           400
comprobar "endpoint protegido"    "$SITE_URL/api/pages/index.php"           401
comprobar "carcajada"             "https://carcajada.rezon.ar/"             200
comprobar "carcajada, el QR"      "$SITE_URL/api/public/carcajada-hoy.php"  200
comprobar "cursos"                "$CURSOS_URL/"                            200

# El 200 de arriba no alcanza: el SPA contesta 200 a cualquier dirección, y
# Hostinger también con la carpeta vacía. salud.json sólo existe si el build
# de cursos está arriba (y si nadie borró public_html/cursos).
if curl -s --max-time 20 "$CURSOS_URL/salud.json" | grep -q '"servicio":"cursos"'; then
  ok "cursos, salud.json"
else
  printf "  ${ROJO}✗${NC} cursos: salud.json no responde (¿se borró public_html/cursos?)\n"
  FALLOS=$((FALLOS+1))
fi

if hacer_frontend; then
  BUNDLE_NOMBRE=$(basename "$(ls "$FRONTEND_DIR/dist/assets/"*.js | head -1)")
  comprobar "bundle JS" "$SITE_URL/assets/$BUNDLE_NOMBRE" 200
fi

if hacer_cursos; then
  comprobar "cursos, bundle JS" "$CURSOS_URL/assets/$(basename "$BUNDLE_CURSOS")" 200
fi

# Que ningún archivo de test o backup haya llegado al servidor.
RESIDUOS=$(ssh_remoto "ls $REMOTE_ROOT/api/tests $REMOTE_ROOT/api/phpunit.xml 2>/dev/null" | wc -l | tr -d ' ')
if [ "$RESIDUOS" = "0" ]; then
  ok "no se subieron archivos de test"
else
  printf "  ${ROJO}✗${NC} quedaron archivos de test en el servidor\n"
  FALLOS=$((FALLOS+1))
fi

titulo "Resultado"
if [ "$FALLOS" -eq 0 ]; then
  printf "  ${VERDE}Deploy correcto${NC} — $RAMA ($COMMIT)\n"
  echo "  Backup: $REMOTE_BACKUPS/rezonar-predeploy-$STAMP.tar.gz"
  exit 0
fi

printf "  ${ROJO}$FALLOS comprobación(es) fallaron${NC}\n"
echo "  Para revertir:"
echo "    ssh -i $SSH_KEY -p $SSH_PORT $SSH_HOST 'cd $REMOTE_ROOT && tar xzf $REMOTE_BACKUPS/rezonar-predeploy-$STAMP.tar.gz'"
exit 1
