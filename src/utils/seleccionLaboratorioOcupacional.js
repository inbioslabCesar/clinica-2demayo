/**
 * ¿La bandeja de laboratorio ocupacional debe quitar la orden seleccionada cuando termina de cargar su lista?
 * Con un enlace contextual (?orden_id=…) la orden viene de la URL y puede no estar en la primera página de la lista
 * (p. ej. una orden antigua): en ese caso NO se debe quitar, o el laboratorista se queda sin los exámenes por rellenar.
 */
export function debeLimpiarSeleccion({ ordenSeleccionadaId = 0, ordenContextoId = 0, existeEnLista = false } = {}) {
  const seleccionada = Number(ordenSeleccionadaId || 0);
  if (seleccionada <= 0) return false;
  if (existeEnLista) return false;
  if (Number(ordenContextoId || 0) > 0 && seleccionada === Number(ordenContextoId)) return false;
  return true;
}
