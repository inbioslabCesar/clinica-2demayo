// Orden en que se muestra el nombre del paciente (configurable por clínica):
//   nombre_apellido (por defecto) -> "JUAN PEREZ"   |   apellido_nombre -> "PEREZ JUAN"
const CLAVE = "orden_nombre_paciente";

export function normalizarOrdenNombre(valor) {
  return String(valor || "").trim().toLowerCase() === "apellido_nombre" ? "apellido_nombre" : "nombre_apellido";
}

export function ordenNombrePaciente() {
  try {
    return normalizarOrdenNombre(globalThis.localStorage?.getItem(CLAVE));
  } catch {
    return "nombre_apellido";
  }
}

export function guardarOrdenNombrePaciente(valor) {
  if (valor === undefined || valor === null) return;
  try {
    globalThis.localStorage?.setItem(CLAVE, normalizarOrdenNombre(valor));
  } catch {
    // sin almacenamiento: se usa el orden clásico
  }
}

export function formatearNombrePaciente(nombre, apellido, orden = ordenNombrePaciente()) {
  const n = String(nombre ?? "").trim();
  const a = String(apellido ?? "").trim();
  const partes = normalizarOrdenNombre(orden) === "apellido_nombre" ? [a, n] : [n, a];
  return partes.filter(Boolean).join(" ");
}

/** Nombre completo de un registro de paciente ({nombre, apellido}). */
export function nombreCompletoPaciente(p, orden) {
  if (!p) return "";
  return formatearNombrePaciente(p.nombre ?? p.nombres, p.apellido ?? p.apellidos, orden);
}

/** Clave para ordenar listas según el orden configurado. */
export function claveOrdenNombre(p, orden = ordenNombrePaciente()) {
  const n = String(p?.nombre ?? "").trim();
  const a = String(p?.apellido ?? p?.apellidos ?? "").trim();
  return (normalizarOrdenNombre(orden) === "apellido_nombre" ? `${a} ${n}` : `${n} ${a}`).trim().toLocaleLowerCase("es");
}
