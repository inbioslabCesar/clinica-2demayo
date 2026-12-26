import { AUD_ANTECEDENTES, AUD_APRECIACION, AUD_FRECUENCIAS, AUD_SERIES, audPuntos } from "./audiometriaOcupacional.js";
import { ANCHO, MARGEN, crearLienzo, texto } from "./pdfFormatoBase.js";

function rgb(hex) {
  const n = parseInt(hex.slice(1), 16);
  return [(n >> 16) & 255, (n >> 8) & 255, n & 255];
}

function dibujarSimbolo(doc, tipo, cx, cy) {
  const r = 1.6;
  doc.setLineWidth(0.3);
  switch (tipo) {
    case "circulo": doc.circle(cx, cy, r, "S"); break;
    case "equis": doc.line(cx - r, cy - r, cx + r, cy + r); doc.line(cx + r, cy - r, cx - r, cy + r); break;
    case "triangulo": doc.triangle(cx, cy - r - 0.3, cx + r + 0.3, cy + r, cx - r - 0.3, cy + r, "S"); break;
    case "cuadrado": doc.rect(cx - r, cy - r, r * 2, r * 2, "S"); break;
    case "menos": doc.line(cx - r, cy, cx + r, cy); break;
    case "mas": doc.line(cx - r, cy, cx + r, cy); doc.line(cx, cy - r, cx, cy + r); break;
    case "corcheteD": doc.line(cx + r, cy - r - 0.4, cx - 0.4, cy - r - 0.4); doc.line(cx - 0.4, cy - r - 0.4, cx - 0.4, cy + r + 0.4); doc.line(cx - 0.4, cy + r + 0.4, cx + r, cy + r + 0.4); break;
    default: doc.line(cx - r, cy - r - 0.4, cx + 0.4, cy - r - 0.4); doc.line(cx + 0.4, cy - r - 0.4, cx + 0.4, cy + r + 0.4); doc.line(cx + 0.4, cy + r + 0.4, cx - r, cy + r + 0.4);
  }
}

/** Dibuja el audiograma (dB 0 arriba) con las 8 series y su leyenda. */
function dibujarAudiograma(doc, L, datos, ancho = 120, alto = 70) {
  L.asegurar(alto + 14);
  const x0 = MARGEN + 12;
  const y0 = L.y + 3;
  const gw = ancho;
  const gh = alto;
  const px = (i) => x0 + (i * gw) / (AUD_FRECUENCIAS.length - 1);
  const py = (db) => y0 + ((Math.min(120, Math.max(-10, db)) + 10) * gh) / 130;
  doc.setDrawColor(200);
  doc.setLineWidth(0.15);
  doc.setFont("helvetica", "normal");
  doc.setFontSize(6.5);
  doc.setTextColor(90);
  [-10, 0, 20, 40, 60, 80, 100, 120].forEach((db) => {
    doc.line(x0, py(db), x0 + gw, py(db));
    doc.text(String(db), x0 - 1.5, py(db) + 0.8, { align: "right" });
  });
  AUD_FRECUENCIAS.forEach((f, i) => {
    doc.line(px(i), y0, px(i), y0 + gh);
    doc.text(f, px(i), y0 + gh + 3, { align: "center" });
  });
  doc.setTextColor(0);
  doc.setDrawColor(0);
  AUD_SERIES.forEach((s) => {
    const [r, g, b] = rgb(s.color);
    doc.setDrawColor(r, g, b);
    const puntos = audPuntos(datos, s.clave);
    if ((s.clave === "od" || s.clave === "oi") && puntos.length > 1) {
      doc.setLineWidth(0.2);
      for (let i = 1; i < puntos.length; i += 1) doc.line(px(puntos[i - 1].indice), py(puntos[i - 1].valor), px(puntos[i].indice), py(puntos[i].valor));
    }
    puntos.forEach((p) => dibujarSimbolo(doc, s.simbolo, px(p.indice), py(p.valor)));
  });
  doc.setDrawColor(0);
  doc.setLineWidth(0.3);
  // Leyenda a la derecha del gráfico.
  const lx = x0 + gw + 8;
  let ly = y0 + 2;
  doc.setFontSize(7);
  AUD_SERIES.forEach((s) => {
    const [r, g, b] = rgb(s.color);
    doc.setDrawColor(r, g, b);
    dibujarSimbolo(doc, s.simbolo, lx, ly - 0.8);
    doc.setTextColor(0);
    doc.text(`${s.oido.toUpperCase()} ${s.etiqueta}`, lx + 4, ly);
    ly += 5.2;
  });
  doc.setDrawColor(0);
  L.y = y0 + gh + 8;
}

/** Dibuja la audiometría ocupacional en un jsPDF ya creado. */
export function dibujarAudiometriaPdf(doc, { orden = {}, datos = {}, logoDataUrl = "", firmaDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  const { asegurar, titulo, parrafo } = L;
  L.cabecera("AUDIOMETRÍA OCUPACIONAL", logoDataUrl);
  L.datosGenerales(orden);
  L.filaCampos([{ etiqueta: "Evaluado por", valor: datos.evaluador, x: MARGEN + 2, ancho: ANCHO - 4 }], { salto: 6 });
  L.filaCampos([
    { etiqueta: "Audiómetro: marca", valor: datos.marca, x: MARGEN + 2, ancho: 56 },
    { etiqueta: "Modelo", valor: datos.modelo, x: MARGEN + 62, ancho: 56 },
    { etiqueta: "Calibración", valor: datos.calibracion, x: MARGEN + 122, ancho: 66 },
  ], { salto: 8 });

  titulo("II.- ANTECEDENTES");
  const protectores = [String(datos.tapones) === "1" ? "Tapones" : "", String(datos.orejeras) === "1" ? "Orejeras" : ""].filter(Boolean).join(" y ") || "Ninguno";
  const aprec = (AUD_APRECIACION.find(([v]) => v === String(datos.apreciacion ?? "")) || [])[1];
  parrafo(`Uso de protectores auditivos: ${protectores}.   Apreciación de ruido: ${aprec && aprec !== "—" ? aprec : "-"}`, { size: 8.6, interlineado: 5, despues: 1 });
  doc.setFont("helvetica", "normal");
  doc.setFontSize(8.6);
  for (let i = 0; i < AUD_ANTECEDENTES.length; i += 3) {
    asegurar(5.6);
    AUD_ANTECEDENTES.slice(i, i + 3).forEach(([k, etq], j) => {
      doc.text(`${etq}: ${String(datos[k]) === "1" ? "SÍ" : "NO"}`, MARGEN + 2 + j * 64, L.y);
    });
    L.y += 5.2;
  }
  if (texto(datos.ant_otra) !== "") {
    parrafo(`Otra: ${texto(datos.ant_otra)}`, { size: 8.6, interlineado: 5, despues: 0.2 });
  }
  L.y += 2;

  titulo("III.- OTOSCOPÍA");
  asegurar(6);
  doc.setFont("helvetica", "bold");
  doc.setFontSize(8.6);
  doc.text("OD:", MARGEN + 2, L.y);
  doc.setFont("helvetica", "normal");
  doc.text(texto(datos.otoscopia_od) || "-", MARGEN + 10, L.y);
  doc.setFont("helvetica", "bold");
  doc.text("OI:", MARGEN + 98, L.y);
  doc.setFont("helvetica", "normal");
  doc.text(texto(datos.otoscopia_oi) || "-", MARGEN + 106, L.y);
  L.y += 8;

  titulo("IV.- AUDIOGRAMA");
  dibujarAudiograma(doc, L, datos);
  // Tabla de valores de la vía aérea.
  asegurar(24);
  doc.setFont("helvetica", "bold");
  doc.setFontSize(7.6);
  doc.text("Vía aérea (dB)", MARGEN + 2, L.y);
  AUD_FRECUENCIAS.forEach((f, i) => doc.text(f, MARGEN + 36 + i * 17, L.y, { align: "center" }));
  L.y += 4.4;
  doc.setFont("helvetica", "normal");
  [["od", "OD"], ["oi", "OI"]].forEach(([clave, etq]) => {
    doc.setFont("helvetica", "bold");
    doc.text(etq, MARGEN + 2, L.y);
    doc.setFont("helvetica", "normal");
    AUD_FRECUENCIAS.forEach((f, i) => doc.text(texto(datos[clave]?.[f]) || "-", MARGEN + 36 + i * 17, L.y, { align: "center" }));
    L.y += 4.6;
  });
  L.y += 4;

  const dosColumnas = (tituloSeccion, od, oi) => {
    titulo(tituloSeccion);
    [["Oído derecho", od], ["Oído izquierdo", oi]].forEach(([etq, valor]) => {
      asegurar(10);
      doc.setFont("helvetica", "bold");
      doc.setFontSize(8.6);
      doc.text(`${etq}:`, MARGEN + 2, L.y);
      L.y += 4.6;
      parrafo(valor, { size: 8.8 });
    });
  };
  dosColumnas("V.- DIAGNÓSTICO AUDIOMÉTRICO", datos.da_od, datos.da_oi);
  dosColumnas("VI.- DIAGNÓSTICO OCUPACIONAL", datos.do_od, datos.do_oi);
  if (texto(datos.conclusiones_od) !== "" || texto(datos.conclusiones_oi) !== "") {
    dosColumnas("VII.- CONCLUSIONES / RESTRICCIONES", datos.conclusiones_od, datos.conclusiones_oi);
  }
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
