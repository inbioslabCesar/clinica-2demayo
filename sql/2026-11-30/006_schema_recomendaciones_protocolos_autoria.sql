-- Protocolos de recomendaciones compartidos (mismas reglas que receta_protocolos) | SOLO ADITIVO (3 columnas)
--   autor_medico_id        -> medico (medicos.id) que creo el protocolo; permite que el autor lo elimine
--   creado_por_nombre      -> nombre de quien lo creo (se muestra en la lista)
--   actualizado_por_nombre -> nombre de quien lo edito por ultima vez (protocolos compartidos)
-- Los protocolos existentes quedan con NULL: siguen siendo personales y funcionan igual.
-- Idempotente: cada columna se agrega solo si falta. La tabla recomendaciones_protocolos se crea sola al primer uso;
-- si aun no existe en esa clinica este script no hace nada (la tabla nueva ya nace con las columnas).
-- IMPORTANTE (no viaja en el build). Equivale al actualizador de esquema (db/esquema_referencia/esquema_referencia.json).

SET @tabla := (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recomendaciones_protocolos');

SET @existe := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recomendaciones_protocolos' AND COLUMN_NAME = 'autor_medico_id');
SET @ddl := IF(@tabla = 1 AND @existe = 0, 'ALTER TABLE recomendaciones_protocolos ADD COLUMN autor_medico_id INT NULL', 'SELECT ''autor_medico_id: nada que hacer'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @existe := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recomendaciones_protocolos' AND COLUMN_NAME = 'creado_por_nombre');
SET @ddl := IF(@tabla = 1 AND @existe = 0, 'ALTER TABLE recomendaciones_protocolos ADD COLUMN creado_por_nombre VARCHAR(150) NULL', 'SELECT ''creado_por_nombre: nada que hacer'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @existe := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recomendaciones_protocolos' AND COLUMN_NAME = 'actualizado_por_nombre');
SET @ddl := IF(@tabla = 1 AND @existe = 0, 'ALTER TABLE recomendaciones_protocolos ADD COLUMN actualizado_por_nombre VARCHAR(150) NULL', 'SELECT ''actualizado_por_nombre: nada que hacer'' AS info');
PREPARE stmt FROM @ddl; EXECUTE stmt; DEALLOCATE PREPARE stmt;
