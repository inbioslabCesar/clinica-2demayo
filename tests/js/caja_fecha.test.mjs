// node tests/js/caja_fecha.test.mjs
import assert from "node:assert/strict";
import { getFechaLimaISO, resolverFechaConsulta, mensajeCajaYaAbierta } from "../../src/utils/cajaFecha.js";

let n = 0;
const t = (nombre, fn) => { fn(); n++; console.log("  ok  " + nombre); };

t("la fecha de hoy se calcula en hora de Lima, no la del navegador ni UTC", () => {
  // 22:00 en Lima del 9/12 = 03:00 UTC del 10/12: sigue siendo 9/12 en Lima
  assert.equal(getFechaLimaISO(0, new Date("2026-12-10T03:00:00Z")), "2026-12-09");
  // 00:30 en Lima del 10/12 = 05:30 UTC
  assert.equal(getFechaLimaISO(0, new Date("2026-12-10T05:30:00Z")), "2026-12-10");
  assert.equal(getFechaLimaISO(0, new Date("2026-12-10T04:59:59Z")), "2026-12-09", "justo antes de medianoche en Lima");
  assert.equal(getFechaLimaISO(0, new Date("2026-12-10T05:00:00Z")), "2026-12-10", "justo después de medianoche en Lima");
});

t("desfase en días, cruzando mes y año", () => {
  const ahora = new Date("2027-01-01T15:00:00Z");
  assert.equal(getFechaLimaISO(-1, ahora), "2026-12-31");
  assert.equal(getFechaLimaISO(-30, ahora), "2026-12-02");
  assert.equal(getFechaLimaISO(1, new Date("2026-02-28T15:00:00Z")), "2026-03-01");
  assert.equal(getFechaLimaISO(undefined, ahora), "2027-01-01");
});

t("la pestaña abierta de ayer avanza sola a hoy; una fecha histórica elegida se respeta", () => {
  assert.equal(resolverFechaConsulta({ fechaConsulta: "2026-12-08", sigueHoy: true, hoy: "2026-12-09" }), "2026-12-09");
  assert.equal(resolverFechaConsulta({ fechaConsulta: "2026-12-09", sigueHoy: true, hoy: "2026-12-09" }), "2026-12-09");
  assert.equal(resolverFechaConsulta({ fechaConsulta: "2026-11-20", sigueHoy: false, hoy: "2026-12-09" }), "2026-11-20", "histórico elegido a propósito");
  assert.equal(resolverFechaConsulta({ fechaConsulta: "2026-12-08", sigueHoy: true, hoy: "" }), "2026-12-08", "sin 'hoy' no cambia");
});

t("mensaje cuando la caja ya estaba abierta", () => {
  const m = mensajeCajaYaAbierta({ hora_apertura: "07:46", turno: "mañana", monto_apertura: 120.5 });
  assert.equal(m.titulo, "Tu caja ya estaba abierta");
  assert.equal(m.texto, "Tu caja de hoy ya estaba abierta (abierta a las 07:46, turno mañana, apertura S/ 120.50). Se actualizó la pantalla; no hace falta abrir otra.");
  assert.equal(mensajeCajaYaAbierta({}).texto, "Tu caja de hoy ya estaba abierta. Se actualizó la pantalla; no hace falta abrir otra.");
  assert.ok(mensajeCajaYaAbierta({ monto_apertura: 0 }).texto.includes("S/ 0.00"));
});

console.log(`\n${n} pruebas pasaron`);
