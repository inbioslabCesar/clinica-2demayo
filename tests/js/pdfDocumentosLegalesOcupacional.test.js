import test from "node:test";
import assert from "node:assert/strict";
import { jsPDF } from "jspdf";
import {
  DOCUMENTOS_LEGALES,
  dibujarAutorizacionFirmaPdf,
  dibujarConsentimientoHcgPdf,
  dibujarConsentimientoVihPdf,
  dibujarDeclaracionConsentimientoPdf,
  dibujarExoneracionRxPdf,
  fechaEnLetras,
} from "../../src/utils/pdfDocumentosLegalesOcupacional.js";

const orden = { paciente_nombre_completo: "Juan Prueba Quispe", documento_numero: "90000001", empresa: "EMPRESA S.A.C.", fecha_orden: "2026-12-22" };

function textosDe(dibujar, clinica) {
  const doc = new jsPDF({ unit: "mm", format: "a4" });
  const textos = [];
  const t = doc.text.bind(doc);
  doc.text = (s, ...r) => { textos.push(Array.isArray(s) ? s.join(" ") : String(s)); return t(s, ...r); };
  dibujar(doc, { orden, clinica });
  return { textos: textos.join(" ").replace(/\s+/g, " "), paginas: doc.getNumberOfPages() };
}

test("la fecha en letras usa el mes en español", () => {
  assert.equal(fechaEnLetras("2026-12-22"), "22 de diciembre del 2026");
  assert.equal(fechaEnLetras("2026-09-05"), "5 de setiembre del 2026");
});

test("el consentimiento usa el nombre y la ciudad de la clínica configurada, sin nombres fijos de otra clínica", () => {
  const { textos, paginas } = textosDe(dibujarDeclaracionConsentimientoPdf, { nombre: "Clínica Santa Rosa", ciudad: "Iquitos" });
  assert.equal(paginas, 1);
  assert.match(textos, /Clínica Santa Rosa/);
  assert.match(textos, /Iquitos, 22 de diciembre del 2026/);
  assert.match(textos, /Juan Prueba Quispe/);
  assert.match(textos, /26842/);
  assert.doesNotMatch(textos, /Fern[aá]ndez|Pucallpa/);
});

test("la autorización de firma y huella menciona la empresa y la fecha de la evaluación", () => {
  const { textos } = textosDe(dibujarAutorizacionFirmaPdf, {});
  assert.match(textos, /EMPRESA S\.A\.C\./);
  assert.match(textos, /22 de diciembre del 2026/);
  assert.match(textos, /firma y huella/i);
});

test("la exoneración de RX deja las casillas para marcar a mano y lista los riesgos", () => {
  const { textos } = textosDe(dibujarExoneracionRxPdf, { ciudad: "Lima" });
  assert.match(textos, /PRESUMO/);
  assert.match(textos, /malformación/);
  assert.match(textos, /cáncer infantil/);
  assert.match(textos, /Lima, 22 de diciembre/);
});

test("hay cinco documentos; los consentimientos de VIH y hCG son opcionales", () => {
  assert.deepEqual(DOCUMENTOS_LEGALES.map((d) => d.clave), ["consentimiento", "firma", "exoneracion_rx", "consentimiento_vih", "consentimiento_hcg"]);
  assert.deepEqual(DOCUMENTOS_LEGALES.filter((d) => d.opcional).map((d) => d.clave), ["consentimiento_vih", "consentimiento_hcg"]);
});

test("los consentimientos de VIH y hCG usan el nombre de la clínica y no nombran a otra", () => {
  const vih = textosDe(dibujarConsentimientoVihPdf, { nombre: "Clínica Santa Rosa", ciudad: "Iquitos" });
  assert.match(vih.textos, /VIH/);
  assert.match(vih.textos, /Clínica Santa Rosa/);
  assert.match(vih.textos, /confidencialidad/);
  assert.doesNotMatch(vih.textos, /Fern[aá]ndez|Pucallpa/);
  const hcg = textosDe(dibujarConsentimientoHcgPdf, { nombre: "Clínica Santa Rosa", ciudad: "Iquitos" });
  assert.match(hcg.textos, /hCG BETA/);
  assert.match(hcg.textos, /Clínica Santa Rosa/);
  assert.doesNotMatch(hcg.textos, /Fern[aá]ndez|Pucallpa/);
});

test("con un nombre muy largo el DNI queda debajo del nombre y no encima", () => {
  const doc = new jsPDF({ unit: "mm", format: "a4" });
  const llamadas = [];
  const t = doc.text.bind(doc);
  doc.text = (s, x, y, ...r) => { llamadas.push({ s: Array.isArray(s) ? s.join(" ") : String(s), y }); return t(s, x, y, ...r); };
  dibujarDeclaracionConsentimientoPdf(doc, {
    orden: { paciente_nombre_completo: "JEAN PIERRE ANTONY PORTUGUEZ BENANCIO DE LA CRUZ MONTENEGRO", documento_numero: "72447707", fecha_orden: "2026-12-12" },
    clinica: { nombre: "Clínica X" },
  });
  const nombres = llamadas.filter((l) => /^(NOMBRE:|BENANCIO|MONTENEGRO|CRUZ|DE LA)/.test(l.s) || l.s.includes("PORTUGUEZ"));
  const dni = llamadas.find((l) => l.s.startsWith("DNI:"));
  assert.ok(nombres.length >= 2, "el nombre largo debe partirse en varias lineas");
  const ultimaLineaNombre = Math.max(...nombres.map((l) => l.y));
  assert.ok(dni.y > ultimaLineaNombre + 3, `DNI y=${dni.y} debe quedar debajo de la ultima linea del nombre y=${ultimaLineaNombre}`);
});
