# Plantillas de imagenología — Centro Médico Dorcas

Las 14 ecografías validadas por el Dr. Regalado, reconstruidas desde los PPT/Word originales como plantillas
dinámicas (editables desde **Plantillas de imagenología**). Logo, cabecera, firma y pie del informe son los del sistema.

| Archivo | Plantilla |
|---|---|
| `chequeo_ginecologico.json` | Chequeo ginecológico integral (PÉLVICO + MAMA) |
| `transvaginal.json` | Ecografía transvaginal / pélvica |
| `mama.json` | Ecografía de mama |
| `piso_pelvico.json` | Ecografía de piso pélvico |
| `mapeo_endometriosis.json` | Mapeo de endometriosis |
| `permeabilidad_trompas.json` | Valoración de permeabilidad de trompas |
| `colposcopia.json` | Reporte de colposcopia (con rueda colposcópica; el médico coloca marcas numeradas) |
| `menor_11_semanas.json` | Ecografía menor de 11 semanas |
| `obstetrica.json` | Ecografía obstétrica Dorcas |
| `morfologica.json` | Ecografía morfológica fetal |
| `genetica.json` | Ecografía genética primer trimestre (con diagrama de cortes a–q) |
| `doppler.json` | Crecimiento fetal Doppler |
| `ecocardiografia.json` | Ecocardiografía fetal |
| `neurosonografia.json` | Neurosonografía fetal |

`assets/` contiene los dos diagramas (cortes del primer trimestre y rueda colposcópica) y los dos logos del encabezado; el cargador los sube a cada clínica (una sola vez por corrida).

## Cargarlas en una clínica

```
php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas --dry-run     # solo muestra qué haría
php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas               # crea las que no existen
php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas --actualizar  # además reemplaza las existentes con el mismo nombre
```

Es idempotente, no borra ni desactiva nada, y los informes ya emitidos conservan su propia copia de la plantilla.
Las plantillas quedan con fecha antigua a propósito para no convertirse en la predeterminada de todas las ecografías.

## Encabezado «estilo Dorcas»
Cada plantilla trae `encabezado_pdf`: logo Dorcas (con su texto) a la izquierda, la línea «Ultrasonido avanzado» y el título del
estudio en MAYÚSCULAS dentro de un banner con barras azules. Los **7 estudios fetales** llevan además el logo **Medicina Fetal**
arriba a la derecha (y el banner debajo del logo Dorcas); en los demás el banner ocupa ese lado derecho. Colposcopia no lleva
la línea «Ultrasonido avanzado». Se edita desde el constructor («Encabezado del PDF»). Los logos (`assets/logo_*.png`) se
extrajeron de los PDF originales; si el doctor tiene versiones de mejor calidad, se cambian desde el constructor.
Las otras clínicas no tienen este bloque y conservan el encabezado del sistema.

## Fidelidad con el formato del doctor
- **Los textos son los del PPTX/DOCX, tal cual**, incluida su ortografía; las notas legales son *notas fijas* (se imprimen
  igual en todos los informes y el médico no las edita). Se verificó con una auditoría automática contra cada archivo.
- Tabla «ESTRUCTURA | DESCRIPCIÓN» = campo **Ficha**; las tablas «Normal / Anormal / No visible» con texto = Ficha con
  columnas adicionales; los checklists de anatomía fetal = **Checklist** con filas de grupo.
- Lo que el original resuelve con «Homogéneo / Heterogéneo» (alternativas en rojo) es una lista desplegable.

## Valores de muestra que el original trae prellenados (confirmar con el doctor)
«no» en antecedentes, «espontánea», «Limitada», «Adecuado», «Negativo», «Bajo riesgo», «Ninguno»; en **Doppler**: FCF «140 lpm»
y columna de líquido «40»; en el **Mapeo**, el texto de ejemplo de las lesiones (Patología miometrial / anexial). Si el
médico no los cambia, se imprimen tal cual.

## Erratas del original que se conservaron (para que el doctor decida)
«Carácterísticas Matenas y del Embarazo», «DESCRICIÓN» (mama), «Partos nates de 34 semanas», «preeclamsia», «cervicometria»,
«Talamos», «Orbitas», «liquido libre», «Alcohol::», «Cuepo del cuerpo calloso», «Hemsferio», «transveersal», «Ecograficamnete»,
«haito genital», «Uréter derecho» repetido (el 2.º sería izquierdo), «VAGIANAL», «Resíduo». Corregirlas es cambiar el texto en
el constructor (o en el JSON y volver a cargar con `--actualizar`).

## No incluido a propósito
Carátula, logos, cabecera y pie de Dorcas, y el bloque de firma impreso en el PPT: el informe usa los del sistema
(nombre, CMP y RNE del médico asignado).
