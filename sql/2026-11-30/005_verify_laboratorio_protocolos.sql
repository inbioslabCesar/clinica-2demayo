-- Verificacion de los protocolos de laboratorio (2026-11-30). Solo lectura.
-- Con 002 y 003 aplicados debe aparecer el protocolo "Pre operatorio" (alcance general, 3 examenes).
-- Si la tabla no existe, falla: aplicar 002_schema_laboratorio_protocolos.sql.
-- Si la tabla existe pero no aparece "Pre operatorio", el catalogo de esa clinica nombra distinto algun examen
-- (hemograma completo, perfil de coagulacion o grupo y factor): crear el protocolo desde la pantalla de solicitud.
SELECT id, nombre, medico_id, especialidad, activo, JSON_LENGTH(items_json) AS examenes, items_json
FROM laboratorio_protocolos
ORDER BY id;
