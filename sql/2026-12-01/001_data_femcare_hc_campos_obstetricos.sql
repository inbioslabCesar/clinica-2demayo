-- ============================================================================
-- 2026-12-01 | Femcare | HC de Ginecología: campos obstétricos adicionales
-- ============================================================================
-- Pedido del médico:
--   1) Más de 4 gestas: "Total de gestas" (numérico) y gestas G5 a G12.
--   2) Junto a FUR y RC: EG (edad gestacional) y FPP (fecha probable de parto).
--
-- NO hay columnas nuevas: el formulario de la HC es dirigido por plantilla. La estructura vive en
-- hc_templates.schema_json y los valores se guardan en historia_clinica.datos (JSON). Este script solo
-- agrega campos a la plantilla `ginecologia` de la clínica `femcare`, sección g_obst.
--
-- Seguro e idempotente:
--   * Hace un respaldo previo de la plantilla en hc_templates_respaldo.
--   * Un solo UPDATE que SOLO se ejecuta si existen los tres puntos de anclaje (p, g4, rc, con su formato exacto)
--     y todavía no existe ninguna clave nueva. Si algo no coincide no modifica nada (0 filas afectadas).
--   * Ejecutarlo dos veces no cambia nada la segunda vez.
--   * Las HC antiguas no se tocan: no tienen las claves nuevas y se muestran vacías.
--
-- IMPORTANTE: ejecutar DESPUÉS de desplegar el frontend (que oculta G5-G12 hasta que se necesiten).
--
-- Resultado en la sección g_obst (28 campos):
--   G | P | Total de gestas
--   G1 | G2 | G3 | G4          (y G5 a G12 aparecen solo cuando se necesitan)
--   FUR | Rc | EG | FPP
--   Mac | Pap | Irs | Nps
--   Antecedentes ..., Motivo de consulta
-- ============================================================================

-- Misma intercalación que la tabla, para que no dependa del cliente (phpMyAdmin o consola).
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET @template_id = 'ginecologia';
SET @clinic_key  = 'femcare';
SET @motivo      = 'campos_obstetricos_2026-12-01';

-- Piezas de JSON (el mismo formato exacto que guarda el editor de plantillas)
SET @campo_false = '{"type":"text","width":"quarter","rows":2,"options":[],"break_after":false}';
SET @campo_true  = '{"type":"text","width":"quarter","rows":2,"options":[],"break_after":true}';

-- Anclajes existentes
SET @a_p  = CONCAT('"p":',  @campo_true);
SET @a_g4 = CONCAT('"g4":', @campo_false);
SET @a_rc = CONCAT('"rc":', @campo_false);

-- Reemplazos
-- p: deja de cortar la línea y se agrega "Total de gestas" (numérico) que sí corta la línea
SET @n_p = CONCAT('"p":', @campo_false,
                  ',"gestas_total":{"type":"number","width":"quarter","rows":2,"options":[],"break_after":true,"label":"Total de gestas"}');
-- g4: G5 a G12 a continuación (el formulario las muestra solo cuando hacen falta)
SET @n_g4 = CONCAT(@a_g4,
                   ',"g5":',  @campo_false, ',"g6":',  @campo_false, ',"g7":',  @campo_false, ',"g8":',  @campo_false,
                   ',"g9":',  @campo_false, ',"g10":', @campo_false, ',"g11":', @campo_false, ',"g12":', @campo_false);
-- rc: EG y FPP justo después
SET @n_rc = CONCAT(@a_rc,
                   ',"eg":{"type":"text","width":"quarter","rows":2,"options":[],"break_after":false,"label":"EG"}',
                   ',"fpp":{"type":"text","width":"quarter","rows":2,"options":[],"break_after":false,"label":"FPP"}');

-- 1) Respaldo de la plantilla antes de cambiarla (una sola vez por plantilla)
CREATE TABLE IF NOT EXISTS hc_templates_respaldo (
  id INT AUTO_INCREMENT PRIMARY KEY,
  hc_template_id INT NOT NULL,
  template_id VARCHAR(100) NOT NULL,
  clinic_key VARCHAR(120) NULL,
  version VARCHAR(50) NOT NULL,
  motivo VARCHAR(120) NOT NULL,
  schema_json LONGTEXT NOT NULL,
  creado_en TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_hc_templates_respaldo (hc_template_id, motivo)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO hc_templates_respaldo (hc_template_id, template_id, clinic_key, version, motivo, schema_json)
SELECT t.id, t.template_id, t.clinic_key, t.version, @motivo, t.schema_json
FROM hc_templates t
WHERE t.template_id = @template_id AND t.clinic_key = @clinic_key
  AND LOCATE(@a_p,  t.schema_json) > 0 AND LOCATE(@a_g4, t.schema_json) > 0 AND LOCATE(@a_rc, t.schema_json) > 0
  AND LOCATE('"fpp":', t.schema_json) = 0
  AND NOT EXISTS (SELECT 1 FROM hc_templates_respaldo r WHERE r.hc_template_id = t.id AND r.motivo = @motivo);

-- 2) Agregar los campos (todo o nada)
UPDATE hc_templates
SET schema_json = REPLACE(REPLACE(REPLACE(schema_json, @a_p, @n_p), @a_g4, @n_g4), @a_rc, @n_rc)
WHERE template_id = @template_id AND clinic_key = @clinic_key
  AND JSON_VALID(schema_json) = 1
  AND LOCATE(@a_p,  schema_json) > 0 AND LOCATE(@a_g4, schema_json) > 0 AND LOCATE(@a_rc, schema_json) > 0
  AND LOCATE('"gestas_total":', schema_json) = 0 AND LOCATE('"g5":', schema_json) = 0
  AND LOCATE('"eg":', schema_json) = 0 AND LOCATE('"fpp":', schema_json) = 0;

-- Debe indicar 1 fila afectada la primera vez y 0 las siguientes. Luego ejecutar 002_verify_hc_campos_obstetricos.sql.
SELECT ROW_COUNT() AS filas_modificadas;
