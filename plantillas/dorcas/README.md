# Plantillas de imagenología — Centro Médico Dorcas

Formatos validados por el Dr. Regalado, reconstruidos desde los PPT/Word originales como plantillas
dinámicas (editables desde **Plantillas de imagenología**). Logo, cabecera, firma y pie del informe son los del sistema.

| Archivo | Plantilla |
|---|---|
| `transvaginal.json` | Ecografía transvaginal / pélvica (PÉLVICO) |
| `chequeo_ginecologico.json` | Chequeo ginecológico integral (PÉLVICO + MAMA) |
| `morfologica.json` | Ecografía morfológica fetal (MORFOLOGIA FETAL) |

## Cargarlas en una clínica

```
php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas --dry-run     # solo muestra qué haría
php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas               # crea las que no existen
php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas --actualizar  # además reemplaza las existentes con el mismo nombre
```

Es idempotente, no borra ni desactiva nada, y los informes ya emitidos conservan su propia copia de la plantilla.

## Fidelidad con el formato del doctor
- **Los textos son los del PPTX, tal cual**, incluida su ortografía (ver abajo). La nota legal de la Morfológica se toma
  textualmente del archivo y es una *nota fija*: se imprime igual en todos los informes y el médico no la edita.
- La tabla «ESTRUCTURA | DESCRIPCIÓN» es un campo **Ficha**: cada fila es un rótulo y una frase con huecos prellenada con
  el resultado normal; el médico solo cambia lo anormal. Las filas/rótulos sin datos no se imprimen.
- Lo que el original resuelve con «Homogéneo / Heterogéneo» (alternativas en rojo) es una lista desplegable.
- Valores prellenados como en el original: «no» en antecedentes, «espontánea», «Limitada», «Adecuado», «Negativo»,
  «Bajo riesgo», «Ninguno», «Continuar con los controles obstétricos programados.», etc.

## Erratas del original que se conservaron (para que el doctor decida)
«Carácterísticas Matenas y del Embarazo», «DESCRICIÓN» (mama), «preeclamsia», «cervicometria», «Talamos», «Orbitas»,
«liquido libre», «Numero de vasos de cordón». Corregirlas es cambiar el texto en el constructor (o en el JSON y volver a cargar con `--actualizar`).
