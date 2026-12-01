// node tests/js/contexto_clinico.test.mjs
import assert from "node:assert/strict";
import {
  CARDS_DEFAULT, normalizarConfig, cargarConfig, guardarConfig, moverCard, alternarCard, unirAlertas, clasesSeveridad, fechaCorta, rolAutomaticoCampo, rolCampoAlerta, alertaDesdeCampo, clavesTextoDePlantilla, debeAplicarPrecarga, aplicarPrecarga, etiquetaPrecarga,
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

console.log(`\n${n} pruebas pasaron`);

