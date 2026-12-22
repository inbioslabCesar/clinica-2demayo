# Medicina Ocupacional — Iteración 1: estados de examen, regla de aptitud y confidencialidad

**Estado:** especificación para revisión (no hay código implementado). **Fecha:** 2026-12-22.
**Alcance:** módulo `ocupacional` (apagado por defecto; hoy activo solo en 2 de Mayo). Ninguna otra clínica se ve afectada.
**Objetivo del módulo:** dar a cada empresa, de forma rápida y confiable, el **dictamen de aptitud** de sus trabajadores
(apto / apto con restricciones / no apto / observado) y cuidar su salud durante el empleo. Este documento prioriza el criterio
n.º 1 (**dictamen correcto y respaldado**) y n.º 5 (**confidencialidad**).

---

## 1. Diagnóstico (hechos verificados en el código y en producción)

### 1.1 El dictamen se puede emitir sin exámenes hechos
- `api_ocupacional_ordenes.php` → `guardar_aptitud_orden` (≈ línea 3312) valida médico, restricciones y fechas, pero **no revisa el estado de los exámenes**.
- `registrar_emision_certificado_orden` (≈ línea 3482) solo exige: orden no anulada, aptitud registrada y médico con CMP y firma.
- En la instalación en producción, casi todas las órdenes tienen **aptitud y certificado emitidos** mientras que **la inmensa mayoría de sus exámenes
  sigue en «pendiente»**. El «avance» de las órdenes es mínimo: no refleja la realidad.

### 1.2 «Observado» se guarda como «No apto»
- `normalize_aptitud_enum_orden()` (≈ líneas 438-490) convierte `OBSERVADO`, `NO CONCLUIDO`, `EN PROCESO`… en **`NO_APTO`**.
- La columna `ocupacional_ordenes.aptitud_final` es `enum('APTO','APTO_CON_RESTRICCIONES','NO_APTO')`: no existe «observado».
- La pantalla ofrece «OBSERVADO» entre las opciones (`OrdenesOcupacionalesPage.jsx` ≈ línea 66). Un trabajador observado quedaría registrado como no apto.
- En el sistema original, **«Observado» no es un dictamen final**: deja la orden abierta (`estado = 0`) y habilita levantamiento, interconsulta y reemisión.
  Era cerca del **8 %** de las órdenes en el histórico del sistema original.

### 1.3 Estados disponibles hoy
| Objeto | Valores actuales |
|---|---|
| Orden (`ocupacional_ordenes.estado`) | `emitida`, `en_proceso`, `completada`, `cerrada`, `anulada` |
| Examen (`ocupacional_orden_detalle.estado_ejecucion`) | `pendiente`, `en_proceso`, `realizado`, `observado` |

`sync_estado_orden_por_detalle()` (≈ línea 823) pasa la orden a `completada` solo cuando **todos** los exámenes están `realizado` **con resultado clínico finalizado**.
No hay forma de registrar un examen **convalidado de otro centro**, **referido** o **exonerado**, ni de marcar qué exámenes son **obligatorios**
(`ocupacional_protocolo_detalle` no tiene esa columna).

### 1.4 Confidencialidad del portal de empresas
`api_empresa_portal_ordenes.php` entrega a la empresa, por orden:
- `aptitud_final`, `restriccion_final`, **`recomendacion_final`** (texto libre: puede contener datos clínicos), puesto y documento del trabajador.
- **`monto_total`** (precio de la orden; muchas órdenes tienen indicada una empresa «a quien facturar» que puede no ser la del trabajador: por verificar).
- Conteos de interconsultas (abiertas, respondidas, levantadas, **favorables / no favorables**).
- La acción `interconsulta_descargar` permite **descargar el documento de respuesta del especialista** (informe clínico).
- No entrega resultados de exámenes individuales (correcto). Cada descarga de certificado queda registrada.

### 1.5 Contraseñas de empresa
La instalación en producción opera con `OCUP_PASSWORDS_VISIBLES=1` (texto plano, visibles para administradores; decisión de transición documentada en
`docs/panel_engineer_modulos.md`). El modo seguro (hash) existe pero no está activo.

---

## 2. Diseño propuesto

### 2.1 Estados de examen (nivel detalle)
Se **agregan** valores; los existentes no cambian de significado.

| Estado | Significado | ¿Final? | Datos que exige |
|---|---|---|---|
| `pendiente` | No iniciado | No | — |
| `en_proceso` | Iniciado | No | — |
| `realizado` | Hecho en esta clínica (con formato clínico **finalizado** si el examen lo tiene) | **Sí** | Resultado finalizado |
| `observado` | Hallazgo que requiere aclaración | No | Observación |
| **`referido`** *(nuevo)* | Enviado a otro centro; se espera el resultado | No | Centro destino, fecha de envío, fecha límite (opcional) |
| **`convalidado`** *(nuevo)* | Se acepta el resultado de otro centro | **Sí** | Centro, fecha del resultado, **documento adjunto** (PDF o imagen) |
| **`exonerado`** *(nuevo)* | No se realiza, con justificación | **Sí** | Motivo (catálogo + texto) y quién autoriza |
| **`no_aplica`** *(nuevo)* | Lo descarta una regla del protocolo (sexo, edad, puesto) | **Sí** | Regla que lo descartó |

Un `referido` pasa a `convalidado` cuando llega el resultado (o a `exonerado`). Todo cambio queda en `ocupacional_orden_eventos`
(quién, cuándo, de qué estado a cuál y el motivo).

### 2.2 Obligatoriedad
- `ocupacional_protocolo_detalle.obligatorio` `TINYINT(1) NOT NULL DEFAULT 1` (casilla en la matriz de protocolos).
- `ocupacional_orden_detalle.obligatorio` `TINYINT(1) NOT NULL DEFAULT 1`: **copia al crear la orden**, así cambiar el protocolo después no altera órdenes ya emitidas.
- Los exámenes existentes quedan obligatorios por defecto (comportamiento equivalente al actual).

### 2.3 Estados de la orden
Se **agrega `observada`**; los demás nombres se conservan para no romper pantallas ni reportes.

| Estado | Cuándo |
|---|---|
| `emitida` | Registrada, sin avance |
| `en_proceso` | Algún examen iniciado |
| `completada` | **Todos los exámenes obligatorios en estado final** (realizado, convalidado, exonerado, no_aplica) = lista para el dictamen |
| `observada` *(nuevo)* | El médico la marcó como observada (ver 2.5) |
| `cerrada` | Dictamen guardado con la orden completada |
| `anulada` | Como hoy |

### 2.4 Regla de aptitud (con transición segura)
Un **modo de regla por instalación** evita cortar la operación de 2 de Mayo el primer día.

| Modo | Comportamiento al guardar aptitud / emitir certificado |
|---|---|
| `libre` | Como hoy (sin revisar exámenes) |
| **`aviso`** *(por defecto al activar)* | Si hay exámenes **obligatorios sin estado final**, el sistema **detiene** y muestra la lista. Se puede continuar solo con un **motivo escrito (≥ 10 caracteres)**; queda el evento `aptitud_con_pendientes` con la lista y el motivo |
| `estricta` | Con exámenes obligatorios pendientes **no se permite** guardar la aptitud |

- Desde la lista de pendientes, atajos para marcar cada examen como **convalidado / referido / exonerado**.
- La regla se evalúa en una **función pura** (`OcupacionalReglaAptitud`) reutilizada por backend y frontend, con pruebas unitarias.
- Plan: 2 de Mayo arranca en `aviso`; tras ~2 semanas de datos se decide pasar a `estricta`.

### 2.5 «Observado» como estado y no como dictamen
- La opción «Observado» **deja de guardarse como `NO_APTO`**. Al elegirla (requiere **motivo**):
  - `aptitud_final` queda **vacío** (o conserva el valor previo si ya había uno), no se cambia a `NO_APTO`.
  - La orden pasa a **`observada`** y se registra el evento `orden_observada`.
  - **No se puede emitir certificado** mientras esté observada.
- **Levantamiento:** acciones `observar_orden` y `resolver_observacion` (resultado: `favorable` / `no_favorable`, con observación).
  Se integra con el flujo de interconsultas existente (`levantar`). Al resolverse, la orden vuelve a `completada` y el médico registra el dictamen final.
- `normalize_aptitud_enum_orden()` se corrige: `OBSERVADO`, `NO CONCLUIDO`, `EN PROCESO` ya **no** mapean a `NO_APTO`.
  (Los valores COVID heredados del sistema original no son parte de este alcance.)
- El enum `aptitud_final` **no cambia** (sin riesgo en la tabla en producción).

### 2.6 Avance real
Las órdenes nuevas muestran `finales / obligatorios` (p. ej. «9 de 14 obligatorios») y la lista de pendientes.
Las órdenes **anteriores a la activación** (fecha `regla_desde`) **no se recalculan ni se modifican**: se muestran como «Histórico» sin barra de avance.
Los certificados ya emitidos siguen válidos tal como están.

### 2.7 Confidencialidad del portal de empresas
Tabla de **reglas del módulo** (administrador). Valores propuestos, **a confirmar con el médico que firma**:

| Regla | Opciones | Propuesto |
|---|---|---|
| `portal_ver_monto` | sí / no | **no** (es información comercial; además la orden puede facturarse a otra empresa) |
| `portal_ver_recomendacion` | sí / no | **sí**, pero con un campo **«texto para la empresa»** separado de la recomendación clínica interna (a decidir) |
| `portal_interconsultas` | `documento` / `estado` / `ninguno` | **`estado`**: la empresa ve «levantada favorable / no favorable», **no** el informe clínico |
| `regla_aptitud` | libre / aviso / estricta | `aviso` |

- Para **2 de Mayo** (en uso) se propone: aplicar **`ocultar monto`** y **`estado`** de interconsultas solo **después** de la aprobación del médico; hasta entonces se conserva el comportamiento actual.
- Para clínicas **nuevas** los valores restrictivos serían el defecto.
- El detalle clínico de los exámenes **no** se entrega a la empresa (ya es así). Las descargas siguen auditadas.

### 2.8 Contraseñas de empresa
- Mantener el modo actual hasta definir el cambio; esta iteración **no lo fuerza**.
- Agregar **«Restablecer contraseña»** (se muestra **una sola vez**) para poder pasar a `OCUP_PASSWORDS_VISIBLES=0` sin perder acceso a las empresas.
- Runbook (no es código): respaldo → `OCUP_PASSWORDS_VISIBLES=0` → `php scripts/ocupacional_hashear_contrasenas.php` (simulacro, luego `--aplicar`) → probar el login de una empresa.

---

## 3. Cambios de datos (solo **aditivos** e idempotentes)

BD ocupacional (`so2demayo` en 2 de Mayo). Se registran en `db/esquema_referencia/esquema_referencia_ocupacional.json` y se aplican con la herramienta de esquema (simulacro primero).

1. `ocupacional_orden_detalle.estado_ejecucion`: ampliar el enum con `referido`, `convalidado`, `exonerado`, `no_aplica`.
2. `ocupacional_ordenes.estado`: ampliar el enum con `observada`.
3. `ocupacional_protocolo_detalle.obligatorio` y `ocupacional_orden_detalle.obligatorio` (`TINYINT(1) NOT NULL DEFAULT 1`).
4. **Tabla nueva** `ocupacional_detalle_externo` (una fila vigente por examen; la historia queda en eventos):
   `id`, `orden_detalle_id` (único), `tipo` (`referido|convalidado|exonerado`), `centro` (160), `fecha_evento`, `fecha_limite` (nulo), `motivo` (255),
   `documento_path`, `documento_nombre`, `documento_mime`, `documento_bytes`, `autorizado_by`, `created_by/at`, `updated_by/at`.
5. **Tabla nueva** `ocupacional_configuracion` (`clave` único, `valor`, `updated_by/at`) con las reglas de 2.4 y 2.7 y `regla_desde`.
6. Adjuntos: `uploads/ocupacional_externos/`, **cerrada al acceso directo** (`.htaccess`, igual que `documentos_externos`) y servida por un endpoint con permiso.

Ningún dato existente se borra ni se reescribe. Ampliar un enum con valores nuevos es un cambio compatible.

## 4. Cambios en el backend
- Módulo nuevo `modules/OcupacionalReglaAptitud.php` (función pura: lista de exámenes + modo → pendientes / permitido / requiere motivo).
- `api_ocupacional_ordenes.php`: `guardar_aptitud_orden` y `registrar_emision_certificado_orden` aplican la regla; nuevas acciones `observar_orden`, `resolver_observacion`;
  `actualizar_detalle_orden` acepta los estados nuevos con sus datos; `sync_estado_orden_por_detalle` usa «estado final» y obligatoriedad; `listar_ordenes` devuelve `total_obligatorios`, `finales`, `pendientes_obligatorios`.
- `api_ocupacional_protocolos.php`: guardar/leer `obligatorio`.
- Nuevo `api_ocupacional_configuracion.php` (solo administrador) y endpoint de descarga de adjuntos externos.
- `api_empresa_portal_ordenes.php`: proyecta la respuesta según las reglas de 2.7 (función pura con pruebas).
- Permiso nuevo `autorizar_exoneraciones_ocupacional` (médico y administrador). Se revalida siempre en backend.

## 5. Cambios en el frontend
- **Orden → detalle:** selector de estado del examen con el formulario de datos de cada estado; adjuntar documento.
- **Modal de aptitud:** lista de pendientes obligatorios con atajos, motivo para continuar (modo `aviso`), opción «Observado» con motivo.
- **Lista de órdenes:** avance «N de M obligatorios», insignia `observada`, «Histórico» para órdenes previas.
- **Protocolos:** casilla «obligatorio» por examen.
- **Administración:** pantalla «Reglas del módulo» y «Restablecer contraseña».
- **Portal de empresas:** oculta lo que indiquen las reglas.

## 6. Pruebas
- PHP unitarias (`tests/php/run.php`): regla de aptitud (3 modos), transición de estados de la orden, proyección del portal por reglas, corrección de `normalize_aptitud_enum_orden`.
- PHP con BD de desarrollo (`--db`): flujos completos por los endpoints (observar → levantar → dictamen; convalidar con adjunto; exonerar sin permiso → 403).
- JS: lógica de avance y de pendientes.
- Regresión: orden antigua sin `obligatorio` se comporta como hoy; certificados emitidos no cambian.

## 7. Despliegue en 2 de Mayo
1. **Respaldo** de `u330560936_bd2DeMayo` y `u330560936_so2demayo`.
2. Simulacro de la herramienta de esquema (solo lectura) y luego `--aplicar`.
3. Deploy (módulo ocupacional ya activo). Regla en **`aviso`**; confidencialidad **sin cambios** hasta la aprobación del médico.
4. Verificación en solo lectura: conteos de estados, ninguna orden o certificado alterado, portal de una empresa de prueba.
5. Observar ~2 semanas (eventos `aptitud_con_pendientes`) y decidir `estricta`.

## 8. Kit de validación para el médico que firma
En la instalación actual un único médico ocupacional firma las órdenes: es el validador natural. Se le pide revisar **capturas y PDFs de ejemplo**, no código:
1. Pantalla de aptitud con exámenes pendientes (aviso y motivo).
2. Un examen **convalidado** con su documento y uno **exonerado** con motivo.
3. El flujo **observado → levantamiento → dictamen**.
4. **Qué ve la empresa** hoy y qué vería con las reglas propuestas (monto, recomendación, interconsultas).
5. Confirmar el catálogo de motivos de exoneración (propuesta: examen reciente vigente; contraindicación médica; gestante (rayos X); rechazo firmado del trabajador; no aplica al puesto; otro).

## 9. Riesgos y mitigaciones
| Riesgo | Mitigación |
|---|---|
| Cortar la operación de 2 de Mayo al exigir exámenes | Modo `aviso` primero; `estricta` solo con datos |
| Enum de producción | Solo se **agregan** valores; respaldo previo |
| Cambiar lo que ve la empresa sin aval clínico | Reglas configurables; defecto actual para 2 de Mayo hasta aprobación |
| Datos históricos | No se recalculan ni se tocan |
| Adjuntos clínicos expuestos | Carpeta cerrada y descarga con permiso y auditoría |

## 10. Decisiones pendientes (con propuesta)
1. ¿Se confirma la regla `aviso` al inicio y `estricta` después? **Sí**.
2. ¿El documento es obligatorio para «convalidado»? **Sí**.
3. ¿Quién autoriza exonerar? Médico o administrador. **Propuesto**.
4. ¿La empresa ve el monto? **No** (confirmar con el médico).
5. ¿La empresa ve el informe de la interconsulta o solo su estado? **Solo el estado** (confirmar con el médico).
6. ¿Separar «recomendación clínica» de «texto para la empresa»? **Sí**, en una iteración posterior si el médico lo pide.

## 11. Fuera de esta iteración
Formatos clínicos faltantes, trabajadores aislados de los pacientes de la clínica, carga masiva por Excel, aviso por WhatsApp, vigencia de exámenes,
documentos previos, QR del certificado, liquidación y paquete para otras clínicas. Ver la hoja de ruta acordada en la conversación del 2026-12-22.
