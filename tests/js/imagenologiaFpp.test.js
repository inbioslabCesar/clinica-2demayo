import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import { NO_RECUERDA, aplicarCalculos, calcularFechaProbableParto, campoParaEstructura } from "../../src/utils/imagenologiaCampos.js";

test("la fecha probable de parto es la FUR más 280 días (40 semanas)", () => {
  assert.equal(calcularFechaProbableParto("2026-05-25"), "2027-03-01");
  assert.equal(calcularFechaProbableParto("2026-01-01"), "2026-10-08");
  assert.equal(calcularFechaProbableParto("2027-05-30"), "2028-03-05", "año bisiesto: febrero de 2028 tiene 29 días");
  assert.equal(calcularFechaProbableParto(""), "");
  assert.equal(calcularFechaProbableParto(NO_RECUERDA), "", "con «No recuerda» no se calcula");
});

const secciones = [{
  id: "p",
  campos: [
    { id: "fur", type: "date", permite_no_recuerda: true },
    { id: "fpp", type: "date", computed: { tipo: "fecha_probable_parto", fur: "p.fur" } },
  ],
}];

test("al poner la FUR la fecha probable de parto se llena sola y sigue a la FUR si se corrige", () => {
  const a = aplicarCalculos(secciones, { p: { fur: "2026-05-25" } }, {});
  assert.equal(a.contenido.p.fpp, "2027-03-01");
  const b = aplicarCalculos(secciones, { p: { fur: "2026-06-01", fpp: a.contenido.p.fpp } }, a.auto);
  assert.equal(b.contenido.p.fpp, "2027-03-08");
});

test("lo que el médico escribió en la fecha probable de parto no se pisa", () => {
  const a = aplicarCalculos(secciones, { p: { fur: "2026-05-25", fpp: "2027-02-20" } }, {});
  assert.equal(a.contenido.p.fpp, "2027-02-20");
  const b = aplicarCalculos(secciones, { p: { fur: "2026-07-01", fpp: "2027-02-20" } }, a.auto);
  assert.equal(b.contenido.p.fpp, "2027-02-20");
});

test("con «No recuerda» la fecha calculada se limpia para escribirla según la biometría", () => {
  const a = aplicarCalculos(secciones, { p: { fur: "2026-05-25" } }, {});
  const b = aplicarCalculos(secciones, { p: { fur: NO_RECUERDA, fpp: a.contenido.p.fpp } }, a.auto);
  assert.equal(b.contenido.p.fpp, "");
});

test("el cálculo se conserva al guardar la plantilla y todas las plantillas Dorcas con FPP lo traen", () => {
  assert.deepEqual(campoParaEstructura({ id: "fpp", label: "FPP", type: "date", computed: { tipo: "fecha_probable_parto", fur: "p.fur" } }).computed, { tipo: "fecha_probable_parto", fur: "p.fur" });
  let con = 0;
  for (const f of fs.readdirSync("plantillas/dorcas").filter((x) => x.endsWith(".json"))) {
    const j = JSON.parse(fs.readFileSync(`plantillas/dorcas/${f}`, "utf8"));
    const campos = j.estructura_json.sections.flatMap((s) => (s.campos || []).map((c) => ({ ...c, sec: s.id })));
    const fpp = campos.find((c) => c.id === "fpp");
    if (!fpp) continue;
    con += 1;
    assert.equal(fpp.computed?.tipo, "fecha_probable_parto", `${f}: la FPP debe calcularse sola`);
    const [sid, cid] = fpp.computed.fur.split(".");
    assert.ok(campos.some((c) => c.sec === sid && c.id === cid && c.type === "date"), `${f}: la FUR referida debe ser un campo Fecha`);
  }
  assert.equal(con, 7);
});
