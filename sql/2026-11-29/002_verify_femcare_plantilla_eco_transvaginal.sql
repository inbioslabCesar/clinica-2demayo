-- Verificacion (solo lectura): debe devolver 1 fila (activa, tipo ecografia) con 2 secciones, 10 campos y json_valido = 1.
-- Ejecutar en la BD de femcarepucallpa.com (u330560936_femcare_bd).
SELECT id, nombre, tipo_examen, es_activa,
       JSON_LENGTH(estructura_json, '$.sections') AS secciones,
       JSON_LENGTH(estructura_json, '$.sections[0].campos') + JSON_LENGTH(estructura_json, '$.sections[1].campos') AS campos,
       JSON_VALID(estructura_json) AS json_valido
FROM imagenologia_plantillas
WHERE tipo_examen = 'ecografia' AND nombre = 'Ecografía Ginecológica Transvaginal';
