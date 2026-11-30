import test from "node:test";
import assert from "node:assert/strict";
import {
  consultaAdmiteRegistroAtencion,
  esEdicionClinica,
  formatearEspera,
  resolverAtencionInicio,
  textoAtencionInicio,
} from "../../src/utils/atencionInicio.js";

const elemento = (seccion, { enBoton = false } = {}) => ({
  closest(selector) {
    if (selector === "[data-hc-clinico]") return seccion ? { getAttribute: () => seccion } : null;
    if (selector === 'button, [role="option"], li') return enBoton ? {} : null;
    return null;
  },
});

test("cuenta la escritura real del usuario en secciones clínicas", () => {
  assert.equal(esEdicionClinica({ type: "input", isTrusted: true, target: elemento("texto") }), true);
  assert.equal(esEdicionClinica({ type: "change", nativeEvent: { isTrusted: true }, target: elemento("seleccion") }), true);
});

test("no cuenta eventos sintéticos ni fuera de las secciones clínicas", () => {
  assert.equal(esEdicionClinica({ type: "input", isTrusted: false, target: elemento("texto") }), false);
  assert.equal(esEdicionClinica({ type: "input", isTrusted: true, target: elemento(null) }), false);
  assert.equal(esEdicionClinica({ type: "input", isTrusted: true, target: {} }), false);
  assert.equal(esEdicionClinica(null), false);
});

test("el clic solo cuenta en botones u opciones de las secciones de selección", () => {
  assert.equal(esEdicionClinica({ type: "click", isTrusted: true, target: elemento("seleccion", { enBoton: true }) }), true);
  assert.equal(esEdicionClinica({ type: "click", isTrusted: true, target: elemento("seleccion") }), false);
  assert.equal(esEdicionClinica({ type: "click", isTrusted: true, target: elemento("texto", { enBoton: true }) }), false);
});

test("solo registra si la BD tiene las columnas y la consulta sigue abierta", () => {
  const base = { id: 1, atencion_apertura_en: null, atencion_inicio_en: null };
  assert.equal(consultaAdmiteRegistroAtencion({ ...base, estado: "pendiente" }), true);
  assert.equal(consultaAdmiteRegistroAtencion({ ...base, estado: "falta_cancelar" }), true);
  assert.equal(consultaAdmiteRegistroAtencion({ ...base, estado: "completada" }), false);
  assert.equal(consultaAdmiteRegistroAtencion({ id: 1, estado: "pendiente" }), false, "BD sin columnas");
  assert.equal(consultaAdmiteRegistroAtencion(null), false);
});

test("la edición manda sobre la apertura y calcula la espera contra la cita", () => {
  const consulta = {
    fecha: "2026-11-30", hora: "10:00:00",
    atencion_apertura_en: "2026-11-30 11:50:00", atencion_inicio_en: "2026-11-30 12:05:00",
  };
  assert.deepEqual(resolverAtencionInicio(consulta), { origen: "edicion", fecha: "2026-11-30", hora: "12:05", esperaMin: 125 });
  assert.equal(textoAtencionInicio(consulta), "30/11/2026 12:05 (espera 2 h 5 min)");
});

test("sin edición usa la apertura y lo indica; sin ningún registro no muestra nada", () => {
  const soloApertura = { fecha: "2026-11-30", hora: "10:00:00", atencion_apertura_en: "2026-11-30 10:20:00", atencion_inicio_en: null };
  assert.equal(textoAtencionInicio(soloApertura), "30/11/2026 10:20 (espera 20 min, al abrir la HC)");
  assert.equal(textoAtencionInicio({ fecha: "2026-11-30", hora: "10:00:00", atencion_apertura_en: null, atencion_inicio_en: null }), "");
});

test("si el médico empieza antes de la hora de la cita no hay espera", () => {
  const c = { fecha: "2026-11-30", hora: "10:00:00", atencion_inicio_en: "2026-11-30 09:50:00", atencion_apertura_en: null };
  assert.equal(resolverAtencionInicio(c).esperaMin, null);
  assert.equal(textoAtencionInicio(c), "30/11/2026 09:50");
});

test("una atención en otro día que la cita no se presenta como espera", () => {
  const c = { fecha: "2026-11-27", hora: "08:00:00", atencion_inicio_en: "2026-11-30 00:09:41", atencion_apertura_en: null };
  assert.equal(textoAtencionInicio(c), "30/11/2026 00:09");
});

test("formatea la espera en horas y minutos", () => {
  assert.equal(formatearEspera(45), "45 min");
  assert.equal(formatearEspera(120), "2 h");
  assert.equal(formatearEspera(125), "2 h 5 min");
  assert.equal(formatearEspera(0), "");
});
