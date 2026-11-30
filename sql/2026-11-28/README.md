# 2026-11-28

Rendimiento de salud ocupacional (ver "Rendimiento y límites de conexión" en [docs/panel_engineer_modulos.md](../../docs/panel_engineer_modulos.md)).
**Se ejecutan en la BD ocupacional** (`u330560936_so2demayo` en 2 de Mayo; `2demayo_so` en desarrollo), no en la clínica.

- `001_schema_ocupacional_indice_eventos.sql` (recomendado, idempotente): índice `idx_ocup_orden_evt_orden_tipo (orden_id, tipo_evento)` en `ocupacional_orden_eventos`.
  El código funciona sin él; solo acelera el conteo de certificados del listado de órdenes.
- `002_schema_opcional_quitar_indice_duplicado.sql` (opcional, idempotente): quita `idx_ocup_detalle_orden_id` de `ocupacional_orden_detalle` solo si
  `idx_ocup_orden_detalle_orden` (idéntico, sobre `orden_id`) también existe.
- `003_verify.sql`: solo lectura; usa el nombre de la BD de forma explícita (`@bd`, producción `u330560936_so2demayo`; en desarrollo cambiarlo a `2demayo_so`), así no depende de la BD seleccionada en phpMyAdmin. El primer SELECT debe dar 2 filas (`orden_id`, `tipo_evento`) y el segundo 1 (`idx_ocup_orden_detalle_orden`, si se aplicó `002`).
- **No viaja en el build:** `sql/` no se despliega; aplicar a mano en cada instalación con módulo ocupacional.
- Pendiente de referencia: tras aplicar `001` en la BD de desarrollo ocupacional, regenerar
  `db/esquema_referencia/esquema_referencia_ocupacional.json` con
  `php scripts/esquema_bd/generar_esquema_referencia.php --bd=2demayo_so --salida=db/esquema_referencia/esquema_referencia_ocupacional.json`
  (revisar el diff: debe añadir solo el índice nuevo) para que el actualizador lo propague a los clientes.
