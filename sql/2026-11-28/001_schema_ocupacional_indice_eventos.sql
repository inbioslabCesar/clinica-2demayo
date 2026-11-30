-- Salud ocupacional: indice compuesto para el conteo de certificados emitidos por orden (listado de ordenes).
-- Acelera: SELECT orden_id, COUNT(*) ... FROM ocupacional_orden_eventos WHERE tipo_evento = 'certificado_emitido' AND orden_id IN (...)
-- Idempotente. Ejecutar en la BD ocupacional (la misma BD clinica salvo que DB_OCUP_NAME apunte a otra).

SET @existe := (SELECT COUNT(*) FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ocupacional_orden_eventos'
                  AND INDEX_NAME = 'idx_ocup_orden_evt_orden_tipo');
SET @ddl := IF(@existe = 0,
               'ALTER TABLE ocupacional_orden_eventos ADD INDEX idx_ocup_orden_evt_orden_tipo (orden_id, tipo_evento)',
               'SELECT ''idx_ocup_orden_evt_orden_tipo ya existe'' AS info');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
