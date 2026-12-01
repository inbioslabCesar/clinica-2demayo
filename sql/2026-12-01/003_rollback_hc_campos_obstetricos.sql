-- ============================================================================
-- REVERSA de 001_data_femcare_hc_campos_obstetricos.sql
-- Quita de la plantilla `ginecologia` de `femcare` los campos agregados (Total de gestas, G5-G12, EG, FPP) y devuelve
-- el salto de línea de P. Conserva cualquier otro cambio que la clínica haya hecho en la plantilla.
--
-- Los valores ya escritos en esos campos dentro de historias clínicas NO se borran (siguen en historia_clinica.datos,
-- solo dejan de mostrarse). Si se vuelve a aplicar el 001 reaparecen.
--
-- Si 0 filas afectadas: la clínica ya editó alguno de los campos nuevos y el texto no coincide. Alternativa: restaurar la
-- plantilla completa desde el respaldo (pierde los cambios hechos después del 001):
--   UPDATE hc_templates t JOIN hc_templates_respaldo r ON r.hc_template_id = t.id AND r.motivo = 'campos_obstetricos_2026-12-01'
--   SET t.schema_json = r.schema_json
--   WHERE t.template_id = 'ginecologia' AND t.clinic_key = 'femcare';
-- ============================================================================
-- Misma intercalación que la tabla, para que no dependa del cliente (phpMyAdmin o consola).
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET @template_id = 'ginecologia';
SET @clinic_key  = 'femcare';

SET @campo_false = '{"type":"text","width":"quarter","rows":2,"options":[],"break_after":false}';
SET @campo_true  = '{"type":"text","width":"quarter","rows":2,"options":[],"break_after":true}';

SET @a_p  = CONCAT('"p":',  @campo_true);
SET @a_g4 = CONCAT('"g4":', @campo_false);
SET @a_rc = CONCAT('"rc":', @campo_false);

SET @n_p = CONCAT('"p":', @campo_false,
                  ',"gestas_total":{"type":"number","width":"quarter","rows":2,"options":[],"break_after":true,"label":"Total de gestas"}');
SET @n_g4 = CONCAT(@a_g4,
                   ',"g5":',  @campo_false, ',"g6":',  @campo_false, ',"g7":',  @campo_false, ',"g8":',  @campo_false,
                   ',"g9":',  @campo_false, ',"g10":', @campo_false, ',"g11":', @campo_false, ',"g12":', @campo_false);
SET @n_rc = CONCAT(@a_rc,
                   ',"eg":{"type":"text","width":"quarter","rows":2,"options":[],"break_after":false,"label":"EG"}',
                   ',"fpp":{"type":"text","width":"quarter","rows":2,"options":[],"break_after":false,"label":"FPP"}');

UPDATE hc_templates
SET schema_json = REPLACE(REPLACE(REPLACE(schema_json, @n_rc, @a_rc), @n_g4, @a_g4), @n_p, @a_p)
WHERE template_id = @template_id AND clinic_key = @clinic_key
  AND LOCATE(@n_p, schema_json) > 0 AND LOCATE(@n_g4, schema_json) > 0 AND LOCATE(@n_rc, schema_json) > 0;

SELECT ROW_COUNT() AS filas_revertidas;
