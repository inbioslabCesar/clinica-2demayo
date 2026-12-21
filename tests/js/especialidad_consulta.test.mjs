// node tests/js/especialidad_consulta.test.mjs
import assert from "node:assert/strict";
import { debeMostrarSelector, avisoEspecialidad, esCambio } from "../../src/utils/especialidadConsulta.js";

let n = 0;
const t = (nombre, fn) => { fn(); n++; console.log("  ok  " + nombre); };

t("el selector solo aparece si el médico tiene más de una especialidad y no es modo lectura", () => {
  const dos = { opciones: [{ especialidad: "Medicina General" }, { especialidad: "Ginecología" }] };
  assert.equal(debeMostrarSelector(dos, false), true);
  assert.equal(debeMostrarSelector(dos, true), false, "modo lectura");
  assert.equal(debeMostrarSelector({ opciones: [{ especialidad: "A" }] }, false), false, "una sola especialidad");
  assert.equal(debeMostrarSelector(null, false), false);
  assert.equal(debeMostrarSelector({}, false), false);
});

t("aviso según la HC esté guardada o no", () => {
  assert.match(avisoEspecialidad({ hc_guardada: true }), /ya se guardó/);
  assert.match(avisoEspecialidad({ hc_guardada: false }), /recarga la HC/);
  assert.match(avisoEspecialidad(null), /recarga la HC/);
});

t("solo se considera cambio si realmente es otra especialidad", () => {
  assert.equal(esCambio("Ginecología", "Medicina General"), true);
  assert.equal(esCambio("Ginecología", "GINECOLOGIA"), false, "mismas tildes y mayúsculas aparte");
  assert.equal(esCambio("Ginecología", ""), false);
  assert.equal(esCambio("", "Pediatría"), true);
});

console.log(`\n${n} pruebas pasaron`);
