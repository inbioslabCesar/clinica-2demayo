-- Verificacion de lotes de medicamentos (solo lectura). Ejecutar cada consulta por separado en phpMyAdmin.
-- Esta devuelve, por estado: cuantos lotes hay y sus unidades. Despues de 009 deben existir lotes 'activo' (SIN LOTE) para los medicamentos con stock.
SELECT estado, COUNT(*) AS lotes, COALESCE(SUM(cantidad_actual), 0) AS unidades
FROM medicamentos_lotes
GROUP BY estado;

-- Medicamentos con stock pero sin ningun lote (debe devolver 0 filas tras 009):
-- SELECT m.id, m.codigo, m.nombre, m.stock FROM medicamentos m
-- WHERE m.stock > 0 AND NOT EXISTS (SELECT 1 FROM medicamentos_lotes l WHERE l.medicamento_id = m.id);

-- Medicamentos cuyo stock no coincide con la suma de sus lotes vendibles (tras abrir la lista de medicamentos debe devolver 0 filas):
-- SELECT m.id, m.codigo, m.stock, COALESCE(SUM(l.cantidad_actual), 0) AS suma_lotes_vendibles
-- FROM medicamentos m JOIN medicamentos_lotes l ON l.medicamento_id = m.id
--   AND l.estado = 'activo' AND (l.fecha_vencimiento IS NULL OR l.fecha_vencimiento >= CURDATE())
-- GROUP BY m.id HAVING m.stock <> suma_lotes_vendibles;
