-- Verificacion de los cambios del 2026-11-28 (indices de salud ocupacional). Solo lectura.
-- Usa el nombre de la BD de forma explicita (no depende de la BD seleccionada en phpMyAdmin).
-- Produccion 2 de Mayo: u330560936_so2demayo. En desarrollo cambiar a 2demayo_so.
SET @bd := 'u330560936_so2demayo';

-- Debe devolver idx_ocup_orden_evt_orden_tipo con columnas orden_id, tipo_evento (2 filas).
SELECT INDEX_NAME, SEQ_IN_INDEX, COLUMN_NAME
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = @bd AND TABLE_NAME = 'ocupacional_orden_eventos'
  AND INDEX_NAME = 'idx_ocup_orden_evt_orden_tipo'
ORDER BY SEQ_IN_INDEX;

-- Indices sobre orden_id en ocupacional_orden_detalle: con el paso 002 aplicado debe quedar 1 (idx_ocup_orden_detalle_orden).
SELECT DISTINCT INDEX_NAME FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = @bd AND TABLE_NAME = 'ocupacional_orden_detalle'
  AND COLUMN_NAME = 'orden_id' AND SEQ_IN_INDEX = 1;
