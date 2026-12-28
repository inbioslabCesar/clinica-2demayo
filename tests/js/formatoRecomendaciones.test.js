import test from "node:test";
import assert from "node:assert/strict";
import { parsearInline, quitarMarcas, separarTamano, alternarMarca, aplicarTamanoALineas } from "../../src/utils/formatoRecomendaciones.js";

test("parsea negrita, cursiva y subrayado, también combinados", () => {
  const t = parsearInline("Tomar **dos veces** al día, __con agua__ y ++sin falta++. **__ambos__**");
  assert.deepEqual(t.map((x) => [x.texto, x.negrita, x.cursiva, x.subrayado]), [
    ["Tomar ", false, false, false], ["dos veces", true, false, false], [" al día, ", false, false, false],
    ["con agua", false, true, false], [" y ", false, false, false], ["sin falta", false, false, true], [". ", false, false, false], ["ambos", true, true, false],
  ]);
});

test("una marca sin cierre se deja como texto y el texto sin marcas no cambia", () => {
  assert.equal(parsearInline("5 ** 3 no es formato").map((x) => x.texto).join(""), "5 ** 3 no es formato");
  assert.equal(quitarMarcas("Hábitos básicos\n\t1.\tCuida tu peso"), "Hábitos básicos\n\t1.\tCuida tu peso");
});

test("quitarMarcas limpia negrita y tamaños sin tocar la sangría", () => {
  assert.equal(quitarMarcas("# **Título**\n\t* Dieta __ligera__\n## Subtítulo"), "Título\n\t* Dieta ligera\nSubtítulo");
});

test("separarTamano reconoce título y subtítulo", () => {
  assert.deepEqual(separarTamano("# Hola"), { nivel: "titulo", texto: "Hola" });
  assert.deepEqual(separarTamano("## Hola"), { nivel: "subtitulo", texto: "Hola" });
  assert.deepEqual(separarTamano("#sin espacio"), { nivel: null, texto: "#sin espacio" });
});

test("alternarMarca envuelve, desenvuelve y funciona sin selección", () => {
  const a = alternarMarca("beber agua", 6, 10, "**");
  assert.equal(a.texto, "beber **agua**");
  assert.equal(a.texto.slice(a.inicio, a.fin), "agua");
  const b = alternarMarca(a.texto, a.inicio, a.fin, "**");
  assert.equal(b.texto, "beber agua");
  assert.equal(alternarMarca("x", 1, 1, "__").texto, "x____");
});

test("aplicarTamanoALineas cambia solo las líneas de la selección y conserva la sangría", () => {
  const base = "Primera\n\tSegunda\nTercera";
  const r = aplicarTamanoALineas(base, 9, 10, "titulo");
  assert.equal(r.texto, "Primera\n\t# Segunda\nTercera");
  const volver = aplicarTamanoALineas(r.texto, 9, 9, null);
  assert.equal(volver.texto, base);
  assert.equal(aplicarTamanoALineas("a\nb", 0, 3, "subtitulo").texto, "## a\n## b");
});
