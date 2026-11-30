# 2026-11-29

## Plantilla de ecografía transvaginal para femcarepucallpa.com — **solo datos, sin cambios de schema**
- `001_data_femcare_plantilla_eco_transvaginal.sql`: inserta en `imagenologia_plantillas` la plantilla "Ecografía Ginecológica Transvaginal"
  (tipo `ecografia`, activa) con las secciones DICTAMEN (equipo, útero, endometrio, ovarios, cérvix, Douglas) e IMPRESIÓN DIAGNÓSTICA
  (impresión, sugerencias, nota). Solo `INSERT`; idempotente (no inserta si ya existe el par `tipo_examen` + `nombre`).
- `002_verify_femcare_plantilla_eco_transvaginal.sql`: solo lectura; debe dar 1 fila con 2 secciones, 10 campos y `json_valido = 1`.
- BD destino: `u330560936_femcare_bd` (femcarepucallpa.com). **No viaja en el build**: es dato de esa BD; para otra clínica hay que ejecutarlo allí.
- Los `____` del texto son los espacios para medidas; el médico edita el texto en el informe. Se puede ajustar luego desde la pantalla de Plantillas de imagenología.

## Plantilla de ecocardiografía fetal para femcarepucallpa.com — **solo datos, sin cambios de schema**
- `003_data_femcare_plantilla_ecocardiografia_fetal.sql`: inserta "Ecocardiografía Fetal" (tipo `ecografia`, activa, `pdf_layout_mode = compact`) basada en
  `docs/ECOCARDIOGRAFIA.docx`: 6 secciones y 55 campos (datos maternos, ultrasonido, fetometría, mediciones cardiacas y Doppler, hallazgos, impresión diagnóstica).
  Solo `INSERT`, idempotente por (`tipo_examen`, `nombre`).
- `004_verify_femcare_plantilla_ecocardiografia_fetal.sql`: solo lectura; 1 fila con 6 secciones, 55 campos, `json_valido = 1` y `layout_pdf = compact`.
- El editor de plantillas no soporta tablas ni `select`: las mediciones son campos `number` (los vacíos no se imprimen) y las estructuras Normal/Anormal/No visible son
  campos de texto con "Normal" por defecto. Los campos de texto en blanco usan `____` (la API rellenaría con un texto genérico si `valor_base` quedara vacío).
- Se corrigieron erratas del Word (p. ej. "normofuncioanntes", "permebale") y se completó la frase cortada "venas pulmonares a la aurícula izquierda".

## Lote de 17 plantillas de FEMCARE para femcarepucallpa.com — **solo datos, sin cambios de schema**
- `005_data_femcare_plantillas_imagenologia_lote.sql`: 17 `INSERT` idempotentes (por `tipo_examen` + `nombre`) generados a partir de los Word de `docs/`:
  Monitoreo Fetal (Cardiotocografía), Neurosonografía Fetal, Ecografía Obstétrica + Perfil Biofísico Fetal, Histeroscopia (Informe), Mapeo de Endometriosis,
  Chequeo Ginecológico 2025 (Transvaginal + Mama), Colposcopia, Ecografía de Mama, Ecografía Obstétrica Doppler + 6D, Ecografía Morfogenética Gemelar y única
  (+ Screening de Preeclampsia + Doppler + 6D), Ecografía Obstétrica I Trimestre, Ecografía Obstétrica Menor a 11 Semanas, Ecografía Morfológica Gemelar y única
  (+ Screening de Preeclampsia + 6D), Ecografía Obstétrica FEMCARE y Ecografía Ginecológica Pélvica.
- `006_verify_femcare_plantillas_imagenologia_lote.sql`: solo lectura; debe devolver 17 filas con `json_valido = 1`.
- Todas son tipo `ecografia` (el sistema solo admite `ecografia`, `rayosx` y `tomografia`). Los `____` son espacios para completar.
- Los Word de histeroscopia y endometriosis traían datos de pacientes reales: **no se copiaron**. Tampoco las firmas/pies de otros médicos o clínicas (mama, chequeo, neurosonografía).
- Los textos "el paciente" y "no se realiza ni diagnóstico" (nota de mapeo de endometriosis) se dejaron como en el Word.
