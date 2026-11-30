-- Foto del medicamento: ruta relativa de la imagen principal (uploads/medicamentos/ID_hash.webp).
-- La miniatura (ID_hash_t.webp) se deduce de esa ruta. La foto es del producto, no del lote. Opcional (NULL = sin foto).
-- Idempotente. Aplicar en la BD clinica de cada instancia.
-- IMPORTANTE (no viaja en el build). Equivale al actualizador de esquema (db/esquema_referencia/esquema_referencia.json).
-- Las fotos viven en uploads/medicamentos/ del servidor de cada clinica (el deploy no toca uploads/): incluirlas en los respaldos.

SET @existe := (SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medicamentos' AND COLUMN_NAME = 'imagen_url');
SET @ddl := IF(@existe = 0,
               'ALTER TABLE medicamentos ADD COLUMN imagen_url VARCHAR(255) NULL DEFAULT NULL COMMENT ''Ruta relativa de la foto principal del medicamento''',
               'SELECT ''medicamentos.imagen_url ya existe'' AS info');
PREPARE stmt FROM @ddl;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
