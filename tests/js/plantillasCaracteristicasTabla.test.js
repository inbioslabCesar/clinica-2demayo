import test from "node:test";
import assert from "node:assert/strict";
import fs from "node:fs";
import { campoParaEstructura } from "../../src/utils/imagenologiaCampos.js";

const PLANTILLAS = ["doppler", "ecocardiografia", "genetica", "menor_11_semanas", "morfologica", "neurosonografia", "obstetrica"];

test("«Características maternas y del embarazo» es una tabla de dos parejas Característica | Resultado en las 7 plantillas Dorcas", () => {
  for (const f of PLANTILLAS) {
    const j = JSON.parse(fs.readFileSync(`plantillas/dorcas/${f}.json`, "utf8"));
    const sec = j.estructura_json.sections.find((s) => s.id === "caracteristicas");
    assert.ok(sec, `${f}: falta la sección`);
    assert.equal(sec.campos.length, 1, `${f}: un solo campo (la tabla)`);
    const t = sec.campos[0];
    assert.equal(t.type, "ficha");
    assert.equal(t.pares, 2);
    assert.equal(sec.columnas, undefined, `${f}: ya no usa columnas de frases`);
    assert.ok(t.filas.length >= 4 && t.filas.length % 2 === 0, `${f}: filas pares para que cierren las parejas`);
    const ids = t.filas.map((x) => x.id);
    assert.equal(new Set(ids).size, ids.length, `${f}: ids únicos`);
    for (const fila of t.filas) {
      assert.ok(!/[:\s]$/.test(fila.label), `${f}: la etiqueta «${fila.label}» no debe terminar en «:»`);
      assert.ok(/^[A-ZÁÉÍÓÚÑ]/.test(fila.label), `${f}: la etiqueta «${fila.label}» empieza en mayúscula`);
      assert.ok(fila.template.includes(`{{${fila.id}}}`));
      assert.equal(fila.slots.length, 1);
    }
    const pa = ids.indexOf("pad");
    assert.equal(ids[pa + 1], "pai", `${f}: los dos brazos de la presión van uno junto al otro`);
    assert.equal(pa % 2, 0, `${f}: ambos brazos caen en el mismo renglón`);
  }
});

test("el constructor conserva «dos parejas por renglón» al guardar la plantilla", () => {
  const c = campoParaEstructura({ id: "t", label: "", type: "ficha", pares: 2, filas: [{ id: "a", label: "A", template: "{{a}}", slots: [{ id: "a", label: "a", type: "text" }] }] });
  assert.equal(c.pares, 2);
  const conExtra = campoParaEstructura({ id: "t", label: "", type: "ficha", pares: 2, cols_extra: ["Anormal"], filas: [] });
  assert.equal(conExtra.pares, undefined, "con columnas adicionales no aplica");
});
