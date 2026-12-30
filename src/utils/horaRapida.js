// Atajos para elegir la hora con un clic (recepción): "Ahora", "+15 min", "+30 min", "+1 h".

export function sumarMinutosHm(hm, minutos) {
  const m = String(hm || "").match(/^(\d{1,2}):(\d{2})/);
  if (!m) return "";
  const total = Math.max(0, Math.min(23 * 60 + 59, Number(m[1]) * 60 + Number(m[2]) + Number(minutos || 0)));
  return `${String(Math.floor(total / 60)).padStart(2, "0")}:${String(total % 60).padStart(2, "0")}`;
}

/** Primera hora (HH:MM) desde `hm` que no está en `ocupadas`; si todo el resto del día está ocupado, devuelve `hm`. */
export function primeraHoraLibreDesde(hm, ocupadas = []) {
  const ocupadasSet = new Set((ocupadas || []).map((h) => String(h || "").slice(0, 5)));
  let actual = String(hm || "").slice(0, 5);
  if (!/^\d{2}:\d{2}$/.test(actual)) return actual;
  for (let i = 0; i < 24 * 60; i += 1) {
    if (!ocupadasSet.has(actual)) return actual;
    const siguiente = sumarMinutosHm(actual, 1);
    if (siguiente === actual) break; // llegó a 23:59
    actual = siguiente;
  }
  return String(hm).slice(0, 5);
}

/**
 * Atajos disponibles según el día: solo el día de hoy tiene sentido "ahora" y los relativos.
 * Si la hora calculada está ocupada se usa el siguiente minuto libre (así "Ahora" nunca choca con otra consulta del mismo minuto).
 */
export function atajosDeHora(esHoy, ahoraHm, ocupadas = []) {
  if (!esHoy || !/^\d{2}:\d{2}$/.test(String(ahoraHm || ""))) return [];
  const libre = (hm) => primeraHoraLibreDesde(hm, ocupadas);
  return [
    { etiqueta: "Ahora", hora: libre(ahoraHm) },
    { etiqueta: "+15 min", hora: libre(sumarMinutosHm(ahoraHm, 15)) },
    { etiqueta: "+30 min", hora: libre(sumarMinutosHm(ahoraHm, 30)) },
    { etiqueta: "+1 h", hora: libre(sumarMinutosHm(ahoraHm, 60)) },
  ];
}
