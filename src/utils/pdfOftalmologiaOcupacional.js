import { OFT_ANTECEDENTES, OFT_HALLAZGOS, oftHallazgosMarcados } from "./oftalmologiaOcupacional.js";
import { ANCHO, MARGEN, crearLienzo, texto } from "./pdfFormatoBase.js";

/** Dibuja la evaluación oftalmológica ocupacional en un jsPDF ya creado. */
export function dibujarOftalmologiaPdf(doc, { orden = {}, datos = {}, logoDataUrl = "", firmaDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  const { asegurar, titulo, parrafo } = L;
  L.cabecera("EVALUACIÓN OFTALMOLÓGICA OCUPACIONAL", logoDataUrl);
  L.datosGenerales(orden);
  L.filaCampos([{ etiqueta: "Evaluado por", valor: datos.evaluador, x: MARGEN + 2, ancho: ANCHO - 4 }], { salto: 8 });

  // Tabla genérica: columnas con x y texto por fila.
  const tabla = (cabeceras, filas, xs, { alturaFila = 5.4 } = {}) => {
    asegurar(alturaFila * (filas.length + 1) + 2);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.2);
    cabeceras.forEach((c, i) => doc.text(c, MARGEN + xs[i], L.y));
    L.y += 1.4;
    doc.line(MARGEN, L.y, MARGEN + ANCHO, L.y);
    L.y += 4;
    doc.setFont("helvetica", "normal");
    filas.forEach((fila) => {
      // Cada celda se parte dentro de su columna (hasta la siguiente); el renglon crece a la celda mas larga.
      const lineasCelda = fila.map((celda, i) => doc.splitTextToSize(texto(celda), Math.max(10, (xs[i + 1] ?? ANCHO) - xs[i] - 2)));
      const extra = (Math.max(1, ...lineasCelda.map((l) => l.length)) - 1) * 4.2;
      asegurar(alturaFila + extra);
      lineasCelda.forEach((lineas, i) => lineas.forEach((l, k) => doc.text(l, MARGEN + xs[i], L.y + k * 4.2)));
      doc.setDrawColor(210);
      doc.line(MARGEN, L.y + extra + 1.5, MARGEN + ANCHO, L.y + extra + 1.5);
      doc.setDrawColor(0);
      L.y += alturaFila + extra;
    });
    L.y += 3;
  };

  titulo("II.- ANTECEDENTES");
  const filasAnt = [];
  for (let i = 0; i < OFT_ANTECEDENTES.length; i += 3) {
    filasAnt.push(OFT_ANTECEDENTES.slice(i, i + 3).map(([k, etq]) => `${etq}: ${String(datos[k]) === "1" ? (k === "a_otros" && texto(datos.a_otros_desc) ? `SÍ (${texto(datos.a_otros_desc)})` : "SÍ") : "NO"}`));
  }
  tabla(["", "", ""], filasAnt.map((f) => [f[0] || "", f[1] || "", f[2] || ""]), [2, 66, 130]);

  titulo("III.- AGUDEZA VISUAL");
  const av = (k, c, o) => datos[`av_${k}_${c}_${o}`] || "-";
  tabla(
    ["", "Sin correctores OD", "Sin correctores OI", "Con correctores OD", "Con correctores OI"],
    [
      ["Visión de cerca", av("viscer", "sc", "od"), av("viscer", "sc", "oi"), av("viscer", "cc", "od"), av("viscer", "cc", "oi")],
      ["Visión de lejos", av("vislej", "sc", "od"), av("vislej", "sc", "oi"), av("vislej", "cc", "od"), av("vislej", "cc", "oi")],
    ],
    [2, 40, 77, 114, 152]
  );

  titulo("IV.- HALLAZGOS");
  const marcados = oftHallazgosMarcados(datos);
  tabla(
    ["Hallazgo", "OD", "OI"],
    OFT_HALLAZGOS.map(([k, etq]) => [etq, String(datos[`h_${k}_od`]) === "1" ? "X" : "", String(datos[`h_${k}_oi`]) === "1" ? "X" : ""]),
    [2, 70, 100],
    { alturaFila: 4.8 }
  );
  if (marcados.od.length + marcados.oi.length === 0) parrafo("Sin hallazgos oculares.", { size: 8.6 });

  titulo("V.- PRUEBAS COMPLEMENTARIAS");
  tabla(
    ["Prueba", "Ojo derecho", "Ojo izquierdo"],
    [
      ["Campimetría por confrontación", datos.cp_od || "-", datos.cp_oi || "-"],
      ["Tonometría (mmHg)", datos.t_od || "-", datos.t_oi || "-"],
      ["Visión de colores (Ishihara)", datos.vc_od || "-", datos.vc_oi || "-"],
      ["Visión de profundidad", datos.vp || "-", ""],
      ["Visión nocturna", datos.vc_vn || "-", ""],
    ],
    [2, 78, 130]
  );

  titulo("VI.- FONDO DE OJO");
  tabla(
    ["", "Ojo derecho", "Ojo izquierdo"],
    [
      ["R.C.D.", datos.fo_rcd_od || "-", datos.fo_rcd_oi || "-"],
      ["A.V.", datos.fo_av_od || "-", datos.fo_av_oi || "-"],
      ["Mácula", datos.fo_macula_od || "-", datos.fo_macula_oi || "-"],
    ],
    [2, 78, 130]
  );

  titulo("VII.- DIAGNÓSTICO");
  doc.setFont("helvetica", "bold");
  doc.setFontSize(8.6);
  doc.text("Ojo derecho:", MARGEN + 2, L.y);
  L.y += 4.6;
  parrafo(datos.d_od, { minLineas: 1, size: 8.8 });
  doc.setFont("helvetica", "bold");
  doc.setFontSize(8.6);
  asegurar(8);
  doc.text("Ojo izquierdo:", MARGEN + 2, L.y);
  L.y += 4.6;
  parrafo(datos.d_oi, { minLineas: 1, size: 8.8 });
  if (texto(datos.obs) !== "") {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.6);
    asegurar(8);
    doc.text("Observaciones:", MARGEN + 2, L.y);
    L.y += 4.6;
    parrafo(datos.obs, { size: 8.8 });
  }

  L.firma(orden, firmaDataUrl);
  return doc;
}
