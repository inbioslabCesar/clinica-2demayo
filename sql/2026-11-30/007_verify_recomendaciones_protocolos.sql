-- Verificacion (solo lectura): columnas de autoria de recomendaciones_protocolos. Debe devolver 3 filas.
-- Si la tabla aun no existe en esa clinica devuelve 0 filas y no hace falta aplicar nada (se crea sola con las columnas).
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'recomendaciones_protocolos'
  AND COLUMN_NAME IN ('autor_medico_id', 'creado_por_nombre', 'actualizado_por_nombre')
ORDER BY COLUMN_NAME;
