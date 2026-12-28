# Agenda del día, llegada del paciente y cobros pendientes (diseño)

Rama: `feat/recordatorios-agenda-del-dia`. Se prueba primero en desarrollo y se despliega a producción solo cuando la lógica
completa esté lista. Pensado para **todas** las clínicas: todo cambio es aditivo, las pantallas actuales siguen igual hasta
que exista el dato nuevo, y las tablas/columnas nuevas se crean solas (como `orden_nombre_paciente`).

## Origen
Femcare lleva una hoja de cálculo por día (citas, pagos, adelantos, llegada, ventas de mostrador e interesadas). Se midió
contra el sistema (sin datos personales en este documento):

- 749 citas en 27 días (≈28/día, pico 58). El 34 % se registra el mismo día; el 58 % con anticipación.
- El sistema ya conoce la cita **el día que el paciente llega** (cotizar/cobrar/agendar); las **reservas futuras viven solo
  en la hoja** (hoy reservar exige una cotización completa).
- «Hora de llegada» se anota en el 79 % de las filas de la hoja; el sistema no la guarda (la cola del médico solo tiene
  `created_at/updated_at`, que se sobrescriben, y Femcare no usa esa cola).
- La columna «Referencia» de la hoja no es captación: es **la recepcionista que programa o reprograma**. El sistema ya
  guarda `created_by/updated_by` en la agenda y un registro de reprogramaciones.
- Cobros: 395 pagadas al reservar, 143 sin pago, 44 «a cuenta» (≈ S/ 10 900 por cobrar). El sistema ya soporta cobro
  parcial (estado `parcial`), pero Femcare no lo usa.
- En farmacia no hay «a cuenta» (80 % pagadas completas en el mostrador): no se crea un flujo propio; el saldo con fecha
  prometida es general.

## Piezas (orden de trabajo)
1. **Llegada del paciente** (evento por paciente y día) + botón «Llegó» + vista en el panel del médico, laboratorio e imagenología.
2. **Tipo de ingreso** calculado (próxima cita, reprogramada, programada, espontánea, control) visible para médico, laboratorio e imagenología.
3. **Saldos con fecha prometida** («¿cuándo pagaría?») y su aviso en Recordatorios y al llegar.
4. **Limpieza de cotizaciones viejas sin pagar** (configurable, con simulacro, solo las seguras).
5. **Agenda del día** (vista tipo hoja: hora, paciente, servicio, precio, pagado por método, saldo, confirmación, llegada, observación).
6. **Mensajes de WhatsApp configurables** por servicio (recomendaciones previas) con cola «Siguiente» (wa.me, sin costo).
7. **Reservar cita en 15 segundos** (sin cotización completa) con adelanto opcional y canal; reprogramar en un clic.
8. Laboratorio: «muestra tomada» y tiempo llegada → muestra → resultado.

## 1. Llegada del paciente
- Tabla `agenda_llegadas` (paciente_id, fecha, llegada_en, registrado_por, origen, estimada, anulada_*). Un registro por
  paciente y día: la llegada es a la clínica, no a una cita. Cada área (médico, laboratorio, imagenología) la ve solo si el
  paciente tiene algo agendado/ordenado allí ese día.
- Origen: `boton` (recepción), `espontaneo` (al registrar un servicio del mismo día: «¿Ya está en la clínica?», por defecto sí),
  `cobro` / `triaje` (respaldo, marcados como estimada).
- «Deshacer llegada» con motivo (queda registrado). Registrar es idempotente: no cambia la hora de una llegada ya registrada.
- Panel del médico: «Llegó 10:42 · espera 23 min» con color (verde < 20, amarillo 20–40, rojo > 40; configurable), y orden sugerido
  por llegada respetando prioridades (adulto mayor, niño, embarazada) y la hora de los programados.
- Laboratorio: columnas Llegada/Espera/Tipo y contador «llegaron/esperando/espera máxima»; botón «muestra tomada».
- Imagenología: lo ve quien la opera (recepción con privilegio desde Atenciones/Cotizaciones y el médico desde su panel).

## 2. Tipo de ingreso (calculado, no se guarda)
Etiquetas combinables, calculadas con datos existentes (`tipo_consulta`, `origen_creacion`, `es_reprogramada`, `hc_origen_id`,
`es_control`, registro de reprogramaciones, `created_at` vs fecha de la cita, `created_by`):
📌 Próxima cita (quién la indicó y cuándo) · 🔁 Reprogramada (de qué fecha, cuántas veces) · 📅 Programada (agendada el … por …) ·
⚡ Espontánea (sin cita previa) · 🔄 Control/Reevaluación. Los servicios sin cita previa se muestran como espontáneos.

## 3. Saldos con fecha prometida
- Al dejar a cuenta se pregunta «¿cuándo pagaría?» → `fecha_promesa` en la cotización. Recordatorio ese día; «Promesa vencida» después.
- Recepción ve Precio | Pagado | Saldo por cita; al registrar la llegada, aviso «cobrar saldo S/ X» (aviso o bloqueo configurable).
- «Falta cancelar» solo muestra saldos con compromiso (abono o fecha prometida), no cotizaciones informativas.
- Farmacia: el stock reservado se libera al vencer la fecha prometida (tope máximo configurable).

## 4. Limpieza de cotizaciones viejas sin pagar
- Configuración «días de espera» (sugerido 30 servicios / 7 farmacia; apagado por defecto).
- Segura = pendiente, sin pago, sin cita futura, sin consulta abierta, sin orden de laboratorio/imagen abierta, no paquete/perfil.
  Anular cancela órdenes, consultas, agenda y honorarios, por eso las no seguras **no se tocan** y van a una lista de revisión.
- Primero simulacro (cantidad, monto, lista) y confirmación de un administrador; motivo «Vencida sin pago» y auditoría.

## Pruebas y despliegue
- Pruebas PHP/JS por pieza; probar en desarrollo con datos ficticios; revisar con una recepcionista de Femcare antes de producción.
- Cada pieza es aditiva y apagada hasta que exista el dato, para no afectar a las clínicas que ya usan Recordatorios.
