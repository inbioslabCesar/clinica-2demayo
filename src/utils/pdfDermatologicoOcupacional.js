import { DERMATO_DECLARACION, DERMATO_PREGUNTAS_MEDICO, DERMATO_PREGUNTAS_TRABAJADOR } from "./dermatologicoOcupacional.js";
import { ANCHO, MARGEN, crearLienzo, texto } from "./pdfFormatoBase.js";

/** Dibuja la ficha de tamizaje dermatológico en un jsPDF ya creado. */
export function dibujarDermatologicoPdf(doc, { orden = {}, datos = {}, logoDataUrl = "", firmaDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  const { asegurar, titulo, parrafo } = L;
  L.cabecera("FICHA DE TAMIZAJE DERMATOLÓGICO", logoDataUrl);
  L.datosGenerales(orden);

  const preguntas = (lista) => {
    lista.forEach(([k, etq], i) => {
      doc.setFont("helvetica", "normal");
      doc.setFontSize(8.8);
      const lineas = doc.splitTextToSize(`${i + 1}. ${etq}`, ANCHO - 40);
      asegurar(lineas.length * 4.4 + 2);
      lineas.forEach((l, j) => doc.text(l, MARGEN + 2, L.y + j * 4.4));
      const si = String(datos[k] || "").toUpperCase() === "SI";
      doc.setFont("helvetica", "bold");
      doc.text(`SI ( ${si ? "X" : " "} )`, MARGEN + ANCHO - 34, L.y);
      doc.text(`NO ( ${si ? " " : "X"} )`, MARGEN + ANCHO - 16, L.y);
      doc.setDrawColor(215);
      doc.line(MARGEN, L.y + lineas.length * 4.4 - 2.4, MARGEN + ANCHO, L.y + lineas.length * 4.4 - 2.4);
      doc.setDrawColor(0);
      L.y += lineas.length * 4.4 + 1.4;
    });
    L.y += 2;
  };

  titulo("II.- PARA EL TRABAJADOR");
  preguntas(DERMATO_PREGUNTAS_TRABAJADOR);
  titulo("III.- DESCRIBA EN CASO DE TENER ALGUNA RESPUESTA POSITIVA");
  parrafo(datos.respuesta, { minLineas: 3 });
  titulo("IV.- DECLARACIÓN DEL TRABAJADOR");
  parrafo(DERMATO_DECLARACION.toUpperCase(), { size: 8.4 });
  asegurar(22);
  doc.line(MARGEN + 10, L.y + 12, MARGEN + 70, L.y + 12);
  doc.setFont("helvetica", "normal");
  doc.setFontSize(8);
  doc.text("Firma del trabajador", MARGEN + 40, L.y + 16, { align: "center" });
  doc.text(`DNI: ${texto(orden.documento_numero)}`, MARGEN + 40, L.y + 20, { align: "center" });
  L.y += 24;
  titulo("V.- PARA EL MÉDICO");
  preguntas(DERMATO_PREGUNTAS_MEDICO);

  L.firma(orden, firmaDataUrl);
  return doc;
}
