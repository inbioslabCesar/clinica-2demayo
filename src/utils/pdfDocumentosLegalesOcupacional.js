import { ANCHO, MARGEN, crearLienzo, texto } from "./pdfFormatoBase.js";

// Documentos legales de apoyo de la evaluación ocupacional (los del sistema original), con el nombre y la ciudad de la clínica
// configurables. Los textos legales deben ser validados por el médico / la administración de cada clínica antes de usarse.
const MESES = ["enero", "febrero", "marzo", "abril", "mayo", "junio", "julio", "agosto", "setiembre", "octubre", "noviembre", "diciembre"];

export const DOCUMENTOS_LEGALES = [
  { clave: "consentimiento", titulo: "Declaración jurada y consentimiento", archivo: "declaracion_jurada_consentimiento" },
  { clave: "firma", titulo: "Autorización de firma y huella", archivo: "autorizacion_firma_huella" },
  { clave: "exoneracion_rx", titulo: "Exoneración de RX", archivo: "exoneracion_rx" },
  // Opcionales: cada clínica los activa en Configuración si realiza esas pruebas.
  { clave: "consentimiento_vih", titulo: "Consentimiento VIH", archivo: "consentimiento_vih", opcional: true },
  { clave: "consentimiento_hcg", titulo: "Consentimiento hCG beta", archivo: "consentimiento_hcg", opcional: true },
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
  // El nombre puede ocupar varias lineas: el DNI va debajo de la ultima para que no se encimen.
  const lineasNombre = doc.splitTextToSize(`NOMBRE: ${nombreDocumento(orden)}`, 90);
  lineasNombre.forEach((linea, i) => doc.text(linea, MARGEN + 50, y + 10 + i * 4.4, { align: "center" }));
  const yDni = y + 10 + lineasNombre.length * 4.4;
  doc.text(`DNI: ${texto(orden.documento_numero) || "________"}`, MARGEN + 50, yDni, { align: "center" });
  doc.rect(MARGEN + 120, L.y + 2, 30, 32);
  doc.text("HUELLA", MARGEN + 135, L.y + 38, { align: "center" });
  L.y = Math.max(L.y + 46, yDni + 6);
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

/** Consentimiento informado para la prueba rápida de VIH. */
export function dibujarConsentimientoVihPdf(doc, { orden = {}, clinica = {}, logoDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  const nombreClinica = texto(clinica.nombre) || "la clínica";
  L.cabecera("CONSENTIMIENTO INFORMADO", logoDataUrl);
  doc.setFont("helvetica", "bold");
  doc.setFontSize(10.5);
  doc.text("PARA REALIZAR LA PRUEBA RÁPIDA PRESUNTIVA O DIAGNÓSTICA DE VIH", MARGEN + ANCHO / 2, L.y - 2, { align: "center", maxWidth: ANCHO - 6 });
  L.y += 9;
  cuerpo(L, doc, [
    `Yo, ${nombreDocumento(orden)}, identificado con DNI: ${texto(orden.documento_numero) || "________"}, certifico que: he leído (o que se me ha leído) el documento sobre consentimiento informado que contiene información sobre el propósito, interpretación y sus limitaciones, y que entiendo su contenido.`,
    "He recibido consejería PRE-TEST (actividad realizada por un profesional de la salud para prepararme y confrontarme con relación a mis conocimientos, prácticas y conductas, antes de realizarme las pruebas diagnósticas).",
    "Certifico que se me brindó la asesoría acerca de la infección por el Virus de la Inmunodeficiencia Humana (VIH) y el Síndrome de Inmunodeficiencia Adquirida (SIDA). Además, tuve la oportunidad de realizar preguntas que fueron satisfactoriamente respondidas por el personal de salud; del mismo modo se me informó que los resultados se me entregarán a mi persona y que estoy de acuerdo con el proceso.",
    `También certifico que la prueba rápida de VIH que se me va a realizar es utilizada para ayudar a identificar si una persona está infectada o no con VIH; expreso que se me ha informado los pasos a seguir para la toma de muestras, procedimiento inocuo al que me someto de manera voluntaria, y manifiesto mi consentimiento para que ${nombreClinica} ejecute la prueba rápida de VIH y conozca sus resultados.`,
    "Asimismo, he sido informado que la prueba rápida de VIH no tiene un grado de sensibilidad y especificidad del 100 %; por lo tanto, acepto de igual manera que se me realice.",
    "Entiendo que la toma de muestra es voluntaria y fui informado de las medidas que se tomarán para proteger la confidencialidad de mis resultados.",
  ]);
  L.y += 4;
  L.parrafo(`${texto(clinica.ciudad) ? `${texto(clinica.ciudad)}, ` : ""}${fechaEnLetras(orden.certificado_fecha_evaluacion || orden.fecha_orden)}`, { size: 10.5 });
  L.y += 4;
  lineaFirmaHuella(L, doc, orden);
  return doc;
}

/** Consentimiento informado para la prueba de embarazo hCG beta cualitativa. */
export function dibujarConsentimientoHcgPdf(doc, { orden = {}, clinica = {}, logoDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  const nombreClinica = texto(clinica.nombre) || "la clínica";
  L.cabecera("CONSENTIMIENTO INFORMADO", logoDataUrl);
  doc.setFont("helvetica", "bold");
  doc.setFontSize(10.5);
  doc.text("PARA LA REALIZACIÓN DE EXAMEN hCG BETA CUALITATIVO", MARGEN + ANCHO / 2, L.y - 2, { align: "center" });
  L.y += 9;
  cuerpo(L, doc, [
    `Yo, ${nombreDocumento(orden)}, identificada con DNI: ${texto(orden.documento_numero) || "________"}, mediante el presente expreso y doy mi consentimiento voluntario al personal de ${nombreClinica} para que me realice una prueba de embarazo hCG BETA cualitativo, a requerimiento propio.`,
    `Asimismo, expreso que se me ha informado los pasos a seguir para la toma de muestras, procedimiento inocuo al que me someto de manera voluntaria. En este sentido, manifiesto mi consentimiento para que ${nombreClinica} conozca los resultados de la prueba a la que me someto con la única finalidad de tener conocimiento de mi estado actual.`,
    "Finalmente suscribo el contenido del presente consentimiento informado, estando totalmente de acuerdo y comprendiendo el contenido de la presente.",
  ]);
  L.y += 4;
  L.parrafo(`${texto(clinica.ciudad) ? `${texto(clinica.ciudad)}, ` : ""}${fechaEnLetras(orden.certificado_fecha_evaluacion || orden.fecha_orden)}`, { size: 10.5 });
  L.y += 4;
  lineaFirmaHuella(L, doc, orden);
  return doc;
}
