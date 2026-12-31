// Cómo se abre la Mesa de atención desde otras pantallas (Dashboard, Recordatorios, Agenda del día) y qué hace el asistente al abrir.
//   inicio=consulta  -> el asistente empieza en "Consulta" (opcionalmente con médico y fecha ya elegidos) y agrega al carrito.
//   inicio=reserva   -> reservar una cita: el asistente pide médico, día, hora y canal y continúa en "Agendar consulta" (sin carrito).

const MODOS = new Set(["consulta", "reserva"]);

export function urlMesaAtencion({ pacienteId = 0, modo = "", medicoId = 0, fecha = "", volverA = "" } = {}) {
  const p = new URLSearchParams({ paciente_id: String(Number(pacienteId) > 0 ? Number(pacienteId) : 0) });
  if (MODOS.has(modo)) p.set("inicio", modo);
  if (Number(medicoId) > 0) p.set("medico_id", String(Number(medicoId)));
  if (/^\d{4}-\d{2}-\d{2}$/.test(String(fecha || ""))) p.set("fecha", String(fecha));
  if (String(volverA || "").startsWith("/")) p.set("volver", String(volverA));
  return `/seleccionar-servicio?${p.toString()}`;
}

/** Lee ?inicio=...&medico_id=...&fecha=...&volver=... de la URL de la Mesa. Devuelve null si no hay inicio especial. */
export function leerInicio(search) {
  const q = new URLSearchParams(search || "");
  const modo = String(q.get("inicio") || "");
  if (!MODOS.has(modo)) return null;
  const medicoId = Number(q.get("medico_id") || 0);
  const fecha = /^\d{4}-\d{2}-\d{2}$/.test(String(q.get("fecha") || "")) ? String(q.get("fecha")) : "";
  const volver = String(q.get("volver") || "");
  return { modo, medicoId: medicoId > 0 ? medicoId : 0, fecha, volverA: volver.startsWith("/") ? volver : "" };
}

/** Parámetros con los que se continúa en "Agendar consulta" al reservar una cita desde el asistente. */
export function urlAgendarConsulta({ pacienteId, medicoId, fecha, hora, canal = "whatsapp", volverA = "/recordatorios-citas" }) {
  const p = new URLSearchParams({
    paciente_id: String(pacienteId), medico_id: String(medicoId), fecha: String(fecha), hora: String(hora), canal: String(canal), back_to: String(volverA),
  });
  return `/agendar-consulta?${p.toString()}`;
}
