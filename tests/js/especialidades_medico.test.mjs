// node tests/js/especialidades_medico.test.mjs
import assert from "node:assert/strict";
import {
  claveEspecialidad, itemsDesdeMedico, asegurarPrincipal, marcarPrincipal, agregarFila, quitarFila, cambiarFila,
  validarEspecialidades, principalDe, datosParaGuardar, textoBusquedaEspecialidades, especialidadesParaMostrar, MAX_ESPECIALIDADES,
} from "../../src/utils/especialidadesMedico.js";

let n = 0;
const t = (nombre, fn) => { fn(); n++; console.log("  ok  " + nombre); };

t("clave de comparación: sin tildes, mayúsculas ni espacios dobles", () => {
  assert.equal(claveEspecialidad("  GINECOLOGÍA  "), "ginecologia");
  assert.equal(claveEspecialidad("Medicina   General"), "medicina general");
  assert.equal(claveEspecialidad(null), "");
});

t("la lista sale del médico del servidor, o de los campos antiguos si no trae lista", () => {
  const nuevo = itemsDesdeMedico({ especialidades: [{ especialidad: "Ginecología", rne: "047057", es_principal: true }, { especialidad: "Medicina General", rne: "", es_principal: false }] });
  assert.deepEqual(nuevo.map((i) => [i.especialidad, i.es_principal]), [["Ginecología", true], ["Medicina General", false]]);
  const viejo = itemsDesdeMedico({ especialidad: "Pediatría", rne: "123" });
  assert.deepEqual(viejo, [{ especialidad: "Pediatría", rne: "123", es_principal: true }]);
  assert.deepEqual(itemsDesdeMedico({}), [{ especialidad: "", rne: "", es_principal: true }], "médico sin especialidad: una fila vacía lista para llenar");
  assert.equal(itemsDesdeMedico({ especialidades: [{ especialidad: "A" }, { especialidad: "B" }] })[0].es_principal, true, "sin marcar: la primera");
});

t("siempre hay una sola principal; quitar la principal pasa la marca a otra; nunca queda la lista vacía", () => {
  const base = [{ especialidad: "A", rne: "", es_principal: true }, { especialidad: "B", rne: "", es_principal: false }, { especialidad: "C", rne: "", es_principal: false }];
  assert.deepEqual(marcarPrincipal(base, 2).map((i) => i.es_principal), [false, false, true]);
  const sinA = quitarFila(base, 0);
  assert.deepEqual(sinA.map((i) => [i.especialidad, i.es_principal]), [["B", true], ["C", false]], "la primera que queda es la principal");
  assert.deepEqual(quitarFila(base, 1).map((i) => i.es_principal), [true, false]);
  assert.equal(quitarFila([base[0]], 0).length, 1, "no se puede quitar la única");
  assert.deepEqual(asegurarPrincipal([{ especialidad: "X", es_principal: true }, { especialidad: "Y", es_principal: true }]).map((i) => i.es_principal), [true, false]);
  assert.deepEqual(asegurarPrincipal([]), []);
});

t("agregar filas (con tope) y editar una fila", () => {
  let items = [{ especialidad: "A", rne: "", es_principal: true }];
  items = agregarFila(items);
  assert.equal(items.length, 2);
  assert.equal(items[1].es_principal, false);
  while (items.length < MAX_ESPECIALIDADES) items = agregarFila(items);
  assert.equal(agregarFila(items).length, MAX_ESPECIALIDADES, "no pasa del máximo");
  assert.equal(agregarFila([])[0].es_principal, true, "la primera fila es la principal");
  assert.equal(cambiarFila([{ especialidad: "A", rne: "" }, { especialidad: "B", rne: "" }], 1, { rne: "99" })[1].rne, "99");
});

t("validación igual que el servidor", () => {
  assert.equal(validarEspecialidades([{ especialidad: "A", rne: "" }]), "");
  assert.equal(validarEspecialidades([{ especialidad: "  ", rne: "" }]), "Indica al menos una especialidad");
  assert.equal(validarEspecialidades([]), "Indica al menos una especialidad");
  assert.match(validarEspecialidades([{ especialidad: "Ginecología" }, { especialidad: "GINECOLOGIA" }]), /repetida/);
  assert.match(validarEspecialidades([{ especialidad: "A", rne: "ab-1" }]), /R\.N\.E\. inválido/);
  assert.match(validarEspecialidades([{ especialidad: "A", rne: "1".repeat(21) }]), /R\.N\.E\. inválido/);
  assert.equal(validarEspecialidades([{ especialidad: "A" }, { especialidad: "" }]), "", "una fila vacía de más no estorba");
});

t("lo que se envía: lista limpia y la principal también como especialidad y rne", () => {
  const d = datosParaGuardar([
    { especialidad: "  Medicina   General ", rne: "", es_principal: false },
    { especialidad: "Ginecología", rne: " 047057 ", es_principal: true },
    { especialidad: "", rne: "", es_principal: false },
  ]);
  assert.deepEqual(d.especialidades.map((i) => [i.especialidad, i.rne, i.es_principal]), [["Medicina General", "", false], ["Ginecología", "047057", true]]);
  assert.equal(d.especialidad, "Ginecología");
  assert.equal(d.rne, "047057");
  assert.deepEqual(principalDe([{ especialidad: "", es_principal: true }, { especialidad: "B", rne: "9" }]), { especialidad: "B", rne: "9" });
  assert.deepEqual(datosParaGuardar([]), { especialidades: [], especialidad: "", rne: "" });
});

t("buscar y mostrar: todas las especialidades, la principal primero", () => {
  const m = { especialidad: "Ginecología", especialidades: [{ especialidad: "Medicina General", es_principal: false }, { especialidad: "Ginecología", es_principal: true }] };
  assert.ok(textoBusquedaEspecialidades(m).includes("medicina general"));
  assert.ok(textoBusquedaEspecialidades(m).includes("ginecología"));
  assert.ok(textoBusquedaEspecialidades({ especialidad: "Pediatría" }).includes("pediatría"), "médico sin lista");
  assert.deepEqual(especialidadesParaMostrar(m).map((i) => i.especialidad), ["Ginecología", "Medicina General"]);
});

console.log(`\n${n} pruebas pasaron`);
