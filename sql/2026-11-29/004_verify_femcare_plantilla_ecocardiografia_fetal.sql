-- Verificacion (solo lectura): debe devolver 1 fila (activa, tipo ecografia) con 6 secciones, 55 campos, json_valido = 1 y layout compact.
-- Ejecutar en la BD de femcarepucallpa.com (u330560936_femcare_bd).
SELECT id, nombre, tipo_examen, es_activa,
       JSON_LENGTH(estructura_json, '$.sections') AS secciones,
       JSON_LENGTH(estructura_json, '$.sections[0].campos') + JSON_LENGTH(estructura_json, '$.sections[1].campos')
         + JSON_LENGTH(estructura_json, '$.sections[2].campos') + JSON_LENGTH(estructura_json, '$.sections[3].campos')
         + JSON_LENGTH(estructura_json, '$.sections[4].campos') + JSON_LENGTH(estructura_json, '$.sections[5].campos') AS campos,
       JSON_VALID(estructura_json) AS json_valido,
       JSON_UNQUOTE(JSON_EXTRACT(estructura_json, '$.pdf_layout_mode')) AS layout_pdf
FROM imagenologia_plantillas
WHERE tipo_examen = 'ecografia' AND nombre = 'Ecocardiografía Fetal';
