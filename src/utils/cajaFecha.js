// Fechas y mensajes del panel de caja (lógica pura, con pruebas en tests/js/caja_fecha.test.mjs).

const FORMATO_LIMA = new Intl.DateTimeFormat("en-CA", {
  timeZone: "America/Lima",
  year: "numeric",
  month: "2-digit",
  day: "2-digit",
});

/** Fecha de hoy en Lima como "YYYY-MM-DD", con un desfase opcional en días ("-30" = hace 30 días). */
export function getFechaLimaISO(offsetDias = 0, ahora = new Date()) {
  const partes = Object.fromEntries(FORMATO_LIMA.formatToParts(ahora).map((p) => [p.type, p.value]));
  const base = new Date(Date.UTC(Number(partes.year), Number(partes.month) - 1, Number(partes.day)));
  base.setUTCDate(base.getUTCDate() + Number(offsetDias || 0));
  return base.toISOString().slice(0, 10);
}

/**
 * Qué fecha debe consultar el panel. Si el usuario está viendo "hoy" (sigueHoy) la fecha avanza sola al cambiar el día, para que una
 * pestaña abierta de un día para otro no siga preguntando por ayer. Si eligió una fecha histórica a propósito, se respeta.
 */
export function resolverFechaConsulta({ fechaConsulta, sigueHoy, hoy }) {
  return sigueHoy && hoy && fechaConsulta !== hoy ? hoy : fechaConsulta;
}

/** Texto cuando el servidor dice que la caja ya estaba abierta (en vez de un error sin salida). */
export function mensajeCajaYaAbierta(data) {
  const partes = [];
  if (data?.hora_apertura) partes.push(`abierta a las ${data.hora_apertura}`);
  const turno = String(data?.turno || "").trim();
  if (turno) partes.push(`turno ${turno}`);
  const monto = Number(data?.monto_apertura);
  if (Number.isFinite(monto)) partes.push(`apertura S/ ${monto.toFixed(2)}`);
  const detalle = partes.length ? ` (${partes.join(", ")})` : "";
  return {
    titulo: "Tu caja ya estaba abierta",
    texto: `Tu caja de hoy ya estaba abierta${detalle}. Se actualizó la pantalla; no hace falta abrir otra.`,
  };
}
