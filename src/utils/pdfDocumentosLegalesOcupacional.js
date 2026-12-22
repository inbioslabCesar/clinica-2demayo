import { ANCHO, MARGEN, crearLienzo, texto } from "./pdfFormatoBase.js";

// Documentos legales de apoyo de la evaluación ocupacional (los del sistema original), con el nombre y la ciudad de la clínica
// configurables. Los textos legales deben ser validados por el médico / la administración de cada clínica antes de usarse.
const MESES = ["enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto", "setiembre", "octubre", "noviembre", "diciembre"];

export const DOCUMENTOS_LEGALES = [
  { clave: "consentimiento", titulo: "Declaración jurada y consentimiento", archivo: "declaracion_jurada_consentimiento" },
  { clave: "firma", titulo: "Autorización de firma y huella", archivo: "autorizacion_firma_huella" },
  { clave: "exoneracion_rx", titulo: "Exoneración de RX", archivo: "exoneracion_rx" },
];

/** «22 de diciembre del 2026» a partir de una fecha ISO (o la de hoy si no es válida). */
export function fechaEnLetras(iso) {
  const m = String(iso || "").match(/^(\d{4})-(\d{2})-(\d{2})/);
  const d = m ? new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3])) : new Date();
  return `${d.getDate()} de ${MESES[d.getMonth()]} del ${d.getFullYear()}`;
}

function nombreDocumento(orden) {
  return texto(orden.paciente_nombre_completo) || "____________________________________";
}

function lineaFirmaHuella(L, doc, orden) {
  L.asegurar(46);
  const y = L.y + 22;
  doc.line(MARGEN + 15, y, MARGEN + 85, y);
  doc.setFont("helvetica", "normal");
  doc.setFontSize(9);
  doc.text("FIRMA", MARGEN + 50, y + 5, { align: "center" });
  doc.text(`NOMBRE: ${nombreDocumento(orden)}`, MARGEN + 50, y + 10, { align: "center", maxWidth: 80 });
  doc.text(`DNI: ${texto(orden.documento_numero) || "________"}`, MARGEN + 50, y + 15, { align: "center" });
  doc.rect(MARGEN + 120, L.y + 2, 30, 32);
  doc.text("HUELLA", MARGEN + 135, L.y + 38, { align: "center" });
  L.y += 46;
}

function cuerpo(L, doc, parrafos) {
  parrafos.forEach((p) => {
    L.parrafo(p, { size: 10.5 });
    L.y += 2;
  });
}

/** Declaración jurada y consentimiento de entrega y custodia de la historia clínica. */
export function dibujarDeclaracionConsentimientoPdf(doc, { orden = {}, clinica = {}, logoDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  const nombreClinica = texto(clinica.nombre) || "la clínica";
  L.cabecera("DECLARACIÓN JURADA", logoDataUrl);
  doc.setFont("helvetica", "bold");
  doc.setFontSize(11);
  doc.text("Y CONSENTIMIENTO DE ENTREGA Y CUSTODIA DE HISTORIA CLÍNICA", MARGEN + ANCHO / 2, L.y - 2, { align: "center" });
  L.y += 8;
  cuerpo(L, doc, [
    `Yo, ${nombreDocumento(orden)}, identificado con ${texto(orden.documento_tipo) || "DNI"} Nº ${texto(orden.documento_numero) || "________"}, domiciliado en ______________________________________________________________,`,
    "Declaro aceptar se me realice el examen médico ocupacional y doy fe de que la información brindada al Centro Médico Ocupacional es verídica.",
    `Doy mi consentimiento para que ${nombreClinica} custodie mi historia clínica y entregue toda la información resultante de mis exámenes al médico ocupacional de ${nombreClinica}.`,
    "La presente autorización se ampara en lo dispuesto en los artículos 5° segundo párrafo, 25°, 27°, 29° y tercer párrafo de la Ley General de Salud N° 26842.",
  ]);
  L.y += 6;
  L.parrafo(`${texto(clinica.ciudad) ? `${texto(clinica.ciudad)}, ` : ""}${fechaEnLetras(orden.certificado_fecha_evaluacion || orden.fecha_orden)}`, { size: 10.5 });
  L.y += 6;
  lineaFirmaHuella(L, doc, orden);
  return doc;
}

/** Declaración jurada para el uso de firma y huella electrónica. */
export function dibujarAutorizacionFirmaPdf(doc, { orden = {}, clinica = {}, logoDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  L.cabecera("DECLARACIÓN JURADA", logoDataUrl);
  doc.setFont("helvetica", "bold");
  doc.setFontSize(11);
  doc.text("PARA EL USO DE FIRMA Y HUELLA ELECTRÓNICA", MARGEN + ANCHO / 2, L.y - 2, { align: "center" });
  L.y += 8;
  cuerpo(L, doc, [
    `Yo, ${nombreDocumento(orden)}, identificado con ${texto(orden.documento_tipo) || "DNI"} Nº ${texto(orden.documento_numero) || "________"}, domiciliado en ______________________________________________________________,`,
    `autorizo el uso de mi firma y huella electrónica de manera exclusiva para los documentos contenidos en la historia clínica de la evaluación médico ocupacional realizada según protocolo médico de la empresa ${texto(orden.empresa) || "________________"}, realizado el día ${fechaEnLetras(orden.certificado_fecha_evaluacion || orden.fecha_orden)}.`,
  ]);
  L.y += 6;
  L.parrafo(`${texto(clinica.ciudad) ? `${texto(clinica.ciudad)}, ` : ""}${fechaEnLetras(orden.certificado_fecha_evaluacion || orden.fecha_orden)}`, { size: 10.5 });
  L.y += 6;
  lineaFirmaHuella(L, doc, orden);
  return doc;
}

/** Exoneración de exámenes radiológicos por sospecha de embarazo (las casillas se marcan a mano). */
export function dibujarExoneracionRxPdf(doc, { orden = {}, clinica = {}, logoDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  L.cabecera("EXONERACIÓN DE RX", logoDataUrl);
  doc.setFont("helvetica", "bold");
  doc.setFontSize(10.5);
  doc.text("FORMATO DE EXONERACIÓN DE EXÁMENES RADIOLÓGICOS POR SOSPECHA DE EMBARAZO", MARGEN + ANCHO / 2, L.y - 2, { align: "center", maxWidth: ANCHO - 6 });
  L.y += 10;
  cuerpo(L, doc, [
    `Yo, ${nombreDocumento(orden)}, identificada con DNI: ${texto(orden.documento_numero) || "________"}, manifiesto que tengo conocimiento de los posibles riesgos derivados de la exposición a radiación "X" durante el embarazo; tales como:`,
    "•  Riesgo de malformación.\n•  Riesgo de cáncer infantil.",
    "Con conocimiento de causa; DECLARO:",
  ]);
  L.asegurar(14);
  doc.setFont("helvetica", "bold");
  doc.setFontSize(10.5);
  doc.text("SI (      )", MARGEN + 20, L.y);
  doc.text("NO (      )", MARGEN + 70, L.y);
  doc.text("PRESUMO (      )", MARGEN + 120, L.y);
  doc.setFont("helvetica", "normal");
  doc.setFontSize(8.5);
  doc.text("(estar en condiciones de gestante)", MARGEN + 120, L.y + 5);
  L.y += 12;
  cuerpo(L, doc, [
    "En el caso que mi condición sea confirmada o presumida, autorizo se me exonere de la realización del examen radiográfico. Caso contrario, se procede a efectuar el examen radiológico.",
  ]);
  L.y += 6;
  L.parrafo(`${texto(clinica.ciudad) ? `${texto(clinica.ciudad)}, ` : ""}${fechaEnLetras(orden.certificado_fecha_evaluacion || orden.fecha_orden)}`, { size: 10.5 });
  L.y += 6;
  lineaFirmaHuella(L, doc, orden);
  return doc;
}
