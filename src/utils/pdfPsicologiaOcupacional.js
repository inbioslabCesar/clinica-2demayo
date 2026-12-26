import { ajustarImagenEnCaja } from "./imagenProporcional.js";

// Informe psicológico ocupacional (formato validado). Se extrajo de la pantalla del formato para poder reutilizarlo en la
// historia clínica completa sin cambiar su diseño.
function normalizeDocDate(input) {
  const value = String(input || "").trim();
  if (!value) return "-";
  const parts = value.split("-");
  if (parts.length === 3 && parts[0].length === 4) return `${parts[2]}-${parts[1]}-${parts[0]}`;
  return value;
}

function normalizePsicoValue(value, fallback = "-") {
  const text = String(value || "").trim();
  return text || fallback;
}

function normalizeCompareText(value) {
  return String(value || "")
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toUpperCase()
    .replace(/[^A-Z0-9\s]/g, " ")
    .replace(/\s+/g, " ")
    .trim();
}

export function dibujarPsicologiaPdf(doc, { orden = {}, datos = {}, responsableNombreVisible = "", logoDataUrl = "", firmaDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const inferDataUrlImageFormat = formatoImagen;
  const responsable = normalizePsicoValue(datos.responsable_evaluacion || responsableNombreVisible, "No consignado");
  const motivo = normalizePsicoValue(datos.motivo_evaluacion, "EVALUACION MEDICA OCUPACIONAL");
  const fechaEvaluacionRaw = String(orden?.fecha_orden || "").trim();
  const fechaEvaluacion = normalizeDocDate(fechaEvaluacionRaw);

  const normalizeKey = (value) => normalizeCompareText(value);
  const hasAny = (value, keys) => {
    const token = normalizeKey(value);
    return keys.some((key) => token === normalizeKey(key));
  };
  const markOption = (value, keys) => (hasAny(value, keys) ? "X" : "");
  const drawSectionHeader = (left, top, widthValue, text) => {
    doc.setFillColor(0, 0, 0);
    doc.rect(left, top, widthValue, 7, "F");
    doc.setFont("helvetica", "bold");
    doc.setFontSize(9);
    doc.setTextColor(255, 255, 255);
    doc.text(text, left + 2, top + 5.1);
    doc.setTextColor(0, 0, 0);
  };

  // Devuelve los mm que se partio de mas (un valor largo se achica y, si no cabe, baja a otra linea dentro de su casilla).
  const drawLabelLine = (left, top, label, value, widthValue, fontSize = 9) => {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(fontSize);
    doc.text(`${label}:`, left, top);
    const dx = doc.getTextWidth(`${label}:`) + 1.4; // la etiqueta se mide en negrita, como se dibuja
    doc.setFont("helvetica", "normal");
    const v = String(value || "");
    const disponible = Math.max(10, widthValue - dx);
    let tam = fontSize;
    doc.setFontSize(tam);
    while (tam > fontSize - 1.4 && doc.getTextWidth(v) > disponible) {
      tam -= 0.4;
      doc.setFontSize(tam);
    }
    const lineas = doc.getTextWidth(v) > disponible ? doc.splitTextToSize(v, disponible) : [v];
    lineas.forEach((l, i) => doc.text(l, left + dx, top + i * 3.6));
    const extra = (lineas.length - 1) * 3.6;
    doc.setFontSize(fontSize);
    doc.line(left, top + extra + 0.8, left + widthValue, top + extra + 0.8);
    return extra;
  };

  const splitDate = (input) => {
    const value = String(input || "").trim();
    if (!value || !value.includes("-")) return ["", "", ""];
    const parts = value.split("-");
    if (parts[0]?.length === 4) return [parts[2] || "", parts[1] || "", parts[0] || ""];
    return [parts[0] || "", parts[1] || "", parts[2] || ""];
  };

  const [dia, mes, anio] = splitDate(fechaEvaluacionRaw || fechaEvaluacion);
  const lugarNacimiento = String(datos.lugar_nacimiento || "").trim();
  const gradoInstruccion = String(datos.grado_instruccion || "").trim();
  const residencia = String(datos.residencia || "").trim();
  const resumenTexto = String(
    datos.resumen
    || datos.hallazgos
    || [datos.conclusion_cognitiva, datos.conclusion_emocional].filter((v) => String(v || "").trim() !== "").join("\n")
  ).trim();
  const conclusionFinal = String(datos.conclusion || datos.recomendaciones || "").trim();
  const recomendacionesFinal = String(datos.observaciones || "").trim();

  const x = 8;
  const w = 194;
  let y = 8;

  doc.setDrawColor(0, 0, 0);
  doc.setLineWidth(0.3);
  doc.rect(x, y, w, 280);

  if (logoDataUrl) {
    const logoProps = doc.getImageProperties(logoDataUrl);
    const ratio = logoProps.width / logoProps.height;
    const logoW = Math.min(56, 18 * ratio);
    const logoH = logoW / ratio;
    doc.addImage(logoDataUrl, inferDataUrlImageFormat(logoDataUrl), x + 6, y + 4, logoW, logoH);
  }

  doc.setFont("helvetica", "bold");
  doc.setFontSize(11.5);
  doc.text("INFORME PSICOLOGICO", x + w / 2, y + 10, { align: "center" });
  doc.text("OCUPACIONAL", x + w / 2, y + 15, { align: "center" });

  y += 23;
  const e0 = Math.max(drawLabelLine(x + 3, y, "Nro. Inf", String(orden?.codigo || ""), 60), drawLabelLine(x + 102, y, "N°HC", String(orden?.paciente_historia_clinica || ""), 25));
  y += 4 + e0;

  drawSectionHeader(x + 0.8, y, w - 1.6, "I.- DATOS GENERALES:");
  y += 10;
  y += drawLabelLine(x + 3, y, "Apellidos y Nombres", normalizePsicoValue(orden?.paciente_nombre_completo, ""), 120, 8.4) + 5;
  y += Math.max(
    drawLabelLine(x + 3, y, "Edad", String(orden?.paciente_edad || ""), 30, 8.4),
    drawLabelLine(x + 37, y, "Lugar de Nacimiento", lugarNacimiento, 60, 8.4),
    drawLabelLine(x + 102, y, "Fecha de Nacimiento", normalizeDocDate(orden?.paciente_fecha_nacimiento || ""), 42, 8.4),
  ) + 5;
  y += Math.max(
    drawLabelLine(x + 3, y, "Grado de Instrucción", gradoInstruccion, 55, 8.4),
    drawLabelLine(x + 62, y, "Lugar de Residencia", residencia, 54, 8.4),
    drawLabelLine(x + 120, y, "Puesto de trabajo", String(orden?.puesto_trabajo || ""), 40, 8.4),
  ) + 5;
  const eEmpresa = drawLabelLine(x + 3, y, "Empresa donde labora", String(orden?.empresa || ""), 107, 8.4);
  doc.setFont("helvetica", "bold");
  doc.setFontSize(8.4);
  doc.text("Fecha de evaluación:", x + 113, y);
  const dateBoxX = x + 153;
  const dateBoxW = 41;
  const dateCellW = dateBoxW / 3;
  doc.rect(dateBoxX, y - 3.4, dateBoxW, 8.2);
  doc.line(dateBoxX + dateCellW, y - 3.4, dateBoxX + dateCellW, y + 4.8);
  doc.line(dateBoxX + dateCellW * 2, y - 3.4, dateBoxX + dateCellW * 2, y + 4.8);
  doc.setFont("helvetica", "normal");
  doc.text(dia, dateBoxX + dateCellW / 2, y - 0.3, { align: "center" });
  doc.text(mes, dateBoxX + dateCellW * 1.5, y - 0.3, { align: "center" });
  doc.text(anio, dateBoxX + dateCellW * 2.5, y - 0.3, { align: "center" });
  doc.setFont("helvetica", "bold");
  doc.text("Dia", dateBoxX + dateCellW / 2, y + 3.4, { align: "center" });
  doc.text("Mes", dateBoxX + dateCellW * 1.5, y + 3.4, { align: "center" });
  doc.text("Año", dateBoxX + dateCellW * 2.5, y + 3.4, { align: "center" });
  y += 7 + Math.max(0, eEmpresa - 1.5);

  drawSectionHeader(x + 0.8, y, w - 1.6, "II.- MOTIVO DE EVALUACION:");
  y += 10;
  doc.setFont("helvetica", "normal");
  doc.setFontSize(9);
  const motivoLines = doc.splitTextToSize(motivo || "", w - 10).slice(0, 3);
  for (let i = 0; i < 3; i += 1) {
    const lineY = y + (i * 4.6);
    doc.line(x + 2, lineY + 1, x + w - 2, lineY + 1);
    if (motivoLines[i]) doc.text(motivoLines[i], x + 3, lineY);
  }
  y += 17;

  drawSectionHeader(x + 0.8, y, w - 1.6, "III.- OBSERVACION DE CONDUCTAS:");
  y += 10;
  doc.setFontSize(9);
  doc.text(`- Presentación: Adecuado ( ${markOption(datos.presentacion, ["0", "adecuada", "adecuado"])} ) Inadecuado ( ${markOption(datos.presentacion, ["1", "inadecuada", "inadecuado"])} )`, x + 3, y);
  y += 5.6;
  doc.text(`- Postura        : Erguida ( ${markOption(datos.postura, ["0", "erguida"])} ) Encorvada ( ${markOption(datos.postura, ["1", "encorvada"])} )`, x + 3, y);
  y += 5.6;
  doc.text(`- Discurso       : Ritmo: Lento ( ${markOption(datos.discurso_ritmo, ["0", "lento"])} ) Rápido ( ${markOption(datos.discurso_ritmo, ["1", "rapido"])} ) Fluido ( ${markOption(datos.discurso_ritmo, ["2", "fluido"])} )`, x + 3, y);
  y += 5.6;
  doc.text(`                      Tono: Bajo ( ${markOption(datos.discurso_tono, ["0", "bajo"])} ) Moderado ( ${markOption(datos.discurso_tono, ["1", "moderado"])} ) Alto ( ${markOption(datos.discurso_tono, ["2", "alto"])} )`, x + 3, y);
  y += 5.6;
  doc.text(`                      Articulación: con dificultad ( ${markOption(datos.discurso_articulacion, ["0", "con_dificultad", "con dificultad"])} ) sin dificultad ( ${markOption(datos.discurso_articulacion, ["1", "sin_dificultad", "sin dificultad"])} )`, x + 3, y);
  y += 5.6;
  doc.text(`- Orientación  ~~ Tiempo : Orientado ( ${markOption(datos.orientacion_tiempo, ["0", "orientado"])} ) Desorientado ( ${markOption(datos.orientacion_tiempo, ["1", "desorientado"])} )`, x + 3, y);
  y += 5.6;
  doc.text(`                     Espacio: Orientado ( ${markOption(datos.orientacion_espacio, ["0", "orientado"])} ) Desorientado ( ${markOption(datos.orientacion_espacio, ["1", "desorientado"])} )`, x + 3, y);
  y += 5.6;
  doc.text(`                     Persona: Orientado ( ${markOption(datos.orientacion_persona, ["0", "orientado"])} ) Desorientado ( ${markOption(datos.orientacion_persona, ["1", "desorientado"])} )`, x + 3, y);
  y += 8;

  drawSectionHeader(x + 0.8, y, w - 1.6, "IV.- RESULTADOS DE EVALUACION:");
  y += 10;
  const drawResultRow = (label, value) => {
    doc.text(`• ${label}`, x + 5, y);
    // El valor se parte dentro de su casilla si es largo (no se sale del marco).
    const lineas = doc.splitTextToSize(`: ${String(value || "")}`, w - 3 - 55 - 2);
    lineas.forEach((l, i) => doc.text(l, x + 55, y + i * 4.2));
    const extra = (lineas.length - 1) * 4.2;
    doc.line(x + 54, y + extra + 1, x + w - 3, y + extra + 1);
    y += 5 + extra;
  };
  drawResultRow("Nivel Intelectual", datos.nivel_intelectual);
  drawResultRow("Coordinación Visomotriz", datos.coordinacion_visomotriz);
  drawResultRow("Nivel de Memoria", datos.nivel_memoria);
  drawResultRow("Personalidad", datos.personalidad);
  drawResultRow("Afectividad", datos.afectividad);
  y += 1.4;

  drawSectionHeader(x + 0.8, y, w - 1.6, "V.- RESUMEN:");
  y += 10;
  doc.setFont("helvetica", "normal");
  const resumenLines = doc.splitTextToSize(resumenTexto, w - 8).slice(0, 8);
  for (let i = 0; i < Math.max(4, resumenLines.length); i += 1) {
    const text = resumenLines[i] || "";
    doc.text(text, x + 3, y + (i * 5.6));
  }
  y += Math.max(4, resumenLines.length) * 5.6 + 2.5;

  drawSectionHeader(x + 0.8, y, w - 1.6, "VI.- CONCLUSION:");
  y += 10;
  const conclusionLines = doc.splitTextToSize(conclusionFinal, w - 8).slice(0, 2);
  doc.text(conclusionLines.length > 0 ? conclusionLines : [""], x + 3, y);
  y += 11;

  drawSectionHeader(x + 0.8, y, w - 1.6, "VI.- RECOMENDACIONES:");
  y += 10;
  const recomendacionLines = doc.splitTextToSize(recomendacionesFinal, w - 8).slice(0, 3);
  for (let i = 0; i < 3; i += 1) {
    const rowY = y + i * 5.6;
    doc.line(x + 2, rowY + 1, x + w - 2, rowY + 1);
    if (recomendacionLines[i]) doc.text(recomendacionLines[i], x + 3, rowY);
  }

  const firmaY = 268;
  if (firmaDataUrl) {
    ajustarImagenEnCaja(doc, firmaDataUrl, inferDataUrlImageFormat(firmaDataUrl), 128, firmaY, 40, 14);
  }
  doc.setFont("helvetica", "bold");
  doc.setFontSize(8.8);
  doc.text("Lic.", 149, firmaY + 15, { align: "center" });
  doc.line(125, firmaY + 16.3, 173, firmaY + 16.3);
  doc.text("C.S.P.:", 149, firmaY + 20, { align: "center" });
  doc.line(125, firmaY + 21.3, 173, firmaY + 21.3);
  doc.text("PSICOLOGA / O", 149, firmaY + 25, { align: "center" });
  return doc;
}
