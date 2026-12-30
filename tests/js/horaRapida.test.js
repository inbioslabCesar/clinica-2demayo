import test from "node:test";
import assert from "node:assert/strict";
import { atajosDeHora, sumarMinutosHm } from "../../src/utils/horaRapida.js";

test("suma minutos sin pasar de las 23:59 ni bajar de 00:00", () => {
  assert.equal(sumarMinutosHm("14:46", 15), "15:01");
  assert.equal(sumarMinutosHm("09:50", 30), "10:20");
  assert.equal(sumarMinutosHm("23:50", 30), "23:59");
  assert.equal(sumarMinutosHm("", 15), "");
});

test("los atajos solo existen para hoy y con una hora actual válida", () => {
  assert.deepEqual(atajosDeHora(false, "14:46"), []);
  assert.deepEqual(atajosDeHora(true, "no"), []);
  assert.deepEqual(atajosDeHora(true, "14:46").map((a) => [a.etiqueta, a.hora]), [["Ahora", "14:46"], ["+15 min", "15:01"], ["+30 min", "15:16"], ["+1 h", "15:46"]]);
});

import { primeraHoraLibreDesde } from "../../src/utils/horaRapida.js";

test("primera hora libre: salta las ocupadas, incluso varias seguidas", () => {
  assert.equal(primeraHoraLibreDesde("17:08", ["17:05", "17:06", "17:07", "17:08"]), "17:09");
  assert.equal(primeraHoraLibreDesde("17:08", ["17:08", "17:09", "17:10"]), "17:11");
  assert.equal(primeraHoraLibreDesde("17:08", []), "17:08");
  assert.equal(primeraHoraLibreDesde("17:08:30", ["17:08"]), "17:09", "ignora segundos");
});

test('"Ahora" y los atajos nunca caen en una hora ocupada', () => {
  const a = atajosDeHora(true, "17:08", ["17:08", "17:23"]);
  assert.deepEqual(a.map((x) => x.hora), ["17:09", "17:24", "17:38", "18:08"]);
});
