-- Verificación (solo lectura) de los campos obstétricos de la HC de Ginecología de Femcare.
-- Debe devolver UNA fila con: json_valido = 1, campos_g_obst = 28, tiene_* = 1, eg_junto_a_rc = 1,
-- orden_ok = 1 y veces_* = 1 (ninguna clave repetida).
-- Se puede ejecutar ANTES de aplicar el 001 (tiene_* = 0, campos_g_obst = 17) y DESPUÉS (todo 1, 28 campos).
-- Misma intercalación que la tabla, para que no dependa del cliente (phpMyAdmin o consola).
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET @template_id = 'ginecologia';
SET @clinic_key  = 'femcare';

SELECT t.id, t.template_id, t.clinic_key, t.version,
       JSON_VALID(t.schema_json)                                                   AS json_valido,
       JSON_LENGTH(JSON_EXTRACT(t.schema_json, '$.sections.g_obst'))               AS campos_g_obst,
       (LOCATE('"gestas_total":', t.schema_json) > 0)                              AS tiene_total_gestas,
       (LOCATE('"g5":', t.schema_json) > 0 AND LOCATE('"g12":', t.schema_json) > 0) AS tiene_g5_a_g12,
       (LOCATE('"eg":', t.schema_json) > 0)                                        AS tiene_eg,
       (LOCATE('"fpp":', t.schema_json) > 0)                                       AS tiene_fpp,
       (LOCATE('"rc":', t.schema_json) < LOCATE('"eg":', t.schema_json)
        AND LOCATE('"eg":', t.schema_json) < LOCATE('"fpp":', t.schema_json)
        AND LOCATE('"fpp":', t.schema_json) < LOCATE('"mac":', t.schema_json))     AS eg_junto_a_rc,
       (LOCATE('"p":', t.schema_json) < LOCATE('"gestas_total":', t.schema_json)
        AND LOCATE('"g4":', t.schema_json) < LOCATE('"g5":', t.schema_json)
        AND LOCATE('"g12":', t.schema_json) < LOCATE('"fur":', t.schema_json))     AS orden_ok,
       (LENGTH(t.schema_json) - LENGTH(REPLACE(t.schema_json, '"eg":', ''))) / LENGTH('"eg":')                      AS veces_eg,
       (LENGTH(t.schema_json) - LENGTH(REPLACE(t.schema_json, '"fpp":', ''))) / LENGTH('"fpp":')                    AS veces_fpp,
       (LENGTH(t.schema_json) - LENGTH(REPLACE(t.schema_json, '"gestas_total":', ''))) / LENGTH('"gestas_total":')  AS veces_total_gestas
FROM hc_templates t
WHERE t.template_id = @template_id AND t.clinic_key = @clinic_key;

-- Solo DESPUÉS de aplicar el 001 (la tabla de respaldo la crea el 001): debe haber 1 respaldo de la plantilla.
-- Ejecutar por separado, quitando los dos guiones del inicio:
-- SELECT r.id, r.hc_template_id, r.template_id, r.clinic_key, r.version, r.motivo, r.creado_en, LENGTH(r.schema_json) AS bytes_respaldo
-- FROM hc_templates_respaldo r
-- WHERE r.template_id = 'ginecologia' AND r.clinic_key = 'femcare' AND r.motivo = 'campos_obstetricos_2026-12-01';
