# Plantillas de imagenología — Centro Médico Dorcas

Formatos validados por el Dr. Regalado, reconstruidos desde los PPT/Word originales como plantillas
dinámicas (editables desde **Plantillas de imagenología**). Logo, cabecera y pie del informe son los del sistema.

| Archivo | Plantilla |
|---|---|
| `transvaginal.json` | Ecografía transvaginal / pélvica |
| `chequeo_ginecologico.json` | Chequeo ginecológico integral (pélvico + mamas) |
| `morfologica.json` | Ecografía morfológica fetal |

## Cargarlas en una clínica

```
php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas --dry-run     # solo muestra qué haría
php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas               # crea las que no existen
php scripts/cargar_plantillas_imagenologia.php plantillas/dorcas --actualizar  # además reemplaza las existentes con el mismo nombre
```

Es idempotente, no borra ni desactiva nada, y los informes ya emitidos conservan su propia copia de la plantilla.
Una vez cargadas se editan desde el constructor como cualquier otra.

## Decisiones a revisar con el médico
- Los valores "normales" de los PPT vienen prellenados (el médico solo edita lo anormal).
- Sin prellenar a propósito (se eligen en cada estudio): visualización (Adecuada/Limitada), sexo fetal, interpretación del
  riesgo de preeclampsia y de la cervicometría. Así no se imprime "Bajo riesgo" si el cálculo no se hizo.
- Las secciones que no se llenan (p. ej. un tamizaje no realizado) no se imprimen, ni su título.
