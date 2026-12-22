import test from "node:test";
import assert from "node:assert/strict";
import { NO_RECUERDA, aplicarCalculos, calcularEdadGestacional, campoParaEstructura, formatearFecha, textoLegibleCampo } from "../../src/utils/imagenologiaCampos.js";

test("«No recuerda» se imprime tal cual y no se confunde con una fecha", () => {
  assert.equal(NO_RECUERDA, "No recuerda");
  assert.equal(formatearFecha(NO_RECUERDA), "No recuerda");
  assert.equal(textoLegibleCampo({ type: "date" }, NO_RECUERDA), "No recuerda");
  assert.equal(formatearFecha("2026-03-05"), "05/03/2026");
});

test("sin FUR (no recuerda) la edad gestacional no se calcula y queda para escribirla a mano", () => {
  assert.equal(calcularEdadGestacional(NO_RECUERDA, "2026-12-22"), "");
  const secciones = [{
    id: "p",
    campos: [
      { id: "fur", type: "date", permite_no_recuerda: true },
      { id: "eg", type: "text", computed: { tipo: "edad_gestacional", fur: "p.fur", al: "hoy" } },
    ],
  }];
  const con = aplicarCalculos(secciones, { p: { fur: "2026-10-06" } }, {}, new Date(2026, 11, 22));
  assert.match(con.contenido.p.eg, /11 semanas/);
  const sin = aplicarCalculos(secciones, { p: { fur: NO_RECUERDA, eg: con.contenido.p.eg } }, con.auto, new Date(2026, 11, 22));
  assert.equal(sin.contenido.p.eg, "", "al marcar «No recuerda» se limpia la edad gestacional calculada con la FUR anterior");
});

test("el ajuste «permite No recuerda» se guarda en la estructura de la plantilla", () => {
  assert.equal(campoParaEstructura({ id: "fur", label: "FUR", type: "date", permite_no_recuerda: true }).permite_no_recuerda, true);
  assert.equal("permite_no_recuerda" in campoParaEstructura({ id: "fur", label: "FUR", type: "date" }), false);
  assert.equal("permite_no_recuerda" in campoParaEstructura({ id: "x", label: "X", type: "text", permite_no_recuerda: true }), false);
});
