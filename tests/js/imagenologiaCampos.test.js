import test from "node:test";
import assert from "node:assert/strict";
import {
  textoAOpciones, textoAItems, textoADefs, defsATexto, slotsDeFrase, sincronizarSlots,
  valorInicialCampo, textoLegibleCampo, calcularVolumenCc, calcularEdadGestacional,
  aplicarCalculos, campoParaEstructura, textoAFilasFicha, filasFichaATexto, textoAFilasTabla, filasTablaATexto, completarCamposNuevos, plantillaPorSimilitud, TIPOS_CAMPO, TIPOS_CON_COMPONENTE, esTipoComplejo,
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

const DSL_FICHA = [
  "ÚTERO: :: {{posicion|text|Anteversoflexo}}, diámetro longitudinal de {{largo|number}} mm, anteroposterior de {{ap|number}} mm y transverso de {{transv|number}} mm.  Volumen: {{vol|number|||volumen:largo,ap,transv}} cc",
  "- Morfología uterina: :: {{v|select|Regular|Regular;Irregular}}",
  "MIOMETRIO :: {{v|text|Visualizado simétrico}}",
  "MAMA DERECHA",
  "- Piel :: {{v|text|Delgada sin deformaciones.}}",
].join("\n");

test("ficha: el texto del constructor se convierte en filas con huecos y vuelve igual", () => {
  const filas = textoAFilasFicha(DSL_FICHA);
  assert.equal(filas.length, 5);
  assert.deepEqual(filas.map((f) => f.nivel), [0, 1, 0, 0, 1]);
  assert.equal(filas[0].template, "{{posicion}}, diámetro longitudinal de {{largo}} mm, anteroposterior de {{ap}} mm y transverso de {{transv}} mm.  Volumen: {{vol}} cc");
  assert.deepEqual(filas[0].slots.map((s) => s.id), ["posicion", "largo", "ap", "transv", "vol"]);
  assert.deepEqual(filas[0].slots[4].computed, { tipo: "volumen", de: ["largo", "ap", "transv"] });
  assert.deepEqual(filas[1].slots[0].options, ["Regular", "Irregular"]);
  assert.equal(filas[3].template, "", "una fila sin descripción es un rótulo de grupo");
  assert.equal(filasFichaATexto(filas), DSL_FICHA);
  // al editar, las filas conservan su id por etiqueta
  const otra = textoAFilasFicha("MIOMETRIO :: {{v|text|Otro}}\n" + DSL_FICHA, filas);
  assert.equal(otra.find((f) => f.label === "MIOMETRIO").id, filas[2].id);
});

const campoFicha = () => ({ type: "ficha", filas: textoAFilasFicha(DSL_FICHA) });

test("ficha: valores iniciales, texto legible y volumen automático dentro de la fila", () => {
  const c = campoFicha();
  const ini = JSON.parse(valorInicialCampo(c));
  assert.equal(ini[c.filas[0].id].posicion, "Anteversoflexo");
  assert.equal(ini[c.filas[3].id], undefined, "el rótulo de grupo no lleva valores");
  assert.equal(textoLegibleCampo(c, JSON.stringify(ini)).split("\n")[1], "Morfología uterina: Regular");
  const sec = [{ id: "utero", campos: [{ id: "ficha", ...c }] }];
  const fila0 = c.filas[0].id;
  const r = aplicarCalculos(sec, { utero: { ficha: JSON.stringify({ [fila0]: { largo: "40", ap: "30", transv: "20" } }) } });
  assert.equal(JSON.parse(r.contenido.utero.ficha)[fila0].vol, "12.6");
});

test("frase: una lista o fecha vacía no deja «___» y un número vacío sí", () => {
  const slots = [{ id: "a", type: "number" }, { id: "b", type: "select" }];
  assert.equal(textoLegibleCampo({ type: "sentence", template: "Mide {{a}} mm {{b}}", slots }, '{"a":"5"}'), "Mide 5 mm");
  assert.equal(textoLegibleCampo({ type: "sentence", template: "Mide {{a}} mm {{b}}", slots }, '{"b":"normal"}'), "Mide ___ mm normal");
});

test("tabla: valores prellenados por fila (solo algunas filas llevan «Adecuado») van y vuelven en el texto", () => {
  const cols = [{ id: "medida", label: "Medida" }, { id: "percentil", label: "Percentil" }];
  const filas = textoAFilasTabla("Diámetro biparietal (mm) | Percentil=%\nCisterna magna (mm) | Percentil=Adecuado\nHueso nasal (mm)", cols);
  assert.deepEqual(filas[1].defaults, { percentil: "Adecuado" });
  assert.equal(filas[2].defaults, undefined);
  assert.equal(filasTablaATexto(filas, cols), "Diámetro biparietal (mm) | Percentil=%\nCisterna magna (mm) | Percentil=Adecuado\nHueso nasal (mm)");
  const ini = JSON.parse(valorInicialCampo({ type: "table", columns: cols, rows: filas }));
  assert.equal(ini[filas[1].id].percentil, "Adecuado");
  assert.equal(ini[filas[2].id].percentil, undefined);
});

test("un informe o borrador de una versión anterior de la plantilla recibe el texto base de los campos nuevos, sin pisar nada", () => {
  const secciones = [{ id: "pelvico", campos: [
    { id: "dictamen", type: "text", valor_base: "El estudio ultrasonográfico muestra:" },
    { id: "se_sugiere", type: "text", valor_base: "Control ecográfico 1 año." },
    { id: "ficha", type: "ficha", filas: textoAFilasFicha("CERVIX: :: {{v|text|Canal cervical lineal.}}") },
  ] }, { id: "nueva", campos: [{ id: "hallazgos", type: "textarea", valor_base: "Ninguno" }] }];
  // el informe viejo tenía "dictamen" (editado) y "se_sugiere" borrado a propósito; los demás campos no existían
  const viejo = { pelvico: { dictamen: "Mi texto", se_sugiere: "" } };
  const r = completarCamposNuevos(viejo, secciones);
  assert.equal(r.pelvico.dictamen, "Mi texto", "lo escrito no se toca");
  assert.equal(r.pelvico.se_sugiere, "", "lo que el médico borró a propósito sigue vacío");
  assert.equal(JSON.parse(r.pelvico.ficha)[secciones[0].campos[2].filas[0].id].v, "Canal cervical lineal.", "campo nuevo con su texto");
  assert.equal(r.nueva.hallazgos, "Ninguno", "sección nueva completa");
  assert.equal(viejo.pelvico.ficha, undefined, "no modifica el original");
  assert.equal(completarCamposNuevos(r, secciones), r, "si no falta nada devuelve el mismo objeto");
});

const PLANTILLAS = [
  { id: 47, nombre: "Chequeo ginecológico integral" }, { id: 49, nombre: "Ecografía transvaginal / pélvica" },
  { id: 48, nombre: "Ecografía morfológica fetal" }, { id: 28, nombre: "Doppler" }, { id: 29, nombre: "TRANSVAGINAL" },
  { id: 18, nombre: "Ecografía Obstétrica" }, { id: 17, nombre: "Ecografía Abdominal" },
];

test("la plantilla se reconoce por el nombre del servicio, sin elegir una al azar", () => {
  assert.equal(plantillaPorSimilitud(PLANTILLAS, "ECOGRAFIA GINECO INTEGRAL · ADICIONAL AUTORIZADO")?.id, 47);
  assert.equal(plantillaPorSimilitud(PLANTILLAS, "Ecografía morfológica")?.id, 48);
  assert.equal(plantillaPorSimilitud(PLANTILLAS, "ECOGRAFIA TRANSVAGINAL PELVICA")?.id, 49);
  assert.equal(plantillaPorSimilitud(PLANTILLAS, "Ecografía obstétrica")?.id, undefined, "con una sola palabra clave no se arriesga");
  assert.equal(plantillaPorSimilitud(PLANTILLAS, "Radiografía de tórax"), null);
  assert.equal(plantillaPorSimilitud(PLANTILLAS, ""), null);
});

test("fecha con valor base «hoy» se prellena con la fecha actual", () => {
  const f = valorInicialCampo({ type: "date", valor_base: "hoy" });
  assert.match(f, /^\d{4}-\d{2}-\d{2}$/);
  assert.equal(valorInicialCampo({ type: "date", valor_base: "" }), "");
});

test("guardar desde el constructor NO convierte ningún tipo en texto largo: todos los tipos con componente son tipos válidos y se conservan", () => {
  TIPOS_CON_COMPONENTE.forEach((t) => assert.ok(TIPOS_CAMPO.includes(t), `${t} falta en TIPOS_CAMPO`));
  ["ficha", "nota", "sentence", "checklist", "table", "group", "image", "multiselect"].forEach((t) => {
    assert.ok(esTipoComplejo(t), `${t} debe ser complejo`);
  });
  const muestras = {
    ficha: { filas: [{ id: "a", label: "A", nivel: 0, template: "{{v}}", slots: [{ id: "v", type: "text" }] }] },
    nota: { texto: "Nota legal", tamano: "pequeno" },
    sentence: { template: "x {{a}}", slots: [{ id: "a", type: "number" }] },
    checklist: { items: [{ id: "g", label: "G", grupo: true }, { id: "i", label: "I", default: "Normal" }] },
    table: { columns: [{ id: "c", label: "C", type: "text" }], rows: [{ id: "r", label: "R", defaults: { c: "x" } }], sin_rotulo: true },
    group: { campos: [{ id: "h", label: "H", type: "text" }], titulos: ["D"] },
    image: { asset_id: 3 },
    multiselect: { options: ["a", "b"] },
    select: { options: ["a"] }, radio: { options: ["a"] }, date: {},
  };
  Object.entries(muestras).forEach(([tipo, extra]) => {
    const salida = campoParaEstructura({ id: "x", label: "X", type: tipo, ...extra });
    assert.equal(salida.type, tipo, `${tipo} no debe cambiar de tipo al guardar`);
  });
  const f = campoParaEstructura({ id: "x", label: "X", type: "ficha", ...muestras.ficha });
  assert.equal(f.filas.length, 1, "la ficha conserva sus filas");
  assert.equal(campoParaEstructura({ id: "n", label: "", type: "nota", ...muestras.nota }).texto, "Nota legal");
});
