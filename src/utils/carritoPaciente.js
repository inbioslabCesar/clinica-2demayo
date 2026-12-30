// Reglas del carrito de cotización respecto del paciente (sin React ni almacenamiento, para poder probarlas).
//  - Un carrito sin servicios no pertenece a nadie: no debe bloquear a otro paciente ("carrito fantasma").
//  - Un carrito sin tocar por mucho tiempo se descarta.

export const CART_MAX_EDAD_MS = 8 * 60 * 60 * 1000;
export const EVENTO_ABRIR_CARRITO = "quote-cart-open";
export const CARRITO_VACIO = { patientId: null, patientName: "", patientDni: "", items: [] };

export function carritoTieneServicios(cart) {
  return Array.isArray(cart?.items) && cart.items.length > 0;
}

/** true si agregar servicios de `patientId` chocaría con servicios de otro paciente ya cargados. */
export function chocaConOtroPaciente(cart, patientId) {
  return carritoTieneServicios(cart)
    && cart.patientId !== null && cart.patientId !== undefined
    && Number(cart.patientId) !== Number(patientId);
}

/**
 * Carrito a restaurar desde lo guardado en el navegador. Sin servicios, vencido o ilegible -> carrito vacío
 * (se descarta también el paciente). `claveItem` recalcula la clave de cada servicio.
 */
export function carritoDesdeGuardado(guardado, ahora = Date.now(), claveItem = (it) => it?.key) {
  if (!guardado || typeof guardado !== "object" || !Array.isArray(guardado.items)) return { ...CARRITO_VACIO };
  const guardadoEn = Number(guardado.savedAt || 0);
  const vencido = guardadoEn > 0 && ahora - guardadoEn > CART_MAX_EDAD_MS;
  if (guardado.items.length === 0 || vencido) return { ...CARRITO_VACIO };
  return {
    patientId: guardado.patientId === 0 ? 0 : (guardado.patientId || null),
    patientName: guardado.patientName || "",
    patientDni: guardado.patientDni || "",
    items: guardado.items.map((item) => ({ ...item, key: claveItem(item || {}) })),
  };
}

/**
 * Pregunta qué hacer cuando el carrito tiene servicios de otro paciente (en lugar de un "Entendido" sin salida).
 * @returns {Promise<"limpiar"|"ver"|"cancelar">}
 */
export async function preguntarCarritoOtroPaciente(Swal, cart) {
  const cantidad = (cart?.items || []).reduce((a, it) => a + Number(it?.quantity || 1), 0);
  const dueno = cart?.patientName || `paciente #${cart?.patientId}`;
  const { isConfirmed, isDenied } = await Swal.fire({
    icon: "warning",
    title: "El carrito es de otro paciente",
    html: `El carrito tiene <b>${cantidad}</b> servicio(s) de <b>${dueno}</b>.<br/>¿Qué quieres hacer?`,
    showCancelButton: true,
    showDenyButton: true,
    confirmButtonText: "Limpiar carrito y continuar",
    denyButtonText: "Ver el carrito",
    cancelButtonText: "Cancelar",
  });
  if (isDenied) return "ver";
  return isConfirmed ? "limpiar" : "cancelar";
}
