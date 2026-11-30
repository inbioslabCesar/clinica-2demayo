-- Verificacion de la foto de medicamentos (solo lectura): debe devolver 1 fila (imagen_url, varchar(255), NULL permitido).
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'medicamentos' AND COLUMN_NAME = 'imagen_url';
