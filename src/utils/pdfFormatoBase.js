import { ajustarImagenEnCaja } from "./imagenProporcional.js";

// Utilidades comunes para los PDF de los formatos clínicos ocupacionales (A4, marco, títulos negros, firma del médico).
export const MARGEN = 10;
export const ANCHO = 190;
const PIE = 282;

export function texto(valor) {
  return String(valor ?? "").trim();
}

export function fechaLegible(valor) {
  const v = texto(valor);
  const m = v.match(/^(\d{4})-(\d{2})-(\d{2})/);
  return m ? `${m[3]}/${m[2]}/${m[1]}` : v;
}

/** Crea el «lienzo» del PDF: cursor vertical `lienzo.y` y funciones que paginan solas. */
export function crearLienzo(doc, { formatoImagen = () => "PNG" } = {}) {
  const lienzo = { y: MARGEN, doc };

  const marco = () => {
    doc.setDrawColor(0, 0, 0);
    doc.setLineWidth(0.3);
    doc.rect(MARGEN - 2, 8, ANCHO + 4, 282);
  };
  const nuevaPagina = () => {
    doc.addPage();
    marco();
    lienzo.y = 16;
  };
  const asegurar = (alto) => {
    if (lienzo.y + alto > PIE) nuevaPagina();
  };
  const titulo = (t) => {
    asegurar(14);
    doc.setFillColor(0, 0, 0);
    doc.rect(MARGEN, lienzo.y, ANCHO, 6.4, "F");
    doc.setFont("helvetica", "bold");
    doc.setFontSize(9);
    doc.setTextColor(255, 255, 255);
    doc.text(t, MARGEN + 2, lienzo.y + 4.6);
    doc.setTextColor(0, 0, 0);
    lienzo.y += 9;
  };
  const parrafo = (t, { minLineas = 1, size = 9 } = {}) => {
    doc.setFont("helvetica", "normal");
    doc.setFontSize(size);
    const lineas = doc.splitTextToSize(texto(t), ANCHO - 4);
    const total = Math.max(minLineas, lineas.length);
    for (let i = 0; i < total; i += 1) {
      asegurar(5.2);
      if (lineas[i]) doc.text(lineas[i], MARGEN + 2, lienzo.y);
      lienzo.y += 5;
    }
    lienzo.y += 1.5;
  };
  const etiquetaValor = (etiqueta, valor, x, ancho) => {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.6);
    doc.text(`${etiqueta}:`, x, lienzo.y);
    doc.setFont("helvetica", "normal");
    const xValor = x + doc.getTextWidth(`${etiqueta}: `) + 0.5;
    // Un valor largo (p. ej. un nombre con varios apellidos) se reduce hasta que quepa en su casilla en vez de montarse sobre el campo vecino.
    let tam = 8.6;
    doc.setFontSize(tam);
    while (tam > 5.8 && xValor + doc.getTextWidth(texto(valor)) > x + ancho) {
      tam -= 0.4;
      doc.setFontSize(tam);
    }
    doc.text(texto(valor), xValor, lienzo.y);
    doc.setFontSize(8.6);
    doc.line(x, lienzo.y + 0.9, x + ancho, lienzo.y + 0.9);
  };

  /** Logo + título centrado. */
  const cabecera = (tituloDoc, logoDataUrl = "") => {
    marco();
    if (logoDataUrl) {
      const p = doc.getImageProperties(logoDataUrl);
      const ratio = p.width / p.height;
      const w = Math.min(50, 16 * ratio);
      doc.addImage(logoDataUrl, formatoImagen(logoDataUrl), MARGEN + 2, lienzo.y + 1, w, w / ratio);
    }
    doc.setFont("helvetica", "bold");
    doc.setFontSize(12);
    doc.text(tituloDoc, MARGEN + ANCHO / 2, lienzo.y + 8, { align: "center" });
    lienzo.y += 19;
  };

  /** Bloque «DATOS GENERALES» común a todos los formatos. */
  const datosGenerales = (orden = {}, tituloSeccion = "I.- DATOS GENERALES") => {
    titulo(tituloSeccion);
    etiquetaValor("Apellidos y nombres", orden.paciente_nombre_completo, MARGEN + 2, 120);
    etiquetaValor("Edad", orden.paciente_edad, MARGEN + 126, 24);
    etiquetaValor("N° orden", orden.codigo, MARGEN + 152, 36);
    lienzo.y += 5.5;
    etiquetaValor("Documento", orden.documento_numero, MARGEN + 2, 40);
    etiquetaValor("N° HC", orden.paciente_historia_clinica, MARGEN + 46, 40);
    etiquetaValor("Fecha", fechaLegible(orden.fecha_orden), MARGEN + 90, 36);
    etiquetaValor("Evaluación", orden.tipo_nombre || orden.tipo_codigo, MARGEN + 130, 58);
    lienzo.y += 5.5;
    etiquetaValor("Empresa", orden.empresa, MARGEN + 2, 120);
    etiquetaValor("Puesto", orden.puesto_trabajo, MARGEN + 126, 62);
    lienzo.y += 8;
  };

  /** Firma, nombre y CMP del médico de la orden (o del evaluador indicado). */
  const firma = (orden = {}, firmaDataUrl = "", { nombre = "", cargo = "" } = {}) => {
    asegurar(30);
    const fy = lienzo.y + 4;
    if (firmaDataUrl) ajustarImagenEnCaja(doc, firmaDataUrl, formatoImagen(firmaDataUrl), MARGEN + 124, fy, 40, 14);
    doc.line(MARGEN + 118, fy + 16, MARGEN + 170, fy + 16);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.4);
    doc.text(texto(nombre) || texto(orden.medico_nombre_snapshot) || "Médico ocupacional", MARGEN + 144, fy + 20, { align: "center" });
    doc.setFont("helvetica", "normal");
    doc.text(cargo || `CMP: ${texto(orden.medico_cmp_snapshot) || "-"}`, MARGEN + 144, fy + 24, { align: "center" });
    lienzo.y = fy + 28;
  };

  Object.assign(lienzo, { marco, nuevaPagina, asegurar, titulo, parrafo, etiquetaValor, cabecera, datosGenerales, firma });
  return lienzo;
}
