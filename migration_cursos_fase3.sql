-- ---------------------------------------------------------------------------
-- Cursos, fase 3 (docs/ANALISIS-CURSOS.md §6 y §8): video y editor.
--
-- Lo que hace falta para verificar los videos de las lecciones y avisar
-- cuando se rompen (§6.5). El resto de la fase (validar links, materiales,
-- lista de alumnos) usa tablas que ya creó migration_cursos.sql.
--
-- Aditiva e idempotente: columnas con ADD COLUMN IF NOT EXISTS y una tabla
-- nueva con IF NOT EXISTS. No toca datos.
--
-- HAY QUE APLICARLA EN PRODUCCIÓN ANTES DE MERGEAR: deploy.sh compara el
-- esquema y frena el deploy si falta.
--
-- Para deshacerla:
--   DROP TABLE IF EXISTS course_video_reports;
--   ALTER TABLE course_lessons DROP COLUMN IF EXISTS video_titulo,
--        DROP COLUMN IF EXISTS video_miniatura, DROP COLUMN IF EXISTS video_aviso_en;
-- ---------------------------------------------------------------------------

-- ---------------------------------------------------------------------------
-- 1. Lecciones.
--
--    video_titulo / video_miniatura: lo que informa el oEmbed del servicio al
--    verificar el video, para mostrárselo al creador en el editor. Sólo texto
--    y una URL de un host conocido: nunca HTML del proveedor.
--
--    video_aviso_en: cuándo se le avisó al creador por última vez que el
--    video de esta lección no se ve. Como mucho un aviso por lección y por
--    día; vuelve a NULL cuando el video se ve de nuevo.
-- ---------------------------------------------------------------------------
ALTER TABLE course_lessons
    ADD COLUMN IF NOT EXISTS video_titulo VARCHAR(200) NULL DEFAULT NULL AFTER video_url,
    ADD COLUMN IF NOT EXISTS video_miniatura VARCHAR(500) NULL DEFAULT NULL AFTER video_titulo,
    ADD COLUMN IF NOT EXISTS video_aviso_en TIMESTAMP NULL DEFAULT NULL AFTER video_error;

-- ---------------------------------------------------------------------------
-- 2. Avisos de lección rota desde el reproductor del alumno.
--
--    Una fila por alumno y lección: sirve de límite (un aviso por persona,
--    lección y día) para que el endpoint no se use para molestar al creador.
--    Se borran al cambiar el video de la lección.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS course_video_reports (
    lesson_id     INT NOT NULL,
    user_id       INT NOT NULL,
    -- Una clave de Videos::MOTIVOS_DEL_REPRODUCTOR.
    motivo        VARCHAR(30) NOT NULL,
    reportado_en  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (lesson_id, user_id),
    KEY idx_reporte_usuario (user_id),
    CONSTRAINT fk_reporte_leccion FOREIGN KEY (lesson_id) REFERENCES course_lessons(id) ON DELETE CASCADE,
    CONSTRAINT fk_reporte_usuario FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
