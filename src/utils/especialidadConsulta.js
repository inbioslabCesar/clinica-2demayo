// Selector "Especialidad de esta consulta" de la HC (lógica pura, con pruebas en tests/js/especialidad_consulta.test.mjs).

/** Solo se ofrece si el médico tiene más de una especialidad y la HC no está en modo lectura. */
export function debeMostrarSelector(datos, readOnly) {
  return !readOnly && Array.isArray(datos?.opciones) && datos.opciones.length > 1;
}

/** Aviso bajo el selector: qué cambia al elegir otra especialidad. */
export function avisoEspecialidad(datos) {
  return datos?.hc_guardada
    ? "La HC ya se guardó con su plantilla: el cambio afecta a protocolos y sugerencias, no a la plantilla de esta HC."
    : "Cambiarla recarga la HC con la plantilla de esa especialidad (lo que ya escribiste se conserva).";
}

/** ¿Hay un cambio real respecto de la especialidad actual? (sin distinguir mayúsculas ni tildes) */
export function esCambio(actual, nueva) {
  const k = (s) => String(s ?? "").normalize("NFD").replace(/[̀-ͯ]/g, "").replace(/\s+/g, " ").trim().toLowerCase();
  return k(nueva) !== "" && k(actual) !== k(nueva);
}
