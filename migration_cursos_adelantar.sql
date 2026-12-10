-- ---------------------------------------------------------------------------
-- Cursos: no dejar adelantar los videos (pedido de Cristian del 10/12/2026,
-- tras probar en producción).
--
-- courses.permitir_adelantar: si el alumno puede saltar hacia adelante en
-- los videos de las lecciones que todavía no completó (1) o sólo volver
-- atrás (0). Por defecto, no: es lo que pidió Cristian para todos los cursos,
-- también los que ya existen. Se cambia por curso en el editor (solapa
-- Información). El bloqueo lo hace el reproductor del alumno
-- (cursos/src/video/adelanto.js); la API sólo informa la opción.
--
-- Es por curso y no por lección: es una decisión del curso entero (cómo se
-- cursa), y por lección obligaría a tildarla en cada una.
--
-- Aditiva e idempotente: una columna con ADD COLUMN IF NOT EXISTS.
--
-- HAY QUE APLICARLA EN PRODUCCIÓN ANTES DE MERGEAR: deploy.sh compara el
-- esquema y frena el deploy si falta.
--
-- Para deshacerla:
--   ALTER TABLE courses DROP COLUMN IF EXISTS permitir_adelantar;
-- ---------------------------------------------------------------------------

ALTER TABLE courses
    ADD COLUMN IF NOT EXISTS permitir_adelantar TINYINT(1) NOT NULL DEFAULT 0 AFTER cargos_al_comprador;
