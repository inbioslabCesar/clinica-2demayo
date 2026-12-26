import { ALTURA_ANTECEDENTES, ALTURA_PRUEBAS } from "./alturaOcupacional.js";
import { ANCHO, MARGEN, crearLienzo, texto } from "./pdfFormatoBase.js";

/** Dibuja la evaluación para trabajos sobre altura física en un jsPDF ya creado. */
export function dibujarAlturaPdf(doc, { orden = {}, datos = {}, triaje = {}, logoDataUrl = "", firmaDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  const { asegurar, titulo, parrafo } = L;
  L.cabecera("EVALUACIÓN PARA TRABAJOS SOBRE ALTURA FÍSICA > 1.8 M", logoDataUrl);
  L.datosGenerales(orden);

  titulo("II.- SIGNOS VITALES");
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

  const mitad = ANCHO / 2;
  const siNo = (valor) => (String(valor || "").toUpperCase() === "SI" ? "SI" : "NO");
  titulo("III.- ANTECEDENTES");
  for (let i = 0; i < ALTURA_ANTECEDENTES.length; i += 2) {
    asegurar(5.4);
    ALTURA_ANTECEDENTES.slice(i, i + 2).forEach(([k, etq], j) => {
      const x = MARGEN + 2 + j * mitad;
      doc.setFont("helvetica", "normal");
      doc.setFontSize(8.2);
      doc.text(etq.toUpperCase(), x, L.y);
      doc.setFont("helvetica", "bold");
      doc.text(siNo(datos[k]), x + mitad - 14, L.y);
    });
    doc.setDrawColor(220);
    doc.line(MARGEN, L.y + 1.5, MARGEN + ANCHO, L.y + 1.5);
    doc.setDrawColor(0);
    L.y += 5;
  }
  L.y += 1;
  [["eventual", "Medicación eventual"], ["permanente", "Medicación permanente"]].forEach(([k, etq]) => {
    asegurar(6);
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.4);
    doc.text(`${etq}: ${siNo(datos[k])}`, MARGEN + 2, L.y);
    let alto = 5.2;
    if (siNo(datos[k]) === "SI") {
      doc.setFont("helvetica", "normal");
      // La descripcion se parte en lineas dentro del marco (no se sale por la derecha).
      const desc = doc.splitTextToSize(`Descripción: ${texto(datos[`${k}_desc`])}`, ANCHO - 66);
      asegurar(desc.length * 4.2 + 1);
      desc.forEach((l, i) => doc.text(l, MARGEN + 62, L.y + i * 4.2));
      alto = Math.max(5.2, desc.length * 4.2 + 1);
    }
    L.y += alto;
  });
  if (texto(datos.obs) !== "") {
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.4);
    asegurar(8);
    doc.text("Observaciones:", MARGEN + 2, L.y);
    L.y += 4.6;
    parrafo(datos.obs, { size: 8.6 });
  }
  L.y += 2;

  titulo("IV.- EXAMEN MÉDICO ESPECÍFICO");
  ALTURA_PRUEBAS.forEach(([k, etq, normal, anormal]) => {
    doc.setFont("helvetica", "normal");
    doc.setFontSize(8.4);
    const lineas = doc.splitTextToSize(etq.toUpperCase(), ANCHO - 60);
    asegurar(lineas.length * 4.2 + 2);
    lineas.forEach((l, j) => doc.text(l, MARGEN + 2, L.y + j * 4.2));
    const valor = String(datos[k] || "").toUpperCase();
    doc.setFont("helvetica", "bold");
    doc.text(`${normal} ( ${valor === normal ? "X" : " "} )`, MARGEN + ANCHO - 54, L.y);
    doc.text(`${anormal} ( ${valor === anormal ? "X" : " "} )`, MARGEN + ANCHO - 26, L.y);
    doc.setDrawColor(220);
    doc.line(MARGEN, L.y + lineas.length * 4.2 - 2.6, MARGEN + ANCHO, L.y + lineas.length * 4.2 - 2.6);
    doc.setDrawColor(0);
    L.y += lineas.length * 4.2 + 1.2;
  });
  L.y += 3;

  doc.setFont("helvetica", "bold");
  doc.setFontSize(11);
  const condicion = doc.splitTextToSize(`CONDICIÓN: ${texto(datos.condicion).toUpperCase() || "-"}`, ANCHO - 4);
  asegurar(condicion.length * 5 + 10);
  condicion.forEach((l, i) => doc.text(l, MARGEN + 2, L.y + 4 + i * 5));
  L.y += 6 + condicion.length * 5;

  L.firma(orden, firmaDataUrl);
  return doc;
}
