import test from "node:test";
import assert from "node:assert/strict";
import { slotAdicionalYaAutorizado } from "../../src/utils/agendaGuardCotizacion.js";

const consultaAprobada = {
  serviceType: "consulta", medicoId: 7, fechaProgramada: "2031-01-15", horaProgramada: "10:30",
  description: "Consulta · Adicional autorizado", adicionalAutorizado: true,
};

test("el mismo médico, fecha y hora ya autorizados como adicional no se vuelven a preguntar", () => {
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 7, fecha: "2031-01-15", hora: "10:30" }, [consultaAprobada]), true);
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 7, fecha: "2031-01-15", hora: "10:30:00" }, [consultaAprobada]), true, "acepta segundos");
});

test("otro horario, otro médico u otro día vuelven a preguntar", () => {
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 7, fecha: "2031-01-15", hora: "11:00" }, [consultaAprobada]), false);
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 8, fecha: "2031-01-15", hora: "10:30" }, [consultaAprobada]), false);
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 7, fecha: "2031-01-16", hora: "10:30" }, [consultaAprobada]), false);
});

test("un servicio del carrito en ese horario que NO fue autorizado como adicional no cuenta", () => {
  const regular = { ...consultaAprobada, description: "Consulta", adicionalAutorizado: false };
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 7, fecha: "2031-01-15", hora: "10:30" }, [regular]), false);
});

test("reconoce la autorización por el texto de la descripción o la observación (carritos y cotizaciones anteriores)", () => {
  const porTexto = { medicoId: 7, fechaProgramada: "2031-01-15", horaProgramada: "10:30", description: "Ecografía · Adicional autorizado" };
  const porObs = { medico_id: 7, fecha_programada: "2031-01-15", hora_programada: "10:30", observacion_programacion: "Adicional autorizado por recepción" };
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 7, fecha: "2031-01-15", hora: "10:30" }, [porTexto]), true);
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 7, fecha: "2031-01-15", hora: "10:30" }, [porObs]), true);
});

test("entradas incompletas o carrito vacío no autorizan nada", () => {
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 0, fecha: "2031-01-15", hora: "10:30" }, [consultaAprobada]), false);
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 7, fecha: "2031-01-15", hora: "10:30" }, []), false);
  assert.equal(slotAdicionalYaAutorizado({ medicoId: 7, fecha: "2031-01-15", hora: "10:30" }, null), false);
});

import { consultaDelMomentoEnCarrito } from "../../src/utils/agendaGuardCotizacion.js";

const consultaEspontanea = { serviceType: "consulta", consultaTipoConsulta: "espontanea", medicoId: 7, fechaProgramada: "2031-01-15", horaProgramada: "16:14" };

test("atención del momento: consulta espontánea del mismo médico y fecha cubre a los demás servicios", () => {
  assert.equal(consultaDelMomentoEnCarrito({ medicoId: 7, fecha: "2031-01-15", hora: "16:15" }, [consultaEspontanea]), true);
  assert.equal(consultaDelMomentoEnCarrito({ medicoId: 7, fecha: "2031-01-15", hora: "16:15" }, [{ ...consultaEspontanea, consultaTipoConsulta: "reservada_sin_turno" }]), true);
});

test("atención del momento: otro médico, otra fecha o una consulta programada no la cubren", () => {
  assert.equal(consultaDelMomentoEnCarrito({ medicoId: 8, fecha: "2031-01-15", hora: "16:15" }, [consultaEspontanea]), false);
  assert.equal(consultaDelMomentoEnCarrito({ medicoId: 7, fecha: "2031-01-16", hora: "16:15" }, [consultaEspontanea]), false);
  assert.equal(consultaDelMomentoEnCarrito({ medicoId: 7, fecha: "2031-01-15", hora: "16:15" }, [{ ...consultaEspontanea, consultaTipoConsulta: "programada" }]), false);
  assert.equal(consultaDelMomentoEnCarrito({ medicoId: 7, fecha: "2031-01-15", hora: "16:15" }, []), false);
});
