-- Hora real de atencion en la HC (distinta de la hora de la cita en consultas.fecha / consultas.hora).
--   atencion_apertura_en: primera vez que el medico abrio la HC de la consulta (respaldo).
--   atencion_inicio_en:   primera edicion real del medico en la HC (hora oficial de inicio de atencion).
-- Se llenan solo una vez, desde el servidor (hora de Lima). Idempotente.
-- Aplicar en la BD clinica de cada instancia (en produccion 2 de Mayo: u330560936_bd2DeMayo).

SET @existe := (SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'consultas'
                  AND COLUMN_NAME = 'atencion_apertura_en');
SET @ddl := IF(@existe = 0,
               'ALTER TABLE consultas ADD COLUMN atencion_apertura_en DATETIME NULL DEFAULT NULL COMMENT ''Primera apertura de la HC por el medico''',
               'SELECT ''consultas.atencion_apertura_en ya existe'' AS info');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @existe := (SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'consultas'
                  AND COLUMN_NAME = 'atencion_inicio_en');
SET @ddl := IF(@existe = 0,
               'ALTER TABLE consultas ADD COLUMN atencion_inicio_en DATETIME NULL DEFAULT NULL COMMENT ''Primera edicion real del medico en la HC''',
               'SELECT ''consultas.atencion_inicio_en ya existe'' AS info');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
