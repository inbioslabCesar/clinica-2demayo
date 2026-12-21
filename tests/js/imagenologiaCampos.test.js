import test from "node:test";
import assert from "node:assert/strict";
import {
  textoAOpciones, textoAItems, textoADefs, defsATexto, slotsDeFrase, sincronizarSlots,
  valorInicialCampo, textoLegibleCampo, calcularVolumenCc, calcularEdadGestacional,
  aplicarCalculos, campoParaEstructura,
} from "../../src/utils/imagenologiaCampos.js";

test("opciones: una por línea, sin vacías ni repetidas", () => {
  assert.deepEqual(textoAOpciones(" Normal \n\nAnormal\nNormal\n"), ["Normal", "Anormal"]);
});

test("items conservan su id al editar el texto (los datos ya guardados siguen apuntando al mismo id)", () => {
  const previos = textoAItems("Forma\nCerebelo");
  const nuevos = textoAItems("Cerebelo\nForma\nTálamos", previos);
  assert.equal(nuevos.find((i) => i.label === "Forma").id, previos[0].id);
  assert.equal(nuevos.find((i) => i.label === "Cerebelo").id, previos[1].id);
  assert.equal(nuevos.find((i) => i.label === "Tálamos").id, "talamos");
});

test("definiciones 'Etiqueta | tipo | opciones' van y vuelven", () => {
  const defs = textoADefs("Dimensiones | text\nPatrón IOTA | radio | 1; 2; 3\nRaro | inventado", ["text", "radio"]);
  assert.deepEqual(defs.map((d) => d.type), ["text", "radio", "text"]);
  assert.deepEqual(defs[1].options, ["1", "2", "3"]);
  assert.equal(defsATexto(defs).split("\n")[1], "Patrón IOTA | radio | 1; 2; 3");
});

test("los huecos de la frase se detectan en orden y se sincronizan sin perder su config", () => {
  const tpl = "Ovario de {{largo}} mm, volumen {{vol}} cc. {{largo}}";
  assert.deepEqual(slotsDeFrase(tpl), ["largo", "vol"]);
  const prev = [{ id: "vol", label: "Vol", type: "number", computed: { tipo: "volumen", de: ["a", "b", "c"] } }];
  const slots = sincronizarSlots(tpl, prev);
  assert.equal(slots[1].computed.tipo, "volumen");
  assert.equal(slots[0].type, "text");
});

test("valores iniciales: lo normal ya viene prellenado y el médico solo edita lo anormal", () => {
  assert.equal(valorInicialCampo({ type: "text", valor_base: "Regular" }), "Regular");
  assert.equal(valorInicialCampo({ type: "checkbox", valor_base: "si" }), "1");
  const frase = { type: "sentence", slots: [{ id: "a", valor_base: "Anteversoflexo" }, { id: "b" }] };
  assert.deepEqual(JSON.parse(valorInicialCampo(frase)), { a: "Anteversoflexo" });
  assert.equal(valorInicialCampo({ type: "sentence", slots: [{ id: "a" }] }), "");
  const lista = { type: "checklist", default: "Normal", items: [{ id: "forma" }, { id: "cer" }] };
  assert.deepEqual(JSON.parse(valorInicialCampo(lista)), { forma: { v: "Normal", c: "" }, cer: { v: "Normal", c: "" } });
  assert.equal(valorInicialCampo({ type: "checklist", default: "", items: [{ id: "x" }] }), "");
  const grupo = { type: "group", titulos: ["Derecha", "Izquierda"], campos: [{ id: "piel", type: "text", valor_base: "Delgada" }] };
  assert.deepEqual(JSON.parse(valorInicialCampo(grupo)), [{ piel: "Delgada" }, { piel: "Delgada" }]);
  assert.equal(valorInicialCampo({ type: "group", min: 0, campos: [] }), "");
});

test("texto legible coincide con el del PDF (frase, checklist, tabla, grupo, selección múltiple, fecha)", () => {
  const frase = { type: "sentence", template: "Ovario de {{a}} mm, volumen {{v}} cc.", slots: [{ id: "a" }, { id: "v" }] };
  assert.equal(textoLegibleCampo(frase, '{"a":"25"}'), "Ovario de 25 mm, volumen ___ cc.");
  assert.equal(textoLegibleCampo(frase, '{"a":""}'), "");
  const check = { type: "checklist", items: [{ id: "forma", label: "Forma" }, { id: "cer", label: "Cerebelo" }] };
  assert.equal(textoLegibleCampo(check, '{"forma":{"v":"Normal"},"cer":{"v":"Anormal","c":"hipoplásico"}}'), "Forma: Normal\nCerebelo: Anormal – hipoplásico");
  const tabla = { type: "table", columns: [{ id: "val", label: "Valor" }, { id: "pct", label: "Percentil" }], rows: [{ id: "dbp", label: "DBP" }, { id: "cc", label: "CC" }] };
  assert.equal(textoLegibleCampo(tabla, '{"dbp":{"val":"21","pct":"50"},"cc":{"val":""}}'), "DBP → Valor: 21; Percentil: 50");
  const grupo = { type: "group", label: "Lesión", campos: [{ id: "dim", label: "Dim", type: "text" }] };
  assert.equal(textoLegibleCampo(grupo, '[{"dim":"5 mm"},{"dim":""},{"dim":"7 mm"}]'), "Lesión 1: Dim: 5 mm\nLesión 3: Dim: 7 mm");
  assert.equal(textoLegibleCampo({ type: "multiselect" }, '["Lineal","Hipoecogénico"]'), "Lineal, Hipoecogénico");
  assert.equal(textoLegibleCampo({ type: "date" }, "2026-07-28"), "28/07/2026");
  assert.equal(textoLegibleCampo({ type: "text" }, ""), "");
});

test("volumen en cc a partir de tres diámetros en mm", () => {
  assert.equal(calcularVolumenCc("40", "30", "20"), "12.6");
  assert.equal(calcularVolumenCc("40", "", "20"), "");
  assert.equal(calcularVolumenCc("0", "30", "20"), "");
});

test("edad gestacional desde la FUR: semanas y días; fuera de rango no se calcula", () => {
  assert.equal(calcularEdadGestacional("2026-01-01", "2026-07-12"), "27 semanas 3 días");
  assert.equal(calcularEdadGestacional("2026-01-01", "2026-01-01"), "0 semanas 0 días");
  assert.equal(calcularEdadGestacional("2026-07-09", "2026-01-01"), "");
  assert.equal(calcularEdadGestacional("2025-01-01", "2026-07-12"), "");
  assert.equal(calcularEdadGestacional("", "2026-07-12"), "");
});

const seccionesCalc = [
  { id: "datos", campos: [
    { id: "fur", type: "date" },
    { id: "eg", type: "text", computed: { tipo: "edad_gestacional", fur: "datos.fur", al: "datos.examen" } },
    { id: "examen", type: "date" },
  ] },
  { id: "utero", campos: [
    { id: "dim", type: "sentence", slots: [
      { id: "l" }, { id: "a" }, { id: "h" },
      { id: "vol", computed: { tipo: "volumen", de: ["l", "a", "h"] } },
    ] },
  ] },
];

test("cálculos: rellenan vacíos, se actualizan solos y NUNCA pisan lo que escribió el médico", () => {
  let r = aplicarCalculos(seccionesCalc, { datos: { fur: "2026-01-01", examen: "2026-07-12" } });
  assert.equal(r.contenido.datos.eg, "27 semanas 3 días");
  // cambia la fecha: el valor automático se recalcula
  r = aplicarCalculos(seccionesCalc, { ...r.contenido, datos: { ...r.contenido.datos, examen: "2026-07-19" } }, r.auto);
  assert.equal(r.contenido.datos.eg, "28 semanas 3 días");
  // el médico lo corrige a mano: ya no se toca
  const manual = { ...r.contenido, datos: { ...r.contenido.datos, eg: "28 semanas por LCN" } };
  r = aplicarCalculos(seccionesCalc, { ...manual, datos: { ...manual.datos, examen: "2026-08-01" } }, r.auto);
  assert.equal(r.contenido.datos.eg, "28 semanas por LCN");
});

test("cálculos: el volumen de la frase se completa al tener los tres diámetros y respeta lo escrito a mano", () => {
  let r = aplicarCalculos(seccionesCalc, { utero: { dim: JSON.stringify({ l: "40", a: "30" }) } });
  assert.deepEqual(JSON.parse(r.contenido.utero.dim), { l: "40", a: "30" });
  r = aplicarCalculos(seccionesCalc, { utero: { dim: JSON.stringify({ l: "40", a: "30", h: "20" }) } }, r.auto);
  assert.equal(JSON.parse(r.contenido.utero.dim).vol, "12.6");
  const editado = { utero: { dim: JSON.stringify({ l: "40", a: "30", h: "20", vol: "15" }) } };
  r = aplicarCalculos(seccionesCalc, editado, r.auto);
  assert.equal(JSON.parse(r.contenido.utero.dim).vol, "15");
  assert.equal(r.cambio, false);
});

test("al enviar la estructura se conserva la config de cada tipo y se descartan claves ajenas", () => {
  const c = campoParaEstructura({
    id: "f", label: "F", type: "sentence", width: "full", template: "Hola {{x}}", slots: [{ id: "zzz" }, { id: "x", type: "number" }],
    options: ["ignora"], basura: 1,
  });
  assert.deepEqual(c.slots.map((s) => s.id), ["x"]);
  assert.equal(c.options, undefined);
  assert.equal(c.basura, undefined);
  const chk = campoParaEstructura({ id: "k", label: "K", type: "checklist", items: [{ id: "a", label: "A" }], default: "Inexistente" });
  assert.deepEqual(chk.options, ["Normal", "Anormal", "No visible"]);
  assert.equal(chk.default, "");
  assert.equal(campoParaEstructura({ id: "z", label: "Z", type: "inventado" }).type, "textarea");
});

test("imagen: texto legible de las marcas y config normalizada", () => {
  assert.equal(textoLegibleCampo({ type: "image" }, '{"marcas":[{"x":0.1,"y":0.2,"t":"1","n":"Lesión"},{"x":0.3,"y":0.3,"t":"2"}]}'), "Marcas: 1 – Lesión; 2");
  assert.equal(textoLegibleCampo({ type: "image" }, ""), "");
  const c = campoParaEstructura({ id: "r", label: "R", type: "image", asset_id: "5", ancho_mm: 500, alineacion: "x", marcas_editables: 1 });
  assert.deepEqual([c.asset_id, c.ancho_mm, c.alineacion, c.marcas_editables, c.imprimir_sin_marcas], [5, 190, "center", true, true]);
});
