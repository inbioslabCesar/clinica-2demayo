import test from "node:test";
import assert from "node:assert/strict";
import { AUD_FRECUENCIAS, AUD_SERIES, audDefaults, audProblema, audPuntos } from "../../src/utils/audiometriaOcupacional.js";

function conUmbrales() {
  const d = audDefaults();
  ["od", "oi"].forEach((o) => ["500", "1000", "2000", "4000"].forEach((f) => { d[o][f] = "15"; }));
  return d;
}

test("hay 8 series (4 por oído) y 9 frecuencias, y los defaults son los de un examen normal", () => {
  const d = audDefaults();
  assert.equal(AUD_SERIES.length, 8);
  assert.equal(AUD_FRECUENCIAS.length, 9);
  assert.equal(d.otoscopia_od, "NORMAL");
  assert.equal(d.da_oi, "AUDICION NORMAL");
  assert.equal(d.do_od, "NORMOACUSIA");
});

test("exige umbrales de vía aérea en 500, 1000, 2000 y 4000 Hz y valida el rango", () => {
  const d = audDefaults();
  assert.match(audProblema(d), /OD 500/);
  const ok = conUmbrales();
  assert.equal(audProblema(ok), "");
  ok.od_vo["1000"] = "200";
  assert.match(audProblema(ok), /fuera de rango/);
});

test("exige los diagnósticos, salvo en un resultado del formato anterior", () => {
  const d = conUmbrales();
  d.da_oi = "";
  assert.match(audProblema(d), /OI es obligatorio/);
  const legacy = { od: { 500: 10, 1000: 10, 2000: 10, 4000: 10 }, oi: { 500: 10, 1000: 10, 2000: 10, 4000: 10 }, impresion: "Normal" };
  assert.equal(audProblema(legacy), "");
});

test("solo grafica los valores numéricos", () => {
  const d = conUmbrales();
  assert.deepEqual(audPuntos(d, "od").map((p) => p.indice), [2, 3, 4, 6]);
  assert.deepEqual(audPuntos(d, "od_vo"), []);
});
