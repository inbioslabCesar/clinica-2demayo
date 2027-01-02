import test from "node:test";
import assert from "node:assert/strict";
import { aplicarPreset, diaDeLaSemana, horarioDelDia, horarioPorDefecto, normalizarHorario } from "../../src/utils/horarioAtencion.js";

test("por defecto: lunes a viernes 07:00-20:00 abierto; sábado y domingo cerrados", () => {
  const h = horarioPorDefecto();
  assert.deepEqual(h.lunes, { abierto: true, inicio: "07:00", fin: "20:00" });
  assert.equal(h.sabado.abierto, false);
  assert.equal(h.domingo.abierto, false);
});

test("normaliza sin errores: rangos invertidos u horas inválidas vuelven al valor por defecto", () => {
  const n = normalizarHorario({
    domingo: { abierto: true, inicio: "8:00", fin: "14:00" },
    martes: { abierto: true, inicio: "21:00", fin: "07:00" },
    jueves: { abierto: true, inicio: "xx", fin: "19:30" },
  });
  assert.deepEqual(n.domingo, { abierto: true, inicio: "08:00", fin: "14:00" });
  assert.deepEqual(n.martes, { abierto: true, inicio: "07:00", fin: "20:00" });
  assert.deepEqual(n.jueves, { abierto: true, inicio: "07:00", fin: "20:00" });
  assert.deepEqual(normalizarHorario("basura"), horarioPorDefecto());
});

test("día de la semana de una fecha, incluido el cambio de año", () => {
  assert.equal(diaDeLaSemana("2026-12-31"), "jueves");
  assert.equal(diaDeLaSemana("2027-01-01"), "viernes");
  assert.equal(diaDeLaSemana("2027-01-02"), "sabado");
  assert.equal(diaDeLaSemana("2027-01-03"), "domingo");
  assert.equal(diaDeLaSemana("2027-01-04"), "lunes");
});

test("horario de una fecha y atajos para clínicas de domingo a viernes", () => {
  const h = aplicarPreset(horarioPorDefecto(), "domingo_viernes", "07:00", "20:00");
  assert.equal(horarioDelDia(h, "2027-01-03").abierto, true); // domingo
  assert.equal(horarioDelDia(h, "2027-01-02").abierto, false); // sábado descansa
  assert.equal(horarioDelDia(h, "2027-01-01").inicio, "07:00");
});
