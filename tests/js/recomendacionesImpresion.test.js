import test from "node:test";
import assert from "node:assert/strict";
import { normalizarGlifosWord, parsearRecomendaciones } from "../../src/utils/recomendacionesImpresion.js";

test("respeta lo guardado: no inventa marcadores y conserva el texto de cada línea", () => {
  const r = parsearRecomendaciones("Tomar mucha agua\nEvitar el sol");
  assert.deepEqual(r, [
    { tipo: "texto", nivel: 0, texto: "Tomar mucha agua" },
    { tipo: "texto", nivel: 0, texto: "Evitar el sol" },
  ]);
});

test("reconoce los marcadores del selector de protocolos: *, numeración y letras", () => {
  const r = parsearRecomendaciones("* Reposo\n2. Dieta blanda\nc) Control en 7 días");
  assert.deepEqual(r.map((x) => [x.tipo, x.marcador, x.texto]), [
    ["item", "*", "Reposo"],
    ["item", "2.", "Dieta blanda"],
    ["item", "c)", "Control en 7 días"],
  ]);
});

test("texto pegado desde Word: viñetas con tabulación, numeración, sangría y glifos Symbol", () => {
  const word = "•\tBeber 2 litros de agua\r\n1.\tEvitar frituras\r\n\t–\tSin gaseosas\r\n\uF0B7 Reposo relativo\r\n";
  const r = parsearRecomendaciones(word);
  assert.deepEqual(r, [
    { tipo: "item", nivel: 0, marcador: "•", texto: "Beber 2 litros de agua" },
    { tipo: "item", nivel: 0, marcador: "1.", texto: "Evitar frituras" },
    { tipo: "item", nivel: 1, marcador: "–", texto: "Sin gaseosas" },
    { tipo: "item", nivel: 0, marcador: "•", texto: "Reposo relativo" },
  ]);
});

test("no confunde con marcador: decimales, abreviaturas ni guiones pegados a la palabra", () => {
  const r = parsearRecomendaciones("1.5 litros al día\nDr. Pérez indicó reposo\n-sin espacio\nAgua 1) tibia");
  assert.deepEqual(r.map((x) => x.tipo), ["texto", "texto", "texto", "texto"]);
});

test("conserva las líneas en blanco intermedias y recorta las de los extremos; limita la sangría", () => {
  const r = parsearRecomendaciones("\n\nPrimero\n\nSegundo\n  \n");
  assert.deepEqual(r.map((x) => x.tipo), ["texto", "vacia", "texto"]);
  assert.equal(parsearRecomendaciones("\t\t\t\t\t\tmuy adentro")[0].nivel, 3);
  assert.deepEqual(parsearRecomendaciones(""), []);
  assert.deepEqual(parsearRecomendaciones(null), []);
});

test("normalizarGlifosWord solo cambia saltos de línea y viñetas de la zona privada", () => {
  assert.equal(normalizarGlifosWord("a\r\nb\rc \uF0B7 d"), "a\nb\nc • d");
  assert.equal(normalizarGlifosWord("Texto normal con acentos: ñ á ü"), "Texto normal con acentos: ñ á ü");
});
