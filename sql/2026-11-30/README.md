# 2026-11-30 — Hora real de atención en la HC y protocolos de laboratorio

## Hora real de atención en la HC
La cita tiene su fecha/hora (`consultas.fecha`, `consultas.hora`). La atención real puede empezar mucho después
si el paciente llega tarde. Se guardan dos momentos en `consultas`, siempre con la hora del servidor (Lima):

- `atencion_apertura_en`: primera apertura de la HC por el médico dueño de la consulta (respaldo).
- `atencion_inicio_en`: primera edición real del médico en la HC (hora oficial de inicio de atención).

Si no hubo edición se muestra la apertura, marcada como "(al abrir la HC)".
El código tolera que las columnas no existan: sin ellas no registra nada y no rompe la HC.

## Protocolos de laboratorio
Listas guardadas de exámenes que el médico aplica con un clic en la solicitud de laboratorio
(`/solicitud-laboratorio/:consultaId`). Mismas reglas de alcance que los protocolos de receta (personal, especialidad
o general). No guardan precios. Sin la tabla, la pantalla simplemente no muestra el bloque de protocolos.

| Script | Qué hace |
|---|---|
| `001_schema.sql` | Agrega `consultas.atencion_apertura_en` y `consultas.atencion_inicio_en` (idempotente). Obligatorio. |
| `002_schema_laboratorio_protocolos.sql` | Crea la tabla `laboratorio_protocolos` (idempotente). Obligatorio. |
| `003_data_protocolo_preoperatorio.sql` | Crea el protocolo general "Pre operatorio" (hemograma, perfil de coagulación, grupo y factor), buscando los exámenes por nombre. Opcional. |
| `004_verify.sql` | Confirma las columnas de `consultas`. |
| `005_verify_laboratorio_protocolos.sql` | Lista los protocolos de laboratorio. |
| `006_schema_recomendaciones_protocolos_autoria.sql` | Agrega a `recomendaciones_protocolos` las columnas de autoría (`autor_medico_id`, `creado_por_nombre`, `actualizado_por_nombre`) para que los protocolos de recomendaciones se compartan igual que los de receta. Obligatorio. |
| `007_verify_recomendaciones_protocolos.sql` | Debe devolver las 3 columnas. |
| `008_schema_medicamentos_lotes.sql` | Crea `medicamentos_lotes` y `movimientos_medicamento_lotes` (idempotente). Obligatorio para usar lotes. |
| `009_data_lotes_iniciales.sql` | Crea un lote "SIN LOTE" por cada medicamento con stock (su stock y vencimiento actuales). Obligatorio, después del 008. |
| `010_verify_medicamentos_lotes.sql` | Resumen de lotes por estado y consultas de control (descomentar una a la vez). |
| `011_schema_medicamentos_imagen.sql` | Agrega `medicamentos.imagen_url` (foto del medicamento, idempotente). Obligatorio para usar fotos; sin la columna el sistema funciona igual, solo sin fotos. |
| `012_verify_medicamentos_imagen.sql` | Debe devolver 1 fila (`imagen_url`). |

Las fotos se guardan en `uploads/medicamentos/` de cada servidor (el deploy no toca `uploads/`): incluirlas en los respaldos.

## Lotes de medicamentos
Un mismo medicamento puede tener varios lotes, cada uno con su vencimiento y cantidad. Al vender se descuenta primero del lote
que vence antes (FEFO); los lotes vencidos, en cuarentena o dados de baja no se venden. `medicamentos.stock` es la suma de los
lotes vendibles y lo mantiene el sistema (`modules/StockMedicamentos.php`). Sin las tablas, el sistema usa el stock simple de siempre.

Ejecutar cada verificación por separado en phpMyAdmin.
