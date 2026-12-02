# Separar cotización, reserva y atención — diagnóstico y plan

Estado: **diseño aprobado en lo conceptual, sin implementar**. Pendiente de decisiones (sección 8). Este documento existe para no repetir el análisis: al empezar, solo hay que cerrar las decisiones y seguir el plan por fases.

Pantallas de origen del problema: `/cotizaciones`, `/seleccionar-servicio?paciente_id=…` (cotizador express) y `/recordatorios-citas`. Desde las tres se puede cotizar o agendar servicios.

---

## 1. Problema

Cotizar, reservar un horario y atender están mezclados en una sola cosa. Una cotización con fecha crea una consulta real que sigue ocupando la agenda aunque nunca se pague, y las cotizaciones no caducan, así que se acumulan.

### Hallazgos en el código (verificados el 2026-12-01)

1. **Cotizar con horario crea una fila en `consultas`** con estado `pendiente`, sin pago. Se ve en datos: cotizaciones `pendiente` con consulta `pendiente` de origen `cotizador` (21) y `agendada` (49). El modal "Elegir fecha y horario de consulta" del cotizador express lo hace al pulsar "Agregar con horario".
2. **Esa consulta ocupa al médico.** [`modules/AgendaMedicoRegla.php`](../modules/AgendaMedicoRegla.php): `agenda_estados_consulta_liberan()` solo libera `cancelada`, `anulada` y `completada`. Una consulta `pendiente` bloquea la hora para siempre. Para eventos de agenda de servicios (`agenda_servicios_cotizacion`) libera `cancelado`, `no_asistio`, `anulada`, `completado`, `atendido`, `espontaneo`, `pagado`.
3. **Las cotizaciones no tienen vigencia ni vencimiento.** Estados actuales de `cotizaciones.estado`: `pendiente`, `parcial`, `pagado`, `anulada`, `control`, `informativo`, `exonerada`. Un trigger de la tabla (`bu_cotizaciones_saldo_guard`) fuerza `pagado` cuando el saldo es 0 y respeta solo `anulada` (ojo: **`anulada`, femenino**; cualquier otro valor lo revierte el trigger).
4. **Hay una excepción ya diseñada:** la *habilitación anticipada* (atender antes de pagar) en `consultas_habilitaciones_anticipadas`, con su propia expiración. Se debe conservar como excepción explícita.
5. **Datos de la base de desarrollo** (orden de magnitud, no de producción): 356 cotizaciones `pendiente`, de las cuales 354 tienen más de 30 días; 70 tienen una consulta `pendiente` con fecha ya pasada (citas fantasma). Ninguna tiene abono.
6. Existe una "reserva sin turno" (hora referencial manual cuando no hay horas libres): se registra para permitir agenda futura. Debe integrarse al nuevo concepto de reserva.

---

## 2. Cómo lo hacen las clínicas profesionales

Separan tres cosas con ciclo de vida propio:

| Concepto | Qué es | Vida |
|---|---|---|
| **Cotización (presupuesto)** | Precio ofrecido. Sin horario ni obligación | Tiene vigencia y vence sola (7–15 días) |
| **Reserva / cita** | Un horario apartado | Temporal hasta confirmarse; se libera sola si no se confirma |
| **Atención (episodio)** | El paciente ya pagó o fue autorizado y entra al flujo clínico | check-in → en atención → completada |

La atención nace al **confirmarse** (pago, autorización de convenio/seguro o habilitación explícita). Un presupuesto nunca aparece como atención.

---

## 3. Flujo objetivo

```
COTIZAR            RESERVAR HORARIO          CONFIRMAR              ATENDER
cotización  ─────► reserva temporal  ───────► cita confirmada ────► atención
(vigente N días)   (vence en N min/horas)     (pagó / autorizado)   (check-in, HC, cobro)
     │                    │
  vence → "vencida"   vence → libera el horario
```

### Estados

- **Cotización:** `borrador` → `vigente` → `aceptada` (se convierte) | `vencida` | `anulada`.
- **Reserva:** `reservada` (con hora de vencimiento) → `confirmada` | `liberada`.
- **Atención:** solo existe desde `confirmada`.

### Reglas

1. Cotizar **sin fecha** no crea ninguna consulta.
2. Cotizar **con horario** crea una **reserva temporal** con vencimiento (duración configurable por clínica, ver decisión D2/D4).
3. La agenda del médico cuenta como ocupada una reserva **solo mientras no haya vencido**.
4. Al **pagar**, la reserva pasa a `confirmada` y aparece en "Atenciones". Antes, no.
5. Si el horario ya se perdió al pagar, se pide elegir otro (como hoy con "sin turno").
6. Las excepciones se mantienen como confirmaciones explícitas: **habilitación anticipada, contratos, convenios/seguros, controles gratuitos, exoneradas**.
7. Las cotizaciones vencidas **no se borran**: pasan a `vencida` (auditoría y reportes) y se pueden **reactivar** o recotizar.
8. El vencimiento se evalúa **al leer** (listar, reservar, calcular disponibilidad) y se limpia en lote de forma periódica. No depende de un cron (Hostinger lo permite, pero es opcional).

---

## 4. Cambios por pantalla

- **`/cotizaciones`**: muestra la vigencia ("vence en 3 días"); filtros *vigente / vencida / aceptada*; botón **Reactivar** para las vencidas.
- **`/seleccionar-servicio` y cotizador express**: "Cotizar" y "Reservar horario" pasan a ser dos pasos. La reserva muestra el temporizador.
- **`/recordatorios-citas`**: solo citas **confirmadas**; las reservas sin confirmar aparecen aparte.
- **Atenciones**: solo lo confirmado o pagado.

---

## 5. Datos que se tocarían

Todo con `CREATE`/`ALTER` automáticos tolerantes (patrón `ensureColumna` / `CREATE TABLE IF NOT EXISTS` del resto del sistema). Cada clínica tiene su propia BD; los cambios deben ser idempotentes.

- `cotizaciones`: fecha de vigencia (`vigente_hasta`) y estado `vencida`.
  - Atención: el trigger `bu_cotizaciones_saldo_guard` solo respeta `anulada`; hay que **ajustarlo** o modelar el vencimiento en otra columna (por ejemplo `vencida_en`) para no depender del `estado`. **Decidir esto antes de implementar.**
- `consultas`: estado `reservada` y `reserva_expira_en`.
- `agenda_estados_consulta_liberan()` y la regla de ocupación: una `reservada` vencida libera.
- Un servicio que expire y limpie lo vencido (al leer y en lote).
- Configuración por clínica: vigencia de cotización, duración de reserva.

Archivos que probablemente se modifiquen:
`api_cotizaciones.php` (muy grande: `crear_consulta_desde_cotizacion`, `asegurar_consulta_desde_cotizacion_interno`, `resolver_estado_financiero_cotizacion`), `modules/AgendaMedicoRegla.php`, `modules/ConsultasAgendaCore.php`, `api_consultas.php`, `api_historia_clinica.php` (reglas de próxima cita), `src/pages/CotizacionesPage.jsx`, `SeleccionarServicioPage.jsx`, `RecordatoriosCitasPage.jsx`, `CotizadorExpressPanel.jsx`, `AgendarConsulta.jsx`.

---

## 6. Riesgos

- Honorarios, paquetes, contratos y cobros se enlazan a la consulta: probar que una consulta confirmada conserva todo igual.
- Las citas fantasma y las cotizaciones viejas requieren **migración con respaldo y aprobación**.
- Pagos parciales y "paga después de atender": cada clínica trabaja distinto.
- Contratos y agenda de contrato programan eventos futuros sin pago inmediato: no deben caer en la regla de vencimiento.
- Controles de HC (`hc_proxima`) y reevaluaciones crean consultas sin cotización pagada: se tratan como confirmadas por origen.

---

## 7. Plan por fases

1. **Vigencia de cotizaciones**: vencimiento automático y filtro en `/cotizaciones`. No toca la agenda (menor riesgo).
2. **Reserva temporal**: estado `reservada` con temporizador y la regla de ocupación.
3. **Atención solo desde confirmado**: separar "Atenciones" de las reservas.
4. **Migración**: marcar como vencidas las pendientes viejas y liberar citas fantasma. Solo con respaldo y aprobación explícita; una clínica a la vez.

Cada fase: rama nueva, pruebas (suite `php tests/php/run.php --db`), prueba en desarrollo, y despliegue por GitHub clínica por clínica con revisión previa en solo lectura.

---

## 8. Decisiones pendientes (cerrar antes de empezar)

- **D1. Vigencia de la cotización.** Recomendado: configurable por clínica, 7 días por defecto.
- **D2. Duración de la reserva** de horario sin pagar. Recomendado: hasta el final del día para citas de ese día; 24 h para citas futuras; configurable.
- **D3. Clínicas que atienden y cobran después.** ¿Basta la habilitación anticipada actual o hace falta otro mecanismo?
- **D4. Citas programadas con anticipación.** ¿Quedan apartadas sin pagar hasta la fecha (agenda real), o se liberan antes? Si quedan apartadas, la reserva dura hasta cierta hora previa a la cita.
- **D5.** Cómo modelar `vencida` frente al trigger de `cotizaciones` (ver sección 5).

Con D1–D5 cerradas, la fase 1 se puede implementar directamente.
