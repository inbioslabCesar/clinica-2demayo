// Qué servicios del carrito admiten cantidad mayor a 1.
// Consulta, ecografía, rayos X, laboratorio, paquetes, perfiles y operaciones van siempre de a uno (repetirlos no tiene sentido).
// Farmacia (unidades y cajas) y procedimientos (inyectables, curaciones, sesiones) sí se repiten.

const CON_CANTIDAD = new Set(["farmacia", "procedimiento", "procedimientos"]);

export function tipoPermiteCantidad(serviceType) {
  return CON_CANTIDAD.has(String(serviceType || "").toLowerCase().trim());
}

/** Cantidad resultante al agregar de nuevo un servicio que ya está: se suma solo si el tipo admite cantidad. */
export function cantidadAlRepetir(serviceType, actual, nueva) {
  const a = Math.max(1, Number(actual || 1));
  return tipoPermiteCantidad(serviceType) ? a + Math.max(1, Number(nueva || 1)) : a;
}

/** Nueva cantidad pedida desde los botones: en tipos de cantidad fija solo se puede bajar (corregir una cantidad vieja mayor a 1). */
export function cantidadPermitida(serviceType, actual, pedida) {
  const p = Math.max(1, Number(pedida || 1));
  if (tipoPermiteCantidad(serviceType)) return p;
  return Math.min(p, Math.max(1, Number(actual || 1)));
}
