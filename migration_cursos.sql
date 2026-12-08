-- ---------------------------------------------------------------------------
-- Cursos (fase 2 de docs/ANALISIS-CURSOS.md): el modelo y la venta.
--
-- Un curso es un producto más (digital_products.tipo = 'curso'): se cobra por
-- el mismo checkout, con la misma preferencia de Mercado Pago. Lo que agrega
-- es el contenido (módulos y lecciones), el acceso de cada alumno y su
-- progreso.
--
-- Aditiva e idempotente: tablas nuevas con IF NOT EXISTS, columnas con
-- ADD COLUMN IF NOT EXISTS y claves foráneas con DROP ... IF EXISTS antes. El
-- único cambio que no es puramente aditivo es el MODIFY del ENUM de tipo, que
-- agrega un valor al final (seguro e idempotente).
--
-- HAY QUE APLICARLA EN PRODUCCIÓN ANTES DE MERGEAR: deploy.sh compara el
-- esquema y frena el deploy si falta.
--
-- Para deshacerla (mientras no haya ventas de cursos):
--   DROP TABLE IF EXISTS product_order_refunds, course_progress, course_access,
--        course_materials, course_lessons, course_modules, courses;
--   ALTER TABLE product_orders DROP FOREIGN KEY IF EXISTS fk_producto_orden_usuario;
--   ALTER TABLE product_orders DROP COLUMN IF EXISTS user_id, DROP COLUMN IF EXISTS mp_estado,
--        DROP COLUMN IF EXISTS devuelto, DROP COLUMN IF EXISTS cargo_mercadopago,
--        DROP COLUMN IF EXISTS cargo_plataforma, DROP COLUMN IF EXISTS mp_revisado_en;
--   ALTER TABLE digital_products MODIFY COLUMN tipo ENUM('digital', 'fisico') NOT NULL DEFAULT 'digital';
-- ---------------------------------------------------------------------------

-- ---------------------------------------------------------------------------
-- 1. Productos: el tipo curso.
-- ---------------------------------------------------------------------------
ALTER TABLE digital_products
    MODIFY COLUMN tipo ENUM('digital', 'fisico', 'curso') NOT NULL DEFAULT 'digital';

-- ---------------------------------------------------------------------------
-- 2. Órdenes de productos.
--
--    user_id: quién compró con su cuenta. Un curso sólo se compra logueado,
--    y el acceso se le da a esa cuenta, nunca "al usuario con ese email"
--    (Rezon no verifica emails). NULL para todo lo anterior y para lo que se
--    compra sin cuenta.
--
--    mp_estado / devuelto: lo último que informó Mercado Pago de un pago ya
--    acreditado (refunded, charged_back, in_mediation...) y cuánto se
--    devolvió. Con refunded o charged_back se revoca el acceso a un curso.
--
--    cargo_mercadopago / cargo_plataforma: lo que se le sumó a quien compró
--    cuando el creador eligió que las comisiones las pague el comprador, como
--    en ticket_orders. `total` sigue siendo lo cobrado.
--
--    mp_revisado_en: la última vez que la conciliación le preguntó a Mercado
--    Pago por una orden ya pagada (para encontrar devoluciones y contracargos
--    hechos por fuera); se recorre de la más vieja a la más nueva.
-- ---------------------------------------------------------------------------
ALTER TABLE product_orders
    ADD COLUMN IF NOT EXISTS user_id INT NULL DEFAULT NULL AFTER product_id,
    ADD COLUMN IF NOT EXISTS mp_estado VARCHAR(30) NULL DEFAULT NULL AFTER mp_payment_id,
    ADD COLUMN IF NOT EXISTS devuelto DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER mp_estado,
    ADD COLUMN IF NOT EXISTS mp_revisado_en TIMESTAMP NULL DEFAULT NULL AFTER devuelto,
    ADD COLUMN IF NOT EXISTS cargo_mercadopago DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER total,
    ADD COLUMN IF NOT EXISTS cargo_plataforma DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER cargo_mercadopago,
    ADD KEY IF NOT EXISTS idx_producto_orden_usuario (user_id);

ALTER TABLE product_orders DROP FOREIGN KEY IF EXISTS fk_producto_orden_usuario;
ALTER TABLE product_orders
    ADD CONSTRAINT fk_producto_orden_usuario FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL;

-- ---------------------------------------------------------------------------
-- 3. Cursos.
--
--    Pertenece a una página (la creadora; quién lo edita lo dice PageAccess)
--    y se vende con un producto (uno a uno). Si la página o el producto se
--    borran, el curso queda (sus alumnos pagaron): esas columnas pasan a NULL.
--
--    acceso_dias: cuántos días dura el acceso desde que se otorga. NULL = de
--    por vida.
--    cargos_al_comprador: 1 = las comisiones (Mercado Pago y Rezon.ar) las
--    paga quien compra; 0 = las absorbe el creador.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS courses (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    page_id             INT NULL DEFAULT NULL,
    product_id          INT NULL DEFAULT NULL,
    slug                VARCHAR(120) NOT NULL,
    titulo              VARCHAR(200) NOT NULL,
    descripcion         TEXT NULL,
    portada_url         VARCHAR(500) NULL DEFAULT NULL,
    estado              ENUM('borrador', 'publicado', 'archivado') NOT NULL DEFAULT 'borrador',
    acceso_dias         INT NULL DEFAULT NULL,
    cargos_al_comprador TINYINT(1) NOT NULL DEFAULT 0,
    certificado         TINYINT(1) NOT NULL DEFAULT 0,
    creado_en           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    publicado_en        TIMESTAMP NULL DEFAULT NULL,
    borrado_en          TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uniq_curso_slug (slug),
    UNIQUE KEY uniq_curso_producto (product_id),
    KEY idx_curso_pagina (page_id, estado),
    CONSTRAINT fk_curso_pagina FOREIGN KEY (page_id) REFERENCES pages(id) ON DELETE SET NULL,
    CONSTRAINT fk_curso_producto FOREIGN KEY (product_id) REFERENCES digital_products(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_modules (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    course_id  INT NOT NULL,
    titulo     VARCHAR(200) NOT NULL,
    orden      INT NOT NULL DEFAULT 0,
    KEY idx_modulo_curso (course_id, orden),
    CONSTRAINT fk_modulo_curso FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- El video vive en la cuenta del creador (YouTube, Vimeo): acá sólo el
-- servicio y el id normalizado (+ el hash de Vimeo y el link original). Rezon
-- nunca guarda el archivo ni HTML del proveedor: el iframe lo arma el frontend.
CREATE TABLE IF NOT EXISTS course_lessons (
    id                  INT AUTO_INCREMENT PRIMARY KEY,
    module_id           INT NOT NULL,
    titulo              VARCHAR(200) NOT NULL,
    tipo                ENUM('video', 'texto', 'archivo') NOT NULL DEFAULT 'video',
    -- Markdown; se sanea al mostrar.
    contenido           MEDIUMTEXT NULL,
    orden               INT NOT NULL DEFAULT 0,
    -- Gratis para quien no compró.
    vista_previa        TINYINT(1) NOT NULL DEFAULT 0,
    -- 'youtube', 'vimeo' (VARCHAR para sumar otros sin migrar).
    video_proveedor     VARCHAR(20) NULL DEFAULT NULL,
    video_id            VARCHAR(64) NULL DEFAULT NULL,
    -- Vimeo: el h= de los links privados o no listados.
    video_hash          VARCHAR(64) NULL DEFAULT NULL,
    -- El link como lo pegó el creador.
    video_url           VARCHAR(500) NULL DEFAULT NULL,
    video_estado        ENUM('sin_verificar', 'ok', 'no_disponible') NULL DEFAULT NULL,
    video_verificado_en TIMESTAMP NULL DEFAULT NULL,
    video_error         VARCHAR(100) NULL DEFAULT NULL,
    duracion_seg        INT NULL DEFAULT NULL,
    KEY idx_leccion_modulo (module_id, orden),
    KEY idx_leccion_video (video_estado, video_verificado_en),
    CONSTRAINT fk_leccion_modulo FOREIGN KEY (module_id) REFERENCES course_modules(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Archivos descargables por curso o por lección (la subida es de la fase 3).
CREATE TABLE IF NOT EXISTS course_materials (
    id              INT AUTO_INCREMENT PRIMARY KEY,
    course_id       INT NOT NULL,
    lesson_id       INT NULL DEFAULT NULL,
    archivo_ruta    VARCHAR(255) NOT NULL,
    archivo_nombre  VARCHAR(255) NOT NULL,
    archivo_bytes   BIGINT UNSIGNED NOT NULL,
    archivo_tipo    VARCHAR(255) NULL DEFAULT NULL,
    creado_en       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_material_curso (course_id, lesson_id),
    CONSTRAINT fk_material_curso FOREIGN KEY (course_id) REFERENCES courses(id) ON DELETE CASCADE,
    CONSTRAINT fk_material_leccion FOREIGN KEY (lesson_id) REFERENCES course_lessons(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 4. Accesos y progreso.
--
--    Acceso vigente = revocado_en IS NULL AND (vence_en IS NULL OR vence_en > NOW()).
--    Sin UNIQUE (curso, usuario) a propósito: una compra revocada y otra
--    vigente pueden convivir. El UNIQUE por orden hace idempotente el alta al
--    acreditar. Nunca se borra una fila: se revoca.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS course_access (
    id                 INT AUTO_INCREMENT PRIMARY KEY,
    course_id          INT NOT NULL,
    user_id            INT NOT NULL,
    origen             ENUM('compra', 'gratis', 'regalo', 'manual') NOT NULL,
    product_order_id   INT NULL DEFAULT NULL,
    otorgado_en        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    vence_en           TIMESTAMP NULL DEFAULT NULL,
    revocado_en        TIMESTAMP NULL DEFAULT NULL,
    -- devolucion, contracargo, manual
    motivo_revocacion  VARCHAR(30) NULL DEFAULT NULL,
    UNIQUE KEY uniq_acceso_orden (product_order_id),
    KEY idx_acceso_usuario (user_id, course_id),
    KEY idx_acceso_curso (course_id, revocado_en),
    CONSTRAINT fk_acceso_curso FOREIGN KEY (course_id) REFERENCES courses(id),
    CONSTRAINT fk_acceso_usuario FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_acceso_orden FOREIGN KEY (product_order_id) REFERENCES product_orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS course_progress (
    user_id         INT NOT NULL,
    lesson_id       INT NOT NULL,
    segundos_vistos INT NOT NULL DEFAULT 0,
    completada_en   TIMESTAMP NULL DEFAULT NULL,
    actualizado_en  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, lesson_id),
    CONSTRAINT fk_progreso_usuario FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_progreso_leccion FOREIGN KEY (lesson_id) REFERENCES course_lessons(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------------
-- 5. Devoluciones de compras de cursos pedidas desde Rezon.ar.
--
--    Como ticket_order_devoluciones: el intento se anota ANTES de llamar a
--    Mercado Pago, con su clave de idempotencia, y mientras haya uno
--    pendiente o incierto no se puede pedir otro. Siempre la compra completa
--    (lo que le llegó al creador); al aprobarse se revoca el acceso.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS product_order_refunds (
    id               INT AUTO_INCREMENT PRIMARY KEY,
    order_id         INT NOT NULL,
    user_id          INT NULL DEFAULT NULL,
    monto            DECIMAL(12,2) NOT NULL,
    estado           ENUM('pendiente', 'aprobada', 'rechazada', 'incierta') NOT NULL DEFAULT 'pendiente',
    mp_payment_id    VARCHAR(100) NOT NULL,
    idempotency_key  VARCHAR(64) NOT NULL,
    mp_refund_id     VARCHAR(100) NULL DEFAULT NULL,
    mp_status_http   INT NULL DEFAULT NULL,
    motivo_rechazo   VARCHAR(255) NULL DEFAULT NULL,
    created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resuelta_en      TIMESTAMP NULL DEFAULT NULL,
    UNIQUE KEY uniq_devolucion_producto_clave (idempotency_key),
    KEY idx_devolucion_producto_orden (order_id, estado),
    CONSTRAINT fk_devolucion_producto_orden FOREIGN KEY (order_id) REFERENCES product_orders(id),
    CONSTRAINT fk_devolucion_producto_usuario FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
