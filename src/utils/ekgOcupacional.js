// Electrocardiograma ocupacional (formato EKG_0001 del sistema original). Mismas claves que
// build_ekg_defaults_result_ocup() de api_ocupacional_resultados.php.
export const EKG_PARAMETROS = [
  ["ritmo", "Ritmo"],
  ["f_auricular", "F. auricular"],
  ["f_ventricular", "F. ventricular"],
  ["pr", "PR"],
  ["ors", "OR"],
  ["qt", "QT"],
  ["vm", "V.M."],
  ["sap", "SAP"],
  ["saqrps", "SAQRPS"],
  ["sat", "SAT"],
  ["ondap", "Onda P"],
  ["complejo_qrs", "Complejo QRS"],
  ["st_ondat", "Segmentos ST / onda T"],
];

/** Tamaño máximo (caracteres) de la imagen del trazado guardada dentro del resultado. */
export const EKG_IMAGEN_MAX_CHARS = 900000;

export function ekgDefaults() {
  const d = { evaluador: "", antecedentes: "", imagen: "" };
  EKG_PARAMETROS.forEach(([k]) => { d[k] = "-"; });
  return { ...d, conclusion: "", comentario: "", obs: "" };
}

/** ¿Resultado del formato anterior (ritmo/frecuencia/eje/hallazgos/conclusión)? */
export function ekgEsLegacy(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  return String(safe.hallazgos || "").trim() !== "" && String(safe.conclusion || "").trim() !== "" && !("f_auricular" in safe);
}

/** Primer problema que impediría finalizar (misma regla que el servidor); "" si todo bien. */
export function ekgProblema(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  if (ekgEsLegacy(safe)) return "";
  const ritmo = String(safe.ritmo || "").trim();
  if (ritmo === "" || ritmo === "-") return "El ritmo es obligatorio";
  if (String(safe.conclusion || "").trim() === "") return "La conclusión es obligatoria";
  if (String(safe.imagen || "").length > EKG_IMAGEN_MAX_CHARS) return "La imagen del trazado es demasiado grande";
  return "";
}
