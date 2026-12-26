import { EKG_PARAMETROS } from "./ekgOcupacional.js";
import { ANCHO, MARGEN, crearLienzo, texto } from "./pdfFormatoBase.js";

/** Dibuja el electrocardiograma ocupacional en un jsPDF ya creado. */
export function dibujarEkgPdf(doc, { orden = {}, datos = {}, triaje = {}, logoDataUrl = "", firmaDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  const { asegurar, titulo, parrafo } = L;
  L.cabecera("ELECTROCARDIOGRAMA OCUPACIONAL", logoDataUrl);
  L.datosGenerales(orden);
  L.filaCampos([{ etiqueta: "Evaluado por", valor: datos.evaluador, x: MARGEN + 2, ancho: ANCHO - 4 }], { salto: 8 });

  titulo("II.- TRIAJE");
  const pa = triaje.presion_sistolica || triaje.presion_diastolica ? `${triaje.presion_sistolica || "-"}/${triaje.presion_diastolica || "-"}` : "";
  const signos = [
    ["Talla (cm)", triaje.talla_cm], ["Peso (kg)", triaje.peso_kg], ["IMC", triaje.imc], ["P. abdominal (cm)", triaje.perimetro_abdominal_cm],
    ["F. resp. (rpm)", triaje.frecuencia_respiratoria], ["F. card. (lpm)", triaje.frecuencia_cardiaca], ["PA (mmHg)", pa], ["Temp. (°C)", triaje.temperatura],
  ];
  const celda = ANCHO / 4;
  signos.forEach(([etq, val], i) => {
    const cx = MARGEN + (i % 4) * celda;
    const cy = L.y + Math.floor(i / 4) * 9;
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
  L.y += 17;

  titulo("III.- ANTECEDENTES PATOLÓGICOS");
  parrafo(datos.antecedentes, { minLineas: 2 });

  if (texto(datos.imagen) !== "") {
    titulo("IV.- TRAZADO");
    try {
      const props = doc.getImageProperties(datos.imagen);
      const ratio = props.width / props.height;
      const anchoMax = ANCHO - 6;
      const altoMax = 85;
      let w = anchoMax;
      let h = w / ratio;
      if (h > altoMax) {
        h = altoMax;
        w = h * ratio;
      }
      asegurar(h + 4);
      doc.addImage(datos.imagen, formatoImagen(datos.imagen), MARGEN + (ANCHO - w) / 2, L.y, w, h);
      L.y += h + 5;
    } catch {
      parrafo("(No se pudo incluir la imagen del trazado)", { size: 8.6 });
    }
  }

  titulo("V.- PARÁMETROS");
  const colX = [2, 66, 130];
  for (let i = 0; i < EKG_PARAMETROS.length; i += 3) {
    const fila = EKG_PARAMETROS.slice(i, i + 3).map(([k, etq], j) => ({ etiqueta: etq, valor: texto(datos[k]) || "-", x: MARGEN + colX[j], ancho: (j < 2 ? colX[j + 1] : ANCHO) - colX[j] - 2 }));
    // Un valor largo se parte dentro de su columna; la raya gris va al pie del renglon.
    const { yBase } = L.filaCampos(fila, { salto: 6, subrayado: false });
    doc.setDrawColor(210);
    doc.line(MARGEN, yBase + 1.6, MARGEN + ANCHO, yBase + 1.6);
    doc.setDrawColor(0);
  }
  L.y += 3;

  titulo("VI.- CONCLUSIÓN");
  parrafo(datos.conclusion, { minLineas: 2 });
  if (texto(datos.comentario) !== "") {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.6);
    asegurar(8);
    doc.text("Comentario:", MARGEN + 2, L.y);
    L.y += 4.6;
    parrafo(datos.comentario, { size: 8.8 });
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
