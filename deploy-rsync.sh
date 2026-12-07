# Filtros de rsync de deploy.sh. Viven aparte para que tests/deploy-rsync.sh
# pueda probarlos de verdad (con rsync, contra carpetas temporales) sin
# desplegar nada. Este archivo sólo define variables: se incluye con `source`.

# Carpetas de public_html que NO son del build de rezon.ar: cada una es la
# raíz de un subdominio y tiene su propio deploy.
#   cursos     cursos.rezon.ar    (build de cursos/)
#   carcajada  carcajada.rezon.ar (copia del build de frontend/)
# Un subdominio nuevo que viva dentro de public_html se agrega acá.
CARPETAS_DE_SUBDOMINIOS=(cursos carcajada)

# Para frontend/dist -> public_html. Ese rsync hoy no usa --delete (en la raíz
# conviven directorios que no maneja el build), pero si algún día lo usa, o
# alguien le agrega --delete-excluded, estas carpetas no se tocan igual:
#   P /x/        las protege de cualquier borrado, también de --delete-excluded
#   --exclude    y además el rsync no entra a mirarlas
FILTROS_RAIZ=()
for _carpeta in "${CARPETAS_DE_SUBDOMINIOS[@]}"; do
  FILTROS_RAIZ+=(--filter "P /$_carpeta/" --exclude "/$_carpeta/")
done
unset _carpeta
FILTROS_RAIZ+=(--exclude '.DS_Store')

# Para cursos/dist -> public_html/cursos, que sí va con --delete: la carpeta
# es sólo del build. Se preserva .well-known/, donde Hostinger deja los
# desafíos para renovar el certificado SSL del subdominio.
FILTROS_CURSOS=(
  --filter 'P /.well-known/' --exclude '/.well-known/'
  --exclude '.DS_Store'
)
