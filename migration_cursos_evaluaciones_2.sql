-- ---------------------------------------------------------------------------
-- Cursos: preguntas y evaluaciones, segunda parte (definiciones de Cristian
-- del 10/12/2026 sobre el PR #82).
--
-- course_questions.mostrar_correcta: si al terminar un intento el alumno ve,
-- para esta pregunta, si acertó, cuál era la correcta y la explicación (1) o
-- si sólo cuenta para el puntaje (0). La opción es por pregunta; por defecto,
-- sí. La aplica la API (Evaluaciones::devolucion): sin ella, la correcta no
-- sale hacia el navegador.
--
-- Los intentos ilimitados por defecto no piden cambio de esquema: la API
-- siempre escribe course_quizzes.reintentos (NULL = ilimitados), así que el
-- DEFAULT 3 de esa columna (migration_cursos_evaluaciones.sql) no se usa.
--
-- Va en una migración aparte porque migration_cursos_evaluaciones.sql ya está
-- aplicada en producción y no se edita.
--
-- Aditiva e idempotente: una columna con ADD COLUMN IF NOT EXISTS.
--
-- HAY QUE APLICARLA EN PRODUCCIÓN ANTES DE MERGEAR: deploy.sh compara el
-- esquema y frena el deploy si falta.
--
-- Para deshacerla:
--   ALTER TABLE course_questions DROP COLUMN IF EXISTS mostrar_correcta;
-- ---------------------------------------------------------------------------

ALTER TABLE course_questions
    ADD COLUMN IF NOT EXISTS mostrar_correcta TINYINT(1) NOT NULL DEFAULT 1 AFTER explicacion;
