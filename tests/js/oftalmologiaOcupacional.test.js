import test from "node:test";
import assert from "node:assert/strict";
import { OFT_ANTECEDENTES, OFT_HALLAZGOS, oftDefaults, oftHallazgosMarcados, oftProblema } from "../../src/utils/oftalmologiaOcupacional.js";

test("los valores por defecto son los de un examen normal y se pueden finalizar", () => {
  const d = oftDefaults();
  OFT_ANTECEDENTES.forEach(([k]) => assert.equal(d[k], "0"));
  OFT_HALLAZGOS.forEach(([k]) => { assert.equal(d[`h_${k}_od`], "0"); assert.equal(d[`h_${k}_oi`], "0"); });
  assert.equal(d.av_viscer_sc_od, "20/20");
  assert.equal(d.d_od, "EMETROPE");
  assert.equal(oftProblema(d), "");
});

test("exige agudeza sin corrección, diagnósticos y la especificación de «Otros»", () => {
  const d = oftDefaults();
  d.av_vislej_sc_oi = "";
  assert.match(oftProblema(d), /lejos/);
  const e = oftDefaults();
  e.d_oi = "";
  assert.match(oftProblema(e), /izquierdo/);
  const f = oftDefaults();
  f.h_otros_od = "1";
  assert.match(oftProblema(f), /Otros/);
  f.h_otros_desc = "Leucoma";
  assert.equal(oftProblema(f), "");
});

test("lista los hallazgos marcados por ojo", () => {
  const d = oftDefaults();
  d.h_ptosis_od = "1";
  d.h_otros_oi = "1";
  d.h_otros_desc = "Leucoma";
  assert.deepEqual(oftHallazgosMarcados(d), { od: ["Ptosis"], oi: ["Otros: Leucoma"] });
});

test("un resultado del formato anterior sigue siendo válido", () => {
  assert.equal(oftProblema({ agudeza_visual_od: "20/20", agudeza_visual_oi: "20/20", impresion: "Normal" }), "");
});
