-- ---------------------------------------------------------------------------
-- OAuth: alcances por recurso y el cliente de la casa "cursos".
--
-- Hasta acá el servidor OAuth emitía un solo tipo de token (administrar
-- eventos por MCP). Con cursos.rezon.ar entra un segundo recurso, y un token
-- emitido para uno no puede servir en el otro: por eso cada token guarda su
-- alcance, y cada endpoint mira que sea el suyo.
--
-- Aditiva e idempotente: columnas nuevas con IF NOT EXISTS y la fila del
-- cliente con INSERT IGNORE. Las filas que ya existen quedan con NULL, que el
-- código lee como el alcance de siempre ("eventos").
--
-- Para deshacerla: DELETE FROM oauth_clients WHERE client_id = 'cursos';
-- y los DROP COLUMN IF EXISTS de cada columna (no las usa nada más).
-- ---------------------------------------------------------------------------

-- 1. Los clientes: qué alcances pueden pedir y si son de la casa.
--
-- Un cliente "de la casa" es una aplicación de Rezon.ar misma: la persona no
-- tiene que autorizar algo que ya es suyo, así que no ve la pantalla de
-- consentimiento. Sólo se marca acá, a mano; el registro dinámico nunca.
ALTER TABLE oauth_clients
    ADD COLUMN IF NOT EXISTS de_la_casa TINYINT(1) NOT NULL DEFAULT 0,
    -- Lista separada por espacios. NULL: sólo "eventos", como hasta ahora.
    ADD COLUMN IF NOT EXISTS scopes VARCHAR(255) NULL DEFAULT NULL;

-- 2. El alcance viaja del código al token.
ALTER TABLE oauth_codes
    ADD COLUMN IF NOT EXISTS scope VARCHAR(255) NULL DEFAULT NULL AFTER resource;

-- 3. Los tokens: su alcance y la familia de refrescos.
--
-- La familia es la cadena de tokens que salió de un mismo código. Si un
-- refresco ya usado vuelve a aparecer, alguien se lo llevó, y se revoca la
-- cadena entera sin desconectar a la persona de sus otros dispositivos.
ALTER TABLE oauth_tokens
    ADD COLUMN IF NOT EXISTS scope VARCHAR(255) NULL DEFAULT NULL AFTER resource,
    ADD COLUMN IF NOT EXISTS familia CHAR(32) NULL DEFAULT NULL AFTER scope,
    ADD KEY IF NOT EXISTS idx_familia (familia);

-- 4. El cliente de cursos.rezon.ar.
--
-- Las direcciones de desarrollo (localhost) no van acá: las agrega el código
-- sólo cuando el sitio no es el de producción.
INSERT IGNORE INTO oauth_clients (client_id, nombre, redirect_uris, de_la_casa, scopes)
VALUES ('cursos', 'Rezon.ar Cursos', '["https://cursos.rezon.ar/auth/vuelta"]', 1, 'cursos');
