// node tests/js/contexto_clinico.test.mjs
import assert from "node:assert/strict";
import {
  CARDS_DEFAULT, normalizarConfig, cargarConfig, guardarConfig, moverCard, alternarCard, unirAlertas, clasesSeveridad, fechaCorta, rolAutomaticoCampo, rolCampoAlerta, alertaDesdeCampo, clavesTextoDePlantilla, debeAplicarPrecarga, aplicarPrecarga, etiquetaPrecarga, agruparPorDia, conReintentos, estadoParametro, textoReferencia, filasVisibles, resumenDia
} from "../../src/components/hc/ContextoClinico/contextoClinicoUtils.js";

let n = 0;
const t = (nombre, fn) => { fn(); n++; console.log("  ok  " + nombre); };

t("config por defecto y tarjetas nuevas se agregan al final", () => {
  assert.deepEqual(normalizarConfig(null), { orden: CARDS_DEFAULT, ocultas: [] });
  const c = normalizarConfig({ orden: ["laboratorio", "alertas"], ocultas: ["signos", "inexistente"] });
  assert.deepEqual(c.orden, ["laboratorio", "alertas", "signos", "imagenologia", "procedimientos"]);
  assert.deepEqual(c.ocultas, ["signos"]);
  assert.deepEqual(normalizarConfig({ orden: ["x", "alertas", "alertas"] }).orden.slice(0, 1), ["alertas"]);
});

t("guardar y cargar desde el almacenamiento; datos corruptos no rompen", () => {
  const mem = new Map();
  const st = { getItem: (k) => mem.get(k) ?? null, setItem: (k, v) => mem.set(k, v) };
  guardarConfig({ orden: ["procedimientos", "alertas"], ocultas: ["signos"] }, st);
  const c = cargarConfig(st);
  assert.equal(c.orden[0], "procedimientos");
  assert.deepEqual(c.ocultas, ["signos"]);
  mem.set("hc_contexto_clinico_v1", "{no es json");
  assert.deepEqual(cargarConfig(st), normalizarConfig(null));
  assert.deepEqual(cargarConfig(null), normalizarConfig(null));
});

t("mover y ocultar tarjetas", () => {
  const base = normalizarConfig(null);
  assert.equal(moverCard(base, "signos", -1).orden[0], "signos");
  assert.equal(moverCard(base, "alertas", -1), base, "no sale del límite");
  assert.equal(moverCard(base, "procedimientos", 1), base);
  const o = alternarCard(base, "signos");
  assert.deepEqual(o.ocultas, ["signos"]);
  assert.deepEqual(alternarCard(o, "signos").ocultas, []);
});

t("las alertas se ordenan por gravedad y lo ya fijado no se repite como sugerencia", () => {
  const datos = {
    fijadas: [{ id: 1, texto: "Alergia: Penicilina", severidad: "alta", tipo: "alergia", creado_en: "2026-12-01 10:00:00", creado_por: "Dr X" }],
    signos: [{ titulo: "Presión elevada", detalle: "150/95 mmHg", severidad: "alta", origen: "signos" }, { titulo: "Fiebre", detalle: "38 °C", severidad: "media", origen: "signos" }],
    antecedentes: [
      { tipo: "alergia", titulo: "Alergia", detalle: "Penicilina", severidad: "alta", origen: "hc" },
      { tipo: "enfermedad_cronica", titulo: "Diabetes", detalle: "DM2", severidad: "media", origen: "hc" },
    ],
    laboratorio: [{ titulo: "Glucosa alto", detalle: "148 mg/dL", severidad: "media", origen: "laboratorio" }],
  };
  const r = unirAlertas(datos);
  assert.deepEqual(r.map((a) => a.titulo), ["Alergia: Penicilina", "Presión elevada", "Fiebre", "Diabetes", "Glucosa alto"]);
  assert.equal(r[0].fijada, true);
  assert.equal(unirAlertas(null).length, 0);
  assert.equal(unirAlertas({}).length, 0);
});

t("colores por gravedad y fecha sin desfase", () => {
  assert.ok(clasesSeveridad("critica").chip.includes("bg-red-600"));
  assert.ok(clasesSeveridad("desconocida").chip.includes("slate"));
  assert.equal(fechaCorta("2026-12-01 23:59:00"), "01/12/2026");
  assert.equal(fechaCorta(null), "");
});

t("rol de un campo de la HC: automático, configurado por la clínica y alerta a fijar", () => {
  assert.equal(rolAutomaticoCampo("alergias"), "alergia");
  assert.equal(rolAutomaticoCampo("antecedentes_alergicos"), "alergia");
  assert.equal(rolAutomaticoCampo("comorbilidades"), "antecedente");
  assert.equal(rolAutomaticoCampo("antecedentes_familiares"), "");
  assert.equal(rolAutomaticoCampo("motivo_de_consulta"), "");
  assert.equal(rolAutomaticoCampo("enfermedad_actual"), "");
  assert.equal(rolCampoAlerta("nota_rara", { nota_rara: "alergia" }), "alergia");
  assert.equal(rolCampoAlerta("alergias", { alergias: "ignorar" }), "");
  assert.equal(rolCampoAlerta("alergias", null), "alergia");
  assert.deepEqual(alertaDesdeCampo("alergia", "  Penicilina \n y sulfas "), { texto: "Alergia: Penicilina y sulfas", tipo: "alergia", severidad: "alta" });
  assert.deepEqual(alertaDesdeCampo("antecedente", "HTA"), { texto: "HTA", tipo: "enfermedad_cronica", severidad: "media" });
  assert.equal(alertaDesdeCampo("alergia", "   "), null);
  assert.equal(alertaDesdeCampo("", "algo"), null);
});

t("precarga: claves de la plantilla y cuándo corresponde aplicarla", () => {
  const sections = {
    antecedentes: { alergias: { type: "textarea" }, quirurgicos: { type: "textarea" }, edad: { type: "number" }, tipo: { type: "select" } },
    plan: { tratamiento: { type: "textarea" } },
    anamnesis: { relato: { type: "textarea" }, tratamiento: { type: "textarea" }, alergias: { type: "text" } },
  };
  assert.deepEqual(clavesTextoDePlantilla(sections), ["alergias", "quirurgicos", "relato"], "sin números, selects, secciones de plan ni repetidas");
  assert.deepEqual(clavesTextoDePlantilla(null), []);
  const base = { readOnly: false, hcGuardada: false, hayBorrador: false, yaIntentada: false };
  assert.equal(debeAplicarPrecarga(base), true);
  assert.equal(debeAplicarPrecarga({ ...base, readOnly: true }), false, "modo lectura");
  assert.equal(debeAplicarPrecarga({ ...base, hcGuardada: true }), false, "HC ya guardada: se respeta lo que el médico dejó");
  assert.equal(debeAplicarPrecarga({ ...base, hayBorrador: true }), false, "hay borrador del médico");
  assert.equal(debeAplicarPrecarga({ ...base, yaIntentada: true }), false, "una sola vez");
});

t("precarga: solo llena campos vacíos, nunca pisa lo escrito, y la etiqueta desaparece al editar", () => {
  const hc = { alergias: "", quirurgicos: "Apendicectomía (escrita hoy)", comorbilidades: "   ", motivo: "" };
  const campos = {
    alergias: { texto: "Penicilina", fecha: "2026-06-20" },
    quirurgicos: { texto: "Cesárea 2019", fecha: "2026-01-10" },
    comorbilidades: { texto: "HTA", fecha: null },
    vacio: { texto: "  ", fecha: null },
  };
  const r = aplicarPrecarga(hc, campos);
  assert.equal(r.hc.alergias, "Penicilina");
  assert.equal(r.hc.quirurgicos, "Apendicectomía (escrita hoy)", "no pisa lo que ya tenía texto");
  assert.equal(r.hc.comorbilidades, "HTA", "un campo con solo espacios cuenta como vacío");
  assert.equal(r.hc.motivo, "", "campos de la atención no se tocan");
  assert.deepEqual(Object.keys(r.precargados).sort(), ["alergias", "comorbilidades"]);
  assert.equal(hc.alergias, "", "no muta el original");
  const nada = aplicarPrecarga({ alergias: "ya escrito" }, { alergias: { texto: "X" } });
  assert.equal(nada.hc.alergias, "ya escrito");
  assert.deepEqual(nada.precargados, {});
  const h = { alergias: "x" };
  assert.equal(aplicarPrecarga(h, {}).hc, h, "sin cambios devuelve el mismo objeto");

  assert.equal(etiquetaPrecarga(r.precargados, "alergias", "Penicilina"), "Precargado de la consulta del 20/06/2026 · revisa y edita");
  assert.equal(etiquetaPrecarga(r.precargados, "alergias", "Penicilina y sulfas"), "", "al modificar el campo desaparece");
  assert.equal(etiquetaPrecarga(r.precargados, "alergias", ""), "", "si lo borra también");
  assert.equal(etiquetaPrecarga(r.precargados, "comorbilidades", "HTA"), "Precargado de consultas anteriores · revisa y edita");
  assert.equal(etiquetaPrecarga(r.precargados, "motivo", ""), "");
  assert.equal(etiquetaPrecarga(null, "alergias", "x"), "");
});

t("laboratorio: las órdenes se agrupan por día con sus destacados y solicitantes", () => {
  const items = [
    { id: 3, dia: "2026-11-29", fecha: "2026-11-29 21:17:26", destacados: ["Eosinófilos 5 % ↑"], tiene_resultado: false, solicito: "Dr. A" },
    { id: 2, dia: "2026-11-29", fecha: "2026-11-29 21:01:03", destacados: ["Eosinófilos 5 % ↑", "Linfocitos 50 % ↑"], tiene_resultado: true, solicito: "Dr. B" },
    { id: 1, fecha: "2026-10-02 08:00:00", destacados: [], tiene_resultado: true, solicito: "Dr. A" },
    { id: 0, destacados: [] },
  ];
  const g = agruparPorDia(items);
  assert.equal(g.length, 2, "dos días; el ítem sin fecha se ignora");
  assert.deepEqual(g.map((x) => [x.dia, x.items.length]), [["2026-11-29", 2], ["2026-10-02", 1]], "orden recibido y día tomado de la fecha si falta");
  assert.deepEqual(g[0].destacados, ["Eosinófilos 5 % ↑", "Linfocitos 50 % ↑"], "sin repetir");
  assert.deepEqual(g[0].solicitantes, ["Dr. A", "Dr. B"]);
  assert.equal(g[0].conResultado, true);
  assert.deepEqual(agruparPorDia(null), []);
});

t("laboratorio: estado, referencia y filtro de solo fuera de rango", () => {
  assert.equal(estadoParametro("alto").texto, "Alto ↑");
  assert.equal(estadoParametro("bajo").texto, "Bajo ↓");
  assert.equal(estadoParametro("referencia_no_determinada").texto, "Referencia no determinada");
  assert.equal(estadoParametro("inventado").texto, "Sin referencia");
  assert.equal(textoReferencia({ referencia: "70 - 110", estado: "normal" }), "70 - 110");
  assert.equal(textoReferencia({ referencia: "", estado: "referencia_no_determinada", referencias: ["15.5 - 22.5", "11.5 - 14.1"] }), "Según edad: 15.5 - 22.5 · 11.5 - 14.1");
  assert.equal(textoReferencia({ referencia: "", estado: "sin_referencia" }), "—");

  const filas = [
    { tipo: "titulo", nombre: "HEMOGRAMA" },
    { tipo: "parametro", nombre: "Hematocrito", estado: "normal" },
    { tipo: "subtitulo", nombre: "FÓRMULA" },
    { tipo: "parametro", nombre: "Eosinófilos", estado: "alto" },
    { tipo: "subtitulo", nombre: "OTRO" },
    { tipo: "parametro", nombre: "Basófilos", estado: "normal" },
    { tipo: "texto", nombre: "Observaciones", estado: "texto" },
  ];
  assert.equal(filasVisibles(filas, false), filas, "sin filtro: todo, el mismo arreglo");
  assert.deepEqual(filasVisibles(filas, true).map((f) => f.nombre), ["HEMOGRAMA", "FÓRMULA", "Eosinófilos"], "solo lo anormal con sus títulos; subtítulos vacíos fuera");
  assert.deepEqual(filasVisibles([{ tipo: "parametro", nombre: "x", estado: "normal" }], true), []);
  assert.deepEqual(filasVisibles(null, true), []);
});

t("laboratorio: resumen del día", () => {
  assert.equal(resumenDia({ parametros: 16, fuera_de_rango: 2, sin_referencia: 2, sin_validar: 0, pendientes: 1 }), "16 resultados · 2 fuera de rango · 2 sin referencia determinada · 1 examen pendiente");
  assert.equal(resumenDia({ parametros: 1, fuera_de_rango: 0, sin_referencia: 0, sin_validar: 1, pendientes: 2 }), "1 resultados · ninguno fuera de rango · 1 sin validar · 2 exámenes pendientes");
  assert.equal(resumenDia(null), "");
});

const dormirFalso = () => Promise.resolve();
const tAsync = async (nombre, fn) => { await fn(); n++; console.log("  ok  " + nombre); };

await tAsync("reintentos: un corte pasajero se absorbe; si no se recupera, se informa el último error", async () => {
  let llamadas = 0;
  const r = await conReintentos(async () => { llamadas++; if (llamadas < 3) throw new Error("Error de conexión a la base de datos"); return "ok"; }, { dormir: dormirFalso });
  assert.equal(r, "ok");
  assert.equal(llamadas, 3, "falló dos veces y a la tercera respondió");

  llamadas = 0;
  await assert.rejects(conReintentos(async () => { llamadas++; throw new Error(`fallo ${llamadas}`); }, { intentos: 3, dormir: dormirFalso }), /fallo 3/);
  assert.equal(llamadas, 3, "no insiste más de los intentos indicados");

  const esperas = [];
  await assert.rejects(conReintentos(async () => { throw new Error("x"); }, { intentos: 4, esperaMs: 100, dormir: async (ms) => { esperas.push(ms); } }));
  assert.deepEqual(esperas, [100, 200, 300], "espera creciente entre intentos y ninguna tras el último");

  let una = 0;
  assert.equal(await conReintentos(async () => { una++; return 7; }, { dormir: dormirFalso }), 7);
  assert.equal(una, 1, "si funciona a la primera no se repite");
});

console.log(`\n${n} pruebas pasaron`);

