import { EVAL_MED_SISTEMAS } from "./evaluacionMedicaOcupacional.js";

const MARGEN = 10;
const ANCHO = 190;
const PIE = 282;

function texto(valor) {
  return String(valor ?? "").trim();
}

function fechaLegible(valor) {
  const v = texto(valor);
  const m = v.match(/^(\d{4})-(\d{2})-(\d{2})/);
  return m ? `${m[3]}/${m[2]}/${m[1]}` : v;
}

/**
 * Dibuja la evaluación médica ocupacional (varias páginas A4) en un jsPDF ya creado.
 * Datos: orden (cabecera de la orden), datos (resultado del formato), triaje, otrosResultados, imágenes en dataURL.
 */
export function dibujarEvaluacionMedicaPdf(doc, { orden = {}, datos = {}, triaje = {}, otrosResultados = [], logoDataUrl = "", firmaDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  let y = MARGEN;

  const marco = () => {
    doc.setDrawColor(0, 0, 0);
    doc.setLineWidth(0.3);
    doc.rect(MARGEN - 2, 8, ANCHO + 4, 282);
  };
  const nuevaPagina = () => {
    doc.addPage();
    marco();
    y = 16;
  };
  const asegurar = (alto) => {
    if (y + alto > PIE) nuevaPagina();
  };
  const titulo = (t) => {
    asegurar(14);
    doc.setFillColor(0, 0, 0);
    doc.rect(MARGEN, y, ANCHO, 6.4, "F");
    doc.setFont("helvetica", "bold");
    doc.setFontSize(9);
    doc.setTextColor(255, 255, 255);
    doc.text(t, MARGEN + 2, y + 4.6);
    doc.setTextColor(0, 0, 0);
    y += 10;
  };
  const parrafo = (t, { minLineas = 1, size = 9 } = {}) => {
    doc.setFont("helvetica", "normal");
    doc.setFontSize(size);
    const lineas = doc.splitTextToSize(texto(t), ANCHO - 4);
    const total = Math.max(minLineas, lineas.length);
    for (let i = 0; i < total; i += 1) {
      asegurar(5.2);
      if (lineas[i]) doc.text(lineas[i], MARGEN + 2, y);
      y += 5;
    }
    y += 1.5;
  };
  const etiquetaValor = (etiqueta, valor, x, ancho) => {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.6);
    doc.text(`${etiqueta}:`, x, y);
    doc.setFont("helvetica", "normal");
    doc.text(texto(valor), x + doc.getTextWidth(`${etiqueta}: `) + 0.5, y);
    doc.line(x, y + 0.9, x + ancho, y + 0.9);
  };

  marco();
  if (logoDataUrl) {
    const p = doc.getImageProperties(logoDataUrl);
    const ratio = p.width / p.height;
    const w = Math.min(50, 16 * ratio);
    doc.addImage(logoDataUrl, formatoImagen(logoDataUrl), MARGEN + 2, y + 1, w, w / ratio);
  }
  doc.setFont("helvetica", "bold");
  doc.setFontSize(12);
  doc.text("EVALUACIÓN MÉDICA OCUPACIONAL", MARGEN + ANCHO / 2, y + 8, { align: "center" });
  y += 20;

  titulo("I.- DATOS GENERALES");
  etiquetaValor("Apellidos y nombres", orden.paciente_nombre_completo, MARGEN + 2, 120);
  etiquetaValor("Edad", orden.paciente_edad, MARGEN + 126, 24);
  etiquetaValor("N° orden", orden.codigo, MARGEN + 152, 36);
  y += 5.5;
  etiquetaValor("Documento", orden.documento_numero, MARGEN + 2, 40);
  etiquetaValor("N° HC", orden.paciente_historia_clinica, MARGEN + 46, 40);
  etiquetaValor("Fecha", fechaLegible(orden.fecha_orden), MARGEN + 90, 36);
  etiquetaValor("Evaluación", orden.tipo_nombre || orden.tipo_codigo, MARGEN + 130, 58);
  y += 5.5;
  etiquetaValor("Empresa", orden.empresa, MARGEN + 2, 120);
  etiquetaValor("Puesto", orden.puesto_trabajo, MARGEN + 126, 62);
  y += 8;

  titulo("II.- ANAMNESIS");
  parrafo(datos.anamnesis, { minLineas: 3 });

  titulo("III.- EXAMEN CLÍNICO");
  const pa = triaje.presion_sistolica || triaje.presion_diastolica ? `${triaje.presion_sistolica || "-"}/${triaje.presion_diastolica || "-"}` : "";
  const signos = [
    ["Talla (cm)", triaje.talla_cm], ["Peso (kg)", triaje.peso_kg], ["IMC", triaje.imc], ["P. abdominal (cm)", triaje.perimetro_abdominal_cm],
    ["F. resp. (rpm)", triaje.frecuencia_respiratoria], ["F. card. (lpm)", triaje.frecuencia_cardiaca], ["PA (mmHg)", pa], ["Temp. (°C)", triaje.temperatura],
  ];
  const celda = ANCHO / 4;
  signos.forEach(([etq, val], i) => {
    const fila = Math.floor(i / 4);
    const col = i % 4;
    const cx = MARGEN + col * celda;
    const cy = y + fila * 9;
    doc.setDrawColor(120);
    doc.rect(cx, cy - 4, celda, 8.5);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(7.2);
    doc.text(etq, cx + 1.5, cy - 0.6);
    doc.setFont("helvetica", "normal");
    doc.setFontSize(9);
    doc.text(texto(val) || "-", cx + 1.5, cy + 3.4);
  });
  doc.setDrawColor(0);
  y += 17;
  etiquetaValor("Ectoscopia", datos.ectoscopia, MARGEN + 2, ANCHO - 4);
  y += 6;
  etiquetaValor("Estado mental", datos.estado_mental, MARGEN + 2, ANCHO - 4);
  y += 8;

  titulo("IV.- EXAMEN FÍSICO POR ÓRGANOS Y SISTEMAS");
  doc.setFont("helvetica", "bold");
  doc.setFontSize(8.2);
  doc.text("Órgano o sistema", MARGEN + 2, y);
  doc.text("Sin hallazgos", MARGEN + 62, y);
  doc.text("Con hallazgos / descripción", MARGEN + 90, y);
  y += 1.5;
  doc.line(MARGEN, y, MARGEN + ANCHO, y);
  y += 4;
  EVAL_MED_SISTEMAS.forEach(([clave, etiqueta]) => {
    const con = datos[`sis_${clave}`] === "con";
    const desc = texto(datos[`sis_${clave}_desc`]);
    doc.setFont("helvetica", "normal");
    doc.setFontSize(8.4);
    const lineas = con ? doc.splitTextToSize(desc || "(sin descripción)", ANCHO - 94) : [];
    const alto = Math.max(5, lineas.length * 4.2 + 1);
    asegurar(alto);
    doc.text(etiqueta, MARGEN + 2, y);
    doc.text(con ? "" : "X", MARGEN + 69, y, { align: "center" });
    if (con) {
      doc.setFont("helvetica", "bold");
      doc.text("X", MARGEN + 82, y, { align: "center" });
      doc.setFont("helvetica", "normal");
      lineas.forEach((l, i) => doc.text(l, MARGEN + 90, y + i * 4.2));
    }
    doc.setDrawColor(200);
    doc.line(MARGEN, y + alto - 3.2, MARGEN + ANCHO, y + alto - 3.2);
    doc.setDrawColor(0);
    y += alto;
  });
  y += 3;

  const conclusionesOtros = (Array.isArray(otrosResultados) ? otrosResultados : []).filter((r) => texto(r.texto) !== "");
  if (conclusionesOtros.length > 0) {
    titulo("V.- CONCLUSIONES DE LOS DEMÁS EXÁMENES");
    conclusionesOtros.forEach((r) => {
      asegurar(10);
      doc.setFont("helvetica", "bold");
      doc.setFontSize(8.6);
      doc.text(texto(r.examen).toUpperCase(), MARGEN + 2, y);
      y += 4.4;
      parrafo(r.texto, { size: 8.6 });
    });
  }

  titulo("VI.- DIAGNÓSTICO MÉDICO OCUPACIONAL");
  parrafo(datos.conclusion, { minLineas: 2 });
  const diagnosticos = Array.isArray(datos.diagnosticos) ? datos.diagnosticos : [];
  if (diagnosticos.length > 0) {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.2);
    asegurar(8);
    doc.text("Otros diagnósticos", MARGEN + 2, y);
    doc.text("Tipo", MARGEN + 128, y);
    doc.text("CIE-10", MARGEN + 160, y);
    y += 4.6;
    doc.setFont("helvetica", "normal");
    diagnosticos.forEach((d) => {
      const lineas = doc.splitTextToSize(texto(d.nombre || d.descripcion), 120);
      asegurar(lineas.length * 4.2 + 1);
      lineas.forEach((l, i) => doc.text(l, MARGEN + 2, y + i * 4.2));
      doc.text(texto(d.tipo) === "presuntivo" ? "Presuntivo" : "Definitivo", MARGEN + 128, y);
      doc.text(texto(d.codigo), MARGEN + 160, y);
      y += lineas.length * 4.2 + 1;
    });
    y += 2;
  }
  if (texto(datos.conclusion_otros) !== "") {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.6);
    asegurar(8);
    doc.text("Otros:", MARGEN + 2, y);
    y += 4.6;
    parrafo(datos.conclusion_otros);
  }

  titulo("VII.- RECOMENDACIONES");
  parrafo(datos.recomendaciones, { minLineas: 3 });
  if (texto(datos.observaciones) !== "") {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.6);
    asegurar(8);
    doc.text("Observaciones:", MARGEN + 2, y);
    y += 4.6;
    parrafo(datos.observaciones);
  }

  asegurar(34);
  const fy = y + 8;
  if (firmaDataUrl) doc.addImage(firmaDataUrl, formatoImagen(firmaDataUrl), MARGEN + 124, fy, 40, 14);
  doc.line(MARGEN + 118, fy + 16, MARGEN + 170, fy + 16);
  doc.setFont("helvetica", "bold");
  doc.setFontSize(8.4);
  doc.text(texto(orden.medico_nombre_snapshot) || "Médico ocupacional", MARGEN + 144, fy + 20, { align: "center" });
  doc.setFont("helvetica", "normal");
  doc.text(`CMP: ${texto(orden.medico_cmp_snapshot) || "-"}`, MARGEN + 144, fy + 24, { align: "center" });
  return doc;
}
