// Evaluación oftalmológica ocupacional (formato OFT_0001 del sistema original). Mismas claves que
// build_oftalmologia_defaults_result_ocup() de api_ocupacional_resultados.php.
export const OFT_AV_OPCIONES = ["20/20", "20/25", "20/30", "20/40", "20/50", "20/60", "20/70", "20/80", "20/100", "20/200", "NO VE", "VE LUZ", "PERCIBE OBJETOS", "VE BORROSO"];

export const OFT_ANTECEDENTES = [
  ["a_hta", "HTA"],
  ["a_glaucoma", "Glaucoma"],
  ["a_sus_qui", "Sustancias químicas"],
  ["a_diabetes", "Diabetes"],
  ["a_traumatismo", "Traumatismo"],
  ["a_radiaciones", "Radiaciones"],
  ["a_hip_ocu", "Hipertensión ocular"],
  ["a_soldadura", "Soldadura"],
  ["a_otros", "Otros (especificar)"],
];

export const OFT_HALLAZGOS = [
  ["ptosis", "Ptosis"],
  ["pterigium", "Pterigium"],
  ["blefaritis", "Blefaritis"],
  ["chalazion", "Chalazion"],
  ["dermatocalasia", "Dermatocalasia"],
  ["estrabismo", "Estrabismo"],
  ["conjuntivitis", "Conjuntivitis"],
  ["otros", "Otros"],
];

/** Pares [clave, etiqueta] de la agudeza visual: distancia × corrección × ojo. */
export const OFT_AGUDEZA = [
  ["cerca", "Visión de cerca", [["sc", "Sin correctores"], ["cc", "Con correctores"]]],
  ["lejos", "Visión de lejos", [["sc", "Sin correctores"], ["cc", "Con correctores"]]],
];

export function oftDefaults() {
  const d = { evaluador: "" };
  OFT_ANTECEDENTES.forEach(([k]) => { d[k] = "0"; });
  d.a_otros_desc = "";
  ["cerca", "lejos"].forEach((dist) => {
    const k = dist === "cerca" ? "viscer" : "vislej";
    ["od", "oi"].forEach((ojo) => {
      d[`av_${k}_sc_${ojo}`] = "20/20";
      d[`av_${k}_cc_${ojo}`] = "";
    });
  });
  OFT_HALLAZGOS.forEach(([k]) => { d[`h_${k}_od`] = "0"; d[`h_${k}_oi`] = "0"; });
  d.h_otros_desc = "";
  Object.assign(d, {
    cp_od: "NORMAL", cp_oi: "NORMAL", t_od: "", t_oi: "", vp: "NORMAL",
    vc_od: "17/17", vc_oi: "17/17", vc_vn: "NORMAL",
    fo_rcd_od: "-", fo_rcd_oi: "-", fo_av_od: "-", fo_av_oi: "-", fo_macula_od: "-", fo_macula_oi: "-",
    d_od: "EMETROPE", d_oi: "EMETROPE", obs: "",
  });
  return d;
}

export function oftClaveAgudeza(distancia, correccion, ojo) {
  return `av_${distancia === "cerca" ? "viscer" : "vislej"}_${correccion}_${ojo}`;
}

/** Hallazgos marcados por ojo, p. ej. {od:["Ptosis"], oi:[]} (para el PDF y el resumen). */
export function oftHallazgosMarcados(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  const out = { od: [], oi: [] };
  OFT_HALLAZGOS.forEach(([k, etiqueta]) => {
    ["od", "oi"].forEach((ojo) => {
      if (String(safe[`h_${k}_${ojo}`]) === "1") {
        out[ojo].push(k === "otros" && String(safe.h_otros_desc || "").trim() ? `Otros: ${String(safe.h_otros_desc).trim()}` : etiqueta);
      }
    });
  });
  return out;
}

/** ¿Resultado guardado con el formato anterior (agudeza_visual_* + impresion)? */
export function oftEsLegacy(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  return String(safe.agudeza_visual_od || "").trim() !== "" && String(safe.impresion || "").trim() !== "" && !("av_viscer_sc_od" in safe);
}

/** Primer problema que impediría finalizar (misma regla que el servidor); "" si todo bien. */
export function oftProblema(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  if (oftEsLegacy(safe)) return "";
  for (const [dist, etqDist] of [["cerca", "visión de cerca"], ["lejos", "visión de lejos"]]) {
    for (const ojo of ["od", "oi"]) {
      if (String(safe[oftClaveAgudeza(dist, "sc", ojo)] || "").trim() === "") return `Agudeza visual ${etqDist} sin corrección (${ojo.toUpperCase()}) es obligatoria`;
    }
  }
  if (String(safe.a_otros) === "1" && String(safe.a_otros_desc || "").trim() === "") return "Especifique el antecedente «Otros»";
  if (String(safe.h_otros_od) === "1" || String(safe.h_otros_oi) === "1") {
    if (String(safe.h_otros_desc || "").trim() === "") return "Especifique el hallazgo «Otros»";
  }
  if (String(safe.d_od || "").trim() === "") return "El diagnóstico del ojo derecho es obligatorio";
  if (String(safe.d_oi || "").trim() === "") return "El diagnóstico del ojo izquierdo es obligatorio";
  return "";
}
