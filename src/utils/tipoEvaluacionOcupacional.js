// Clasifica un tipo de evaluación ocupacional por su código o nombre (los catálogos de cada clínica usan códigos distintos:
// PRE / PER / POST en el sistema original, PRE / PERI / RET en instalaciones nuevas…).
function limpiar(valor) {
  return String(valor || "").normalize("NFD").replace(/[\u0300-\u036f]/g, "").toLowerCase().trim();
}

/** @returns {"pre"|"periodico"|"retiro"|""} */
export function clasificarTipoEvaluacion({ codigo = "", nombre = "" } = {}) {
  const c = limpiar(codigo);
  const n = limpiar(nombre);
  if (n.includes("retiro") || n.includes("post") || c === "post" || c.startsWith("ret")) return "retiro";
  if (n.includes("period") || c === "per" || c.startsWith("peri")) return "periodico";
  if (n.includes("pre") || n.includes("ingreso") || c.startsWith("pre")) return "pre";
  return "";
}
