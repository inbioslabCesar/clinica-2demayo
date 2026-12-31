// Reglas de venta de medicamentos compartidas por el cotizador de farmacia y el asistente de atención.

export function parseDecimal(value) {
  if (value === null || value === undefined || value === "") return 0;
  if (typeof value === "number") return Number.isFinite(value) ? value : 0;
  const parsed = Number(String(value).replace(",", ".").trim());
  return Number.isFinite(parsed) ? parsed : 0;
}

/** Precio de venta de UNA unidad: precio de compra + margen; si no hay compra, el precio directo. */
export function precioVentaUnidad(med) {
  if (!med) return 0;
  const compra = parseDecimal(med.precio_compra);
  const margen = parseDecimal(med.margen_ganancia);
  if (compra > 0) return compra + (compra * margen) / 100;
  const directo = parseDecimal(med.precio_venta ?? med.precio ?? 0);
  return directo > 0 ? directo : 0;
}

export function unidadesPorCajaDe(med) {
  const n = Number(med?.unidades_por_caja);
  return Number.isFinite(n) && n > 0 ? n : 30;
}

export function stockDe(med) {
  const unidades = Math.max(0, Math.floor(Number(med?.stock || 0)));
  return { unidades, cajas: Math.floor(unidades / unidadesPorCajaDe(med)) };
}

/** Cantidad máxima vendible en esa presentación según el stock. */
export function cantidadMaxima(med, presentacion) {
  const { unidades, cajas } = stockDe(med);
  return presentacion === "caja" ? cajas : unidades;
}

/** Presentación inicial: unidad si hay unidades; si solo hay cajas completas, caja; sin stock, "". */
export function presentacionInicial(med) {
  const { unidades, cajas } = stockDe(med);
  if (unidades > 0) return "unidad";
  if (cajas > 0) return "caja";
  return "";
}

/** Unidades (no cajas) que pide una cantidad en una presentación. */
export function unidadesDe(med, presentacion, cantidad) {
  return presentacion === "caja" ? Number(cantidad || 0) * unidadesPorCajaDe(med) : Number(cantidad || 0);
}
