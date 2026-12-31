// Precio de una línea de farmacia en el carrito.
// El carrito calcula subtotal = precio × cantidad, así que una venta por CAJA debe llevar el precio de la caja
// (precio por unidad × unidades por caja) y la cantidad en cajas; con el precio de una unidad se cobraría casi nada.

export function presentacionDeDescripcion(descripcion) {
  return String(descripcion || "").toLowerCase().includes("(caja)") ? "caja" : "unidad";
}

export function precioLineaCarritoFarmacia({ precioUnidad, presentacion, unidadesPorCaja }) {
  const unidad = Number(precioUnidad || 0);
  if (String(presentacion || "").toLowerCase() !== "caja") return unidad;
  const unidades = Math.max(1, Number(unidadesPorCaja || 1));
  return Number((unidad * unidades).toFixed(2));
}
