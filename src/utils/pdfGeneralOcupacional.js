import { ANCHO, MARGEN, crearLienzo, texto } from "./pdfFormatoBase.js";

// Hoja genérica para los exámenes sin formato propio de PDF (triaje, laboratorio, rayos X y otros): datos del trabajador + el
// contenido del resultado, más la firma del médico. Se usa en la historia clínica completa.
const ETIQUETAS = {
  presion_sistolica: "Presión sistólica (mmHg)", presion_diastolica: "Presión diastólica (mmHg)", frecuencia_cardiaca: "Frecuencia cardíaca (lpm)",
  frecuencia_respiratoria: "Frecuencia respiratoria (rpm)", temperatura: "Temperatura (°C)", saturacion_oxigeno: "Saturación de oxígeno (%)",
  peso_kg: "Peso (kg)", talla_cm: "Talla (cm)", perimetro_abdominal_cm: "Perímetro abdominal (cm)", imc: "IMC",
  hallazgos: "Hallazgos", conclusion: "Conclusión", recomendaciones: "Recomendaciones", observaciones: "Observaciones", obs: "Observaciones",
  tipo_muestra: "Tipo de muestra", condiciones_muestra: "Condiciones de la muestra", responsable_evaluacion: "Responsable de la evaluación",
  motivo: "Motivo", impresion: "Impresión",
};

function etiqueta(clave) {
  return ETIQUETAS[clave] || clave.replace(/_/g, " ").replace(/^./, (c) => c.toUpperCase());
}

function valoresSimples(datos) {
  return Object.entries(datos || {})
    .filter(([, v]) => ["string", "number"].includes(typeof v) && texto(v) !== "")
    .map(([k, v]) => [k, texto(v)]);
}

/** @param {string} templateCode  triaje_clinico | lab_basico | epworth_test | fobia_estres | general_basico … */
export function dibujarGeneralPdf(doc, { orden = {}, titulo = "RESULTADO", templateCode = "", datos = {}, logoDataUrl = "", firmaDataUrl = "", formatoImagen = () => "PNG" } = {}) {
  const L = crearLienzo(doc, { formatoImagen });
  const { asegurar, parrafo } = L;
  L.cabecera(texto(titulo).toUpperCase(), logoDataUrl);
  L.datosGenerales(orden);

  const fila = (a, b, c) => {
    asegurar(6);
    doc.setFont("helvetica", "normal");
    doc.setFontSize(8.6);
    const lineas = doc.splitTextToSize(texto(b), 80);
    doc.setFont("helvetica", "bold");
    doc.text(texto(a), MARGEN + 2, L.y);
    doc.setFont("helvetica", "normal");
    doc.text(lineas, MARGEN + 82, L.y);
    if (c) doc.text(texto(c), MARGEN + 150, L.y);
    doc.setDrawColor(215);
    doc.line(MARGEN, L.y + lineas.length * 3.8 - 1.8, MARGEN + ANCHO, L.y + lineas.length * 3.8 - 1.8);
    doc.setDrawColor(0);
    L.y += Math.max(5.2, lineas.length * 3.8 + 1);
  };

  if (templateCode === "triaje_clinico") {
    L.titulo("SIGNOS VITALES Y ANTROPOMETRÍA");
    ["presion_sistolica", "presion_diastolica", "frecuencia_cardiaca", "frecuencia_respiratoria", "temperatura", "saturacion_oxigeno", "peso_kg", "talla_cm", "imc", "perimetro_abdominal_cm"]
      .filter((k) => texto(datos[k]) !== "")
      .forEach((k) => fila(etiqueta(k), datos[k]));
    if (texto(datos.observaciones) !== "") {
      L.y += 2;
      parrafo(`Observaciones: ${datos.observaciones}`, { size: 9 });
    }
  } else if (templateCode === "lab_basico") {
    L.titulo("RESULTADOS DE LABORATORIO");
    doc.setFont("helvetica", "bold");
    doc.setFontSize(8.2);
    doc.text("Parámetro", MARGEN + 2, L.y);
    doc.text("Resultado", MARGEN + 82, L.y);
    doc.text("Unidad", MARGEN + 118, L.y);
    doc.text("Referencia", MARGEN + 146, L.y);
    L.y += 5;
    (Array.isArray(datos.parametros) ? datos.parametros : [])
      .filter((p) => p && texto(p.nombre) !== "")
      .forEach((p) => {
        asegurar(6);
        doc.setFont("helvetica", "normal");
        doc.setFontSize(8.6);
        doc.text(texto(p.nombre), MARGEN + 2, L.y, { maxWidth: 78 });
        doc.text(texto(p.valor) || "-", MARGEN + 82, L.y);
        doc.text(texto(p.unidad), MARGEN + 118, L.y);
        doc.text(texto(p.referencia), MARGEN + 146, L.y, { maxWidth: 42 });
        doc.setDrawColor(215);
        doc.line(MARGEN, L.y + 1.6, MARGEN + ANCHO, L.y + 1.6);
        doc.setDrawColor(0);
        L.y += 5.2;
      });
    L.y += 3;
    if (texto(datos.hallazgos) !== "") parrafo(`Hallazgos: ${datos.hallazgos}`, { size: 9 });
    if (texto(datos.conclusion) !== "") parrafo(`Conclusión: ${datos.conclusion}`, { size: 9 });
  } else if (templateCode === "epworth_test" || templateCode === "fobia_estres") {
    L.titulo(templateCode === "epworth_test" ? "TEST DE EPWORTH" : "TEST DE FOBIAS Y ESTRÉS");
    const claves = Object.keys(datos).filter((k) => /^p\d+$/.test(k)).sort((a, b) => Number(a.slice(1)) - Number(b.slice(1)));
    claves.forEach((k) => fila(`Pregunta ${k.slice(1)}`, datos[k]));
    const total = claves.reduce((acc, k) => acc + (templateCode === "epworth_test" ? Number(datos[k] || 0) : (texto(datos[k]).toUpperCase() === "SI" ? 1 : 0)), 0);
    L.y += 2;
    parrafo(templateCode === "epworth_test" ? `Suma total de puntos: ${total}` : `Respuestas "SI": ${total}`, { size: 9.5 });
    if (texto(datos.obs) !== "") parrafo(`Observaciones: ${datos.obs}`, { size: 9 });
  } else {
    L.titulo("RESULTADO");
    const orden_ = ["hallazgos", "conclusion", "recomendaciones", "impresion", "motivo", "observaciones", "obs"];
    const simples = valoresSimples(datos);
    const claves = [...orden_.filter((k) => simples.some(([c]) => c === k)), ...simples.map(([k]) => k).filter((k) => !orden_.includes(k))];
    claves.forEach((k) => {
      const v = simples.find(([c]) => c === k)[1];
      if (v.length > 70) {
        asegurar(10);
        doc.setFont("helvetica", "bold");
        doc.setFontSize(8.8);
        doc.text(`${etiqueta(k)}:`, MARGEN + 2, L.y);
        L.y += 4.6;
        parrafo(v, { size: 9 });
      } else {
        fila(etiqueta(k), v);
      }
    });
  }

  L.firma(orden, firmaDataUrl);
  return doc;
}
