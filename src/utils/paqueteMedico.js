/**
 * Médico del paquete.
 *
 * Un componente clínico de un paquete puede tener:
 *   - médico FIJO (medico_id guardado en el paquete, como hasta ahora), o
 *   - "médico del paquete": el paquete no fija médico y se elige uno al cotizar, que se aplica a todos los
 *     componentes marcados así. El modo se guarda en paquetes_perfiles_items.reglas_json = {"medico_modo":"paquete"}.
 */

export const MODO_MEDICO_PAQUETE = "paquete";

// Componentes que atiende un médico (los de laboratorio/farmacia no llevan médico).
const TIPOS_CLINICOS = new Set(["consulta", "ecografia", "rayosx", "procedimiento", "procedimientos", "operacion", "tomografia"]);

export function esTipoClinico(tipo) {
  return TIPOS_CLINICOS.has(String(tipo || "").toLowerCase().replace(/[\s_]/g, ""));
}

export function parseReglasItem(item) {
  const raw = item?.reglas_json;
  if (raw && typeof raw === "object" && !Array.isArray(raw)) return raw;
  if (typeof raw === "string" && raw.trim()) {
    try {
      const parsed = JSON.parse(raw);
      if (parsed && typeof parsed === "object" && !Array.isArray(parsed)) return parsed;
    } catch {
      return {};
    }
  }
  return {};
}

/** true si el componente usa el médico que se elige al cotizar el paquete. */
export function itemUsaMedicoPaquete(item) {
  return parseReglasItem(item).medico_modo === MODO_MEDICO_PAQUETE;
}

/** Valor del selector del editor: "paquete", "" (sin médico) o el id del médico fijo. */
export function valorSelectorMedicoItem(item) {
  if (itemUsaMedicoPaquete(item)) return MODO_MEDICO_PAQUETE;
  return item?.medico_id ? String(item.medico_id) : "";
}

/** Aplica el valor del selector del editor a un componente. */
export function aplicarSelectorMedicoItem(item, valor) {
  const reglasActuales = parseReglasItem(item);
  const { medico_modo: _omit, ...resto } = reglasActuales;
  if (valor === MODO_MEDICO_PAQUETE) {
    return { ...item, medico_id: "", medico_nombre_snapshot: "", reglas_json: { ...resto, medico_modo: MODO_MEDICO_PAQUETE } };
  }
  return {
    ...item,
    medico_id: valor || "",
    medico_nombre_snapshot: "",
    reglas_json: Object.keys(resto).length ? resto : null,
  };
}

/** true si el paquete tiene componentes que esperan el médico del paquete. */
export function paqueteUsaMedicoPaquete(pkg) {
  const items = Array.isArray(pkg?.items) ? pkg.items : [];
  return items.some((it) => itemUsaMedicoPaquete(it));
}

/** Devuelve el paquete con el médico elegido inyectado en sus componentes "médico del paquete". */
export function paqueteConMedico(pkg, medicoId) {
  const items = Array.isArray(pkg?.items) ? pkg.items : [];
  if (!paqueteUsaMedicoPaquete(pkg)) return pkg;
  const elegido = Number(medicoId || 0);
  return {
    ...pkg,
    requiere_medico_paquete: true,
    medico_paquete_id: elegido > 0 ? elegido : 0,
    items: items.map((it) => (itemUsaMedicoPaquete(it) && !(Number(it?.medico_id || 0) > 0)
      ? { ...it, medico_id: elegido > 0 ? elegido : null }
      : it)),
  };
}
