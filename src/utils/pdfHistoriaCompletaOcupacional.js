import { dibujarAlturaPdf } from "./pdfAlturaOcupacional.js";
import { dibujarAudiometriaPdf } from "./pdfAudiometriaOcupacional.js";
import { dibujarDeclaracionConsentimientoPdf } from "./pdfDocumentosLegalesOcupacional.js";
import { dibujarDermatologicoPdf } from "./pdfDermatologicoOcupacional.js";
import { dibujarEkgPdf } from "./pdfEkgOcupacional.js";
import { dibujarEvaluacionMedicaPdf } from "./pdfEvaluacionMedicaOcupacional.js";
import { dibujarGeneralPdf } from "./pdfGeneralOcupacional.js";
import { dibujarOftalmologiaPdf } from "./pdfOftalmologiaOcupacional.js";
import { dibujarPsicologiaPdf } from "./pdfPsicologiaOcupacional.js";

// Orden en que salen los formatos en el expediente (como la «historia clínica» del sistema original); lo demás va al final.
export const ORDEN_FORMATOS = [
  "evaluacion_medica_ocupacional",
  "triaje_clinico",
  "altura_fisica",
  "dermatologico_tamizaje",
  "audiometria_basica",
  "oftalmologia_basica",
  "psicologia_basica",
  "epworth_test",
  "fobia_estres",
  "ekg_basico",
  "lab_basico",
];

export function ordenarResultados(resultados) {
  const rango = (r) => {
    const i = ORDEN_FORMATOS.indexOf(r.template_code);
    return i === -1 ? ORDEN_FORMATOS.length : i;
  };
  return [...(resultados || [])].sort((a, b) => rango(a) - rango(b) || Number(a.detalle_id) - Number(b.detalle_id));
}

/**
 * Arma la historia clínica completa de una orden en UN solo PDF: declaración jurada y consentimiento, certificado
 * (lo dibuja `dibujarCertificado`, que vive en la pantalla de órdenes) y todos los formatos finalizados, cada uno en hoja nueva.
 * @returns {Promise<string[]>} nombres de las secciones incluidas
 */
export async function construirHistoriaCompleta(doc, { orden = {}, resultados = [], clinica = {}, logoDataUrl = "", firmaDataUrl = "", formatoImagen = () => "PNG", dibujarCertificado = null, incluirConsentimiento = true } = {}) {
  const incluidas = [];
  let primera = true;
  const nuevaHoja = () => {
    if (!primera) doc.addPage();
    primera = false;
  };
  const triaje = orden.triaje && typeof orden.triaje === "object" ? orden.triaje : {};
  const base = { orden, logoDataUrl, firmaDataUrl, formatoImagen };

  if (incluirConsentimiento) {
    nuevaHoja();
    dibujarDeclaracionConsentimientoPdf(doc, { orden, clinica, logoDataUrl, formatoImagen });
    incluidas.push("Declaración jurada y consentimiento");
  }
  if (typeof dibujarCertificado === "function") {
    nuevaHoja();
    await dibujarCertificado(doc);
    incluidas.push("Certificado");
  }

  for (const r of ordenarResultados(resultados)) {
    const datos = r.datos && typeof r.datos === "object" ? r.datos : {};
    nuevaHoja();
    switch (r.template_code) {
      case "evaluacion_medica_ocupacional": dibujarEvaluacionMedicaPdf(doc, { ...base, datos, triaje, otrosResultados: [] }); break;
      case "altura_fisica": dibujarAlturaPdf(doc, { ...base, datos, triaje }); break;
      case "dermatologico_tamizaje": dibujarDermatologicoPdf(doc, { ...base, datos }); break;
      case "audiometria_basica": dibujarAudiometriaPdf(doc, { ...base, datos }); break;
      case "oftalmologia_basica": dibujarOftalmologiaPdf(doc, { ...base, datos }); break;
      case "ekg_basico": dibujarEkgPdf(doc, { ...base, datos, triaje }); break;
      case "psicologia_basica": dibujarPsicologiaPdf(doc, { ...base, datos, responsableNombreVisible: orden.medico_nombre_snapshot || "" }); break;
      default: dibujarGeneralPdf(doc, { ...base, datos, titulo: r.examen_descripcion || "Resultado", templateCode: r.template_code });
    }
    incluidas.push(r.examen_descripcion || r.template_code);
  }
  return incluidas;
}
