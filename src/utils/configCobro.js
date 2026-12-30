// Ajustes del cobro por clínica (comprobante, método de pago por defecto y métodos visibles). Misma normalización que
// modules/ConfiguracionCobro.php. Las pantallas de cobro usan estos valores; si el servidor no responde, rigen los de siempre.

export const TICKET_MODOS = ["siempre", "preguntar", "principal", "nunca"];
export const METODOS = ["efectivo", "tarjeta", "transferencia", "yape", "plin"];
export const DEFECTOS = ["efectivo", "ultimo", "ninguno"];
export const METODO_LABEL = { efectivo: "Efectivo", tarjeta: "Tarjeta", transferencia: "Transferencia", yape: "Yape", plin: "Plin" };

export const CONFIG_COBRO_POR_DEFECTO = { ticket_modo: "principal", metodo_defecto: "efectivo", metodos_visibles: [...METODOS] };

export function normalizarConfigCobro(c = {}) {
  const modo = String(c?.ticket_modo || "").trim().toLowerCase();
  let defecto = String(c?.metodo_defecto || "").trim().toLowerCase();
  let visibles = c?.metodos_visibles ?? METODOS;
  if (typeof visibles === "string") visibles = visibles.split(",");
  const pedidos = new Set((Array.isArray(visibles) ? visibles : []).map((m) => String(m).trim().toLowerCase()));
  visibles = METODOS.filter((m) => pedidos.has(m));
  if (visibles.length === 0) visibles = [...METODOS];
  if (!DEFECTOS.includes(defecto)) defecto = CONFIG_COBRO_POR_DEFECTO.metodo_defecto;
  if (defecto === "efectivo" && !visibles.includes("efectivo")) defecto = "ninguno";
  return {
    ticket_modo: TICKET_MODOS.includes(modo) ? modo : CONFIG_COBRO_POR_DEFECTO.ticket_modo,
    metodo_defecto: defecto,
    metodos_visibles: visibles,
  };
}

/** Método marcado al abrir el cobro ("" = ninguno: se elige con un clic). */
export function resolverMetodoInicial(config, ultimoUsado = "") {
  const c = normalizarConfigCobro(config);
  const ultimo = String(ultimoUsado || "").trim().toLowerCase();
  if (c.metodo_defecto === "ninguno") return "";
  if (c.metodo_defecto === "ultimo") {
    if (c.metodos_visibles.includes(ultimo)) return ultimo;
    return c.metodos_visibles.includes("efectivo") ? "efectivo" : "";
  }
  return c.metodos_visibles.includes("efectivo") ? "efectivo" : "";
}

const CLAVE_ULTIMO = "cobro_ultimo_metodo_";

export function leerUltimoMetodo(usuarioId) {
  try {
    return String(window.localStorage.getItem(`${CLAVE_ULTIMO}${Number(usuarioId || 0)}`) || "");
  } catch {
    return "";
  }
}

export function guardarUltimoMetodo(usuarioId, metodo) {
  try {
    window.localStorage.setItem(`${CLAVE_ULTIMO}${Number(usuarioId || 0)}`, String(metodo || ""));
  } catch {
    // sin almacenamiento: se usa el valor por defecto
  }
}

/** Imprime un documento HTML sin abrir pestañas (no lo bloquea el navegador). */
export function imprimirHtmlEnIframe(html) {
  const iframe = document.createElement("iframe");
  iframe.setAttribute("aria-hidden", "true");
  iframe.style.cssText = "position:fixed;right:0;bottom:0;width:0;height:0;border:0;";
  document.body.appendChild(iframe);
  const doc = iframe.contentWindow.document;
  doc.open();
  doc.write(html);
  doc.close();
  const limpiar = () => setTimeout(() => iframe.remove(), 1500);
  iframe.onload = () => {
    try {
      iframe.contentWindow.focus();
      iframe.contentWindow.print();
    } finally {
      limpiar();
    }
  };
  // Algunos navegadores no disparan onload con document.write
  setTimeout(() => {
    if (document.body.contains(iframe)) {
      try {
        iframe.contentWindow.focus();
        iframe.contentWindow.print();
      } finally {
        limpiar();
      }
    }
  }, 400);
}
