-- OPCIONAL: ocupacional_orden_detalle tiene dos indices identicos sobre (orden_id):
-- idx_ocup_detalle_orden_id e idx_ocup_orden_detalle_orden. Se elimina uno para reducir el costo de escritura.
-- Solo se elimina si el otro existe (nunca se queda la tabla sin indice por orden_id). Idempotente.

SET @ambos := (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ocupacional_orden_detalle'
                 AND INDEX_NAME IN ('idx_ocup_detalle_orden_id', 'idx_ocup_orden_detalle_orden'));
SET @ddl := IF(@ambos = 2,
               'ALTER TABLE ocupacional_orden_detalle DROP INDEX idx_ocup_detalle_orden_id',
               'SELECT ''Sin indice duplicado que eliminar'' AS info');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
