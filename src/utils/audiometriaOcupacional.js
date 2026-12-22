// Audiometría ocupacional (formato AUD_0001 del sistema original). Mismas claves que
// build_audiometria_defaults_result_ocup() de api_ocupacional_resultados.php.
// `od` / `oi` son la vía aérea (clave histórica del sistema nuevo); las demás series se añaden con sufijo.
export const AUD_FRECUENCIAS = ["125", "250", "500", "1000", "2000", "3000", "4000", "6000", "8000"];
export const AUD_FRECUENCIAS_OBLIGATORIAS = ["500", "1000", "2000", "4000"];

/** Series del audiograma: clave del dato, etiqueta, símbolo (para el gráfico) y color. */
export const AUD_SERIES = [
  { clave: "od", oido: "od", etiqueta: "Vía aérea", simbolo: "circulo", color: "#dc2626" },
  { clave: "oi", oido: "oi", etiqueta: "Vía aérea", simbolo: "equis", color: "#2563eb" },
  { clave: "od_ae", oido: "od", etiqueta: "Vía aérea con enmascaramiento", simbolo: "triangulo", color: "#dc2626" },
  { clave: "oi_ae", oido: "oi", etiqueta: "Vía aérea con enmascaramiento", simbolo: "cuadrado", color: "#2563eb" },
  { clave: "od_vo", oido: "od", etiqueta: "Vía ósea", simbolo: "menos", color: "#dc2626" },
  { clave: "oi_vo", oido: "oi", etiqueta: "Vía ósea", simbolo: "mas", color: "#2563eb" },
  { clave: "od_voe", oido: "od", etiqueta: "Vía ósea con enmascaramiento", simbolo: "corcheteD", color: "#dc2626" },
  { clave: "oi_voe", oido: "oi", etiqueta: "Vía ósea con enmascaramiento", simbolo: "corcheteI", color: "#2563eb" },
];

export const AUD_ANTECEDENTES = [
  ["ant_tabaco", "Consumo de tabaco"],
  ["ant_disminucion", "Disminución de la audición"],
  ["ant_militar", "Servicio militar"],
  ["ant_dolor", "Dolor de oídos"],
  ["ant_hobbies", "Hobbies con exposición al ruido"],
  ["ant_zumbido", "Zumbido"],
  ["ant_exposicion", "Exposición laboral a químicos"],
  ["ant_mareos", "Mareos"],
  ["ant_infeccion", "Infección al oído"],
  ["ant_inflamacion", "Inflamación al oído"],
  ["ant_uso", "Uso de ototóxicos"],
];

export const AUD_APRECIACION = [["", "—"], ["0", "Ruido no molesto"], ["1", "Ruido moderado"], ["2", "Ruido muy intenso"]];

function serieVacia() {
  const m = {};
  AUD_FRECUENCIAS.forEach((f) => { m[f] = ""; });
  return m;
}

export function audDefaults() {
  const d = { evaluador: "", marca: "-", modelo: "-", calibracion: "-", tapones: "0", orejeras: "0", apreciacion: "" };
  AUD_ANTECEDENTES.forEach(([k]) => { d[k] = "0"; });
  d.ant_otra = "";
  AUD_SERIES.forEach((s) => { d[s.clave] = serieVacia(); });
  return {
    ...d,
    otoscopia_od: "NORMAL", otoscopia_oi: "NORMAL",
    da_od: "AUDICION NORMAL", da_oi: "AUDICION NORMAL",
    do_od: "NORMOACUSIA", do_oi: "NORMOACUSIA",
    conclusiones_od: "", conclusiones_oi: "",
    impresion: "", recomendaciones: "", obs: "",
  };
}

/** Puntos graficables de una serie: [{ indice, valor }] solo con valores numéricos. */
export function audPuntos(datos, clave) {
  const mapa = datos && typeof datos === "object" && datos[clave] && typeof datos[clave] === "object" ? datos[clave] : {};
  const puntos = [];
  AUD_FRECUENCIAS.forEach((f, indice) => {
    const v = mapa[f];
    if (v !== undefined && v !== null && String(v).trim() !== "" && Number.isFinite(Number(v))) puntos.push({ indice, valor: Number(v) });
  });
  return puntos;
}

/** Primer problema que impediría finalizar (misma regla que el servidor); "" si todo bien. */
export function audProblema(datos) {
  const safe = datos && typeof datos === "object" ? datos : {};
  for (const oido of ["od", "oi"]) {
    const mapa = safe[oido] && typeof safe[oido] === "object" ? safe[oido] : {};
    for (const f of AUD_FRECUENCIAS_OBLIGATORIAS) {
      const v = mapa[f];
      if (v === undefined || String(v).trim() === "" || !Number.isFinite(Number(v))) return `${oido.toUpperCase()} ${f} Hz debe ser numérico`;
    }
  }
  for (const s of AUD_SERIES) {
    const mapa = safe[s.clave] && typeof safe[s.clave] === "object" ? safe[s.clave] : {};
    for (const f of AUD_FRECUENCIAS) {
      const v = String(mapa[f] ?? "").trim();
      if (v !== "" && (!Number.isFinite(Number(v)) || Number(v) < -10 || Number(v) > 130)) return `${s.etiqueta} ${s.oido.toUpperCase()} ${f} Hz fuera de rango (-10 a 130 dB)`;
    }
  }
  const legacy = String(safe.impresion || "").trim() !== "" && !("da_od" in safe);
  if (legacy) return "";
  for (const [k, etq] of [["da_od", "Diagnóstico audiométrico OD"], ["da_oi", "Diagnóstico audiométrico OI"], ["do_od", "Diagnóstico ocupacional OD"], ["do_oi", "Diagnóstico ocupacional OI"]]) {
    if (String(safe[k] || "").trim() === "") return `${etq} es obligatorio`;
  }
  return "";
}
