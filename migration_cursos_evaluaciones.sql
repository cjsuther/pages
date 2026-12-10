-- ---------------------------------------------------------------------------
-- Cursos: preguntas sobre el video y evaluaciones (docs/ANALISIS-CURSOS.md
-- §6.9 y §7, fase 2).
--
-- Un "cuestionario" es lo que el creador pone en un punto del curso:
--   - una placa sobre el video, en un segundo concreto o al final, que pausa
--     el video y hace una pregunta (tipo 'pregunta': se contesta y se sigue,
--     acierte o no) o una evaluación obligatoria (tipo 'evaluacion');
--   - una lección entera de tipo 'evaluacion', entre las demás lecciones.
-- Una evaluación tiene varias preguntas, un porcentaje mínimo para aprobar y
-- una cantidad de reintentos (NULL = ilimitados). Sin aprobarla, el alumno no
-- avanza a las lecciones siguientes ni completa la lección (lo controla la
-- API, Evaluaciones::bloqueo).
--
-- Aditiva e idempotente: tablas nuevas con IF NOT EXISTS y un valor más al
-- final del ENUM de course_lessons.tipo (el MODIFY repetido no cambia nada).
-- No toca datos.
--
-- HAY QUE APLICARLA EN PRODUCCIÓN ANTES DE MERGEAR: deploy.sh compara el
-- esquema y frena el deploy si falta.
--
-- Para deshacerla (mientras no haya lecciones de tipo 'evaluacion'):
--   DROP TABLE IF EXISTS course_quiz_extra_attempts;
--   DROP TABLE IF EXISTS course_quiz_attempts;
--   DROP TABLE IF EXISTS course_questions;
--   DROP TABLE IF EXISTS course_quizzes;
--   ALTER TABLE course_lessons
--       MODIFY COLUMN tipo ENUM('video', 'texto', 'archivo') NOT NULL DEFAULT 'video';
-- ---------------------------------------------------------------------------

-- ---------------------------------------------------------------------------
-- 1. Lecciones: la evaluación como lección propia.
-- ---------------------------------------------------------------------------
ALTER TABLE course_lessons
    MODIFY COLUMN tipo ENUM('video', 'texto', 'archivo', 'evaluacion') NOT NULL DEFAULT 'video';

-- ---------------------------------------------------------------------------
-- 2. Cuestionarios: placas sobre el video y evaluaciones.
--
--    segundo: en qué segundo del video aparece la placa; NULL = al final del
--    video (o, en una lección de tipo 'evaluacion', la lección entera).
--    minimo_aprobacion y reintentos sólo cuentan para las evaluaciones: el
--    alumno tiene 1 + reintentos intentos (más los que le habilite el creador).
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS course_quizzes (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    lesson_id          INT NOT NULL,
    tipo               ENUM('pregunta', 'evaluacion') NOT NULL DEFAULT 'pregunta',
    segundo            INT NULL DEFAULT NULL,
    titulo             VARCHAR(200) NULL DEFAULT NULL,
    -- Porcentaje de respuestas correctas para aprobar (0 a 100).
    minimo_aprobacion  TINYINT UNSIGNED NOT NULL DEFAULT 70,
    -- Reintentos después del primer intento; NULL = ilimitados.
    reintentos         INT NULL DEFAULT 3,
    creado_en          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_cuestionario_leccion (lesson_id, segundo),
    CONSTRAINT fk_cuestionario_leccion FOREIGN KEY (lesson_id) REFERENCES course_lessons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 3. Preguntas.
--
--    tipo es VARCHAR para sumar tipos sin migrar (hoy: 'opcion_multiple',
--    'verdadero_falso'; Evaluaciones::TIPOS_DE_PREGUNTA). opciones y
--    correcta son JSON escrito por la API: la lista de opciones y la
--    respuesta correcta con la forma que pide cada tipo. La correcta y la
--    explicación nunca salen hacia el alumno antes de que conteste, y
--    después sólo si la pregunta tiene mostrar_correcta.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS course_questions (
    id           INT AUTO_INCREMENT PRIMARY KEY,
    quiz_id      INT NOT NULL,
    orden        INT NOT NULL DEFAULT 0,
    tipo         VARCHAR(30) NOT NULL,
    enunciado    TEXT NOT NULL,
    opciones     TEXT NULL,
    correcta     VARCHAR(255) NOT NULL,
    explicacion  TEXT NULL,
    -- Si al terminar el intento el alumno ve si acertó, la correcta y la
    -- explicación de esta pregunta; si no, sólo cuenta para el puntaje.
    mostrar_correcta TINYINT(1) NOT NULL DEFAULT 1,
    KEY idx_pregunta_cuestionario (quiz_id, orden),
    CONSTRAINT fk_pregunta_cuestionario FOREIGN KEY (quiz_id) REFERENCES course_quizzes(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Por si esta migración ya se aplicó antes de sumar la columna (no hace nada si existe).
ALTER TABLE course_questions
    ADD COLUMN IF NOT EXISTS mostrar_correcta TINYINT(1) NOT NULL DEFAULT 1 AFTER explicacion;

-- ---------------------------------------------------------------------------
-- 4. Intentos: cada vez que el alumno contesta, con sus respuestas y puntaje.
--
--    respuestas: JSON con [{pregunta_id, respuesta, correcta}], tal como se
--    corrigió (si el creador cambia las preguntas después, el intento queda
--    como fue). Nunca se borran: son la historia del alumno.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS course_quiz_attempts (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    quiz_id     INT NOT NULL,
    user_id     INT NOT NULL,
    numero      INT NOT NULL,
    respuestas  TEXT NOT NULL,
    correctas   INT NOT NULL,
    total       INT NOT NULL,
    puntaje     TINYINT UNSIGNED NOT NULL,
    aprobado    TINYINT(1) NOT NULL DEFAULT 0,
    creado_en   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_intento_numero (quiz_id, user_id, numero),
    KEY idx_intento_usuario (user_id, quiz_id),
    CONSTRAINT fk_intento_cuestionario FOREIGN KEY (quiz_id) REFERENCES course_quizzes(id) ON DELETE CASCADE,
    CONSTRAINT fk_intento_usuario FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. Intentos extra que el creador le habilita a un alumno que agotó los
--    suyos (desde la lista de alumnos). Se suman a 1 + reintentos.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS course_quiz_extra_attempts (
    quiz_id         INT NOT NULL,
    user_id         INT NOT NULL,
    extra           INT NOT NULL DEFAULT 0,
    otorgado_por    INT NULL DEFAULT NULL,
    actualizado_en  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (quiz_id, user_id),
    KEY idx_extra_usuario (user_id),
    CONSTRAINT fk_extra_cuestionario FOREIGN KEY (quiz_id) REFERENCES course_quizzes(id) ON DELETE CASCADE,
    CONSTRAINT fk_extra_usuario FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_extra_otorgante FOREIGN KEY (otorgado_por) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
