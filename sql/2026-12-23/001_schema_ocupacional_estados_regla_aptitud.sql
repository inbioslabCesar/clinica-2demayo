-- Salud ocupacional · iteración 1 (estados de examen, regla de aptitud, observación de la orden).
-- Ver docs/2026-12-22_ocupacional_iteracion1_estados_aptitud_confidencialidad.md
-- Solo ADITIVO e idempotente: no borra ni reescribe datos. Ejecutar en la BD ocupacional (la misma BD clínica salvo que DB_OCUP_NAME apunte a otra).
-- Hacer respaldo antes de aplicar en producción.

-- 1) Estados nuevos de examen (se AGREGAN valores al enum; los existentes no cambian).
SET @tiene := (SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ocupacional_orden_detalle'
                 AND COLUMN_NAME = 'estado_ejecucion' AND COLUMN_TYPE LIKE '%convalidado%');
SET @ddl := IF(@tiene = 0,
  'ALTER TABLE ocupacional_orden_detalle MODIFY COLUMN estado_ejecucion ENUM(''pendiente'',''en_proceso'',''realizado'',''observado'',''referido'',''convalidado'',''exonerado'',''no_aplica'') NOT NULL DEFAULT ''pendiente''',
  'SELECT ''estado_ejecucion ya tiene los estados nuevos'' AS info');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

-- 2) Estado «observada» de la orden.
SET @tiene := (SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ocupacional_ordenes'
                 AND COLUMN_NAME = 'estado' AND COLUMN_TYPE LIKE '%observada%');
SET @ddl := IF(@tiene = 0,
  'ALTER TABLE ocupacional_ordenes MODIFY COLUMN estado ENUM(''emitida'',''en_proceso'',''completada'',''cerrada'',''anulada'',''observada'') NOT NULL DEFAULT ''emitida''',
  'SELECT ''estado ya incluye observada'' AS info');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

-- 3) Obligatoriedad del examen (por defecto obligatorio = comportamiento actual).
SET @tiene := (SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ocupacional_protocolo_detalle' AND COLUMN_NAME = 'obligatorio');
SET @ddl := IF(@tiene = 0,
  'ALTER TABLE ocupacional_protocolo_detalle ADD COLUMN obligatorio TINYINT(1) NOT NULL DEFAULT 1',
  'SELECT ''protocolo_detalle.obligatorio ya existe'' AS info');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

SET @tiene := (SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ocupacional_orden_detalle' AND COLUMN_NAME = 'obligatorio');
SET @ddl := IF(@tiene = 0,
  'ALTER TABLE ocupacional_orden_detalle ADD COLUMN obligatorio TINYINT(1) NOT NULL DEFAULT 1',
  'SELECT ''orden_detalle.obligatorio ya existe'' AS info');
PREPARE s FROM @ddl; EXECUTE s; DEALLOCATE PREPARE s;

-- 4) Datos del examen referido / convalidado / exonerado (una fila vigente por examen; la historia queda en ocupacional_orden_eventos).
CREATE TABLE IF NOT EXISTS ocupacional_detalle_externo (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  orden_detalle_id INT UNSIGNED NOT NULL,
  tipo ENUM('referido','convalidado','exonerado') NOT NULL,
  centro VARCHAR(160) NOT NULL DEFAULT '',
  fecha_evento DATE NULL,
  fecha_limite DATE NULL,
  motivo VARCHAR(255) NOT NULL DEFAULT '',
  documento_path VARCHAR(255) NULL,
  documento_nombre VARCHAR(255) NULL,
  documento_mime VARCHAR(100) NULL,
  documento_bytes INT UNSIGNED NULL,
  autorizado_by INT UNSIGNED NULL,
  created_by INT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_by INT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_ocup_detalle_externo_detalle (orden_detalle_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5) Reglas del módulo (regla de aptitud, confidencialidad del portal…).
CREATE TABLE IF NOT EXISTS ocupacional_configuracion (
  clave VARCHAR(60) NOT NULL,
  valor VARCHAR(255) NOT NULL DEFAULT '',
  updated_by INT UNSIGNED NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (clave)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Valores iniciales: la regla arranca en «aviso» y rige para las órdenes creadas desde este momento (las anteriores son «histórico»).
INSERT IGNORE INTO ocupacional_configuracion (clave, valor) VALUES ('regla_aptitud', 'aviso');
INSERT IGNORE INTO ocupacional_configuracion (clave, valor) VALUES ('regla_desde', DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s'));
