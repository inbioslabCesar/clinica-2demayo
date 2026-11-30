-- Verificacion de los cambios del 2026-11-30 (hora de atencion en la HC). Solo lectura.
-- Produccion 2 de Mayo: u330560936_bd2DeMayo. En otras instancias cambiar al nombre de su BD clinica.
SET @bd := 'u330560936_bd2DeMayo';

-- Debe devolver 2 filas: atencion_apertura_en y atencion_inicio_en (datetime, NULL permitido).
SELECT COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = @bd AND TABLE_NAME = 'consultas'
  AND COLUMN_NAME IN ('atencion_apertura_en', 'atencion_inicio_en')
ORDER BY COLUMN_NAME;
