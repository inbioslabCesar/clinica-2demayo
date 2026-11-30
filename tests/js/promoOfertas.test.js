import test from "node:test";
import assert from "node:assert/strict";
import {
  contarConContador,
  descomponer,
  etiquetaTarjeta,
  fechaLocalISO,
  formatearRestante,
  formatearRestanteCorto,
  intervaloActualizacionMs,
  ofertaMasProxima,
  offsetServidor,
  restanteSegundos,
} from "../../public-site/src/utils/promoOfertas.js";

const AHORA = Date.parse("2026-11-30T02:00:00-05:00");
const oferta = (id, fin) => ({ id, fin_en: fin });

test("el contador usa la hora del servidor aunque el reloj del dispositivo esté mal", () => {
  const relojLocal = Date.parse("2026-11-30T09:00:00-05:00"); // dispositivo 7 h adelantado
  const offset = offsetServidor("2026-11-30T02:00:00-05:00", relojLocal);
  assert.equal(relojLocal + offset, AHORA);
  assert.equal(offsetServidor(null, 123), 0);
});

test("elige la oferta que termina primero entre las que aún no terminaron", () => {
  const ofertas = [
    oferta(1, "2026-12-10T23:59:59-05:00"),
    oferta(2, "2026-11-30T23:59:59-05:00"),
    oferta(3, "2026-11-29T23:59:59-05:00"), // ya terminó
    { id: 4, fin_en: null }, // permanente
  ];
  const r = ofertaMasProxima(ofertas, AHORA);
  assert.equal(r.oferta.id, 2);
  assert.equal(r.restanteSeg, 21 * 3600 + 59 * 60 + 59);
  assert.equal(contarConContador(ofertas, AHORA), 2);
  assert.equal(ofertaMasProxima([{ id: 4, fin_en: null }], AHORA), null);
  assert.equal(ofertaMasProxima([], AHORA), null);
});

test("el tiempo restante nunca es negativo", () => {
  assert.equal(restanteSegundos(AHORA - 5000, AHORA), 0);
  assert.equal(restanteSegundos(NaN, AHORA), null);
});

test("formatea con días o, en el último día, con segundos", () => {
  assert.deepEqual(descomponer(3 * 86400 + 5 * 3600 + 12 * 60 + 9), { dias: 3, horas: 5, minutos: 12, segundos: 9 });
  assert.equal(formatearRestante(3 * 86400 + 5 * 3600 + 12 * 60), "3 d 05 h 12 min");
  assert.equal(formatearRestante(5 * 3600 + 12 * 60 + 33), "05 h 12 min 33 s");
  assert.equal(formatearRestante(59), "00 h 00 min 59 s");
});

test("el texto corto para lectores de pantalla no incluye segundos", () => {
  assert.equal(formatearRestanteCorto(2 * 86400 + 3 * 3600), "2 días y 3 h");
  assert.equal(formatearRestanteCorto(86400 + 3600), "1 día y 1 h");
  assert.equal(formatearRestanteCorto(5 * 3600 + 12 * 60 + 33), "5 h 12 min");
  assert.equal(formatearRestanteCorto(20), "1 min");
});

test("la etiqueta de la tarjeta distingue el último día", () => {
  assert.equal(etiquetaTarjeta(2 * 86400 + 5 * 3600), "Termina en 2 días 05 h");
  assert.equal(etiquetaTarjeta(86400 + 60), "Termina en 1 día 00 h");
  assert.equal(etiquetaTarjeta(3600 + 5), "Termina hoy · 01 h 00 min 05 s");
  assert.equal(etiquetaTarjeta(null), "");
});

test("el reloj se actualiza por segundo solo en el último día", () => {
  assert.equal(intervaloActualizacionMs(3600), 1000);
  assert.equal(intervaloActualizacionMs(2 * 86400), 30000);
});

test("la clave del día de cierre usa la fecha local", () => {
  assert.equal(fechaLocalISO(new Date(2026, 10, 30, 23, 59)), "2026-11-30");
  assert.equal(fechaLocalISO(new Date(2026, 0, 5)), "2026-01-05");
});
