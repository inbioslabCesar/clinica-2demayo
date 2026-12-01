# 2026-12-01 — HC de Ginecología (Femcare): campos obstétricos adicionales

Pedido del médico para la plantilla **Ginecología** de `femcarepucallpa.com`, sección **G Obst**:

1. **Más de 4 gestas:** se agrega **Total de gestas** (numérico) y las gestas **G5 a G12**.
2. **EG** (edad gestacional) y **FPP** (fecha probable de parto), junto a **FUR** y **Rc**.

## Cómo está armada la HC (importante)
El formulario de la HC es **dirigido por plantilla**: los campos se definen en `hc_templates.schema_json` y los valores se guardan
como JSON en `historia_clinica.datos`. Por eso **no hay columnas nuevas** ni migración de datos: solo se agregan campos a la
plantilla. Las HC antiguas no se tocan (no tienen las claves nuevas y las muestran vacías). Esos campos también se pueden editar
desde *Configuración → Plantillas HC*.

Las gestas G5–G12 **no se dibujan todas a la vez**: el formulario las muestra solo cuando hacen falta (ya tienen valor, el *Total de
gestas* indica que existen, o el médico pulsa **+ Agregar gesta**). En modo lectura solo se ven las que tienen valor, y la
impresión solo incluye campos con datos.

## Scripts
| Script | Qué hace |
|---|---|
| `001_data_femcare_hc_campos_obstetricos.sql` | Respalda la plantilla en `hc_templates_respaldo` y agrega los campos (28 en total en G Obst). **Idempotente**: la segunda vez no cambia nada. Solo se aplica si la plantilla tiene el formato esperado; si no, no toca nada. |
| `002_verify_hc_campos_obstetricos.sql` | Solo lectura. Se puede ejecutar antes (17 campos, todo en 0) y después (28 campos, todo en 1). |
| `003_rollback_hc_campos_obstetricos.sql` | Quita solo los campos agregados y conserva cualquier otro cambio de la plantilla. |

## Pasos
1. **Desplegar primero el frontend** (workflow *Deploy a Hostinger* desde `main`). Sin ese despliegue, G5–G12 se verían todas siempre.
2. Respaldo de la base (phpMyAdmin → Exportar, o `mysqldump`).
3. En phpMyAdmin, base de Femcare, pestaña SQL: ejecutar `001_…`. Debe mostrar `filas_modificadas = 1`.
4. Ejecutar `002_…`: `json_valido = 1`, `campos_g_obst = 28`, `tiene_* = 1`, `eg_junto_a_rc = 1`, `orden_ok = 1`, `veces_* = 1`.
5. Probar en una HC: aparecen **Total de gestas**, **EG** y **FPP**; escribir `Total de gestas = 6` muestra G5 y G6; el botón agrega la siguiente.
6. Reversa si hiciera falta: ejecutar `003_…` (o restaurar desde `hc_templates_respaldo`, explicado en el propio script).

Si en el paso 3 sale `filas_modificadas = 0` en la primera ejecución, la plantilla de la clínica ya fue editada y no coincide con el
formato esperado: no se modificó nada; avisar para ajustar el script.

## Archivos del cambio
- Base de datos: **no** hay columnas nuevas. Una tabla nueva de respaldo (`hc_templates_respaldo`) y una fila actualizada de `hc_templates`
  (`template_id = 'ginecologia'`, `clinic_key = 'femcare'`).
- Frontend: `src/components/paciente/FormularioHistoriaClinica.jsx`, `src/utils/gestasExtra.js`, `src/pages/HistoriaClinicaPage.jsx`.
- Pruebas: `tests/php/run.php` (SQL contra el texto real de la plantilla de producción) y `tests/php/support/hc_template_ginecologia_femcare.json`.
