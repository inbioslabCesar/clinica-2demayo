import { EVAL_MED_SISTEMAS } from "./evaluacionMedicaOcupacional.js";

import { ANCHO, MARGEN, crearLienzo, texto } from "./pdfFormatoBase.js";

/**
 * Dibuja la evaluación médica ocupacional (varias páginas A4) en un jsPDF ya creado.
 * Datos: orden (cabecera de la orden), datos (resultado del formato), triaje, otrosResultados, imágenes en dataURL.
 */
export function dibujarEvaluacionMedicaPdf(doc, { orden = {}, datos = {}, triaje = {}, otrosResultados = [], logoDataUrl = "", firmaDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  const { asegurar, titulo, parrafo } = L;
  L.cabecera("EVALUACIÓN MÉDICA OCUPACIONAL", logoDataUrl);
  L.datosGenerales(orden);

  titulo("II.- ANAMNESIS");
  parrafo(datos.anamnesis, { minLineas: 2 });

  titulo("III.- EXAMEN CLÍNICO");
  L.y += 2; // las casillas de signos no deben tapar la barra del titulo
  const pa = triaje.presion_sistolica || triaje.presion_diastolica ? `${triaje.presion_sistolica || "-"}/${triaje.presion_diastolica || "-"}` : "";
  const signos = [
    ["Talla (cm)", triaje.talla_cm], ["Peso (kg)", triaje.peso_kg], ["IMC", triaje.imc], ["P. abd. (cm)", triaje.perimetro_abdominal_cm],
    ["F. resp. (rpm)", triaje.frecuencia_respiratoria], ["F. card. (lpm)", triaje.frecuencia_cardiaca], ["PA (mmHg)", pa], ["Temp. (°C)", triaje.temperatura],
  ];
  // Una sola fila de 8 casillas (ahorra espacio para que la firma quepa en la misma hoja).
  const celda = ANCHO / 8;
  signos.forEach(([etq, val], i) => {
    const cx = MARGEN + i * celda;
    const cy = L.y;
    doc.setDrawColor(120);
    doc.rect(cx, cy - 4, celda, 8.5);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(6.4);
    doc.text(etq, cx + 1.2, cy - 0.6);
    doc.setFont("helvetica", "normal");
    doc.setFontSize(9);
    doc.text(texto(val) || "-", cx + 1.5, cy + 3.4);
  });
  doc.setDrawColor(0);
  L.y += 10;
  L.filaCampos([
    { etiqueta: "Ectoscopia", valor: datos.ectoscopia, x: MARGEN + 2, ancho: 90 },
    { etiqueta: "Estado mental", valor: datos.estado_mental, x: MARGEN + 98, ancho: 90 },
  ], { salto: 8 });

  titulo("IV.- EXAMEN FÍSICO POR ÓRGANOS Y SISTEMAS");
  doc.setFont("helvetica", "bold");
  doc.setFontSize(8.2);
  doc.text("Órgano o sistema", MARGEN + 2, L.y);
  doc.text("Sin hallazgos", MARGEN + 62, L.y);
  doc.text("Con hallazgos / descripción", MARGEN + 90, L.y);
  L.y += 1.5;
  doc.line(MARGEN, L.y, MARGEN + ANCHO, L.y);
  L.y += 4;
  EVAL_MED_SISTEMAS.forEach(([clave, etiqueta]) => {
    const con = datos[`sis_${clave}`] === "con";
    const desc = texto(datos[`sis_${clave}_desc`]);
    doc.setFont("helvetica", "normal");
    doc.setFontSize(8.4);
    const lineas = con ? doc.splitTextToSize(desc || "(sin descripción)", ANCHO - 94) : [];
    const alto = Math.max(4.5, lineas.length * 4.2 + 1);
    asegurar(alto);
    doc.text(etiqueta, MARGEN + 2, L.y);
    doc.text(con ? "" : "X", MARGEN + 69, L.y, { align: "center" });
    if (con) {
      doc.setFont("helvetica", "bold");
      doc.text("X", MARGEN + 82, L.y, { align: "center" });
      doc.setFont("helvetica", "normal");
      lineas.forEach((l, i) => doc.text(l, MARGEN + 90, L.y + i * 4.2));
    }
    doc.setDrawColor(200);
    doc.line(MARGEN, L.y + alto - 3.2, MARGEN + ANCHO, L.y + alto - 3.2);
    doc.setDrawColor(0);
    L.y += alto;
  });
  L.y += 3;

  const conclusionesOtros = (Array.isArray(otrosResultados) ? otrosResultados : []).filter((r) => texto(r.texto) !== "");
  if (conclusionesOtros.length > 0) {
    titulo("V.- CONCLUSIONES DE LOS DEMÁS EXÁMENES");
    conclusionesOtros.forEach((r) => {
      asegurar(10);
      // El nombre del examen puede ser muy largo: se parte en lineas dentro del marco.
      parrafo(texto(r.examen).toUpperCase(), { size: 8.6, negrita: true, interlineado: 4.4, despues: 0.4 });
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
    doc.text("Otros diagnósticos", MARGEN + 2, L.y);
    doc.text("Tipo", MARGEN + 128, L.y);
    doc.text("CIE-10", MARGEN + 160, L.y);
    L.y += 4.6;
    doc.setFont("helvetica", "normal");
    diagnosticos.forEach((d) => {
      const lineas = doc.splitTextToSize(texto(d.nombre || d.descripcion), 120);
      asegurar(lineas.length * 4.2 + 1);
      lineas.forEach((l, i) => doc.text(l, MARGEN + 2, L.y + i * 4.2));
      doc.text(texto(d.tipo) === "presuntivo" ? "Presuntivo" : "Definitivo", MARGEN + 128, L.y);
      doc.text(texto(d.codigo), MARGEN + 160, L.y);
      L.y += lineas.length * 4.2 + 1;
    });
    L.y += 2;
  }
  if (texto(datos.conclusion_otros) !== "") {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.6);
    asegurar(8);
    doc.text("Otros:", MARGEN + 2, L.y);
    L.y += 4.6;
    parrafo(datos.conclusion_otros);
  }

  // La firma viaja con las recomendaciones: si no caben juntas, se pasa de página desde el título (nunca una firma sola).
  asegurar(53);
  titulo("VII.- RECOMENDACIONES");
  parrafo(datos.recomendaciones, { minLineas: 2 });
  if (texto(datos.observaciones) !== "") {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.6);
    asegurar(8);
    doc.text("Observaciones:", MARGEN + 2, L.y);
    L.y += 4.6;
    parrafo(datos.observaciones);
  }

  L.firma(orden, firmaDataUrl);
  return doc;
}
