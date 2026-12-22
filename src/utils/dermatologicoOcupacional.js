// Ficha de tamizaje dermatológico ocupacional (tamizaje_dermato del sistema original). Mismas claves que
// build_dermatologico_defaults_result_ocup() de api_ocupacional_resultados.php.
export const DERMATO_PREGUNTAS_TRABAJADOR = [
  ["p1", "¿Sufre usted enfermedades de la piel?"],
  ["p2", "¿Actualmente tiene alguna lesión (ampolla, escama, rascado) en la piel?"],
  ["p3", "¿Presenta algún cambio en la coloración de la piel?"],
  ["p4", "¿Estas lesiones se repiten varias veces al año?"],
  ["p5", "¿Tiene enrojecimiento en alguna zona del cuerpo?"],
  ["p6", "¿Tiene comezón?"],
  ["p7", "¿Presenta hinchazón en parte de su cuerpo?"],
  ["p8", "¿Sufre de rinitis alérgica o asma?"],
  ["p9", "¿Usa EPP?"],
  ["p10", "¿Presenta cambios en las uñas?"],
  ["p11", "¿Está tomando alguna medicación?"],
];

export const DERMATO_PREGUNTAS_MEDICO = [
  ["p12", "¿El paciente al examen físico presenta alguna lesión sugerente a dermatopatía?"],
  ["p13", "¿El paciente necesita ser evaluado por médico dermatólogo para la realización de las siguientes pruebas: prueba de sensibilidad mucocutánea, luz de Wood y maniobra de Nikolsky?"],
];

export const DERMATO_DECLARACION = "Toda la información que he proporcionado a la clínica es verdadera, no habiendo omitido ningún dato en forma voluntaria.";

export function dermatoDefaults() {
  const d = {};
  [...DERMATO_PREGUNTAS_TRABAJADOR, ...DERMATO_PREGUNTAS_MEDICO].forEach(([k]) => { d[k] = "NO"; });
  return { ...d, respuesta: "" };
}

/** Preguntas del trabajador respondidas «SI». */
export function dermatoPositivas(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  return DERMATO_PREGUNTAS_TRABAJADOR.filter(([k]) => String(safe[k] || "").toUpperCase() === "SI");
}

/** Primer problema que impediría finalizar (misma regla que el servidor); "" si todo bien. */
export function dermatoProblema(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  for (const [k] of [...DERMATO_PREGUNTAS_TRABAJADOR, ...DERMATO_PREGUNTAS_MEDICO]) {
    if (!["SI", "NO"].includes(String(safe[k] || "").toUpperCase())) return "Responda todas las preguntas de la ficha (SI o NO)";
  }
  if (dermatoPositivas(safe).length > 0 && String(safe.respuesta || "").trim() === "") return "Describa las respuestas positivas";
  return "";
}
