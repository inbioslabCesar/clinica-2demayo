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
  /** Texto que se parte en lineas dentro del ancho y pagina solo. Opciones: tamano, negrita, interlineado (mm) y espacio al final (mm). */
  const parrafo = (t, { minLineas = 1, size = 9, negrita = false, interlineado = 5, despues = 1.5, x = MARGEN + 2, ancho = ANCHO - 4 } = {}) => {
    doc.setFont("helvetica", negrita ? "bold" : "normal");
    doc.setFontSize(size);
    const lineas = doc.splitTextToSize(texto(t), ancho);
    const total = Math.max(minLineas, lineas.length);
    for (let i = 0; i < total; i += 1) {
      asegurar(interlineado + 0.2);
      if (lineas[i]) doc.text(lineas[i], x, lienzo.y);
      lienzo.y += interlineado;
    }
    lienzo.y += despues;
  };
  const TAM_CAMPO = 8.6;
  const TAM_MIN_CAMPO = 7.2;
  const INTERLINEADO_CAMPO = 3.8;

  /** Mide un campo «Etiqueta: valor»: tamano que cabe en su casilla o, si no cabe ni al minimo, las lineas en que se parte. */
  const medirCampo = (etiqueta, valor, ancho) => {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(TAM_CAMPO);
    const dx = doc.getTextWidth(`${etiqueta}:`) + 1.4; // la etiqueta se mide en NEGRITA (como se dibuja)
    const disponible = Math.max(12, ancho - dx);
    const v = texto(valor);
    doc.setFont("helvetica", "normal");
    let tam = TAM_CAMPO;
    doc.setFontSize(tam);
    while (tam > TAM_MIN_CAMPO && doc.getTextWidth(v) > disponible) {
      tam -= 0.4;
      doc.setFontSize(tam);
    }
    const lineas = doc.getTextWidth(v) > disponible ? doc.splitTextToSize(v, disponible) : [v];
    return { dx, tam, lineas, extra: (lineas.length - 1) * INTERLINEADO_CAMPO };
  };
  const dibujarCampo = (etiqueta, m, x, ancho, { subrayado = true } = {}) => {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(TAM_CAMPO);
    doc.text(`${etiqueta}:`, x, lienzo.y);
    doc.setFont("helvetica", "normal");
    doc.setFontSize(m.tam);
    m.lineas.forEach((l, i) => doc.text(l, x + m.dx, lienzo.y + i * INTERLINEADO_CAMPO));
    doc.setFontSize(TAM_CAMPO);
    if (subrayado) doc.line(x, lienzo.y + m.extra + 0.9, x + ancho, lienzo.y + m.extra + 0.9);
  };
  /**
   * Una fila de campos «Etiqueta: valor» (cada uno con su x y ancho). Un valor largo se achica hasta un minimo legible y, si aun asi no cabe,
   * se parte en varias lineas dentro de SU casilla; la fila crece al alto del campo mas largo y empuja lo siguiente. Devuelve {alto, yBase}.
   */
  const filaCampos = (campos, { salto = 5.5, subrayado = true } = {}) => {
    const medidos = campos.map((c) => ({ ...c, m: medirCampo(c.etiqueta, c.valor, c.ancho) }));
    const extra = Math.max(0, ...medidos.map((c) => c.m.extra));
    asegurar(extra + salto + 2);
    medidos.forEach((c) => dibujarCampo(c.etiqueta, c.m, c.x, c.ancho, { subrayado }));
    const yBase = lienzo.y + extra;
    lienzo.y += extra + salto;
    return { alto: extra + salto, yBase };
  };
  /** Un solo campo; devuelve lo que se partio de mas (mm) para que quien lo llama avance su cursor. */
  const etiquetaValor = (etiqueta, valor, x, ancho) => {
    const m = medirCampo(etiqueta, valor, ancho);
    dibujarCampo(etiqueta, m, x, ancho);
    return m.extra;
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
    filaCampos([
      { etiqueta: "Apellidos y nombres", valor: orden.paciente_nombre_completo, x: MARGEN + 2, ancho: 120 },
      { etiqueta: "Edad", valor: orden.paciente_edad, x: MARGEN + 126, ancho: 24 },
      { etiqueta: "N° orden", valor: orden.codigo, x: MARGEN + 152, ancho: 36 },
    ]);
    filaCampos([
      { etiqueta: "Documento", valor: orden.documento_numero, x: MARGEN + 2, ancho: 40 },
      { etiqueta: "N° HC", valor: orden.paciente_historia_clinica, x: MARGEN + 46, ancho: 40 },
      { etiqueta: "Fecha", valor: fechaLegible(orden.fecha_orden), x: MARGEN + 90, ancho: 36 },
      { etiqueta: "Evaluación", valor: orden.tipo_nombre || orden.tipo_codigo, x: MARGEN + 130, ancho: 58 },
    ]);
    filaCampos([
      { etiqueta: "Empresa", valor: orden.empresa, x: MARGEN + 2, ancho: 120 },
      { etiqueta: "Puesto", valor: orden.puesto_trabajo, x: MARGEN + 126, ancho: 62 },
    ], { salto: 8 });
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

  Object.assign(lienzo, { marco, nuevaPagina, asegurar, titulo, parrafo, etiquetaValor, filaCampos, cabecera, datosGenerales, firma });
  return lienzo;
}
