/** Una cotización nueva abre la Mesa de atención; editar una cotización, un cobro o el "Modo clásico" abren la pantalla de siempre. */
export function usaMesaAtencion(search, state) {
  const qs = new URLSearchParams(search || "");
  if (qs.get("clasico") === "1") return false;
  if (qs.get("cotizacion_id") || state?.cotizacionId) return false;
  if (qs.get("cobro_id")) return false;
  return true;
}
