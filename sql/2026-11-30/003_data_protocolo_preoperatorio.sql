-- Protocolo inicial "Pre operatorio" (general: lo ven todos los medicos): hemograma, perfil de coagulacion y grupo sanguineo.
-- Los ids de examenes cambian entre clinicas, por eso se buscan por nombre en el catalogo (solo activos).
-- Idempotente: no inserta si ya existe un protocolo general activo con ese nombre, ni si falta alguno de los 3 examenes.
-- Despues de aplicarlo revisar 004_verify.sql: si no aparece el protocolo, el catalogo de esa clinica nombra distinto algun examen.
-- Requiere 002_schema_laboratorio_protocolos.sql.

INSERT INTO laboratorio_protocolos (nombre, especialidad, medico_id, activo, items_json, creado_por_nombre)
SELECT 'Pre operatorio', NULL, NULL, 1,
       JSON_ARRAY(
         JSON_OBJECT('id', h.id, 'nombre', h.nombre),
         JSON_OBJECT('id', c.id, 'nombre', c.nombre),
         JSON_OBJECT('id', g.id, 'nombre', g.nombre)
       ),
       'Sistema'
FROM (SELECT id, TRIM(nombre) AS nombre FROM examenes_laboratorio WHERE activo = 1 AND nombre LIKE 'HEMOGRAMA COMPLETO%' ORDER BY id LIMIT 1) h
JOIN (SELECT id, TRIM(nombre) AS nombre FROM examenes_laboratorio WHERE activo = 1 AND nombre LIKE 'PERFIL DE COAGULACI%' ORDER BY id LIMIT 1) c
JOIN (SELECT id, TRIM(nombre) AS nombre FROM examenes_laboratorio WHERE activo = 1 AND nombre LIKE 'GRUPO Y FACTOR%' ORDER BY id LIMIT 1) g
WHERE NOT EXISTS (
  SELECT 1 FROM laboratorio_protocolos
  WHERE nombre = 'Pre operatorio' AND medico_id IS NULL AND COALESCE(especialidad, '') = '' AND activo = 1
);
