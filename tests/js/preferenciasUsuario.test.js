import test from "node:test";
import assert from "node:assert/strict";
import { resolverModoMesa } from "../../src/utils/preferenciasUsuario.js";

test("manda el modo del servidor; sin él se usa el del navegador y se sube; sin nada, asistente", () => {
  assert.deepEqual(resolverModoMesa({ servidor: "lista", local: "asistente" }), { modo: "lista", subir: false });
  assert.deepEqual(resolverModoMesa({ servidor: "", local: "lista" }), { modo: "lista", subir: true });
  assert.deepEqual(resolverModoMesa({ servidor: undefined, local: null }), { modo: "asistente", subir: false });
  assert.deepEqual(resolverModoMesa({ servidor: "raro", local: "raro" }), { modo: "asistente", subir: false });
});
