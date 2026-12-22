// Evaluación para trabajos sobre altura física > 1.8 m (altura_0001 del sistema original). Mismas claves que
// build_altura_defaults_result_ocup() de api_ocupacional_resultados.php.
export const ALTURA_ANTECEDENTES = [
  ["agorafobia", "Agorafobia"],
  ["diabetes", "Diabetes no controlada"],
  ["acrofobia", "Acrofobia"],
  ["insuficiencia", "Insuficiencia cardiaca"],
  ["alcohol", "Consumo de alcohol"],
  ["hipertension", "Hipertensión arterial no controlada"],
  ["drogas", "Consumo de drogas"],
  ["cardiovascular", "Alteraciones cardiovasculares"],
  ["traumatismo", "Traumatismo encefalocraneano"],
  ["ametropia", "Ametropía de lejos"],
  ["convulsiones", "Convulsiones / epilepsia"],
  ["esteropsia", "Esteropsia alterada"],
  ["vertigos", "Vértigos / mareos"],
  ["asma", "Asma bronquial / patrón obstructivo"],
  ["sincope", "Síncope"],
  ["hipoacusia", "Hipoacusia severa"],
  ["mioclonias", "Mioclonías"],
  ["primeros", "Entrenamiento en primeros auxilios"],
  ["acatisia", "Acatisia"],
  ["altura", "Entrenamiento para trabajo en altura"],
  ["cefalea", "Cefalea / migraña"],
  ["psiquiatricas", "Enfermedades psiquiátricas"],
];

/** Pruebas del examen médico específico: [clave, etiqueta, valorNormal, valorAnormal]. */
export const ALTURA_PRUEBAS = [
  ["timpanos", "Tímpanos", "NORMAL", "ANORMAL"],
  ["audicion", "Audición", "NORMAL", "ANORMAL"],
  ["sustentacion", "Sustentación en un pie por 15 segundos", "NORMAL", "ANORMAL"],
  ["recta", "Caminar libre sobre recta de 3 m (sin desvío)", "NORMAL", "ANORMAL"],
  ["vendados", "Caminar libre ojos vendados, 3 m (sin desvío)", "NORMAL", "ANORMAL"],
  ["punta", "Caminar libre ojos vendados punta-talón, 3 m (sin desvío)", "NORMAL", "ANORMAL"],
  ["marcha", "Marcha", "NORMAL", "ANORMAL"],
  ["directa", "Diadococinesia directa", "NORMAL", "ANORMAL"],
  ["cruzada", "Diadococinesia cruzada", "NORMAL", "ANORMAL"],
  ["anatomica", "Constitución anatómica y funcional de extremidades / columna", "NORMAL", "ANORMAL"],
  ["romberg", "Romberg", "NEGATIVO", "POSITIVO"],
  ["nistagmus", "Nistagmus", "NEGATIVO", "POSITIVO"],
];

export function alturaDefaults() {
  const d = {};
  ALTURA_ANTECEDENTES.forEach(([k]) => { d[k] = "NO"; });
  d.eventual = "NO";
  d.eventual_desc = "";
  d.permanente = "NO";
  d.permanente_desc = "";
  d.obs = "";
  ALTURA_PRUEBAS.forEach(([k, , normal]) => { d[k] = normal; });
  d.condicion = "APTO";
  return d;
}

/** Hallazgos a destacar: antecedentes «SI» (salvo los entrenamientos, que son favorables) y pruebas alteradas. */
export function alturaAlertas(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  const favorables = ["primeros", "altura"];
  const antecedentes = ALTURA_ANTECEDENTES.filter(([k]) => !favorables.includes(k) && String(safe[k] || "").toUpperCase() === "SI").map(([, etq]) => etq);
  const pruebas = ALTURA_PRUEBAS.filter(([k, , , anormal]) => String(safe[k] || "").toUpperCase() === anormal).map(([, etq]) => etq);
  return { antecedentes, pruebas };
}

/** Primer problema que impediría finalizar (misma regla que el servidor); "" si todo bien. */
export function alturaProblema(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  for (const [k, etq] of ALTURA_ANTECEDENTES) {
    if (!["SI", "NO"].includes(String(safe[k] || "").toUpperCase())) return `Responda el antecedente: ${etq}`;
  }
  for (const k of ["eventual", "permanente"]) {
    if (!["SI", "NO"].includes(String(safe[k] || "").toUpperCase())) return "Responda si usa medicación eventual y permanente";
    if (String(safe[k]).toUpperCase() === "SI" && String(safe[`${k}_desc`] || "").trim() === "") return `Describa la medicación ${k}`;
  }
  for (const [k, etq, normal, anormal] of ALTURA_PRUEBAS) {
    if (![normal, anormal].includes(String(safe[k] || "").toUpperCase())) return `Indique el resultado de: ${etq}`;
  }
  if (!["APTO", "NO APTO"].includes(String(safe.condicion || "").toUpperCase())) return "Indique la condición (APTO / NO APTO)";
  return "";
}
