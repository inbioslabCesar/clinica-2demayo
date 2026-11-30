import test from "node:test";
import assert from "node:assert/strict";
import {
  etiquetaVencimiento,
  formatearFecha,
  nivelVencimiento,
  resumenAlertas,
  unidadesATexto,
  unidadesDesde,
} from "../../src/utils/lotesMedicamento.js";

test("el nivel de un lote sale de sus días para vencer", () => {
  assert.equal(nivelVencimiento(-1), "vencido");
  assert.equal(nivelVencimiento(0), "rojo");
  assert.equal(nivelVencimiento(30), "rojo");
  assert.equal(nivelVencimiento(31), "naranja");
  assert.equal(nivelVencimiento(90), "naranja");
  assert.equal(nivelVencimiento(91), "ok");
  assert.equal(nivelVencimiento(null), "sin_fecha");
});

test("las etiquetas de vencimiento son legibles", () => {
  assert.equal(etiquetaVencimiento(-3), "Vencido hace 3 d");
  assert.equal(etiquetaVencimiento(0), "Vence hoy");
  assert.equal(etiquetaVencimiento(1), "Vence mañana");
  assert.equal(etiquetaVencimiento(45), "Vence en 45 d");
  assert.equal(etiquetaVencimiento(undefined), "Sin fecha");
});

test("convierte unidades a cajas y viceversa", () => {
  assert.equal(unidadesATexto(75, 30), "2 cajas + 15 und");
  assert.equal(unidadesATexto(60, 30), "2 cajas (60 und)");
  assert.equal(unidadesATexto(12, 30), "12 und");
  assert.equal(unidadesATexto(5, 1), "5 und");
  assert.equal(unidadesDesde(2, 15, 30), 75);
  assert.equal(unidadesDesde("", "", 30), 0);
});

test("formatea fechas y descarta las inválidas", () => {
  assert.equal(formatearFecha("2026-12-30"), "30/12/2026");
  assert.equal(formatearFecha("0000-00-00"), "—");
  assert.equal(formatearFecha(null), "—");
});

test("el resumen de alertas no repite los lotes que vencen en 30 días dentro de los de 90", () => {
  assert.equal(
    resumenAlertas({ vencidos: { lotes: 2 }, por_vencer_30: 1, por_vencer_90: 4 }),
    "2 lotes vencidos · 1 por vencer en 30 días · 3 por vencer en 90 días"
  );
  assert.equal(resumenAlertas({ vencidos: { lotes: 1 }, por_vencer_30: 0, por_vencer_90: 0 }), "1 lote vencido");
  assert.equal(resumenAlertas({}), "");
});
