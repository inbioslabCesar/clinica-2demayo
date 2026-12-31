// Cambiar la fecha y hora de un servicio del carrito (lógica pura, con pruebas).

const MARCA_ADICIONAL = /\s*·\s*Adicional autorizado/gi;

/** Aplica una nueva fecha y hora a un servicio del carrito; una autorización de "adicional" anterior ya no vale para el nuevo horario. */
export function aplicarHorarioAItem(item, fecha, hora) {
  const f = String(fecha || "").slice(0, 10);
  const h = String(hora || "").slice(0, 5);
  if (!f || !h) return item;
  const esConsulta = String(item?.serviceType || "").toLowerCase() === "consulta";
  let description = String(item?.description || "").replace(MARCA_ADICIONAL, "");
  if (esConsulta && /\(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}\)/.test(description)) {
    description = description.replace(/\(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}\)/, `(${f} ${h})`);
  }
  const siguiente = {
    ...item,
    description,
    fechaProgramada: f,
    horaProgramada: h,
    adicionalAutorizado: false,
    observacionProgramacion: /adicional autorizado/i.test(String(item?.observacionProgramacion || "")) ? "" : (item?.observacionProgramacion || ""),
  };
  if (esConsulta) {
    siguiente.consultaFecha = f;
    siguiente.consultaHora = h;
  }
  if (Array.isArray(item?.componentes) && item.componentes.length > 0) {
    siguiente.componentes = item.componentes.map((c) => (
      c && typeof c === "object" && (c.fecha_programada || c.hora_programada)
        ? { ...c, fecha_programada: f, hora_programada: h }
        : c
    ));
  }
  return siguiente;
}
