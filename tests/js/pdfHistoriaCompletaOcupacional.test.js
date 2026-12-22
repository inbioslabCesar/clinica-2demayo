import test from "node:test";
import assert from "node:assert/strict";
import { jsPDF } from "jspdf";
import { construirHistoriaCompleta, ordenarResultados } from "../../src/utils/pdfHistoriaCompletaOcupacional.js";
import { alturaDefaults } from "../../src/utils/alturaOcupacional.js";
import { audDefaults } from "../../src/utils/audiometriaOcupacional.js";
import { dermatoDefaults } from "../../src/utils/dermatologicoOcupacional.js";
import { ekgDefaults } from "../../src/utils/ekgOcupacional.js";
import { evalMedDefaults } from "../../src/utils/evaluacionMedicaOcupacional.js";
import { oftDefaults } from "../../src/utils/oftalmologiaOcupacional.js";

const orden = { paciente_nombre_completo: "Juan Prueba", codigo: "OO1", documento_numero: "1", fecha_orden: "2026-12-22", empresa: "EMPRESA", medico_nombre_snapshot: "Dr. X", triaje: { talla_cm: 170 } };

test("los resultados se ordenan como el expediente del sistema original y lo desconocido va al final", () => {
  const r = ordenarResultados([
    { detalle_id: 5, template_code: "general_basico" },
    { detalle_id: 4, template_code: "ekg_basico" },
    { detalle_id: 3, template_code: "evaluacion_medica_ocupacional" },
    { detalle_id: 2, template_code: "audiometria_basica" },
    { detalle_id: 1, template_code: "lab_basico" },
  ]);
  assert.deepEqual(r.map((x) => x.template_code), ["evaluacion_medica_ocupacional", "audiometria_basica", "ekg_basico", "lab_basico", "general_basico"]);
});

test("la historia completa reúne consentimiento, certificado y todos los formatos finalizados, uno por hoja como mínimo", async () => {
  const doc = new jsPDF({ unit: "mm", format: "a4" });
  let certificados = 0;
  const resultados = [
    { detalle_id: 1, examen_descripcion: "Evaluacion medica", template_code: "evaluacion_medica_ocupacional", datos: { ...evalMedDefaults(), anamnesis: "Bien", conclusion: "SANO" } },
    { detalle_id: 2, examen_descripcion: "Triaje", template_code: "triaje_clinico", datos: { peso_kg: "70", talla_cm: "170" } },
    { detalle_id: 3, examen_descripcion: "Audiometria", template_code: "audiometria_basica", datos: audDefaults() },
    { detalle_id: 4, examen_descripcion: "Oftalmologia", template_code: "oftalmologia_basica", datos: oftDefaults() },
    { detalle_id: 5, examen_descripcion: "Psicologia", template_code: "psicologia_basica", datos: { nivel_intelectual: "NORMAL" } },
    { detalle_id: 6, examen_descripcion: "EKG", template_code: "ekg_basico", datos: { ...ekgDefaults(), ritmo: "SINUSAL", conclusion: "Normal" } },
    { detalle_id: 7, examen_descripcion: "Hemograma", template_code: "lab_basico", datos: { parametros: [{ nombre: "Hemoglobina", valor: "15", unidad: "g/dL" }], conclusion: "Normal" } },
    { detalle_id: 8, examen_descripcion: "RX de torax", template_code: "general_basico", datos: { hallazgos: "Sin alteraciones", conclusion: "Normal" } },
    { detalle_id: 9, examen_descripcion: "Altura", template_code: "altura_fisica", datos: alturaDefaults() },
    { detalle_id: 10, examen_descripcion: "Dermatologico", template_code: "dermatologico_tamizaje", datos: dermatoDefaults() },
  ];
  const incluidas = await construirHistoriaCompleta(doc, {
    orden, resultados, clinica: { nombre: "Clínica X", ciudad: "Lima" },
    dibujarCertificado: async (d) => { certificados += 1; d.text("CERTIFICADO", 10, 10); },
  });
  assert.equal(certificados, 1);
  assert.equal(incluidas.length, 12);
  assert.equal(incluidas[0], "Declaración jurada y consentimiento");
  assert.equal(incluidas[1], "Certificado");
  assert.equal(incluidas[2], "Evaluacion medica");
  assert.ok(doc.getNumberOfPages() >= 12, `paginas ${doc.getNumberOfPages()}`);
});

test("sin certificado ni consentimiento solo salen los formatos", async () => {
  const doc = new jsPDF({ unit: "mm", format: "a4" });
  const incluidas = await construirHistoriaCompleta(doc, { orden, resultados: [{ detalle_id: 1, examen_descripcion: "RX", template_code: "general_basico", datos: { conclusion: "Normal" } }], incluirConsentimiento: false });
  assert.deepEqual(incluidas, ["RX"]);
  assert.equal(doc.getNumberOfPages(), 1);
});

test("un nombre muy largo se reduce para no invadir el campo de la edad en los datos generales", async () => {
  const doc = new jsPDF({ unit: "mm", format: "a4" });
  const tamanos = [];
  const fs = doc.setFontSize.bind(doc);
  const t = doc.text.bind(doc);
  let tam = 0;
  doc.setFontSize = (n) => { tam = n; return fs(n); };
  doc.text = (s, ...r) => { if (String(s).startsWith("JEAN")) tamanos.push(tam); return t(s, ...r); };
  await construirHistoriaCompleta(doc, {
    orden: { paciente_nombre_completo: "JEAN PIERRE ANTONY PORTUGUEZ BENANCIO DE LA CRUZ MONTENEGRO LLANOS", codigo: "OO1", documento_numero: "1" },
    resultados: [{ detalle_id: 1, examen_descripcion: "RX", template_code: "general_basico", datos: { conclusion: "Normal" } }],
    incluirConsentimiento: false,
  });
  assert.ok(tamanos.length > 0 && tamanos[0] < 8.6, `el nombre largo debe usar letra menor a 8.6 (uso ${tamanos[0]})`);
});
