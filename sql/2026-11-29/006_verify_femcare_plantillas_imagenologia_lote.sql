-- Verificacion (solo lectura): debe devolver 17 filas (activas, tipo ecografia, json_valido = 1).
-- Ejecutar en la BD de femcarepucallpa.com (u330560936_femcare_bd).
SELECT id, nombre, es_activa, JSON_VALID(estructura_json) AS json_valido, JSON_LENGTH(estructura_json, '$.sections') AS secciones,
       JSON_UNQUOTE(JSON_EXTRACT(estructura_json, '$.pdf_layout_mode')) AS layout_pdf
FROM imagenologia_plantillas
WHERE tipo_examen = 'ecografia' AND nombre IN (
  'Monitoreo Fetal (Cardiotocografía)',
  'Neurosonografía Fetal',
  'Ecografía Obstétrica + Perfil Biofísico Fetal',
  'Histeroscopia (Informe)',
  'Mapeo de Endometriosis',
  'Chequeo Ginecológico 2025 (Transvaginal + Mama)',
  'Colposcopia',
  'Ecografía de Mama',
  'Ecografía Obstétrica Doppler + 6D',
  'Ecografía Morfogenética Gemelar + Screening de Preeclampsia + Doppler + 6D',
  'Ecografía Morfogenética + Screening de Preeclampsia + Doppler + 6D',
  'Ecografía Obstétrica I Trimestre',
  'Ecografía Obstétrica Menor a 11 Semanas',
  'Ecografía Morfológica Gemelar + Screening de Preeclampsia + 6D',
  'Ecografía Morfológica + Screening de Preeclampsia + 6D',
  'Ecografía Obstétrica FEMCARE',
  'Ecografía Ginecológica Pélvica'
)
ORDER BY id;
