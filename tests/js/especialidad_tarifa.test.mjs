// node tests/js/especialidad_tarifa.test.mjs
import assert from "node:assert/strict";
import {
  especialidadesDelMedico, medicoTieneEspecialidad, medicosParaTarifa, opcionesEspecialidadTarifa, especialidadValidaPara,
  elegirTarifaConsulta, etiquetaEspecialidadTarifa, resolverTarifaSeleccionada, opcionesAgregablesTarifa, esEspecialidadAgregable, consultasSinEspecialidadAmbiguas,
} from "../../src/utils/especialidadTarifa.js";
import { construirTarifasConsulta } from "../../src/utils/tarifasConsulta.js";

let n = 0;
const t = (nombre, fn) => { fn(); n++; console.log("  ok  " + nombre); };

const doble = { id: 1, nombre: "Ana", especialidad: "Medicina General", especialidades: [{ especialidad: "Medicina General", es_principal: true }, { especialidad: "Ginecología" }] };
const gine = { id: 2, nombre: "Luis", especialidad: "GINECOLOGÍA" }; // médico antiguo, sin lista
const pedia = { id: 3, nombre: "Eva", especialidad: "Pediatría", especialidades: [{ especialidad: "Pediatría", es_principal: true }] };
const todos = [doble, gine, pedia];

t("especialidades del médico: su lista o, si no la trae, la de siempre", () => {
  assert.deepEqual(especialidadesDelMedico(doble), ["Medicina General", "Ginecología"]);
  assert.deepEqual(especialidadesDelMedico(gine), ["GINECOLOGÍA"]);
  assert.deepEqual(especialidadesDelMedico({}), []);
  assert.equal(medicoTieneEspecialidad(doble, "ginecologia"), true, "sin distinguir tildes ni mayúsculas");
  assert.equal(medicoTieneEspecialidad(pedia, "Ginecología"), false);
  assert.equal(medicoTieneEspecialidad(pedia, ""), true, "sin especialidad pedida, cualquiera");
});

t("una tarifa con especialidad solo ofrece a los médicos que la tienen; sin especialidad ofrece a todos", () => {
  assert.deepEqual(medicosParaTarifa({ especialidad: "Ginecología" }, todos).map((m) => m.id), [1, 2], "la doble y el antiguo");
  assert.deepEqual(medicosParaTarifa({ especialidad: "Medicina General" }, todos).map((m) => m.id), [1]);
  assert.deepEqual(medicosParaTarifa({ especialidad: null }, todos).map((m) => m.id), [1, 2, 3]);
  assert.deepEqual(medicosParaTarifa({}, null), []);
  assert.deepEqual(medicosParaTarifa({ especialidad: "Cardiología" }, todos), []);
});

t("opciones de especialidad en Gestión de Tarifas: las del médico elegido o todas las de la clínica", () => {
  assert.deepEqual(opcionesEspecialidadTarifa(1, todos), ["Ginecología", "Medicina General"]);
  const gen = opcionesEspecialidadTarifa("general", todos);
  assert.equal(gen.length, 3, "Ginecología y GINECOLOGÍA cuentan como una sola");
  assert.deepEqual(opcionesEspecialidadTarifa(999, todos), gen, "médico desconocido: como general");
  assert.equal(especialidadValidaPara(3, todos, "Ginecología"), "", "al cambiar a un médico que no la tiene, se limpia");
  assert.equal(especialidadValidaPara(1, todos, "Ginecología"), "Ginecología");
  assert.equal(especialidadValidaPara(1, todos, ""), "");
});

t("agenda: la tarifa de la especialidad con la que se atiende; si no hay, la de siempre", () => {
  const tarifas = [
    { id: 10, servicio_tipo: "consulta", activo: 1, medico_id: 1, descripcion: "Consulta (propia de Ana)" },
    { id: 11, servicio_tipo: "consulta", activo: 1, medico_id: null, descripcion: "Consulta general sin especialidad" },
    { id: 12, servicio_tipo: "consulta", activo: 1, medico_id: null, especialidad: "Ginecología", descripcion: "Consulta Ginecología" },
    { id: 13, servicio_tipo: "consulta", activo: 1, medico_id: 1, especialidad: "Ginecología", descripcion: "Consulta Ginecología de Ana" },
    { id: 14, servicio_tipo: "consulta", activo: 0, medico_id: 1, especialidad: "Ginecología", descripcion: "inactiva" },
    { id: 15, servicio_tipo: "ecografia", activo: 1, medico_id: null, especialidad: "Ginecología" },
  ];
  assert.equal(elegirTarifaConsulta(tarifas, 1, "Ginecología").id, 13, "la propia del médico con esa especialidad");
  assert.equal(elegirTarifaConsulta(tarifas, 2, "ginecologia").id, 12, "sin propia: la general de esa especialidad");
  assert.equal(elegirTarifaConsulta(tarifas, 1, "").id, 10, "sin especialidad: como siempre, la propia del médico");
  assert.equal(elegirTarifaConsulta(tarifas, 2, "").id, 11, "sin propia ni especialidad: la general");
  assert.equal(elegirTarifaConsulta(tarifas, 1, "Medicina General").id, 10, "especialidad sin tarifa propia: cae a la de siempre");
  assert.equal(elegirTarifaConsulta([], 1, "x"), null);
  assert.equal(elegirTarifaConsulta(null, 1, ""), null);
});

t("etiqueta de la especialidad de la tarifa", () => {
  assert.equal(etiquetaEspecialidadTarifa({ especialidad: "Ginecología" }), "Especialidad: Ginecología");
  assert.equal(etiquetaEspecialidadTarifa({ especialidad: null }), "");
});

t("agendar: una tarifa general con especialidad solo se expande a los médicos que la tienen", () => {
  const tarifas = [
    { id: 20, servicio_tipo: "consulta", activo: 1, medico_id: null, descripcion: "Consulta Ginecología", especialidad: "Ginecología" },
    { id: 21, servicio_tipo: "consulta", activo: 1, medico_id: null, descripcion: "Consulta Medicina General", especialidad: "Medicina General" },
    { id: 22, servicio_tipo: "consulta", activo: 1, medico_id: null, descripcion: "Consulta general sin especialidad" },
  ];
  const r = construirTarifasConsulta(tarifas, todos);
  const por = (id) => r.filter((x) => x.id === id).map((x) => x.medico_id).sort();
  assert.deepEqual(por(20), [1, 2], "ginecología: la doble y el antiguo");
  assert.deepEqual(por(21), [1], "medicina general: solo la doble");
  assert.deepEqual(por(22), [1, 2, 3], "sin especialidad: todos, como siempre");
  assert.equal(r.find((x) => x.id === 20 && x.medico_id === 1).especialidad, "Ginecología", "la especialidad viaja en la tarifa expandida");
  assert.equal(r.filter((x) => x.medico_id === 1).length, 3, "el médico de dos especialidades aparece con sus dos tarifas y la general");
});

t("agendar: la consulta elegida en la lista (médico + tarifa) manda sobre la primera del médico", () => {
  // Caso real: el mismo médico con dos consultas de precio distinto
  const tarifas = [
    { id: 30, servicio_tipo: "consulta", activo: 1, medico_id: 7, descripcion: "CONSULTA GINECOLOGICA", precio_particular: 100 },
    { id: 31, servicio_tipo: "consulta", activo: 1, medico_id: 7, descripcion: "MEDICINA GENERAL", precio_particular: 50 },
  ];
  assert.equal(resolverTarifaSeleccionada(tarifas, 7, "31", "").precio_particular, 50, "eligió Medicina General: S/ 50");
  assert.equal(resolverTarifaSeleccionada(tarifas, 7, "30", "").precio_particular, 100);
  assert.equal(resolverTarifaSeleccionada(tarifas, 7, "", "").id, 30, "sin elegir una entrada: la primera, como siempre");
  assert.equal(resolverTarifaSeleccionada(tarifas, 8, "31", ""), null, "la tarifa elegida de otro médico no vale");
  assert.equal(resolverTarifaSeleccionada([{ ...tarifas[1], activo: 0 }, tarifas[0]], 7, "31", "").id, 30, "una tarifa inactiva no se usa");
  const conEsp = [{ ...tarifas[0], especialidad: "Ginecología" }, { ...tarifas[1], especialidad: "Medicina General" }];
  assert.equal(resolverTarifaSeleccionada(conEsp, 7, "", "Medicina General").id, 31, "sin entrada elegida, decide la especialidad");
  assert.equal(resolverTarifaSeleccionada(null, 7, "31", ""), null);
});

t("Gestión de Tarifas: se pueden elegir especialidades de la clínica que el médico aún no tiene (se le agregan al guardar)", () => {
  // Caso real: médico solo ginecólogo; en la clínica existe Medicina General (la tiene otro médico)
  const gineco = { id: 5, nombre: "Pagan", especialidad: "GINECOLOGO OBSTETRA" };
  const general = { id: 6, nombre: "Ana", especialidad: "MEDICINA GENERAL" };
  const medicos = [gineco, general, pedia];
  assert.deepEqual(opcionesAgregablesTarifa(5, medicos), ["MEDICINA GENERAL", "Pediatría"], "las de la clínica que no tiene");
  assert.deepEqual(opcionesAgregablesTarifa(5, [gineco, { ...general, especialidades: [{ especialidad: "MEDICINA GENERAL" }, { especialidad: "GINECOLOGO OBSTETRA" }] }]), ["MEDICINA GENERAL"], "no repite las que ya tiene aunque cambien tildes o mayúsculas");
  assert.deepEqual(opcionesAgregablesTarifa("general", medicos), [], "en una tarifa general no hay nada que agregar");
  assert.deepEqual(opcionesAgregablesTarifa("", medicos), []);
  assert.equal(esEspecialidadAgregable(5, medicos, "medicina general"), true);
  assert.equal(esEspecialidadAgregable(5, medicos, "GINECOLOGO OBSTETRA"), false, "una propia no se agrega");
  assert.equal(esEspecialidadAgregable(5, medicos, ""), false);
  assert.equal(esEspecialidadAgregable(5, medicos, "Cardiología"), false, "una que no existe en la clínica no se puede agregar así");
});

t("Gestión de Tarifas avisa de las consultas sin especialidad de un médico con varias consultas", () => {
  const tarifas = [
    { id: 1, servicio_tipo: "consulta", activo: 1, medico_id: 7, especialidad: "Ginecología" },
    { id: 2, servicio_tipo: "consulta", activo: 1, medico_id: 7, especialidad: null },                // ambigua: la HC usaría la principal
    { id: 3, servicio_tipo: "consulta", activo: 1, medico_id: 8, especialidad: null },                // un solo médico con una sola consulta: normal
    { id: 4, servicio_tipo: "consulta", activo: 1, medico_id: null, especialidad: null },             // general: no aplica
    { id: 5, servicio_tipo: "consulta", activo: 0, medico_id: 9, especialidad: null },
    { id: 6, servicio_tipo: "consulta", activo: 1, medico_id: 9, especialidad: "" },                  // la otra de 9 está inactiva: no es ambigua
    { id: 7, servicio_tipo: "ecografia", activo: 1, medico_id: 7, especialidad: null },
  ];
  assert.deepEqual([...consultasSinEspecialidadAmbiguas(tarifas)], [2]);
  assert.equal(consultasSinEspecialidadAmbiguas(null).size, 0);
  assert.deepEqual([...consultasSinEspecialidadAmbiguas([{ id: 1, servicio_tipo: "consulta", activo: 1, medico_id: 7 }, { id: 2, servicio_tipo: "consulta", activo: 1, medico_id: 7 }])].sort(), [1, 2], "dos consultas sin especialidad: ambas");
});

console.log(`\n${n} pruebas pasaron`);
