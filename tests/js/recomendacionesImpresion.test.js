import test from "node:test";
import assert from "node:assert/strict";
import { normalizarGlifosWord, parsearRecomendaciones } from "../../src/utils/recomendacionesImpresion.js";
import { anexarTalCual, textoProtocoloTalCual } from "../../src/utils/aplicarProtocoloRecomendaciones.js";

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
    { tipo: "item", nivel: 0, marcador: "•", hueco: 1, texto: "Beber 2 litros de agua" },
    { tipo: "item", nivel: 0, marcador: "1.", hueco: 1, texto: "Evitar frituras" },
    { tipo: "item", nivel: 1, marcador: "–", hueco: 1, texto: "Sin gaseosas" },
    { tipo: "item", nivel: 0, marcador: "•", hueco: 1, texto: "Reposo relativo" },
  ]);
});

test("no confunde con marcador: decimales, abreviaturas ni guiones pegados a la palabra", () => {
  const r = parsearRecomendaciones("1.5 litros al día\nDr. Pérez indicó reposo\n-sin espacio\nAgua 1) tibia");
  assert.deepEqual(r.map((x) => x.tipo), ["texto", "texto", "texto", "texto"]);
});

test("conserva las líneas en blanco intermedias y recorta las de los extremos; limita la sangría", () => {
  const r = parsearRecomendaciones("\n\nPrimero\n\nSegundo\n  \n");
  assert.deepEqual(r.map((x) => x.tipo), ["texto", "vacia", "texto"]);
  assert.equal(parsearRecomendaciones("\t".repeat(9) + "muy adentro")[0].nivel, 6);
  assert.deepEqual(parsearRecomendaciones(""), []);
  assert.deepEqual(parsearRecomendaciones(null), []);
});

test("normalizarGlifosWord solo cambia saltos de línea y viñetas de la zona privada", () => {
  assert.equal(normalizarGlifosWord("a\r\nb\rc \uF0B7 d"), "a\nb\nc • d");
  assert.equal(normalizarGlifosWord("Texto normal con acentos: ñ á ü"), "Texto normal con acentos: ñ á ü");
});

test("numeración romana de Word (I) II) III.) se reconoce como marcador; abreviaturas y unidades no", () => {
  const r = parsearRecomendaciones("I)\tLorem ipsum\nII)\tDolor sit\nIII. Amet\nml. de agua\nDr. Pérez");
  assert.deepEqual(r.map((x) => x.tipo), ["item", "item", "item", "texto", "texto"]);
  assert.deepEqual(r.slice(0, 3).map((x) => x.marcador), ["I)", "II)", "III."]);
});

test("aplicar protocolo tal cual: conserva marcadores, sangría y líneas en blanco", () => {
  const protocolo = "I. ESTILOS DE VIDA:\r\n  1. JABÓN ÍNTIMO:\r\n    a. GLICEVAGI. Higiene externa.\r\n\r\nII. DIETA DASH:\r\n  - Agua 1 - 2 litros\r\n\r\n";
  assert.equal(
    textoProtocoloTalCual(protocolo),
    "I. ESTILOS DE VIDA:\n  1. JABÓN ÍNTIMO:\n    a. GLICEVAGI. Higiene externa.\n\nII. DIETA DASH:\n  - Agua 1 - 2 litros",
  );
  assert.equal(textoProtocoloTalCual("\n\n  Primera línea con sangría\nfin"), "  Primera línea con sangría\nfin");
  assert.equal(textoProtocoloTalCual(null), "");
});

test("anexar tal cual: separa con una línea en blanco y no duplica separadores", () => {
  assert.equal(anexarTalCual("", "I. Uno\n  a. dos"), "I. Uno\n  a. dos");
  assert.equal(anexarTalCual("Texto previo\n\n\n", "II. Tres"), "Texto previo\n\nII. Tres");
  assert.equal(anexarTalCual("Solo esto", ""), "Solo esto");
});
