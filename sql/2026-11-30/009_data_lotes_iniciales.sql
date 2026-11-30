-- Lotes iniciales: cada medicamento con stock recibe UN lote "SIN LOTE" con su stock y su fecha de vencimiento actuales.
-- El quimico regulariza el codigo real del lote editandolo desde el boton "Lotes" del medicamento, o al registrar el siguiente ingreso.
-- Idempotente: solo crea el lote a los medicamentos que todavia no tienen ninguno. No modifica medicamentos.stock.
-- Un vencimiento vacio o invalido (0000-00-00) pasa a NULL: ese lote no genera alertas hasta que se le ponga fecha.
-- Requiere 008_schema_medicamentos_lotes.sql.
-- Despues de aplicarlo, la primera carga de la lista de medicamentos recalcula medicamentos.stock como la suma de lotes VENDIBLES:
-- el stock cuyo vencimiento ya paso sale del stock vendible y aparece como "vencido" para darlo de baja.

INSERT INTO medicamentos_lotes (medicamento_id, lote_codigo, fecha_vencimiento, cantidad_inicial, cantidad_actual, estado, observaciones, created_at)
SELECT m.id, 'SIN LOTE',
       CASE WHEN m.fecha_vencimiento IS NULL OR m.fecha_vencimiento < '1000-01-01' THEN NULL ELSE m.fecha_vencimiento END,
       m.stock, m.stock, 'activo',
       'Stock inicial migrado; regularizar el codigo de lote', NOW()
FROM medicamentos m
WHERE m.stock > 0
  AND NOT EXISTS (SELECT 1 FROM medicamentos_lotes l WHERE l.medicamento_id = m.id);
