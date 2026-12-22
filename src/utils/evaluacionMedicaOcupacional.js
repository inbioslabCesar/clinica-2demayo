// Evaluación médica ocupacional (formato EV_0001 del sistema original). Mismas claves que
// build_evaluacion_medica_defaults_result_ocup() de api_ocupacional_resultados.php.
export const EVAL_MED_SISTEMAS = [
  ["piel", "Piel y faneras"],
  ["oidos", "Oídos"],
  ["nariz", "Nariz"],
  ["boca", "Boca y faringe"],
  ["cuello", "Cuello"],
  ["respiratorio", "Aparato respiratorio"],
  ["cardiovascular", "Aparato cardiovascular"],
  ["digestivo", "Aparato digestivo"],
  ["genitourinario", "Aparato genitourinario"],
  ["locomotor", "Aparato locomotor"],
  ["marcha", "Marcha"],
  ["columna", "Columna"],
  ["superiores", "Miembros superiores"],
  ["inferiores", "Miembros inferiores"],
  ["linfatico", "Sistema linfático"],
  ["nervioso", "Sistema nervioso"],
];

/** Valores por defecto: todos los sistemas «sin hallazgos». */
export function evalMedDefaults() {
  const d = { anamnesis: "", ectoscopia: "", estado_mental: "" };
  EVAL_MED_SISTEMAS.forEach(([clave]) => {
    d[`sis_${clave}`] = "sin";
    d[`sis_${clave}_desc`] = "";
  });
  return { ...d, conclusion: "", diagnosticos: [], conclusion_otros: "", recomendaciones: "", observaciones: "" };
}

/** Sistemas con hallazgos y su descripción (para el PDF y para validar antes de finalizar). */
export function evalMedHallazgos(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  return EVAL_MED_SISTEMAS
    .filter(([clave]) => safe[`sis_${clave}`] === "con")
    .map(([clave, etiqueta]) => ({ clave, etiqueta, descripcion: String(safe[`sis_${clave}_desc`] || "").trim() }));
}

/** Primer problema que impediría finalizar (misma regla que el servidor); "" si todo bien. */
export function evalMedProblema(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  const legacy = String(safe.examen_fisico || "").trim() !== "" && String(safe.conclusion || "").trim() !== "";
  if (legacy && String(safe.anamnesis || "").trim() === "") return "";
  if (String(safe.anamnesis || "").trim() === "") return "Anamnesis es obligatoria";
  const sinDescripcion = evalMedHallazgos(safe).find((h) => h.descripcion === "");
  if (sinDescripcion) return `Describa los hallazgos de: ${sinDescripcion.etiqueta}`;
  if (String(safe.conclusion || "").trim() === "") return "El diagnóstico médico ocupacional es obligatorio";
  return "";
}
