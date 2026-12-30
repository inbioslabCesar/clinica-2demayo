// Atajos para elegir la hora con un clic (recepción): "Ahora", "+15 min", "+30 min", "+1 h".

export function sumarMinutosHm(hm, minutos) {
  const m = String(hm || "").match(/^(\d{1,2}):(\d{2})/);
  if (!m) return "";
  const total = Math.max(0, Math.min(23 * 60 + 59, Number(m[1]) * 60 + Number(m[2]) + Number(minutos || 0)));
  return `${String(Math.floor(total / 60)).padStart(2, "0")}:${String(total % 60).padStart(2, "0")}`;
}

/** Atajos disponibles según el día: solo el día de hoy tiene sentido "ahora" y los relativos. */
export function atajosDeHora(esHoy, ahoraHm) {
  if (!esHoy || !/^\d{2}:\d{2}$/.test(String(ahoraHm || ""))) return [];
  return [
    { etiqueta: "Ahora", hora: ahoraHm },
    { etiqueta: "+15 min", hora: sumarMinutosHm(ahoraHm, 15) },
    { etiqueta: "+30 min", hora: sumarMinutosHm(ahoraHm, 30) },
    { etiqueta: "+1 h", hora: sumarMinutosHm(ahoraHm, 60) },
  ];
}
