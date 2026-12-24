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

test("Morfológica: «Ultrasonido» como título, «Sexo fetal» dentro de la tabla de anatomía y el tamizaje de disfunción placentaria siempre se imprime", () => {
  const j = JSON.parse(fs.readFileSync("plantillas/dorcas/morfologica.json", "utf8"));
  const sec = (id) => j.estructura_json.sections.find((s) => s.id === id);
  assert.equal(sec("ultrasonido").sin_titulo, false, "el título «Ultrasonido» debe verse");
  const anat = sec("anatomia");
  assert.equal(anat.campos.some((c) => c.id === "sexo_fetal"), false, "ya no es un campo suelto");
  const items = anat.campos.find((c) => c.type === "checklist").items;
  const g = items.findIndex((i) => i.id === "genitales");
  assert.equal(items[g + 1].id, "sexo_fetal", "«Sexo fetal» va bajo «Genitales», dentro de la misma tabla");
  assert.deepEqual(items[g + 1].opciones, ["FEMENINO", "MASCULINO", "SORPRESA", "NO VISTO"], "incluye «NO VISTO», que agregó el equipo de Dorcas");
  assert.equal(items[g + 1].default, "SORPRESA");
  assert.equal(sec("disfuncion_placentaria").campos[0].type, "ficha", "las IP uterinas son una tabla, que se imprime siempre (___)");
});

test("el título «Ultrasonido» de las plantillas Dorcas no se repite dentro de la primera frase", () => {
  for (const f of ["doppler", "ecocardiografia", "genetica", "menor_11_semanas", "morfologica", "neurosonografia"]) {
    const j = JSON.parse(fs.readFileSync(`plantillas/dorcas/${f}.json`, "utf8"));
    const u = j.estructura_json.sections.find((s) => s.id === "ultrasonido");
    assert.equal(u.sin_titulo, false, `${f}: título visible`);
    assert.ok(!/^\s*ultrasonido:/i.test(u.campos[0].template || ""), `${f}: la primera frase ya no repite «Ultrasonido:»`);
  }
});

test("una fila de checklist con opciones propias se conserva en el constructor y se edita como «Etiqueta = A / B | A»", async () => {
  const { textoAItemsChecklist, itemsChecklistATexto } = await import("../../src/utils/imagenologiaCampos.js");
  const items = textoAItemsChecklist("# Genitales\nSexo fetal = FEMENINO / MASCULINO / SORPRESA | SORPRESA\nOtra fila", [], ["Normal", "Anormal"]);
  assert.deepEqual(items[1].opciones, ["FEMENINO", "MASCULINO", "SORPRESA"]);
  assert.equal(items[1].default, "SORPRESA");
  assert.equal(items[2].opciones, undefined);
  assert.equal(itemsChecklistATexto(items), "# Genitales\nSexo fetal = FEMENINO / MASCULINO / SORPRESA | SORPRESA\nOtra fila");
  const c = campoParaEstructura({ id: "k", type: "checklist", options: ["Normal", "Anormal"], items });
  assert.deepEqual(c.items[1].opciones, ["FEMENINO", "MASCULINO", "SORPRESA"]);
});

test("Genética: «Ultrasonido» es una tabla Parámetro | Resultado de dos parejas con todos sus datos", () => {
  const j = JSON.parse(fs.readFileSync("plantillas/dorcas/genetica.json", "utf8"));
  const u = j.estructura_json.sections.find((s) => s.id === "ultrasonido");
  assert.equal(u.columnas, undefined);
  assert.equal(u.campos.length, 1);
  const t = u.campos[0];
  assert.equal(t.type, "ficha");
  assert.equal(t.pares, 2);
  const slots = t.filas.flatMap((f) => f.slots.map((s) => s.id));
  for (const id of ["vis", "fcf", "lcn", "sem", "dias", "tn", "hn", "ipdv", "dt", "pl", "liq", "a", "b", "c"]) assert.ok(slots.includes(id), `falta el dato ${id}`);
  assert.equal(new Set(t.filas.map((f) => f.id)).size, t.filas.length, "ids de fila únicos");
  for (const f of t.filas) for (const s of f.slots) assert.ok(f.template.includes(`{{${s.id}}}`), `la fila ${f.id} usa ${s.id}`);
});

test("«Ultrasonido» (Visualización, FCF, SPP) es una tabla Parámetro | Resultado en las plantillas Dorcas, y las IP uterinas de Morfológica también", () => {
  for (const f of ["doppler", "ecocardiografia", "morfologica", "neurosonografia", "obstetrica", "menor_11_semanas"]) {
    const j = JSON.parse(fs.readFileSync(`plantillas/dorcas/${f}.json`, "utf8"));
    const u = j.estructura_json.sections.find((s) => s.id === "ultrasonido");
    const t = u.campos.find((c) => c.id === "tabla_ultrasonido");
    assert.ok(t, `${f}: falta la tabla`);
    assert.equal(t.type, "ficha");
    assert.equal(t.pares, 2);
    assert.ok(!u.campos.some((c) => c.id === "linea_ultrasonido"), `${f}: ya no queda la línea suelta`);
    const slots = t.filas.flatMap((x) => x.slots.map((s) => s.id));
    const esperados = f === "menor_11_semanas" ? ["vis", "fcf"] : f === "obstetrica" ? ["vis", "fcf", "spp", "sexo"] : ["vis", "fcf", "spp"];
    assert.deepEqual(slots, esperados, `${f}: datos de la tabla`);
  }
  const m = JSON.parse(fs.readFileSync("plantillas/dorcas/morfologica.json", "utf8"));
  const ip = m.estructura_json.sections.find((s) => s.id === "disfuncion_placentaria").campos[0];
  assert.equal(ip.type, "ficha");
  assert.deepEqual(ip.filas.flatMap((x) => x.slots.map((s) => s.id)), ["ipd", "ipi", "ipp"]);
  // el narrativo del útero de «Menor de 11 semanas» sigue como texto
  const mn = JSON.parse(fs.readFileSync("plantillas/dorcas/menor_11_semanas.json", "utf8"));
  assert.equal(mn.estructura_json.sections.find((s) => s.id === "ultrasonido").campos.find((c) => c.id === "linea_utero").type, "sentence");
});

test("Doppler: «Sexo fetal» va bajo «Genitales» en la tabla de anatomía; Obstétrica: «Sexo fetal» es una fila de la tabla Ultrasonido", () => {
  const d = JSON.parse(fs.readFileSync("plantillas/dorcas/doppler.json", "utf8"));
  const anat = d.estructura_json.sections.find((s) => s.id === "anatomia");
  assert.equal(anat.campos.some((c) => c.id === "sexo_fetal"), false);
  const items = anat.campos.find((c) => c.type === "checklist").items;
  const g = items.findIndex((i) => i.id === "genitales");
  assert.ok(g >= 0 && items[g].grupo, "grupo Genitales");
  assert.equal(items[g + 1].id, "sexo_fetal");
  assert.deepEqual(items[g + 1].opciones, ["FEMENINO", "MASCULINO", "SORPRESA", "NO VISTO"]);
  const o = JSON.parse(fs.readFileSync("plantillas/dorcas/obstetrica.json", "utf8"));
  const u = o.estructura_json.sections.find((s) => s.id === "ultrasonido");
  assert.equal(u.campos.some((c) => c.id === "sexo_fetal"), false, "ya no es un campo suelto");
  const fila = u.campos.find((c) => c.id === "tabla_ultrasonido").filas.find((f) => f.id === "sexo_fetal");
  assert.ok(fila, "fila Sexo fetal");
  assert.deepEqual(fila.slots[0].options, ["FEMENINO", "MASCULINO", "SORPRESA", "NO VISTO"]);
});

test("se conservan las ediciones que el equipo de Dorcas hizo en producción (no se pierden al recargar las plantillas)", () => {
  const cargar = (n) => JSON.parse(fs.readFileSync(`plantillas/dorcas/${n}.json`, "utf8")).estructura_json;
  const campo = (e, sec, id) => e.sections.find((s) => s.id === sec).campos.find((c) => c.id === id);
  for (const n of ["doppler", "genetica", "menor_11_semanas", "morfologica", "obstetrica"]) {
    const c = campo(cargar(n), "impresion", "impresion_texto");
    assert.equal(c.type, "textarea", `${n}: la impresión diagnóstica es un texto editable`);
    assert.ok(/según|Según/.test(c.valor_base), `${n}: conserva el texto base`);
  }
  for (const n of ["chequeo_ginecologico", "transvaginal"]) {
    const e = cargar(n);
    const utero = campo(e, "pelvico", "estructura_pelvica").filas.find((f) => f.id === "utero");
    assert.equal(utero.template, "{{v}}", `${n}: fila Útero como texto libre`);
    assert.equal(utero.slots[0].type, "textarea");
  }
  assert.equal(cargar("chequeo_ginecologico").pdf_font_scale, "grande");
  const fcf = campo(cargar("menor_11_semanas"), "ultrasonido", "tabla_ultrasonido").filas.find((f) => f.id === "fcf");
  assert.equal(fcf.slots[0].type, "text");
  assert.ok(!/lpm/.test(fcf.template));
  assert.equal(campo(cargar("genetica"), "detalles_visualizacion", "diagrama_cortes").imprimir_sin_marcas, true);
});
