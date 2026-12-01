-- Femcare: anula las cotizaciones de receta duplicadas de la consulta 1661 (paciente 1624): #2201 y #2202.
-- Se conserva la #2203 (receta completa, 4 medicamentos). Solo anula si siguen sin cobros (total 0 y sin pagos).
-- Respaldar la base antes. Reversa: 002_rollback (vuelve a 'pagado').
UPDATE cotizaciones
SET estado = 'anulado'
WHERE id IN (2201, 2202)
  AND observaciones LIKE 'Cotizacion automatica de receta desde Historia Clinica. Consulta #1661%'
  AND COALESCE(total, 0) <= 0.00001
  AND COALESCE(total_pagado, 0) <= 0.00001
  AND LOWER(TRIM(estado)) = 'pagado';
SELECT ROW_COUNT() AS filas_anuladas;
SELECT id, estado, total, total_pagado FROM cotizaciones WHERE id IN (2201, 2202, 2203);
