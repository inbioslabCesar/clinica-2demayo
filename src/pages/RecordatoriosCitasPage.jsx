import LlegadaBadge from "../components/LlegadaBadge";
import HospitalizadoBadge from "../components/HospitalizadoBadge";
import { fetchConfigSingleton, getCachedOrdenLlegada } from "../config/config";
import AvatarMedico from "../components/medico/AvatarMedico";
import { Fragment, useEffect, useMemo, useRef, useState } from "react";
import { useNavigate } from "react-router-dom";
import { authFetch } from "../utils/apiClient";
import Swal from "sweetalert2";
import QuickAccessNav from "../components/comunes/QuickAccessNav";
import ReservaRapida from "../components/agenda/ReservaRapida";
import { renderizarPlantilla, clavePlantillaPorServicio } from "../utils/plantillasWhatsApp";
import { REEVALUACION_BADGE_CLASSES, addDaysYmd, formatReevaluacionCuando, limaYmd } from "../utils/reevaluacion";

const ESTADOS_GESTION = [
  { value: "", label: "Todos" },
  { value: "pendiente", label: "Pendiente" },
  { value: "contactado", label: "Contactado" },
  { value: "confirmado", label: "Confirmado" },
  { value: "no_contesta", label: "No contesta" },
  { value: "reprogramar", label: "Reprogramar" },
  { value: "cancelado", label: "Cancelado" },
];

const ORDER_STORAGE_KEY = "recordatorios_citas_orden_v1";
const ROWS_STORAGE_KEY = "recordatorios_citas_rows_v1";


function formatFecha(fecha) {
  if (!fecha) return "-";
  const d = new Date(`${fecha}T00:00:00`);
  if (Number.isNaN(d.getTime())) return fecha;
  return d.toLocaleDateString("es-PE", {
    day: "2-digit",
    month: "2-digit",
    year: "numeric",
  });
}

function formatFechaHora(fecha, hora) {
  if (!fecha) return "-";
  const hh = String(hora || "").slice(0, 5);
  return `${formatFecha(fecha)} ${hh || ""}`.trim();
}

function normalizePhoneForWa(value) {
  const digits = String(value || "").replace(/\D+/g, "").trim();
  if (!digits) return "";
  if (digits.startsWith("51") && digits.length >= 11) return digits;
  if (digits.length === 9) return `51${digits}`;
  return digits;
}

function getLimaDateYmd() {
  const now = new Date();
  const parts = new Intl.DateTimeFormat("en-CA", {
    timeZone: "America/Lima",
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
  }).formatToParts(now);
  const y = parts.find((p) => p.type === "year")?.value;
  const m = parts.find((p) => p.type === "month")?.value;
  const d = parts.find((p) => p.type === "day")?.value;
  return `${y}-${m}-${d}`;
}

function horaHm(value) {
  return String(value || "").slice(0, 5);
}

function disponibilidadPagoLabel(cita) {
  const cotId = Number(cita?.cotizacion_id || 0);
  const saldo = Number(cita?.saldo_pendiente || 0);
  const estado = String(cita?.cotizacion_estado || "").toLowerCase();

  if (cita?.origen === "reevaluacion") return "Sin costo (control)";
  if (estado === "exonerada") return "Sin cobro (exonerada)";
  if (cotId <= 0) return "Sin orden";
  if (saldo > 0) return estado === "parcial" ? "Parcial" : "Falta cancelar";
  if (["pagado", "pagada", "control"].includes(estado)) return "Pagado";
  return "Sin saldo";
}

function disponibilidadPagoBadge(cita) {
  const cotId = Number(cita?.cotizacion_id || 0);
  const saldo = Number(cita?.saldo_pendiente || 0);
  const estado = String(cita?.cotizacion_estado || "").toLowerCase();
  const saldoRepetido = Boolean(cita?._saldo_repetido_cotizacion);

  if (cita?.origen === "reevaluacion") return "border-emerald-300 bg-emerald-50 text-emerald-700";
  if (estado === "exonerada") return "border-fuchsia-300 bg-fuchsia-100 text-fuchsia-800";
  if (cotId <= 0) return "border-slate-300 bg-slate-100 text-slate-700";
  if (saldo > 0 && saldoRepetido) return "border-amber-300 bg-amber-50 text-amber-800";
  if (saldo > 0) return "border-rose-300 bg-rose-100 text-rose-700";
  if (["pagado", "pagada", "control"].includes(estado)) return "border-emerald-300 bg-emerald-100 text-emerald-700";
  return "border-slate-300 bg-slate-100 text-slate-700";
}

function diasParaCita(fecha) {
  if (!fecha) return null;
  const hoy = new Date();
  hoy.setHours(0, 0, 0, 0);
  const target = new Date(`${fecha}T00:00:00`);
  if (Number.isNaN(target.getTime())) return null;
  const ms = target.getTime() - hoy.getTime();
  return Math.floor(ms / 86400000);
}

function estadoLabel(estado) {
  switch (estado) {
    case "contactado":
      return "Contactado";
    case "confirmado":
      return "Confirmado";
    case "no_contesta":
      return "No contesta";
    case "reprogramar":
      return "Reprogramar";
    case "cancelado":
      return "Cancelado";
    default:
      return "Pendiente";
  }
}

const ESTADO_PRINCIPAL_CLS = {
  atencion: "border-violet-300 bg-violet-100 text-violet-800",
  sala: "border-rose-300 bg-rose-100 text-rose-800",
  confirmado: "border-emerald-300 bg-emerald-100 text-emerald-800",
  reprogramar: "border-fuchsia-300 bg-fuchsia-100 text-fuchsia-800",
  neutro: "border-slate-300 bg-slate-100 text-slate-700",
  alerta: "border-amber-300 bg-amber-100 text-amber-800",
  cancelado: "border-rose-300 bg-rose-100 text-rose-700",
};

// Un solo estado principal por fila: dónde está el paciente > si confirmó > pendiente de contactar.
function estadoPrincipalItem(item, colaEstado) {
  const cola = String(colaEstado || "").toLowerCase();
  const gestion = String(item?.estado_gestion || "pendiente").toLowerCase();
  if (cola === "en_atencion") return { tipo: "estado", texto: "🟣 En atención", cls: ESTADO_PRINCIPAL_CLS.atencion };
  if (cola === "llamando") return { tipo: "estado", texto: "🔔 Llamando al paciente", cls: ESTADO_PRINCIPAL_CLS.sala };
  if (cola === "en_sala") return { tipo: "estado", texto: "🔴 En sala", cls: ESTADO_PRINCIPAL_CLS.sala };
  if (cola === "retirado") return { tipo: "estado", texto: "Se retiró", cls: ESTADO_PRINCIPAL_CLS.neutro };
  if (item?.llegada_en || cola === "llego") {
    return item?.llegada_en ? { tipo: "llegada" } : { tipo: "estado", texto: "🟢 Llegó", cls: ESTADO_PRINCIPAL_CLS.confirmado };
  }
  // Cita de hoy sin llegada: "Por llegar HH:MM" o "Atrasada N min" (la llegada la marca solo recepción).
  const fechaItem = String(item?.fecha || "").slice(0, 10);
  const horaItem = String(item?.hora || "").slice(0, 5);
  const hoyLocal = new Date().toLocaleDateString("en-CA");
  if (item?.llegada_clave && fechaItem === hoyLocal && /^\d{2}:\d{2}$/.test(horaItem)) {
    const ahora = new Date();
    const minutosAhora = ahora.getHours() * 60 + ahora.getMinutes();
    const minutosCita = Number(horaItem.slice(0, 2)) * 60 + Number(horaItem.slice(3, 5));
    const atraso = minutosAhora - minutosCita;
    if (atraso > 10) return { tipo: "estado", texto: `⏰ Atrasada ${atraso} min (era ${horaItem})`, cls: ESTADO_PRINCIPAL_CLS.reprogramar };
    return { tipo: "estado", texto: `⏳ Por llegar ${horaItem}`, cls: ESTADO_PRINCIPAL_CLS.neutro };
  }
  if (gestion === "confirmado") return { tipo: "estado", texto: "✅ Confirmó asistencia", cls: ESTADO_PRINCIPAL_CLS.confirmado };
  if (gestion === "reprogramar") return { tipo: "estado", texto: "🔁 Por reprogramar", cls: ESTADO_PRINCIPAL_CLS.reprogramar };
  if (gestion === "cancelado") return { tipo: "estado", texto: "Cancelado", cls: ESTADO_PRINCIPAL_CLS.cancelado };
  if (gestion === "no_contesta") return { tipo: "estado", texto: "⚪ No contesta", cls: ESTADO_PRINCIPAL_CLS.neutro };
  if (gestion === "contactado") return { tipo: "estado", texto: "📞 Contactado", cls: ESTADO_PRINCIPAL_CLS.alerta };
  return { tipo: "estado", texto: "📞 Por confirmar", cls: ESTADO_PRINCIPAL_CLS.alerta };
}



function colaPrioridadLabel(prioridad) {
  const p = String(prioridad || "").toLowerCase().trim();
  if (p === "adulto_mayor") return "Adulto mayor";
  if (p === "nino") return "Niño";
  if (p === "embarazada") return "Embarazada";
  if (p === "urgente") return "Urgente";
  return "Normal";
}

function colaPrioridadBadge(prioridad) {
  const p = String(prioridad || "").toLowerCase().trim();
  if (p === "urgente") return "bg-rose-100 text-rose-700 border-rose-200";
  if (p === "embarazada") return "bg-fuchsia-100 text-fuchsia-700 border-fuchsia-200";
  if (p === "nino") return "bg-cyan-100 text-cyan-700 border-cyan-200";
  if (p === "adulto_mayor") return "bg-orange-100 text-orange-700 border-orange-200";
  return "bg-slate-100 text-slate-700 border-slate-200";
}








function consultaAtendidaEnHC(item) {
  return Number(item?.hc_tiene_registro || 0) === 1;
}

function esRecordatorioFaltaCancelar(item) {
  return String(item?.recordatorio_tipo || "") === "falta_cancelar";
}

function esRecordatorioReevaluacion(item) {
  return String(item?.recordatorio_tipo || "") === "reevaluacion";
}

function esRecordatorioAgendaServicio(item) {
  return String(item?.origen_consulta || "") === "agenda_servicio" && Number(item?.cotizacion_id || 0) > 0;
}

function compararFechaHoraItem(a, b) {
  const fa = `${String(a?.fecha || "")} ${String(a?.hora || "").slice(0, 5)}`;
  const fb = `${String(b?.fecha || "")} ${String(b?.hora || "").slice(0, 5)}`;
  return fa.localeCompare(fb);
}

function parseFechaHora(item) {
  const fecha = String(item?.fecha || "").trim();
  const hora = String(item?.hora || "").trim().slice(0, 5) || "00:00";
  if (!fecha) return null;
  const d = new Date(`${fecha}T${hora}:00`);
  if (Number.isNaN(d.getTime())) return null;
  return d;
}

function minutosDistancia(a, b) {
  const da = parseFechaHora(a);
  const db = parseFechaHora(b);
  if (!da || !db) return Number.POSITIVE_INFINITY;
  return Math.abs(da.getTime() - db.getTime()) / 60000;
}

function servicioTokensDesdeItem(item) {
  const raw = String(item?.servicios_label || "").trim();
  if (raw) {
    return raw
      .split("+")
      .map((part) => part.trim())
      .filter((part) => part && !["paquete", "perfil"].includes(part.toLowerCase()));
  }
  const fallback = String(tipoServicioLabel(item)).trim();
  return fallback ? [fallback] : [];
}

function consolidarPagoGrupo(agendas, cotizacionReferencia = 0) {
  const listaRaw = Array.isArray(agendas) ? agendas : [];
  const cotRef = Number(cotizacionReferencia || 0);
  const listaFiltrada = cotRef > 0
    ? listaRaw.filter((item) => {
        const cotId = Number(item?.cotizacion_id || 0);
        const cotGrupoId = Number(item?.cotizacion_grupo_id || cotId || 0);
        return cotId === cotRef || cotGrupoId === cotRef || cotId <= 0;
      })
    : listaRaw;
  const lista = listaFiltrada.length > 0 ? listaFiltrada : listaRaw;
  const conCobro = lista.filter((item) => Number(item?.cotizacion_id || 0) > 0 || Number(item?.saldo_pendiente || 0) > 0 || ["pagado", "pagada", "control"].includes(String(item?.cotizacion_estado || "").toLowerCase()));
  const porCotizacion = new Map();
  for (const item of conCobro) {
    const cotId = Number(item?.cotizacion_id || 0);
    const key = cotId > 0 ? `cot-${cotId}` : `tmp-${porCotizacion.size + 1}`;
    if (!porCotizacion.has(key)) {
      porCotizacion.set(key, item);
    }
  }
  const cotizacionesUnicas = Array.from(porCotizacion.values());
  const grupoBaseId = cotRef > 0
    ? cotRef
    : Number(
        cotizacionesUnicas.find((item) => Number(item?.cotizacion_grupo_id || 0) > 0)?.cotizacion_grupo_id || 0
      );
  const baseGrupo = grupoBaseId > 0
    ? cotizacionesUnicas.find((item) => Number(item?.cotizacion_id || 0) === grupoBaseId) || null
    : null;
  const saldoPositivo = cotizacionesUnicas.find((item) => Number(item?.saldo_pendiente || 0) > 0) || null;
  const pagado = cotizacionesUnicas.find((item) => ["pagado", "pagada", "control"].includes(String(item?.cotizacion_estado || "").toLowerCase()) && Number(item?.saldo_pendiente || 0) <= 0) || null;
  const conCotizacion = cotizacionesUnicas.find((item) => Number(item?.cotizacion_id || 0) > 0) || null;
  const haySaldoPendiente = cotizacionesUnicas.some((item) => Number(item?.saldo_pendiente || 0) > 0);
  const hayPagado = cotizacionesUnicas.some((item) => ["pagado", "pagada", "control"].includes(String(item?.cotizacion_estado || "").toLowerCase()) && Number(item?.saldo_pendiente || 0) <= 0);
  const saldoTotalGrupo = cotizacionesUnicas.reduce((acc, item) => acc + Math.max(0, Number(item?.saldo_pendiente || 0)), 0);

  if (haySaldoPendiente && hayPagado) {
    return {
      saldo_pendiente: saldoTotalGrupo > 0 ? saldoTotalGrupo : Number(saldoPositivo?.saldo_pendiente || 0),
      cotizacion_estado: "parcial",
      cotizacion_id: Number(baseGrupo?.cotizacion_id || saldoPositivo?.cotizacion_id || conCotizacion?.cotizacion_id || 0),
    };
  }

  if (saldoPositivo) {
    return {
      saldo_pendiente: saldoTotalGrupo > 0 ? saldoTotalGrupo : Number(saldoPositivo.saldo_pendiente || 0),
      cotizacion_estado: String(saldoPositivo.cotizacion_estado || "").toLowerCase(),
      cotizacion_id: Number(saldoPositivo.cotizacion_id || 0),
    };
  }

  if (baseGrupo) {
    return {
      saldo_pendiente: Number(baseGrupo.saldo_pendiente || 0),
      cotizacion_estado: String(baseGrupo.cotizacion_estado || "").toLowerCase(),
      cotizacion_id: Number(baseGrupo.cotizacion_id || 0),
    };
  }

  if (pagado) {
    return {
      saldo_pendiente: 0,
      cotizacion_estado: String(pagado.cotizacion_estado || "pagado").toLowerCase(),
      cotizacion_id: Number(pagado.cotizacion_id || 0),
    };
  }

  if (conCotizacion) {
    return {
      saldo_pendiente: Number(conCotizacion.saldo_pendiente || 0),
      cotizacion_estado: String(conCotizacion.cotizacion_estado || "").toLowerCase(),
      cotizacion_id: Number(conCotizacion.cotizacion_id || 0),
    };
  }

  return {
    saldo_pendiente: 0,
    cotizacion_estado: "",
    cotizacion_id: 0,
  };
}

function agruparRecordatoriosAgendaServicio(items) {
  const grupos = new Map();
  const salida = [];

  for (const item of Array.isArray(items) ? items : []) {
    if (!esRecordatorioAgendaServicio(item)) {
      salida.push({ ...item });
      continue;
    }

    const cotizacionGrupoId = Number(item.cotizacion_grupo_id || item.cotizacion_id || 0);
    const key = `cotizacion-grupo-${cotizacionGrupoId > 0 ? cotizacionGrupoId : Number(item.cotizacion_id || 0)}`;
    const existente = grupos.get(key);
    if (!existente) {
      const base = { ...item, _agenda_items: [{ ...item }] };
      grupos.set(key, base);
      salida.push(base);
      continue;
    }

    existente._agenda_items.push({ ...item });
  }

  // Unir consulta del mismo paciente (origen cotizador, sin cotizacion_id) al paquete
  // cuando cae cercana en tiempo a un grupo agenda_servicio del mismo paciente.
  for (let i = 0; i < salida.length; i += 1) {
    const item = salida[i];
    if (esRecordatorioAgendaServicio(item)) continue;

    const esConsultaCotizador =
      String(item?.servicio_tipo || "").toLowerCase().trim() === "consulta"
      && String(item?.origen_consulta || "") !== "agenda_servicio";

    if (!esConsultaCotizador) continue;

    // Evita mezclar consultas ya cerradas con paquetes agenda pendientes.
    const estadoConsultaItem = String(item?.estado_consulta || "").toLowerCase().trim();
    if (["completada", "atendida", "cancelada", "anulada"].includes(estadoConsultaItem)) {
      continue;
    }

    let mejorGrupo = null;
    let mejorDistancia = Number.POSITIVE_INFINITY;
    let mejorCoincideCotizacion = false;
    let mejorCoincideConsultaRef = false;
    const cotizacionItem = Number(item?.cotizacion_grupo_id || item?.cotizacion_id || 0);
    const consultaRefItem = Number(item?.consulta_id_ref || item?.id || 0);
    for (const candidato of salida) {
      if (!esRecordatorioAgendaServicio(candidato)) continue;
      const mismoPaciente = Number(candidato?.paciente_id || 0) > 0 && Number(candidato?.paciente_id || 0) === Number(item?.paciente_id || 0);
      if (!mismoPaciente) continue;
      const cotizacionCandidato = Number(candidato?.cotizacion_grupo_id || candidato?.cotizacion_id || 0);
      const coincideCotizacion = cotizacionItem > 0 && cotizacionCandidato > 0 && cotizacionItem === cotizacionCandidato;
      const consultaRefCandidato = Number(candidato?.consulta_id_ref || candidato?.id || 0);
      const coincideConsultaRef = consultaRefItem > 0 && consultaRefCandidato > 0 && consultaRefItem === consultaRefCandidato;
      const tienePaquete = String(candidato?.servicios_label || "").includes("+");
      if (!tienePaquete && !coincideCotizacion && !coincideConsultaRef) continue;

      // Si la consulta tiene cotización y es distinta, nunca se fusiona al paquete.
      if (cotizacionItem > 0 && cotizacionCandidato > 0 && !coincideCotizacion && !coincideConsultaRef) {
        continue;
      }

      const distancia = coincideCotizacion ? 0 : minutosDistancia(candidato, item);

      if (coincideCotizacion) {
        mejorGrupo = candidato;
        mejorDistancia = 0;
        mejorCoincideCotizacion = true;
        mejorCoincideConsultaRef = coincideConsultaRef;
        break;
      }

      if (coincideConsultaRef) {
        mejorGrupo = candidato;
        mejorDistancia = 0;
        mejorCoincideConsultaRef = true;
        break;
      }

      if (distancia < mejorDistancia) {
        mejorDistancia = distancia;
        mejorGrupo = candidato;
        mejorCoincideConsultaRef = false;
      }
    }

    // Sin misma cotización, permitir fusión solo en ventana corta para evitar cruces de atenciones.
    if (mejorGrupo && (mejorCoincideCotizacion || mejorCoincideConsultaRef || mejorDistancia <= (12 * 60))) {
      const agendaItems = Array.isArray(mejorGrupo._agenda_items) ? mejorGrupo._agenda_items : [{ ...mejorGrupo }];
      agendaItems.push({ ...item, _fusionado_desde_consulta: true });
      mejorGrupo._agenda_items = agendaItems;
      salida.splice(i, 1);
      i -= 1;
    }
  }

  for (const item of salida) {
    const agendas = Array.isArray(item._agenda_items) ? [...item._agenda_items] : [];
    if (agendas.length <= 1) {
      if (agendas.length === 1) {
        const unico = agendas[0];
        const servicios = servicioTokensDesdeItem(unico);
        item.servicios_label = servicios.join(" + ");
        item.servicios_count = new Set(servicios).size;
      }
      continue;
    }

    agendas.sort(compararFechaHoraItem);
    const agendasReferencia = agendas.filter((ag) => !ag?._fusionado_desde_consulta);
    const agendasBase = agendasReferencia.length > 0 ? agendasReferencia : agendas;
    const agendaInicio = agendasBase[0] || agendas[0] || null;
    const agendaFin = agendasBase[agendasBase.length - 1] || agendas[agendas.length - 1] || null;
    const serviciosTokens = agendas.flatMap(servicioTokensDesdeItem);
    const serviciosUnicos = Array.from(new Set(serviciosTokens));
    const medicosUnicos = Array.from(new Set(agendas.map((ag) => `${String(ag.medico_nombre || "").trim()} ${String(ag.medico_apellido || "").trim()}`.trim()).filter(Boolean)));
    const primerAgendaConMedico = agendas.find((ag) => `${String(ag.medico_nombre || "").trim()} ${String(ag.medico_apellido || "").trim()}`.trim() !== "") || null;
    const fechasUnicas = Array.from(new Set(agendasBase.map((ag) => String(ag.fecha || "").trim()).filter(Boolean)));
    const pagoConsolidado = consolidarPagoGrupo(agendas);
    const correlativosEstables = agendas
      .map((ag) => Number(ag?.correlativo_estable || 0))
      .filter((n) => Number.isFinite(n) && n > 0)
      .sort((a, b) => a - b);

    item.servicio_tipo = "paquete";
    item.servicios_label = serviciosUnicos.join(" + ") || "Paquete";
    item.agendas_count = agendas.length;
    item.servicios_count = serviciosUnicos.length;
    item.fechas_count = fechasUnicas.length;
    item.medico_nombre = medicosUnicos.length > 1 ? "Varios" : (primerAgendaConMedico?.medico_nombre || agendasBase[0]?.medico_nombre || item.medico_nombre || "");
    item.medico_apellido = medicosUnicos.length > 1 ? "médicos" : (primerAgendaConMedico?.medico_apellido || agendasBase[0]?.medico_apellido || item.medico_apellido || "");
    item.fecha = agendaInicio?.fecha || item.fecha || "";
    item.hora = agendaInicio?.hora || item.hora || "";
    item.fecha_fin = agendaFin?.fecha || item.fecha_fin || "";
    item.hora_fin = agendaFin?.hora || item.hora_fin || "";
    item.correlativo_estable = correlativosEstables[0] || Number(item?.correlativo_estable || 0) || null;
    item._pago_grupo = pagoConsolidado;
  }

  return salida;
}

function esConsultaHcProxima(item) {
  return String(item?.origen_consulta || "") === "hc_proxima";
}

function esConsultaReservadaSinTurno(item) {
  return String(item?.origen_consulta || "") === "reservada_sin_turno";
}

function tipoConsultaLabel(item) {
  if (esConsultaReservadaSinTurno(item)) return "Reservada sin turno";
  const tipo = String(item?.tipo_consulta || "").toLowerCase();
  if (tipo === "programada") return "Programada";
  if (tipo === "espontanea") return "Espontanea";
  return tipo ? `${tipo.charAt(0).toUpperCase()}${tipo.slice(1)}` : "Sin tipo";
}

function tipoConsultaBadge(item) {
  if (esConsultaReservadaSinTurno(item)) {
    return "bg-cyan-100 text-cyan-700 border-cyan-200";
  }
  const tipo = String(item?.tipo_consulta || "").toLowerCase();
  if (tipo === "programada") {
    return "bg-sky-100 text-sky-700 border-sky-200";
  }
  if (tipo === "espontanea") {
    return "bg-orange-100 text-orange-700 border-orange-200";
  }
  return "bg-slate-100 text-slate-700 border-slate-200";
}

function tipoServicioLabel(item) {
  const tipo = String(item?.servicio_tipo || "").toLowerCase().trim();
  const serviciosLabel = String(item?.servicios_label || '').trim();
  if (serviciosLabel !== '') return serviciosLabel;
  if (tipo === "rayosx" || tipo === "rayos_x" || tipo === "rayos x") return "Rayos X";
  if (tipo === "ecografia") return "Ecografía";
  if (tipo === "laboratorio") return "Laboratorio";
  if (tipo === "farmacia") return "Farmacia";
  if (tipo === "consulta") return "Consulta";
  if (tipo === "procedimiento") return "Procedimiento";
  if (tipo === "operacion") return "Operación";
  if (tipo === "hospitalizacion") return "Hospitalización";
  return tipo.charAt(0).toUpperCase() + tipo.slice(1);
}

function tipoServicioBadge(item) {
  const tipo = String(item?.servicio_tipo || "").toLowerCase().trim();
  if (tipo === "paquete" || tipo === "perfil") return "bg-violet-100 text-violet-700 border-violet-200";
  if (tipo === "consulta") return "bg-sky-100 text-sky-700 border-sky-200";
  if (tipo === "ecografia") return "bg-violet-100 text-violet-700 border-violet-200";
  if (tipo === "laboratorio") return "bg-emerald-100 text-emerald-700 border-emerald-200";
  if (tipo === "farmacia") return "bg-amber-100 text-amber-700 border-amber-200";
  if (tipo === "rayosx" || tipo === "rayos_x" || tipo === "rayos x") return "bg-indigo-100 text-indigo-700 border-indigo-200";
  if (tipo === "procedimiento") return "bg-orange-100 text-orange-700 border-orange-200";
  if (tipo === "operacion") return "bg-rose-100 text-rose-700 border-rose-200";
  if (tipo === "hospitalizacion") return "bg-teal-100 text-teal-700 border-teal-200";
  return "bg-slate-100 text-slate-700 border-slate-200";
}

function esCobroAnulado(item) {
  const pago = item?._pago_grupo || item;
  return Number(item?.cobro_anulado || 0) === 1 && Number(pago?.cotizacion_id || 0) <= 0;
}

function esUnidadPaqueteFinanciera(item) {
  if (String(item?.origen_consulta || "") !== "agenda_servicio") return false;
  const agendas = Array.isArray(item?._agenda_items) ? item._agenda_items : [];
  if (agendas.length <= 1) {
    return String(item?.servicio_tipo || "").toLowerCase().trim() === "paquete";
  }
  const cotIds = new Set(
    agendas
      .map((ag) => Number(ag?.cotizacion_id || 0))
      .filter((id) => id > 0)
  );
  return cotIds.size <= 1;
}

function pagoServicioLabel(item) {
  const pago = item?._pago_grupo || item;
  const saldo = Number(pago?.saldo_pendiente || 0);
  const estado = String(pago?.cotizacion_estado || "").toLowerCase();
  if (esUnidadPaqueteFinanciera(item)) {
    if (saldo > 0) return estado === "parcial" ? "Paquete parcial" : "Falta cancelar paquete";
    if (estado === "pagado" || estado === "pagada") return "Paquete pagado";
    if (Number(pago?.cotizacion_id || 0) > 0) return "Paquete sin saldo";
    return "Paquete sin cobro";
  }
  if (esCobroAnulado(item)) return "Cobro anulado";
  if (saldo > 0) return estado === "parcial" ? "Parcial" : "Falta cancelar";
  if (estado === "pagado" || estado === "pagada") return "Pagado";
  if (Number(pago?.cotizacion_id || 0) > 0) return "Sin saldo";
  return "Sin cobro";
}

function pagoServicioBadge(item) {
  const pago = item?._pago_grupo || item;
  const saldo = Number(pago?.saldo_pendiente || 0);
  const estado = String(pago?.cotizacion_estado || "").toLowerCase();
  if (esUnidadPaqueteFinanciera(item)) {
    if (saldo > 0) return "bg-amber-100 text-amber-800 border-amber-300";
    if (estado === "pagado" || estado === "pagada") return "bg-emerald-100 text-emerald-700 border-emerald-200";
    if (Number(pago?.cotizacion_id || 0) > 0) return "bg-violet-100 text-violet-700 border-violet-200";
    return "bg-slate-50 text-slate-500 border-slate-200";
  }
  if (esCobroAnulado(item)) return "bg-fuchsia-100 text-fuchsia-700 border-fuchsia-200";
  if (saldo > 0) return "bg-rose-100 text-rose-700 border-rose-200";
  if (estado === "pagado" || estado === "pagada") return "bg-emerald-100 text-emerald-700 border-emerald-200";
  if (Number(pago?.cotizacion_id || 0) > 0) return "bg-slate-100 text-slate-700 border-slate-200";
  return "bg-slate-50 text-slate-500 border-slate-200";
}

function origenFinancieroLabel(item) {
  const pago = item?._pago_grupo || item;
  const saldo = Number(pago?.saldo_pendiente || 0);
  const estado = String(pago?.cotizacion_estado || "").toLowerCase();
  const cotId = Number(pago?.cotizacion_id || 0);

  if (esRecordatorioFaltaCancelar(item)) return "Cuenta por cobrar";

  if (esRecordatorioAgendaServicio(item)) {
    if (esUnidadPaqueteFinanciera(item)) {
      if (saldo > 0) return estado === "parcial" ? "Cobro global del paquete (parcial)" : "Cobro global del paquete";
      if (estado === "pagado" || estado === "pagada" || estado === "control") return "Cobro global del paquete (pagado)";
      if (cotId > 0) return "Cobro global del paquete";
      return "Paquete sin cobro";
    }
    if (saldo > 0) return estado === "parcial" ? "Servicio parcial" : "Falta cancelar servicio";
    if (estado === "pagado" || estado === "pagada" || estado === "control") return "Servicio pagado";
    if (cotId > 0) return "Servicio sin deuda";
    return "Servicio sin cobro";
  }

  if (String(item?.servicio_tipo || "").toLowerCase() === "consulta") {
    if (esCobroAnulado(item)) return "Consulta anulada / devuelta";
    if (saldo > 0) return estado === "parcial" ? "Consulta parcial" : "Falta cancelar consulta";
    if (estado === "pagado" || estado === "pagada" || estado === "control") return "Consulta pagada";
    if (estado === "exonerada") return "Consulta exonerada (sin cobro)";
    if (cotId > 0) return "Consulta sin deuda";
    return "Consulta sin cobro";
  }

  return "Origen financiero";
}

function origenFinancieroBadge(item) {
  const pago = item?._pago_grupo || item;
  const saldo = Number(pago?.saldo_pendiente || 0);
  const estado = String(pago?.cotizacion_estado || "").toLowerCase();
  const cotId = Number(pago?.cotizacion_id || 0);

  if (esRecordatorioFaltaCancelar(item)) return "bg-amber-100 text-amber-700 border-amber-200";

  if (esRecordatorioAgendaServicio(item) && esUnidadPaqueteFinanciera(item)) {
    if (saldo > 0) return "bg-amber-100 text-amber-800 border-amber-300";
    if (estado === "pagado" || estado === "pagada" || estado === "control") return "bg-emerald-100 text-emerald-700 border-emerald-200";
    if (cotId > 0) return "bg-violet-100 text-violet-700 border-violet-200";
    return "bg-slate-50 text-slate-500 border-slate-200";
  }

  if (esCobroAnulado(item)) return "bg-fuchsia-100 text-fuchsia-700 border-fuchsia-200";
  if (saldo > 0) return "bg-rose-100 text-rose-700 border-rose-200";
  if (estado === "pagado" || estado === "pagada" || estado === "control") return "bg-emerald-100 text-emerald-700 border-emerald-200";
  if (estado === "exonerada") return "bg-fuchsia-100 text-fuchsia-700 border-fuchsia-200";
  if (cotId > 0) return "bg-slate-100 text-slate-700 border-slate-200";

  return "bg-slate-50 text-slate-500 border-slate-200";
}

function normalizarDetallesCotizacion(detalles) {
  if (!Array.isArray(detalles)) return [];

  return detalles
    .filter((det) => String(det?.estado_item || "activo").trim().toLowerCase() !== "eliminado"
      && !["paquete", "perfil"].includes(String(det?.servicio_tipo || "").trim().toLowerCase()))
    .map((det, index) => {
      const tipoRaw = String(det?.servicio_tipo || "otros").trim().toLowerCase();
      const descripcion = String(det?.descripcion || det?.descripcion_snapshot || "").trim();
      const cantidad = Number(det?.cantidad || 1);
      const subtotal = Number(det?.subtotal || 0);
      const detalleId = Number(det?.id || 0);
      const servicioId = Number(det?.servicio_id || 0);
      const tipoLabel = tipoServicioLabel({ servicio_tipo: tipoRaw });

      return {
        key: detalleId > 0 ? `det-${detalleId}` : `det-${tipoRaw}-${servicioId}-${index}`,
        detalle_id: detalleId,
        tipo: tipoRaw,
        tipo_label: tipoLabel,
        descripcion: descripcion || `${tipoLabel} ${servicioId > 0 ? `#${servicioId}` : ""}`.trim(),
        cantidad: Number.isFinite(cantidad) && cantidad > 0 ? cantidad : 1,
        subtotal: Number.isFinite(subtotal) ? subtotal : 0,
      };
    })
    .filter((det) => Boolean(det.descripcion));
}

const ATENCION_SERVICIO_BADGE = {
  atendido: { label: "Atendido", cls: "border-emerald-300 bg-emerald-100 text-emerald-800" },
  parcial: { label: "Falta informe", cls: "border-amber-300 bg-amber-100 text-amber-800" },
  pendiente: { label: "Por atender", cls: "border-slate-300 bg-white text-slate-600" },
  cancelado: { label: "Cancelado", cls: "border-rose-300 bg-rose-100 text-rose-700" },
  no_asistio: { label: "No asistió", cls: "border-rose-300 bg-rose-100 text-rose-700" },
};

const DETALLE_TIPO_ORDEN = {
  Consulta: 1,
  Laboratorio: 2,
  "Rayos X": 3,
  Ecografía: 4,
  Procedimiento: 5,
  Operación: 6,
  Hospitalización: 7,
  Farmacia: 8,
};

function ordenarTiposDetalle(tipos) {
  return [...tipos].sort((a, b) => {
    const ordenA = Number(DETALLE_TIPO_ORDEN[a] || 999);
    const ordenB = Number(DETALLE_TIPO_ORDEN[b] || 999);
    if (ordenA !== ordenB) return ordenA - ordenB;
    return String(a).localeCompare(String(b), "es", { sensitivity: "base" });
  });
}

function waitMs(ms) {
  return new Promise((resolve) => window.setTimeout(resolve, ms));
}

async function fetchJsonWithRetry(url, options = {}, { attempts = 3, baseDelayMs = 220 } = {}) {
  let lastError = null;
  for (let attempt = 1; attempt <= attempts; attempt += 1) {
    try {
      const res = await authFetch(url, options);
      const status = Number(res?.status || 0);
      const contentType = String(res?.headers?.get?.("content-type") || "").toLowerCase();
      const looksJson = contentType.includes("application/json") || contentType.includes("+json");
      const retryableStatus = status === 429 || status >= 500;

      const data = looksJson ? await res.json().catch(() => null) : null;
      if (res?.ok && data && typeof data === "object") {
        return data;
      }

      const message = looksJson
        ? String(data?.error || data?.message || `HTTP ${status || "desconocido"}`)
        : `El servidor devolvió una respuesta temporal no JSON (HTTP ${status || "desconocido"})`;

      if (!retryableStatus || attempt >= attempts) {
        throw new Error(message);
      }
      lastError = new Error(message);
    } catch (error) {
      if (error?.name === "AbortError") throw error;
      lastError = error instanceof Error ? error : new Error("Error de red");
      if (attempt >= attempts) break;
    }
    await waitMs(baseDelayMs * attempt);
  }

  throw lastError || new Error("No se pudo completar la solicitud");
}

function obtenerPrioridad(item) {
  const dias = diasParaCita(item?.fecha);
  const estado = String(item?.estado_gestion || "pendiente");

  if (consultaAtendidaEnHC(item)) {
    return { nivel: "atendido", etiqueta: "Atendido", orden: 4, badge: "bg-violet-100 text-violet-700 border-violet-200" };
  }

  if (estado === "confirmado" || estado === "cancelado") {
    return { nivel: "resuelto", etiqueta: "Resuelto", orden: 5, badge: "bg-emerald-100 text-emerald-700 border-emerald-200" };
  }

  // Una reevaluación atrasada sigue abierta (ventana de 7 días): se prioriza como crítica.
  if (esRecordatorioReevaluacion(item) && Number.isFinite(dias) && dias < 0) {
    return { nivel: "critico", etiqueta: "Atrasada", orden: 0, badge: "bg-rose-100 text-rose-700 border-rose-200" };
  }

  if (dias === 0) {
    return { nivel: "critico", etiqueta: "Critico", orden: 0, badge: "bg-rose-100 text-rose-700 border-rose-200" };
  }

  if (Number.isFinite(dias) && dias >= 1 && dias <= 3) {
    return { nivel: "alto", etiqueta: "Alto", orden: 1, badge: "bg-amber-100 text-amber-700 border-amber-200" };
  }

  return { nivel: "normal", etiqueta: "Normal", orden: 2, badge: "bg-sky-100 text-sky-700 border-sky-200" };
}

export default function RecordatoriosCitasPage() {
  const navigate = useNavigate();

  const initialOrdenCitas = (() => {
    try {
      const stored = window.localStorage.getItem(ORDER_STORAGE_KEY);
      return stored === "prioridad" ? "prioridad" : "fecha";
    } catch {
      return "fecha";
    }
  })();

  const initialRowsPerPage = (() => {
    try {
      const stored = Number(window.localStorage.getItem(ROWS_STORAGE_KEY) || 10);
      return [10, 20, 30, 50].includes(stored) ? stored : 10;
    } catch {
      return 10;
    }
  })();

  const [items, setItems] = useState([]);
  const [loading, setLoading] = useState(true);
  const [savingId, setSavingId] = useState(null);
  const [plantillasWa, setPlantillasWa] = useState(null);
  const [irAlSiguiente, setIrAlSiguiente] = useState(false);
  const [reservando, setReservando] = useState(false);
  const [reservandoDisponibilidad, setReservandoDisponibilidad] = useState(false); // reservar con el médico y día consultados
  const [error, setError] = useState("");
  const [mensaje, setMensaje] = useState("");

  const [dias, setDias] = useState(30);
  const [estadoGestion, setEstadoGestion] = useState("");
  const [origenConsulta, setOrigenConsulta] = useState("");
  const [tipoRecordatorio, setTipoRecordatorio] = useState("citas");
  const [busqueda, setBusqueda] = useState("");
  const [busquedaInput, setBusquedaInput] = useState("");
  const [soloSinGestion, setSoloSinGestion] = useState(false);
  const [vistaRapida, setVistaRapida] = useState("todas");
  const [ordenCitas, setOrdenCitas] = useState(initialOrdenCitas);
  const [filaActivaId, setFilaActivaId] = useState(null);
  const [filaFlashId, setFilaFlashId] = useState(null);
  const [detalleExpandedRows, setDetalleExpandedRows] = useState({});
  const [detalleTipoFiltroRows, setDetalleTipoFiltroRows] = useState({});
  const [detalleCotizacionCache, setDetalleCotizacionCache] = useState({});
  const [atencionServicios, setAtencionServicios] = useState({});
  const [detalleCotizacionLoading, setDetalleCotizacionLoading] = useState({});
  const [page, setPage] = useState(1);
  const [rowsPerPage, setRowsPerPage] = useState(initialRowsPerPage);
  const [totalItems, setTotalItems] = useState(0);
  const [totalPages, setTotalPages] = useState(1);
  const [statsGlobal, setStatsGlobal] = useState({ urgentes: 0, hoy: 0, sin_telefono: 0, confirmadas: 0, atendidas: 0 });
  const [prioridadGlobal, setPrioridadGlobal] = useState({ critico: 0, alto: 0, normal: 0, bajo: 0, atendido: 0, resuelto: 0 });
  const [medicosCatalogo, setMedicosCatalogo] = useState([]);
  const [busquedaMedicoDisponibilidad, setBusquedaMedicoDisponibilidad] = useState("");
  const [medicoDisponibilidadId, setMedicoDisponibilidadId] = useState("");
  const [fechaDisponibilidad, setFechaDisponibilidad] = useState(getLimaDateYmd());
  const [filtroPagoDisponibilidad, setFiltroPagoDisponibilidad] = useState("todos");
  const [agendaMedicoLoading, setAgendaMedicoLoading] = useState(false);
  const [agendaMedicoError, setAgendaMedicoError] = useState("");
  const [agendaMedicoData, setAgendaMedicoData] = useState(null);
  // Modo "Por orden de llegada": no hay turnos con hora fija, así que "horas libres/ocupadas" no aplican.
  const [ordenLlegada, setOrdenLlegada] = useState(() => getCachedOrdenLlegada());
  useEffect(() => {
    let cancelado = false;
    fetchConfigSingleton().then(() => { if (!cancelado) setOrdenLlegada(getCachedOrdenLlegada()); }).catch(() => {});
    return () => { cancelado = true; };
  }, []);
  const [mostrarTodasHorasLibres, setMostrarTodasHorasLibres] = useState(false);
  const [mostrarTodasHorasOcupadas, setMostrarTodasHorasOcupadas] = useState(false);
  const [pacienteFoco, setPacienteFoco] = useState(null);
  const [nombreClinicaRemitente, setNombreClinicaRemitente] = useState("MI CLINICA");
  const skipFirstPaginationFetchRef = useRef(true);
  const skipNextPaginationFetchRef = useRef(false);
  const cargarSeqRef = useRef(0);
  const cargarAbortRef = useRef(null);
  const filaFlashTimerRef = useRef(null);
  const usandoVistaUnificada = tipoRecordatorio === "todos";
  const usaPaginacionCliente = usandoVistaUnificada;

  useEffect(() => {
    return () => {
      if (filaFlashTimerRef.current) {
        window.clearTimeout(filaFlashTimerRef.current);
        filaFlashTimerRef.current = null;
      }
    };
  }, []);

  const enfocarFilaVisual = (rowKey, options = {}) => {
    if (!rowKey) return;
    const texto = String(options?.mensaje || "").trim();
    setFilaActivaId(rowKey);
    setFilaFlashId(rowKey);
    if (texto) setMensaje(texto);

    if (filaFlashTimerRef.current) {
      window.clearTimeout(filaFlashTimerRef.current);
    }
    filaFlashTimerRef.current = window.setTimeout(() => {
      setFilaFlashId((prev) => (prev === rowKey ? null : prev));
      filaFlashTimerRef.current = null;
    }, 5000);

    const scrollToRow = () => {
      const el = document.getElementById(`rc-row-${rowKey}`);
      if (el) {
        el.scrollIntoView({ behavior: "smooth", block: "center" });
        return true;
      }
      return false;
    };

    if (!scrollToRow()) {
      window.setTimeout(scrollToRow, 220);
    }
  };

  const cargar = async () => {
    // Solo la última consulta puede actualizar la pantalla; las anteriores se cancelan y se ignoran.
    const seq = ++cargarSeqRef.current;
    cargarAbortRef.current?.abort();
    const controller = new AbortController();
    cargarAbortRef.current = controller;
    const esVigente = () => seq === cargarSeqRef.current;
    const fetchOpts = { cache: "no-store", signal: controller.signal };

    setLoading(true);
    setError("");
    try {
      if (tipoRecordatorio === "todos") {
        const base = {
          dias: String(dias),
          estado_gestion: estadoGestion,
          origen_consulta: origenConsulta,
          busqueda: busqueda.trim(),
          solo_sin_gestion: soloSinGestion ? "1" : "0",
          _t: String(Date.now()),
        };
        if (Number(pacienteFoco?.id || 0) > 0) {
          base.paciente_id = String(Number(pacienteFoco.id));
        }

        const citasParams = new URLSearchParams({ ...base, tipo_recordatorio: "citas" });
        const faltasParams = new URLSearchParams({ ...base, tipo_recordatorio: "falta_cancelar" });
        const reevParams = new URLSearchParams({ ...base, tipo_recordatorio: "reevaluaciones" });

        const [dataCitas, dataFaltas, dataReev] = await Promise.all([
          fetchJsonWithRetry(`api_recordatorios_citas.php?${citasParams.toString()}`, fetchOpts, { attempts: 3, baseDelayMs: 240 }),
          fetchJsonWithRetry(`api_recordatorios_citas.php?${faltasParams.toString()}`, fetchOpts, { attempts: 3, baseDelayMs: 240 }),
          // Un fallo de reevaluaciones no debe vaciar citas ni faltas por cancelar.
          fetchJsonWithRetry(`api_recordatorios_citas.php?${reevParams.toString()}`, fetchOpts, { attempts: 2, baseDelayMs: 240 })
            .catch((err) => {
              if (err?.name === "AbortError") throw err;
              return { success: true, items: [], prioridad: {} };
            }),
        ]);
        if (!esVigente()) return;

        if (!dataCitas.success) throw new Error(dataCitas.error || "No se pudo cargar recordatorios de citas");
        if (!dataFaltas.success) throw new Error(dataFaltas.error || "No se pudo cargar faltas por cancelar");

        const itemsCitas = Array.isArray(dataCitas.items) ? dataCitas.items : [];
        const itemsFaltas = Array.isArray(dataFaltas.items) ? dataFaltas.items : [];
        const itemsReev = Array.isArray(dataReev?.items) ? dataReev.items : [];
        const combinados = [...itemsCitas, ...itemsFaltas, ...itemsReev];

        setItems(combinados);
        setTotalItems(combinados.length);
        setTotalPages(Math.max(1, Math.ceil(combinados.length / rowsPerPage)));

        setStatsGlobal({
          urgentes: Number(dataCitas?.stats?.urgentes || 0),
          hoy: Number(dataCitas?.stats?.hoy || 0),
          sin_telefono: Number(dataCitas?.stats?.sin_telefono || 0),
          confirmadas: Number(dataCitas?.stats?.confirmadas || 0),
          atendidas: Number(dataCitas?.stats?.atendidas || 0),
        });

        setPrioridadGlobal({
          critico: Number(dataCitas?.prioridad?.critico || 0) + Number(dataFaltas?.prioridad?.critico || 0) + Number(dataReev?.prioridad?.critico || 0),
          alto: Number(dataCitas?.prioridad?.alto || 0) + Number(dataFaltas?.prioridad?.alto || 0) + Number(dataReev?.prioridad?.alto || 0),
          normal: Number(dataCitas?.prioridad?.normal || 0) + Number(dataFaltas?.prioridad?.normal || 0) + Number(dataReev?.prioridad?.normal || 0),
          bajo: Number(dataCitas?.prioridad?.bajo || 0) + Number(dataFaltas?.prioridad?.bajo || 0) + Number(dataReev?.prioridad?.bajo || 0),
          atendido: Number(dataCitas?.prioridad?.atendido || 0) + Number(dataFaltas?.prioridad?.atendido || 0) + Number(dataReev?.prioridad?.atendido || 0),
          resuelto: Number(dataCitas?.prioridad?.resuelto || 0) + Number(dataFaltas?.prioridad?.resuelto || 0) + Number(dataReev?.prioridad?.resuelto || 0),
        });

        return;
      }

      const params = new URLSearchParams({
        dias: String(dias),
        estado_gestion: estadoGestion,
        origen_consulta: origenConsulta,
        tipo_recordatorio: tipoRecordatorio,
        busqueda: busqueda.trim(),
        solo_sin_gestion: soloSinGestion ? "1" : "0",
        _t: String(Date.now()),
      });
      if (Number(pacienteFoco?.id || 0) > 0) {
        params.set("paciente_id", String(Number(pacienteFoco.id)));
      }
      if (!usaPaginacionCliente) {
        params.set("page", String(page));
        params.set("per_page", String(rowsPerPage));
      }
      const data = await fetchJsonWithRetry(`api_recordatorios_citas.php?${params.toString()}`, fetchOpts, { attempts: 3, baseDelayMs: 240 });
      if (!esVigente()) return;
      if (!data.success) {
        throw new Error(data.error || "No se pudo cargar recordatorios");
      }
      const loadedItems = Array.isArray(data.items) ? data.items : [];
      setItems(loadedItems);
      if (usaPaginacionCliente) {
        setTotalItems(loadedItems.length);
        setTotalPages(Math.max(1, Math.ceil(loadedItems.length / rowsPerPage)));
      } else {
        setTotalItems(Number(data?.pagination?.total ?? data?.total ?? 0));
        setTotalPages(Math.max(1, Number(data?.pagination?.total_pages ?? 1)));
      }
      setStatsGlobal({
        urgentes: Number(data?.stats?.urgentes || 0),
        hoy: Number(data?.stats?.hoy || 0),
        sin_telefono: Number(data?.stats?.sin_telefono || 0),
        confirmadas: Number(data?.stats?.confirmadas || 0),
        atendidas: Number(data?.stats?.atendidas || 0),
      });
      setPrioridadGlobal({
        critico: Number(data?.prioridad?.critico || 0),
        alto: Number(data?.prioridad?.alto || 0),
        normal: Number(data?.prioridad?.normal || 0),
        bajo: Number(data?.prioridad?.bajo || 0),
        atendido: Number(data?.prioridad?.atendido || 0),
        resuelto: Number(data?.prioridad?.resuelto || 0),
      });
    } catch (err) {
      if (err?.name === "AbortError" || !esVigente()) return;
      // Se conserva la última lista cargada: un fallo de red no debe vaciar la pantalla.
      setError(`${err.message || "Error cargando recordatorios"}. Se muestra la última lista cargada; reintente en unos segundos.`);
    } finally {
      if (esVigente()) setLoading(false);
    }
  };

  const cargarMedicos = async () => {
    try {
      const data = await fetchJsonWithRetry("api_medicos.php", { credentials: "include", cache: "no-store" }, { attempts: 3, baseDelayMs: 240 });
      const rows = Array.isArray(data?.medicos) ? data.medicos : [];
      const activos = rows.filter((m) => Number(m?.activo ?? 1) === 1 || String(m?.activo ?? "1") === "1");
      setMedicosCatalogo(activos);
    } catch {
      setMedicosCatalogo([]);
    }
  };

  const cargarNombreClinicaRemitente = async () => {
    try {
      const data = await fetchJsonWithRetry("api_get_configuracion.php", { method: "GET", cache: "no-store" }, { attempts: 2, baseDelayMs: 180 });
      const cfg = data?.data || data?.configuracion || {};
      const nombre = String(cfg?.nombre_clinica || cfg?.nombre || "").trim();
      if (nombre) {
        setNombreClinicaRemitente(nombre);
        return;
      }
    } catch {
      // Si falla el endpoint, intenta resolver desde cache local.
    }

    try {
      const raw =
        window.localStorage.getItem("public_brand_cache") ||
        window.sessionStorage.getItem("public_brand_cache") ||
        "";
      if (!raw) return;
      const parsed = JSON.parse(raw);
      const nombreCache = String(parsed?.nombre || "").trim();
      if (nombreCache) {
        setNombreClinicaRemitente(nombreCache);
      }
    } catch {
      // Mantiene fallback por defecto.
    }
  };

  const cargarAgendaPorMedico = async () => {
    const medicoId = Number(medicoDisponibilidadId || 0);
    const fecha = String(fechaDisponibilidad || "").trim();
    if (medicoId <= 0 || !fecha) {
      setAgendaMedicoError("Selecciona medico y fecha para consultar disponibilidad.");
      setAgendaMedicoData(null);
      return;
    }

    setAgendaMedicoLoading(true);
    setAgendaMedicoError("");
    try {
      const paramsVista = new URLSearchParams({
        vista: "disponibilidad_medico",
        medico_id: String(medicoId),
        fecha,
        _t: String(Date.now()),
      });
      const paramsDisp = new URLSearchParams({
        medico_id: String(medicoId),
        fecha,
      });

      const [dataVista, dataDisp] = await Promise.all([
        fetchJsonWithRetry(`api_recordatorios_citas.php?${paramsVista.toString()}`, { cache: "no-store" }, { attempts: 3, baseDelayMs: 220 }),
        fetchJsonWithRetry(`api_horarios_disponibles.php?${paramsDisp.toString()}`, { cache: "no-store" }, { attempts: 2, baseDelayMs: 180 }),
      ]);
      if (!dataVista?.success) {
        throw new Error(dataVista?.error || "No se pudo cargar agenda del médico");
      }

      const citas = Array.isArray(dataVista?.citas_programadas) ? dataVista.citas_programadas : [];
      const horasOcupadas = Array.isArray(dataVista?.horas_ocupadas) ? dataVista.horas_ocupadas : [];
      const horasLibres = (dataDisp?.success && Array.isArray(dataDisp?.horarios_disponibles))
        ? dataDisp.horarios_disponibles.map((h) => String(h?.hora || "").trim()).filter(Boolean)
        : [];

      setAgendaMedicoData({
        medico_id: medicoId,
        fecha,
        citas,
        horas_ocupadas: horasOcupadas,
        horas_libres: horasLibres,
      });
    } catch (err) {
      setAgendaMedicoData(null);
      setAgendaMedicoError(err?.message || "No se pudo consultar disponibilidad.");
    } finally {
      setAgendaMedicoLoading(false);
    }
  };

  useEffect(() => {
    cargar();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [dias, estadoGestion, origenConsulta, soloSinGestion, tipoRecordatorio, pacienteFoco, busqueda]);

  useEffect(() => {
    const next = String(busquedaInput || "");
    const current = String(busqueda || "");
    if (next === current) return undefined;

    const trimmed = next.trim();
    if (trimmed !== "" && trimmed.length < 3) return undefined;

    const timer = setTimeout(() => {
      if (page !== 1) setPage(1);
      setBusqueda(next);
    }, 350);

    return () => clearTimeout(timer);
  }, [busquedaInput, busqueda, page]);

  useEffect(() => {
    cargarMedicos();
    cargarNombreClinicaRemitente();
    return () => {
      cargarAbortRef.current?.abort();
    };
  }, []);

  useEffect(() => {
    if (medicoDisponibilidadId) return;
    if (!Array.isArray(medicosCatalogo) || medicosCatalogo.length === 0) return;
    setMedicoDisponibilidadId(String(medicosCatalogo[0].id || ""));
  }, [medicoDisponibilidadId, medicosCatalogo]);

  useEffect(() => {
    if (usaPaginacionCliente) return;
    if (skipFirstPaginationFetchRef.current) {
      skipFirstPaginationFetchRef.current = false;
      return;
    }
    if (skipNextPaginationFetchRef.current) {
      skipNextPaginationFetchRef.current = false;
      return;
    }
    cargar();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, rowsPerPage, usaPaginacionCliente]);

  useEffect(() => {
    if (!usaPaginacionCliente && page !== 1) {
      skipNextPaginationFetchRef.current = true;
    }
    setPage(1);
    setDetalleExpandedRows({});
    setDetalleTipoFiltroRows({});
  }, [dias, estadoGestion, origenConsulta, soloSinGestion, busqueda, vistaRapida, rowsPerPage, tipoRecordatorio, usaPaginacionCliente]);

  useEffect(() => {
    if (!usaPaginacionCliente) return;
    setTotalPages(Math.max(1, Math.ceil(items.length / rowsPerPage)));
  }, [items.length, rowsPerPage, usaPaginacionCliente]);

  useEffect(() => {
    try {
      window.localStorage.setItem(ORDER_STORAGE_KEY, ordenCitas);
    } catch {
      // Si localStorage no está disponible, se conserva el comportamiento en memoria.
    }
  }, [ordenCitas]);

  useEffect(() => {
    try {
      window.localStorage.setItem(ROWS_STORAGE_KEY, String(rowsPerPage));
    } catch {
      // Si localStorage no está disponible, se conserva el comportamiento en memoria.
    }
  }, [rowsPerPage]);

  const pendientesUrgentes = useMemo(
    () => items.filter((item) => {
      const d = diasParaCita(item.fecha);
      return d !== null && d <= 1 && ["pendiente", "no_contesta"].includes(item.estado_gestion) && !consultaAtendidaEnHC(item);
    }).length,
    [items]
  );

  const faltasPendientes = useMemo(
    () => items.filter((item) => esRecordatorioFaltaCancelar(item)).length,
    [items]
  );

  const reevaluacionesAbiertas = useMemo(
    () => items.filter((item) => esRecordatorioReevaluacion(item)).length,
    [items]
  );

  const metricas = useMemo(() => ({
    urgentes: Number(statsGlobal.urgentes || 0),
    hoy: Number(statsGlobal.hoy || 0),
    sinTelefono: Number(statsGlobal.sin_telefono || 0),
    confirmadas: Number(statsGlobal.confirmadas || 0),
    atendidas: Number(statsGlobal.atendidas || 0),
  }), [statsGlobal]);

  const medicoDisponibilidadActual = useMemo(() => {
    const id = Number(medicoDisponibilidadId || 0);
    if (id <= 0) return null;
    return medicosCatalogo.find((m) => Number(m?.id || 0) === id) || null;
  }, [medicoDisponibilidadId, medicosCatalogo]);

  const medicosDisponibilidadFiltrados = useMemo(() => {
    const q = String(busquedaMedicoDisponibilidad || "").trim().toLowerCase();
    if (!q) return medicosCatalogo;
    return medicosCatalogo.filter((m) => {
      const full = `${String(m?.nombre || "")} ${String(m?.apellido || "")}`.toLowerCase();
      const especialidad = String(m?.especialidad || "").toLowerCase();
      return full.includes(q) || especialidad.includes(q);
    });
  }, [busquedaMedicoDisponibilidad, medicosCatalogo]);

  const citasDisponibilidadFiltradas = useMemo(() => {
    const citas = Array.isArray(agendaMedicoData?.citas) ? agendaMedicoData.citas : [];
    const citasBase = filtroPagoDisponibilidad === "saldo_pendiente"
      ? citas
        .filter((cita) => Number(cita?.saldo_pendiente || 0) > 0)
        .sort((a, b) => {
          const saldoA = Number(a?.saldo_pendiente || 0);
          const saldoB = Number(b?.saldo_pendiente || 0);
          if (saldoB !== saldoA) return saldoB - saldoA;
          const horaA = String(a?.hora || "").slice(0, 5);
          const horaB = String(b?.hora || "").slice(0, 5);
          return horaA.localeCompare(horaB);
        })
      : citas;

    const cotizacionesConSaldoMostrado = new Set();
    return citasBase.map((cita) => {
      const cotId = Number(cita?.cotizacion_id || 0);
      const saldo = Number(cita?.saldo_pendiente || 0);
      if (cotId <= 0 || saldo <= 0) {
        return { ...cita, _saldo_repetido_cotizacion: false };
      }

      if (!cotizacionesConSaldoMostrado.has(cotId)) {
        cotizacionesConSaldoMostrado.add(cotId);
        return { ...cita, _saldo_repetido_cotizacion: false };
      }

      return { ...cita, _saldo_repetido_cotizacion: true };
    });
  }, [agendaMedicoData, filtroPagoDisponibilidad]);

  const resumenSaldoDisponibilidad = useMemo(() => {
    const citas = Array.isArray(agendaMedicoData?.citas) ? agendaMedicoData.citas : [];
    const citasConSaldo = citas.filter((cita) => Number(cita?.saldo_pendiente || 0) > 0);
    const cotizacionesConSaldo = new Set(
      citasConSaldo
        .map((cita) => Number(cita?.cotizacion_id || 0))
        .filter((cotId) => cotId > 0)
    );
    return {
      serviciosConSaldo: citasConSaldo.length,
      cotizacionesConSaldo: cotizacionesConSaldo.size,
    };
  }, [agendaMedicoData]);

  const horasLibresResumen = useMemo(() => {
    const horas = Array.isArray(agendaMedicoData?.horas_libres)
      ? agendaMedicoData.horas_libres
      : [];
    const total = horas.length;
    const limite = 8;
    const visible = mostrarTodasHorasLibres ? horas : horas.slice(0, limite);
    const ocultas = Math.max(0, total - visible.length);
    return { total, visible, ocultas, limite };
  }, [agendaMedicoData, mostrarTodasHorasLibres]);

  const horasOcupadasResumen = useMemo(() => {
    const horas = Array.isArray(agendaMedicoData?.horas_ocupadas)
      ? agendaMedicoData.horas_ocupadas
      : [];
    const total = horas.length;
    const limite = 8;
    const visible = mostrarTodasHorasOcupadas ? horas : horas.slice(0, limite);
    const ocultas = Math.max(0, total - visible.length);
    return { total, visible, ocultas, limite };
  }, [agendaMedicoData, mostrarTodasHorasOcupadas]);

  const bloquesDisponibilidad = useMemo(() => {
    const bloques = [];
    const porGrupo = new Map();

    for (const cita of citasDisponibilidadFiltradas) {
      const cotId = Number(cita?.cotizacion_id || 0);
      const cotGrupoId = Number(cita?.cotizacion_grupo_id || cotId || 0);
      const consultaRefId = Number(cita?.consulta_id_ref || 0);
      const groupKey = cotGrupoId > 0
        ? `cot-grupo-${cotGrupoId}`
        : (consultaRefId > 0 ? `consulta-ref-${consultaRefId}` : "");

      if (!groupKey) {
        bloques.push({
          key: `single-${String(cita?.origen || "x")}-${Number(cita?.id || 0)}`,
          cotizacion_id: 0,
          citas: [cita],
        });
        continue;
      }

      if (!porGrupo.has(groupKey)) {
        const bloque = {
          key: groupKey,
          cotizacion_id: cotGrupoId > 0 ? cotGrupoId : cotId,
          citas: [cita],
        };
        porGrupo.set(groupKey, bloque);
        bloques.push(bloque);
        continue;
      }

      porGrupo.get(groupKey).citas.push(cita);
    }

    return bloques;
  }, [citasDisponibilidadFiltradas]);

  useEffect(() => {
    setMostrarTodasHorasLibres(false);
    setMostrarTodasHorasOcupadas(false);
  }, [agendaMedicoData?.medico_id, agendaMedicoData?.fecha, filtroPagoDisponibilidad]);

  const irAAgendarConHora = (hora) => {
    const medicoId = Number(medicoDisponibilidadId || 0);
    const fecha = String(fechaDisponibilidad || "").trim();
    const hh = String(hora || "").trim();
    if (medicoId <= 0 || !fecha || !hh) return;

    const medicoNombre = medicoDisponibilidadActual
      ? `${medicoDisponibilidadActual.nombre || ""} ${medicoDisponibilidadActual.apellido || ""}`.trim()
      : "";
    const medicoEspecialidad = String(medicoDisponibilidadActual?.especialidad || "").trim();

    const params = new URLSearchParams({
      agendar_medico_id: String(medicoId),
      agendar_fecha: fecha,
      agendar_hora: hh,
      agendar_origen: "recordatorios_disponibilidad",
      back_to: "/recordatorios-citas",
    });
    if (medicoNombre) params.set("agendar_medico_nombre", medicoNombre);
    if (medicoEspecialidad) params.set("agendar_medico_especialidad", medicoEspecialidad);

    navigate(`/pacientes?${params.toString()}`);
  };

  const construirMensajeDisponibilidadRapida = () => {
    if (!agendaMedicoData) return "";
    const nombreMedico = medicoDisponibilidadActual
      ? `${medicoDisponibilidadActual.nombre || ""} ${medicoDisponibilidadActual.apellido || ""}`.trim()
      : `Medico #${agendaMedicoData.medico_id}`;
    const fecha = formatFecha(agendaMedicoData.fecha);
    const libres = Array.isArray(agendaMedicoData.horas_libres)
      ? agendaMedicoData.horas_libres.map((h) => horaHm(h)).filter(Boolean)
      : [];

    // Sin turnos con hora fija (médico sin horario ese día o clínica por orden de llegada): se atiende sin turno, por orden de llegada.
    if (ordenLlegada || libres.length === 0) {
      return [
        "Estimado(a) paciente,",
        `con ${nombreMedico} el ${fecha} la atención es por orden de llegada (sin hora fija).`,
        "Si desea, lo registramos para ese día y lo atenderán según su llegada. También podemos revisar otra fecha.",
      ].join("\n");
    }

    const top5 = libres.slice(0, 5);
    const cola = libres.length > 5
      ? `\nTenemos mas horarios disponibles ese dia (${libres.length} en total).`
      : "";

    return [
      "Estimado(a) paciente,",
      `para ${nombreMedico} el ${fecha} tenemos disponible: ${top5.join(", ")}.`,
      "Indiquenos que horario le acomoda para agendar su cita.",
    ].join("\n") + cola;
  };

  const copiarMensajeDisponibilidadRapida = async () => {
    const texto = construirMensajeDisponibilidadRapida();
    if (!texto) {
      setAgendaMedicoError("Primero consulta la disponibilidad para copiar el mensaje.");
      return;
    }

    try {
      if (navigator?.clipboard?.writeText) {
        await navigator.clipboard.writeText(texto);
      } else {
        const ta = document.createElement("textarea");
        ta.value = texto;
        ta.style.position = "fixed";
        ta.style.opacity = "0";
        document.body.appendChild(ta);
        ta.focus();
        ta.select();
        document.execCommand("copy");
        document.body.removeChild(ta);
      }
      setMensaje("Mensaje de disponibilidad copiado al portapapeles.");
      setAgendaMedicoError("");
    } catch {
      setAgendaMedicoError("No se pudo copiar automaticamente. Intenta nuevamente.");
    }
  };

  const construirMensajeRecordatorioCita = (item) => {
    const remitente = String(nombreClinicaRemitente || "MI CLINICA").trim().toUpperCase() || "MI CLINICA";
    const paciente = `${String(item?.paciente_nombre || "").trim()} ${String(item?.paciente_apellido || "").trim()}`.trim() || "paciente";
    const servicio = String(tipoServicioLabel(item) || "consulta").trim();
    const fechaTxt = formatFecha(item?.fecha || "");
    const horaTxt = String(item?.hora || "").slice(0, 5) || "";
    const dias = diasParaCita(item?.fecha || "");
    const medico = `${String(item?.medico_nombre || "").trim()} ${String(item?.medico_apellido || "").trim()}`.trim();

    let cuando = `el ${fechaTxt}`;
    if (dias === 0) cuando = "el día de hoy";
    if (dias === 1) cuando = "mañana";

    if (esRecordatorioReevaluacion(item)) {
      const horaReev = horaTxt && Number(item?.reevaluacion_sin_hora_fija || 0) !== 1 ? ` a las ${horaTxt}` : "";
      const medicoReev = medico && medico !== "-" ? ` con ${medico}` : "";
      return [
        remitente,
        `Hola ${paciente},`,
        `Le recordamos su reevaluación ${cuando}${horaReev}${medicoReev} para revisar su evolución y resultados.`,
        "Por favor, confirmar su asistencia respondiendo a este mensaje.",
        "Gracias.",
      ].join("\n");
    }
    // Plantillas editables por servicio (api_plantillas_wa.php); si aún no cargaron se usa el texto de siempre.
    if (plantillasWa) {
      const esFalta = esRecordatorioFaltaCancelar(item);
      const clave = esFalta
        ? "cobro_saldo"
        : clavePlantillaPorServicio(item?.servicio_tipo, !esRecordatorioAgendaServicio(item));
      const saldo = Number(item?.saldo_pendiente || 0);
      return renderizarPlantilla(plantillasWa[clave] || "", {
        clinica: remitente,
        paciente,
        servicio,
        cuando,
        hora: horaTxt,
        medico: medico && medico !== "-" ? medico : "",
        saldo: saldo > 0 ? saldo.toFixed(2) : "",
        promesa: item?.promesa_fecha ? `Quedamos en que cancelaría el ${formatFecha(item.promesa_fecha)}.` : "",
        indicaciones: "",
      });
    }
    const citaLinea = horaTxt
      ? `Le recordamos su cita ${cuando} a las ${horaTxt}`
      : `Le recordamos su cita ${cuando}`;

    const medicoLinea = medico && medico !== "-" ? ` con ${medico}` : "";

    return [
      remitente,
      `Hola ${paciente},`,
      `${citaLinea} para ${servicio}${medicoLinea}.`,
      "Por favor, confirmar su asistencia respondiendo a este mensaje.",
      "Gracias.",
    ].join("\n");
  };

  const enviarRecordatorioWhatsApp = async (item) => {
    const telefonoRaw = String(item?.paciente_telefono || "").trim();
    const telefono = normalizePhoneForWa(telefonoRaw);
    if (!telefono) {
      await Swal.fire("Sin teléfono", "Este paciente no tiene teléfono válido para WhatsApp.", "warning");
      return;
    }

    const mensajeWa = construirMensajeRecordatorioCita(item);
    const waUrl = `https://wa.me/${telefono}?text=${encodeURIComponent(mensajeWa)}`;
    const opened = window.open(waUrl, "_blank");

    if (!opened) {
      try {
        if (navigator?.clipboard?.writeText) {
          await navigator.clipboard.writeText(mensajeWa);
          await Swal.fire("Atención", "No se pudo abrir WhatsApp automáticamente. Se copió el mensaje para pegar manualmente.", "warning");
        }
      } catch {
        await Swal.fire("Atención", "No se pudo abrir WhatsApp automáticamente.", "warning");
      }
      return;
    }

    const { isConfirmed, isDenied } = await Swal.fire({
      title: "¿Ya envió el mensaje?",
      text: "Márquelo como contactado para llevar el control, y pase directo a la siguiente llamada.",
      icon: "question",
      showCancelButton: true,
      showDenyButton: true,
      confirmButtonText: "Marcar y pasar al siguiente",
      denyButtonText: "Solo marcar",
      cancelButtonText: "Omitir",
    });

    if (!isConfirmed && !isDenied) return;
    if (isConfirmed) setIrAlSiguiente(true);

    if (esRecordatorioAgendaServicio(item)) {
      await guardarGestionAgenda(item, "contactado");
    } else if (esRecordatorioReevaluacion(item)) {
      await guardarGestionReevaluacion(item, "contactado");
    } else {
      await guardarGestion(item, "contactado");
    }
  };

  const enfocarPacienteRecordatorio = (cita) => {
    const pacienteId = Number(cita?.paciente_id || 0);
    if (pacienteId <= 0) return;

    const nombre = String(cita?.paciente_nombre || "").trim();
    const foco = { id: pacienteId, nombre };

    const matchLocal = itemsPriorizados.find((it) => Number(it?.paciente_id || 0) === pacienteId) || null;
    setPacienteFoco(foco);
    setTipoRecordatorio("citas");
    setVistaRapida("todas");
    setSoloSinGestion(false);
    setPage(1);

    if (matchLocal?._rowKey) {
      enfocarFilaVisual(
        matchLocal._rowKey,
        { mensaje: `Redirección aplicada: fila de ${nombre || "paciente"} resaltada en la tabla principal.` }
      );
    } else {
      setMensaje(`Redirección aplicada: buscando y resaltando la fila de ${nombre || "paciente"}...`);
    }
  };

  const limpiarFocoPaciente = () => {
    setPacienteFoco(null);
    setFilaActivaId(null);
    setPage(1);
  };

  const itemsVista = useMemo(() => {
    const base = agruparRecordatoriosAgendaServicio(items);
    if (vistaRapida === "criticos") {
      return base.filter((item) => {
        const d = diasParaCita(item.fecha);
        return d === 0 && ["pendiente", "no_contesta"].includes(item.estado_gestion) && !consultaAtendidaEnHC(item);
      });
    }
    if (vistaRapida === "urgentes") {
      return base.filter((item) => {
        const d = diasParaCita(item.fecha);
        return d !== null && d <= 1 && ["pendiente", "no_contesta"].includes(item.estado_gestion) && !consultaAtendidaEnHC(item);
      });
    }
    if (vistaRapida === "sin_telefono") {
      return base.filter((item) => !String(item.paciente_telefono || "").trim());
    }
    if (vistaRapida === "confirmadas") {
      return base.filter((item) => item.estado_gestion === "confirmado");
    }
    if (vistaRapida === "atendidas") {
      return base.filter((item) => consultaAtendidaEnHC(item));
    }
    return base;
  }, [items, vistaRapida]);

  const itemsPriorizados = useMemo(() => {
    const enriched = itemsVista.map((item) => {
      const prioridad = obtenerPrioridad(item);
      const diasRestantes = diasParaCita(item.fecha);
      const rowKey = esRecordatorioAgendaServicio(item)
        ? `agenda-${Number(item?.cotizacion_grupo_id || item?.cotizacion_id || 0)}`
        : `${String(item?.recordatorio_tipo || "cita")}-${Number(item?.id || 0)}`;
      return { ...item, prioridad, diasRestantes, _rowKey: rowKey };
    });

    if (ordenCitas === "fecha") {
      enriched.sort((a, b) => {
        const fa = `${a.fecha || ""} ${String(a.hora || "").slice(0, 5)}`;
        const fb = `${b.fecha || ""} ${String(b.hora || "").slice(0, 5)}`;
        const cmp = fa.localeCompare(fb);
        if (cmp !== 0) return cmp;
        return Number(a.id || 0) - Number(b.id || 0);
      });
      return enriched;
    }

    enriched.sort((a, b) => {
      if (a.prioridad.orden !== b.prioridad.orden) {
        return a.prioridad.orden - b.prioridad.orden;
      }

      const da = Number.isFinite(a.diasRestantes) ? a.diasRestantes : 999;
      const db = Number.isFinite(b.diasRestantes) ? b.diasRestantes : 999;
      if (da !== db) return da - db;

      const fa = `${a.fecha || ""} ${String(a.hora || "").slice(0, 5)}`;
      const fb = `${b.fecha || ""} ${String(b.hora || "").slice(0, 5)}`;
      return fa.localeCompare(fb);
    });

    return enriched;
  }, [itemsVista, ordenCitas]);

  const resumenPrioridad = useMemo(() => ({
    critico: Number(prioridadGlobal.critico || 0),
    alto: Number(prioridadGlobal.alto || 0),
    normal: Number(prioridadGlobal.normal || 0),
    bajo: Number(prioridadGlobal.bajo || 0),
    atendido: Number(prioridadGlobal.atendido || 0),
    resuelto: Number(prioridadGlobal.resuelto || 0),
  }), [prioridadGlobal]);

  const resumenPago = useMemo(() => {
    return items.reduce((acc, item) => {
      const saldo = Number(item?.saldo_pendiente || 0);
      const estado = String(item?.cotizacion_estado || "").toLowerCase();
      const tieneCobro = Number(item?.cotizacion_id || 0) > 0 || saldo > 0 || estado === "pagado" || estado === "pagada";
      if (esCobroAnulado(item)) {
        acc.anulados += 1;
      } else if (!tieneCobro) {
        acc.sinCobro += 1;
      } else if (saldo > 0) {
        acc.conSaldo += 1;
      } else if (estado === "pagado" || estado === "pagada") {
        acc.pagados += 1;
      } else {
        acc.sinSaldo += 1;
      }
      return acc;
    }, { pagados: 0, conSaldo: 0, sinSaldo: 0, sinCobro: 0, anulados: 0 });
  }, [items]);

  const siguienteLlamada = useMemo(
    () => itemsPriorizados.find((item) => !["confirmado", "cancelado"].includes(String(item.estado_gestion || "")) && !consultaAtendidaEnHC(item)) || null,
    [itemsPriorizados]
  );

  const totalItemsVista = usaPaginacionCliente ? itemsPriorizados.length : totalItems;
  const totalPagesVista = Math.max(1, usaPaginacionCliente ? Math.ceil(totalItemsVista / rowsPerPage) : totalPages);
  const pageVista = Math.min(page, totalPagesVista);

  const itemsPaginados = useMemo(() => {
    if (!usaPaginacionCliente) return itemsPriorizados;
    const start = (pageVista - 1) * rowsPerPage;
    return itemsPriorizados.slice(start, start + rowsPerPage);
  }, [itemsPriorizados, pageVista, rowsPerPage, usaPaginacionCliente]);

  useEffect(() => {
    const pacienteId = Number(pacienteFoco?.id || 0);
    if (pacienteId <= 0) return;
    const target = itemsPriorizados.find((it) => Number(it?.paciente_id || 0) === pacienteId) || null;
    if (!target?._rowKey) return;

    enfocarFilaVisual(target._rowKey);
  }, [itemsPriorizados, pacienteFoco]);

  useEffect(() => {
    if (page > totalPagesVista) {
      setPage(totalPagesVista);
    }
  }, [page, totalPagesVista]);

  useEffect(() => {
    let cancelado = false;
    authFetch("api_plantillas_wa.php")
      .then((res) => res.json())
      .then((json) => { if (!cancelado && json?.success) setPlantillasWa(json.plantillas || null); })
      .catch(() => {});
    return () => { cancelado = true; };
  }, []);

  useEffect(() => {
    if (!irAlSiguiente) return;
    setIrAlSiguiente(false);
    if (siguienteLlamada) {
      enfocarFilaVisual(siguienteLlamada._rowKey, { mensaje: "Siguiente llamada resaltada." });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [irAlSiguiente, siguienteLlamada]);

  const editarPlantillasWa = async () => {
    try {
      const res = await authFetch("api_plantillas_wa.php");
      const json = await res.json();
      if (!json?.success) throw new Error(json?.error || "No se pudieron cargar las plantillas");
      const claves = Object.keys(json.etiquetas || {});
      let actuales = { ...json.plantillas };
      const { isConfirmed, isDenied, value } = await Swal.fire({
        title: "Plantillas de WhatsApp",
        width: 640,
        html: `
          <div style="text-align:left;font-size:13px">
            <select id="pw-clave" class="swal2-select" style="margin:0 0 8px 0;width:100%">${claves.map((k) => `<option value="${k}">${json.etiquetas[k]}</option>`).join("")}</select>
            <textarea id="pw-texto" class="swal2-textarea" style="margin:0;width:100%;height:190px;font-size:13px"></textarea>
            <div style="margin-top:6px;color:#64748b">Marcadores: {clinica} {paciente} {servicio} {cuando} {hora} {medico} {saldo} {promesa} {indicaciones}.<br/>
            Entre corchetes va un tramo opcional que se omite si falta el dato, por ejemplo: <code>[ con {medico}]</code>.</div>
          </div>`,
        showCancelButton: true,
        showDenyButton: Boolean(json.puede_editar),
        showConfirmButton: Boolean(json.puede_editar),
        confirmButtonText: "Guardar esta plantilla",
        denyButtonText: "Restaurar original",
        cancelButtonText: "Cerrar",
        didOpen: () => {
          const sel = document.getElementById("pw-clave");
          const ta = document.getElementById("pw-texto");
          const pintar = () => { ta.value = actuales[sel.value] || ""; };
          sel.addEventListener("change", pintar);
          ta.addEventListener("input", () => { actuales[sel.value] = ta.value; });
          pintar();
        },
        preConfirm: () => ({ clave: document.getElementById("pw-clave").value, texto: document.getElementById("pw-texto").value }),
        preDeny: () => ({ clave: document.getElementById("pw-clave").value }),
      });
      if (!isConfirmed && !isDenied) return;
      const cuerpo = isDenied
        ? { accion: "restaurar", clave: value.clave }
        : { accion: "guardar", clave: value.clave, texto: value.texto };
      const r2 = await authFetch("api_plantillas_wa.php", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(cuerpo) });
      const j2 = await r2.json();
      if (!j2?.success) throw new Error(j2?.error || "No se pudo guardar");
      setPlantillasWa(j2.plantillas || null);
      setMensaje(isDenied ? "Plantilla restaurada." : "Plantilla guardada.");
    } catch (err) {
      setError(err?.message || "No se pudieron editar las plantillas");
    }
  };

  const enviarWhatsAppCobro = async (item) => {
    const telefono = normalizePhoneForWa(String(item?.paciente_telefono || "").trim());
    if (!telefono) {
      await Swal.fire("Sin teléfono", "Este paciente no tiene teléfono válido para WhatsApp.", "warning");
      return;
    }
    window.open(`https://wa.me/${telefono}?text=${encodeURIComponent(construirMensajeRecordatorioCita(item))}`, "_blank");
  };

  const enfocarSiguienteLlamada = () => {
    if (!siguienteLlamada) return;
    enfocarFilaVisual(siguienteLlamada._rowKey, { mensaje: "Fila de siguiente llamada resaltada." });
  };

  const resolverCotizacionesDetalleRow = (item) => {
    const ids = new Set();
    const principal = Number(item?.cotizacion_id || 0);
    const grupo = Number(item?.cotizacion_grupo_id || 0);
    if (principal > 0) ids.add(principal);
    if (grupo > 0) ids.add(grupo);

    const agendaItems = Array.isArray(item?._agenda_items) ? item._agenda_items : [];
    for (const agendaItem of agendaItems) {
      const idAgenda = Number(agendaItem?.cotizacion_id || 0);
      if (idAgenda > 0) ids.add(idAgenda);
    }

    return Array.from(ids).sort((a, b) => a - b);
  };

  const cargarDetalleCotizacion = async (cotizacionId) => {
    const cotId = Number(cotizacionId || 0);
    if (cotId <= 0 || detalleCotizacionCache[cotId]) return;

    setDetalleCotizacionLoading((prev) => ({ ...prev, [cotId]: true }));
    try {
      const res = await authFetch(`api_cotizaciones.php?cotizacion_id=${cotId}&_t=${Date.now()}`);
      const data = await res.json();
      if (!data?.success || !data?.cotizacion) {
        throw new Error(data?.error || "No se pudo cargar detalle de cotización");
      }

      const detalles = normalizarDetallesCotizacion(data?.cotizacion?.detalles || []);
      setDetalleCotizacionCache((prev) => ({
        ...prev,
        [cotId]: {
          ok: true,
          items: detalles,
        },
      }));
    } catch (err) {
      setDetalleCotizacionCache((prev) => ({
        ...prev,
        [cotId]: {
          ok: false,
          items: [],
          error: err?.message || "No se pudo cargar detalle de cotización",
        },
      }));
    } finally {
      setDetalleCotizacionLoading((prev) => ({ ...prev, [cotId]: false }));
    }
  };

  // Se consulta en cada apertura: el estado de atencion cambia desde los paneles del medico.
  const cargarAtencionServicios = async (cotizacionId) => {
    const cotId = Number(cotizacionId || 0);
    if (cotId <= 0) return;
    try {
      const res = await authFetch(`api_recordatorios_citas.php?vista=atencion_servicios&cotizacion_id=${cotId}&_t=${Date.now()}`);
      const data = await res.json();
      if (data?.success && data?.estados) {
        setAtencionServicios((prev) => ({ ...prev, ...data.estados }));
      }
    } catch {
      // Sin este dato el detalle se muestra igual, solo sin la insignia de atencion.
    }
  };

  const toggleDetalleRow = async (item) => {
    const rowKey = String(item?._rowKey || "");
    if (!rowKey) return;

    const isExpanded = Boolean(detalleExpandedRows[rowKey]);
    if (isExpanded) {
      setDetalleExpandedRows((prev) => {
        const next = { ...prev };
        delete next[rowKey];
        return next;
      });
      setDetalleTipoFiltroRows((prev) => {
        const next = { ...prev };
        delete next[rowKey];
        return next;
      });
      return;
    }

    setDetalleExpandedRows((prev) => ({ ...prev, [rowKey]: true }));
    const cotizacionesDetalle = resolverCotizacionesDetalleRow(item);
    if (cotizacionesDetalle.length > 0) {
      cargarAtencionServicios(cotizacionesDetalle[0]);
      await Promise.all(
        cotizacionesDetalle
          .filter((cotId) => !detalleCotizacionCache[cotId])
          .map((cotId) => cargarDetalleCotizacion(cotId))
      );
    }
  };

  const actualizarGestionLocal = (item, estado, observacion, proximo, esAgendaServicio = false) => {
    const itemId = Number(item?.id || 0);
    const cotizacionId = Number(item?.cotizacion_id || 0);
    const ahoraIso = new Date().toISOString().slice(0, 19).replace("T", " ");
    const observacionTexto = String(observacion || "").trim();
    const proximoTexto = String(proximo || "").trim();

    setItems((prev) => prev.map((row) => {
      const coincide = esAgendaServicio
        ? Number(row?.cotizacion_id || 0) > 0
          && Number(row?.cotizacion_id || 0) === cotizacionId
          && String(row?.origen_consulta || "") === "agenda_servicio"
        : Number(row?.id || 0) === itemId;

      if (!coincide) return row;

      return {
        ...row,
        estado_gestion: estado,
        observacion: observacionTexto || String(row?.observacion || ""),
        fecha_proximo_contacto: proximoTexto || row?.fecha_proximo_contacto || null,
        fecha_ultimo_contacto: ahoraIso,
        intentos: Math.max(0, Number(row?.intentos || 0) + 1),
        gestion_updated_at: ahoraIso,
      };
    }));
  };

  const cambiarFiltroDetalleRow = (rowKey, filtroTipo) => {
    const key = String(rowKey || "");
    if (!key) return;
    const filtro = String(filtroTipo || "todos");
    setDetalleTipoFiltroRows((prev) => ({ ...prev, [key]: filtro }));
  };

  const postReevaluacion = async (payload) => {
    const res = await authFetch("api_reevaluaciones.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(payload),
    });
    const data = await res.json();
    if (!data?.success) {
      throw new Error(data?.error || "No se pudo completar la acción sobre la reevaluación");
    }
    return data.reevaluacion;
  };

  // Ejecuta una acción sobre la reevaluación y refresca la lista (el servidor es la fuente de verdad).
  const ejecutarAccionReevaluacion = async (item, payload, mensajeOk) => {
    setSavingId(`rev-${item.id}`);
    setMensaje("");
    setError("");
    try {
      await postReevaluacion({ id: item.id, ...payload });
      setMensaje(mensajeOk);
      await cargar();
      return true;
    } catch (err) {
      setError(err.message || "No se pudo completar la acción");
      return false;
    } finally {
      setSavingId(null);
    }
  };

  const guardarGestionReevaluacion = async (item, estado) => {
    const requiereProximo = estado === "no_contesta" || estado === "reprogramar";
    const modal = await Swal.fire({
      title: `Registrar gestion: ${estadoLabel(estado)}`,
      html: `
        <div style="display:flex;flex-direction:column;gap:10px;text-align:left;">
          <label style="font-size:12px;font-weight:600;color:#334155;">Observacion</label>
          <textarea id="rc_obs_rev" class="swal2-textarea" style="margin:0;width:100%;" placeholder="Detalle breve de la gestion"></textarea>
          ${requiereProximo ? `
            <label style="font-size:12px;font-weight:600;color:#334155;">Proximo contacto (opcional)</label>
            <input id="rc_next_rev" type="datetime-local" class="swal2-input" style="margin:0;width:100%;" />
          ` : ""}
        </div>
      `,
      didOpen: () => {
        const obsEl = document.getElementById("rc_obs_rev");
        if (obsEl) obsEl.value = String(item.observacion || "");
      },
      focusConfirm: false,
      showCancelButton: true,
      confirmButtonText: "Guardar",
      cancelButtonText: "Cancelar",
      preConfirm: () => ({
        observacion: String(document.getElementById("rc_obs_rev")?.value || "").trim(),
        proximo: String(document.getElementById("rc_next_rev")?.value || "").trim(),
      }),
    });
    if (!modal.isConfirmed) return false;

    return ejecutarAccionReevaluacion(
      item,
      { accion: "gestion", estado, observacion: modal.value.observacion, fecha_proximo_contacto: modal.value.proximo },
      "Gestion guardada correctamente."
    );
  };

  const reprogramarReevaluacion = async (item) => {
    const hoy = limaYmd();
    const maxFecha = String(item?.reevaluacion_fecha_limite || addDaysYmd(hoy, 7)).slice(0, 10);
    const fechaActual = String(item?.fecha || "").slice(0, 10);
    const horaActual = Number(item?.reevaluacion_sin_hora_fija || 0) === 1 ? "" : String(item?.hora || "").slice(0, 5);

    const modal = await Swal.fire({
      title: "Reprogramar reevaluación",
      html: `
        <div style="display:flex;flex-direction:column;gap:10px;text-align:left;">
          <p style="font-size:12px;color:#475569;margin:0;">Hasta el ${maxFecha} (la ventana de reevaluación no se extiende). Para un plazo mayor, el médico debe indicar una próxima cita.</p>
          <label style="font-size:12px;font-weight:600;color:#334155;">Fecha</label>
          <input id="rc_rev_fecha" type="date" class="swal2-input" style="margin:0;width:100%;" min="${hoy}" max="${maxFecha}" value="${fechaActual}" />
          <label style="font-size:12px;font-weight:600;color:#334155;">Hora</label>
          <input id="rc_rev_hora" type="time" class="swal2-input" style="margin:0;width:100%;" value="${horaActual}" />
          <label style="font-size:12px;color:#334155;display:flex;gap:6px;align-items:center;">
            <input id="rc_rev_sinhora" type="checkbox" ${horaActual === "" ? "checked" : ""} /> Sin hora fija (durante el día)
          </label>
        </div>
      `,
      focusConfirm: false,
      showCancelButton: true,
      confirmButtonText: "Reprogramar",
      cancelButtonText: "Cancelar",
      preConfirm: () => {
        const fecha = String(document.getElementById("rc_rev_fecha")?.value || "").trim();
        const hora = String(document.getElementById("rc_rev_hora")?.value || "").trim();
        const sinHora = Boolean(document.getElementById("rc_rev_sinhora")?.checked) || hora === "";
        if (!fecha) {
          Swal.showValidationMessage("Indique la fecha");
          return false;
        }
        if (fecha < hoy || fecha > maxFecha) {
          Swal.showValidationMessage(`La fecha debe estar entre ${hoy} y ${maxFecha}`);
          return false;
        }
        return { fecha, hora: sinHora ? "" : hora, sin_hora_fija: sinHora };
      },
    });
    if (!modal.isConfirmed) return false;

    return ejecutarAccionReevaluacion(item, { accion: "reprogramar", ...modal.value }, "Reevaluación reprogramada.");
  };

  const cancelarReevaluacion = async (item) => {
    const modal = await Swal.fire({
      title: "Cancelar reevaluación",
      input: "textarea",
      inputLabel: "Motivo (obligatorio)",
      inputPlaceholder: "Ej: el paciente indicó que no podrá asistir",
      showCancelButton: true,
      confirmButtonText: "Cancelar reevaluación",
      cancelButtonText: "Volver",
      inputValidator: (value) => (String(value || "").trim().length < 3 ? "Indique el motivo" : undefined),
    });
    if (!modal.isConfirmed) return false;

    return ejecutarAccionReevaluacion(item, { accion: "cancelar", motivo: String(modal.value || "").trim() }, "Reevaluación cancelada.");
  };

  const marcarLlegadaReevaluacion = async (item) => {
    const hoy = limaYmd();
    const fechaItem = String(item?.fecha || "").slice(0, 10);
    const cuando = formatReevaluacionCuando(item?.fecha, item?.hora, Number(item?.reevaluacion_sin_hora_fija || 0) === 1);
    const aviso = fechaItem > hoy
      ? `Estaba indicada para ${cuando}: llega antes de la fecha.`
      : fechaItem < hoy
        ? `Estaba indicada para ${cuando}: llega después de la fecha, dentro de su ventana.`
        : "";
    const paciente = `${item?.paciente_nombre || ""} ${item?.paciente_apellido || ""}`.trim() || "El paciente";
    const modal = await Swal.fire({
      title: "Registrar llegada",
      html: `<div style="text-align:left;font-size:14px;"><b>${paciente}</b> llegó para su reevaluación con ${item?.medico_nombre || ""} ${item?.medico_apellido || ""}.${aviso ? `<br/><span style="color:#92400e;font-size:12px;">${aviso}</span>` : ""}<br/><span style="font-size:12px;color:#475569;">Se crea su visita sin costo y pasa a la cola del médico.</span></div>`,
      icon: "question",
      showCancelButton: true,
      confirmButtonText: "Registrar llegada",
      cancelButtonText: "Cancelar",
    });
    if (!modal.isConfirmed) return false;

    setSavingId(`rev-${item.id}`);
    setMensaje("");
    setError("");
    try {
      const reev = await postReevaluacion({ accion: "llegada", id: item.id });
      const visitaId = Number(reev?.consulta_visita_id || 0);
      if (visitaId > 0) {
        // Que figure como "llegó" en la cola de sala; si falla, recepción puede marcarlo después.
        await authFetch("api_recordatorios_citas.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            action: "actualizar_cola_medico",
            consulta_id: visitaId,
            medico_id: Number(item?.medico_id || 0),
            fecha: hoy,
            estado_cola: "llego",
          }),
        }).catch(() => null);
      }
      setMensaje("Llegada registrada. El paciente figura en la cola del médico como reevaluación.");
      await cargar();
      return true;
    } catch (err) {
      setError(err.message || "No se pudo registrar la llegada");
      return false;
    } finally {
      setSavingId(null);
    }
  };

  const deshacerLlegadaReevaluacion = async (item) => {
    const modal = await Swal.fire({
      title: "Deshacer llegada",
      text: "La visita se cancela y el paciente vuelve a quedar pendiente de reevaluación.",
      icon: "warning",
      showCancelButton: true,
      confirmButtonText: "Sí, deshacer",
      cancelButtonText: "Volver",
    });
    if (!modal.isConfirmed) return false;
    return ejecutarAccionReevaluacion(
      { id: item.reevaluacion_id },
      { accion: "deshacer_llegada" },
      "Llegada deshecha: la reevaluación vuelve a estar pendiente."
    );
  };

  const marcarNoAsistioReevaluacion = async (item) => {
    const modal = await Swal.fire({
      title: "¿El paciente no asistió?",
      text: "La reevaluación se cerrará como «No asistió». El médico podrá indicar una nueva.",
      icon: "question",
      showCancelButton: true,
      confirmButtonText: "Sí, no asistió",
      cancelButtonText: "Volver",
    });
    if (!modal.isConfirmed) return false;

    return ejecutarAccionReevaluacion(item, { accion: "no_asistio" }, "Reevaluación cerrada: no asistió.");
  };

  const guardarGestion = async (item, estado) => {
    const requiereProximo = estado === "no_contesta" || estado === "reprogramar";
    const modal = await Swal.fire({
      title: `Registrar gestion: ${estadoLabel(estado)}`,
      html: `
        <div style="display:flex;flex-direction:column;gap:10px;text-align:left;">
          <label style="font-size:12px;font-weight:600;color:#334155;">Observacion</label>
          <textarea id="rc_obs" class="swal2-textarea" style="margin:0;width:100%;" placeholder="Detalle breve de la gestion">${item.observacion || ""}</textarea>
          ${requiereProximo ? `
            <label style="font-size:12px;font-weight:600;color:#334155;">Proximo contacto (opcional)</label>
            <input id="rc_next" type="datetime-local" class="swal2-input" style="margin:0;width:100%;" />
          ` : ""}
        </div>
      `,
      focusConfirm: false,
      showCancelButton: true,
      confirmButtonText: "Guardar",
      cancelButtonText: "Cancelar",
      preConfirm: () => {
        const obsEl = document.getElementById("rc_obs");
        const nextEl = document.getElementById("rc_next");
        const observacion = obsEl ? String(obsEl.value || "").trim() : "";
        const proximo = nextEl ? String(nextEl.value || "").trim() : "";
        return { observacion, proximo };
      },
    });

    if (!modal.isConfirmed) return false;

    const observacion = String(modal.value?.observacion || "");
    const proximo = String(modal.value?.proximo || "");

    setSavingId(item.id);
    setMensaje("");
    try {
      const res = await authFetch(`api_recordatorios_citas.php`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          consulta_id: item.id,
          estado,
          observacion,
          fecha_proximo_contacto: proximo,
        }),
      });
      const data = await res.json();
      if (!data.success) {
        throw new Error(data.error || "No se pudo guardar gestion");
      }
      setMensaje("Gestion guardada correctamente.");
      actualizarGestionLocal(item, estado, observacion, proximo, false);
      return true;
    } catch (err) {
      setError(err.message || "No se pudo guardar gestion");
      return false;
    } finally {
      setSavingId(null);
    }
  };

  const guardarGestionAgenda = async (item, estado) => {
    const requiereProximo = estado === "no_contesta" || estado === "reprogramar";
    const modal = await Swal.fire({
      title: `Registrar gestion: ${estadoLabel(estado)}`,
      html: `
        <div style="display:flex;flex-direction:column;gap:10px;text-align:left;">
          <label style="font-size:12px;font-weight:600;color:#334155;">Observacion</label>
          <textarea id="rc_obs_agenda" class="swal2-textarea" style="margin:0;width:100%;" placeholder="Detalle breve de la gestion">${item.observacion || ""}</textarea>
          ${requiereProximo ? `
            <label style="font-size:12px;font-weight:600;color:#334155;">Proximo contacto (opcional)</label>
            <input id="rc_next_agenda" type="datetime-local" class="swal2-input" style="margin:0;width:100%;" />
          ` : ""}
        </div>
      `,
      focusConfirm: false,
      showCancelButton: true,
      confirmButtonText: "Guardar",
      cancelButtonText: "Cancelar",
      preConfirm: () => {
        const obsEl = document.getElementById("rc_obs_agenda");
        const nextEl = document.getElementById("rc_next_agenda");
        const observacion = obsEl ? String(obsEl.value || "").trim() : "";
        const proximo = nextEl ? String(nextEl.value || "").trim() : "";
        return { observacion, proximo };
      },
    });

    if (!modal.isConfirmed) return false;

    const observacion = String(modal.value?.observacion || "");
    const proximo = String(modal.value?.proximo || "");

    setSavingId(item.id);
    setMensaje("");
    try {
      const res = await authFetch(`api_recordatorios_citas.php`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          action: "guardar_gestion_agenda",
          cotizacion_id: Number(item.cotizacion_id),
          estado,
          observacion,
          fecha_proximo_contacto: proximo,
        }),
      });
      const data = await res.json();
      if (!data.success) {
        throw new Error(data.error || "No se pudo guardar gestion");
      }
      setMensaje("Gestion guardada correctamente.");
      actualizarGestionLocal(item, estado, observacion, proximo, true);
      return true;
    } catch (err) {
      setError(err.message || "No se pudo guardar gestion");
      return false;
    } finally {
      setSavingId(null);
    }
  };

  const reprogramarConsultaDirecta = async (item) => {
    const consultaId = Number(item?.id || 0);
    const medicoId = Number(item?.medico_id || 0);
    const fechaActual = String(item?.fecha || "").slice(0, 10);
    const horaActual = item?.hora ? String(item.hora).slice(0, 5) : "";

    if (consultaId <= 0 || medicoId <= 0) {
      setError("No se pudo reprogramar: falta consulta o medico.");
      return false;
    }

    const modal = await Swal.fire({
      title: "Reprogramar proxima cita",
      html: `
        <div style="display:flex;flex-direction:column;gap:12px;text-align:left;">
          <div>
            <label style="font-size:12px;font-weight:600;color:#334155;">Nueva fecha</label>
            <input id="rc_fecha_reprog_consulta" type="date" class="swal2-input" style="margin:0;width:100%;" value="${fechaActual}" />
          </div>
          <div>
            <label style="font-size:12px;font-weight:600;color:#334155;">Turnos libres del medico</label>
            <select id="rc_hora_reprog_consulta_sugerida" class="swal2-input" style="margin:0;width:100%;">
              <option value="">Cargando turnos...</option>
            </select>
          </div>
          <div>
            <label style="font-size:12px;font-weight:600;color:#334155;">Nueva hora</label>
            <input id="rc_hora_reprog_consulta" type="time" class="swal2-input" style="margin:0;width:100%;" value="${horaActual}" />
          </div>
          <div id="rc_hora_reprog_consulta_hint" style="font-size:12px;color:#64748b;line-height:1.35;"></div>
        </div>
      `,
      focusConfirm: false,
      showCancelButton: true,
      confirmButtonText: "Reprogramar",
      cancelButtonText: "Cancelar",
      didOpen: async () => {
        const fechaEl = document.getElementById("rc_fecha_reprog_consulta");
        const horaEl = document.getElementById("rc_hora_reprog_consulta");
        const selectEl = document.getElementById("rc_hora_reprog_consulta_sugerida");
        const hintEl = document.getElementById("rc_hora_reprog_consulta_hint");
        if (!fechaEl || !horaEl || !selectEl || !hintEl) return;

        const llenarSelect = (horasLibres = []) => {
          selectEl.innerHTML = "";
          if (!Array.isArray(horasLibres) || horasLibres.length === 0) {
            const opt = document.createElement("option");
            opt.value = "";
            opt.textContent = "Sin turnos libres en esta fecha";
            selectEl.appendChild(opt);
            return;
          }
          const placeholder = document.createElement("option");
          placeholder.value = "";
          placeholder.textContent = "Elegir turno libre";
          selectEl.appendChild(placeholder);
          horasLibres.forEach((h) => {
            const hh = String(h || "").slice(0, 5);
            if (!hh) return;
            const opt = document.createElement("option");
            opt.value = hh;
            opt.textContent = `${hh} (disponible)`;
            selectEl.appendChild(opt);
          });
        };

        const cargarTurnos = async (fecha, conservarHoraActual = false) => {
          if (!fecha) return;
          hintEl.textContent = "Consultando turnos libres...";
          llenarSelect([]);
          try {
            const params = new URLSearchParams({
              medico_id: String(medicoId),
              fecha: String(fecha),
              _t: String(Date.now()),
            });
            const res = await authFetch(`api_horarios_disponibles.php?${params.toString()}`);
            const data = await res.json();
            if (!data?.success) {
              throw new Error(data?.error || "No se pudo cargar turnos libres");
            }
            const turnos = Array.isArray(data?.horarios_disponibles)
              ? data.horarios_disponibles.map((h) => String(h?.hora || "").slice(0, 5)).filter(Boolean)
              : [];
            llenarSelect(turnos);
            if (turnos.length > 0) {
              const horaActualInput = String(horaEl.value || "").slice(0, 5);
              const horaValida = conservarHoraActual && turnos.includes(horaActualInput);
              const horaSeleccionada = horaValida ? horaActualInput : String(turnos[0] || "");
              horaEl.value = horaSeleccionada;
              selectEl.value = horaSeleccionada;
              hintEl.textContent = `Turnos libres del medico: ${turnos.join(", ")}. Tambien puedes ingresar una hora manual; se validara al guardar.`;
            } else {
              hintEl.textContent = "No hay turnos libres ese dia segun la agenda regular. Puedes intentar otra fecha o una hora manual.";
            }
          } catch (err) {
            llenarSelect([]);
            hintEl.textContent = err?.message || "No se pudo cargar turnos libres.";
          }
        };

        fechaEl.addEventListener("change", () => {
          cargarTurnos(String(fechaEl.value || "").trim(), false);
        });
        selectEl.addEventListener("change", () => {
          const hh = String(selectEl.value || "").slice(0, 5);
          if (hh) {
            horaEl.value = hh;
            hintEl.textContent = `Turno ${hh} seleccionado.`;
          }
        });

        await cargarTurnos(String(fechaEl.value || "").trim(), true);
      },
      preConfirm: () => {
        const fechaEl = document.getElementById("rc_fecha_reprog_consulta");
        const horaEl = document.getElementById("rc_hora_reprog_consulta");
        const fecha = fechaEl ? String(fechaEl.value || "").trim() : "";
        const hora = horaEl ? String(horaEl.value || "").trim() : "";
        if (!fecha || !hora) {
          Swal.showValidationMessage("Debes ingresar fecha y hora");
          return null;
        }
        const now = new Date();
        const yyyy = String(now.getFullYear());
        const mm = String(now.getMonth() + 1).padStart(2, "0");
        const dd = String(now.getDate()).padStart(2, "0");
        const hoy = `${yyyy}-${mm}-${dd}`;
        if (fecha < hoy) {
          Swal.showValidationMessage("No se puede reprogramar en una fecha pasada.");
          return null;
        }
        if (fecha === hoy) {
          const [hSel, mSel] = hora.split(":").map((v) => Number(v || 0));
          const minutoSeleccionado = (hSel * 60) + mSel;
          const minutoActual = (now.getHours() * 60) + now.getMinutes();
          if (minutoSeleccionado <= minutoActual) {
            Swal.showValidationMessage("La hora elegida ya paso para hoy. Elige una hora futura.");
            return null;
          }
        }
        return { fecha, hora };
      },
    });

    if (!modal.isConfirmed) return false;

    const { fecha, hora } = modal.value || {};
    setSavingId(item.id);
    setMensaje("");
    setError("");
    try {
      const res = await authFetch("api_consultas.php", {
        method: "PUT",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          id: consultaId,
          medico_id: medicoId,
          fecha,
          hora,
          tipo_consulta: String(item?.tipo_consulta || "programada"),
        }),
      });
      const data = await res.json();
      if (!data?.success) {
        throw new Error(data?.error || "No se pudo reprogramar la consulta");
      }

      setMensaje(`Consulta reprogramada para ${fecha} ${String(hora || "").slice(0, 5)}.`);
      setItems((prev) => prev.map((row) => {
        if (Number(row?.id || 0) !== consultaId) return row;
        return {
          ...row,
          fecha,
          hora: String(hora || "").slice(0, 5),
          observacion: `Cita reprogramada para ${fecha} ${String(hora || "").slice(0, 5)}`,
        };
      }));
      await cargar();
      if (agendaMedicoData) {
        await cargarAgendaPorMedico();
      }
      return true;
    } catch (err) {
      setError(err?.message || "No se pudo reprogramar la consulta");
      return false;
    } finally {
      setSavingId(null);
    }
  };

  const reprogramarAgendaServicio = async (item) => {
    const fechaActual = item.fecha || "";
    const horaActual = item.hora ? String(item.hora).slice(0, 5) : "";
    let iniciosValidos = [];
    let turnosLibresMedicoActual = [];
    let horasOcupadasActual = [];
    let duracionTurnoActual = 20;

    const hmAMinutos = (hm) => {
      const [h, m] = String(hm || "").slice(0, 5).split(":").map(Number);
      return Number.isFinite(h) && Number.isFinite(m) ? (h * 60) + m : null;
    };
    // Un turno dura `duracionTurnoActual` min: choca si los intervalos se solapan.
    const buscarChoqueOcupado = (hm) => {
      const ini = hmAMinutos(hm);
      if (ini === null) return null;
      return horasOcupadasActual.find((o) => {
        const oi = hmAMinutos(o?.hora);
        return oi !== null && ini < oi + duracionTurnoActual && oi < ini + duracionTurnoActual;
      }) || null;
    };
    const describirOcupada = (o) => {
      const servicios = Array.isArray(o?.servicios) && o.servicios.length > 0 ? ` (${o.servicios.join(", ")})` : "";
      return `${o?.hora} · ${String(o?.paciente || "Paciente").replace(/\s+/g, " ").trim()}${servicios}`;
    };

    const modal = await Swal.fire({
      title: "Reprogramar servicios",
      html: `
        <div style="display:flex;flex-direction:column;gap:12px;text-align:left;">
          <div>
            <label style="font-size:12px;font-weight:600;color:#334155;">Nueva fecha</label>
            <input id="rc_fecha_reprog" type="date" class="swal2-input" style="margin:0;width:100%;" value="${fechaActual}" />
            <div style="display:flex;gap:6px;flex-wrap:wrap;margin-top:6px;">
              ${[["Mañana", 1], ["En 2 días", 2], ["En 3 días", 3], ["En 1 semana", 7]].map(([t, d]) => `<button type="button" data-rc-dias="${d}" class="swal2-styled" style="margin:0;padding:3px 10px;font-size:12px;background:#e0e7ff;color:#3730a3;">${t}</button>`).join("")}
            </div>
            <div style="font-size:11px;color:#64748b;margin-top:4px;">Los botones conservan la misma hora si está libre; si no, proponen la primera disponible.</div>
          </div>
          <div>
            <label style="font-size:12px;font-weight:600;color:#334155;">Turnos libres del médico</label>
            <select id="rc_hora_reprog_sugerida" class="swal2-input" style="margin:0;width:100%;">
              <option value="">Cargando turnos...</option>
            </select>
          </div>
          <div>
            <label style="font-size:12px;font-weight:600;color:#334155;">Nueva hora</label>
            <input id="rc_hora_reprog" type="time" class="swal2-input" style="margin:0;width:100%;" value="${horaActual}" />
          </div>
          <div id="rc_horas_ocupadas" style="display:none;max-height:64px;overflow-y:auto;font-size:12px;line-height:1.4;color:#991b1b;"></div>
          <div id="rc_hora_reprog_alerta" style="display:none;font-size:12px;font-weight:700;color:#b91c1c;"></div>
          <div id="rc_hora_reprog_hint" style="font-size:12px;color:#64748b;line-height:1.35;"></div>
        </div>
      `,
      focusConfirm: false,
      showCancelButton: true,
      confirmButtonText: "Reprogramar",
      cancelButtonText: "Cancelar",
      didOpen: async () => {
        const fechaEl = document.getElementById("rc_fecha_reprog");
        const horaEl = document.getElementById("rc_hora_reprog");
        const selectEl = document.getElementById("rc_hora_reprog_sugerida");
        const hintEl = document.getElementById("rc_hora_reprog_hint");
        const ocupadasEl = document.getElementById("rc_horas_ocupadas");
        const alertaEl = document.getElementById("rc_hora_reprog_alerta");
        if (!fechaEl || !horaEl || !selectEl || !hintEl || !ocupadasEl || !alertaEl) return;

        const renderOcupadas = () => {
          ocupadasEl.innerHTML = "";
          // Una sola chip por hora; el detalle (paciente/servicio) queda en el tooltip.
          const porHora = new Map();
          horasOcupadasActual.forEach((o) => {
            const h = String(o?.hora || "").slice(0, 5);
            if (!h) return;
            porHora.set(h, [...(porHora.get(h) || []), describirOcupada(o)]);
          });
          if (porHora.size === 0) {
            ocupadasEl.style.display = "none";
            return;
          }
          const titulo = document.createElement("span");
          titulo.style.fontWeight = "700";
          titulo.style.marginRight = "6px";
          titulo.textContent = "Horas ocupadas:";
          ocupadasEl.appendChild(titulo);
          [...porHora.keys()].sort().forEach((h) => {
            const chip = document.createElement("span");
            chip.textContent = h;
            chip.title = porHora.get(h).join("\n");
            chip.style.cssText = "display:inline-block;margin:2px 4px 2px 0;padding:0 8px;border-radius:999px;background:#fee2e2;border:1px solid #fecaca;font-weight:600;cursor:help;";
            ocupadasEl.appendChild(chip);
          });
          ocupadasEl.style.display = "block";
        };

        const actualizarAlertaChoque = () => {
          const hh = String(horaEl.value || "").slice(0, 5);
          const choque = hh ? buscarChoqueOcupado(hh) : null;
          if (!choque) {
            alertaEl.style.display = "none";
            alertaEl.textContent = "";
            return;
          }
          alertaEl.textContent = `⚠ ${hh} está ocupada. Elige otra hora.`;
          alertaEl.style.display = "block";
        };
        const llenarSelect = (horasLibres = [], horasInicioValidas = [], textoVacio = "Sin turnos libres en esta fecha") => {
          selectEl.innerHTML = "";
          if (!Array.isArray(horasLibres) || horasLibres.length === 0) {
            const opt = document.createElement("option");
            opt.value = "";
            opt.textContent = textoVacio;
            selectEl.appendChild(opt);
            return;
          }
          const placeholder = document.createElement("option");
          placeholder.value = "";
          placeholder.textContent = "Elegir turno libre";
          selectEl.appendChild(placeholder);
          horasLibres.forEach((h) => {
            const hh = String(h || "").slice(0, 5);
            if (!hh) return;
            const esInicioValido = Array.isArray(horasInicioValidas) && horasInicioValidas.includes(hh);
            const opt = document.createElement("option");
            opt.value = hh;
            opt.textContent = esInicioValido ? `${hh} (disponible)` : `${hh} (no disponible)`;
            selectEl.appendChild(opt);
          });
        };

        const cargarTurnos = async (fecha, conservarHoraActual = false) => {
          if (!fecha) return;
          hintEl.textContent = "Consultando turnos libres...";
          iniciosValidos = [];
          turnosLibresMedicoActual = [];
          horasOcupadasActual = [];
          renderOcupadas();
          actualizarAlertaChoque();
          llenarSelect([]);
          try {
            const params = new URLSearchParams({
              vista: "reprogramacion_turnos",
              cotizacion_id: String(Number(item?.cotizacion_id || 0)),
              fecha: String(fecha),
              _t: String(Date.now()),
            });
            const res = await authFetch(`api_recordatorios_citas.php?${params.toString()}`);
            const data = await res.json();
            if (!data?.success) {
              throw new Error(data?.error || "No se pudo cargar turnos libres");
            }

            const turnosLibresMedico = Array.isArray(data?.turnos_libres_medico) ? data.turnos_libres_medico : [];
            const turnos = Array.isArray(data?.turnos_libres_inicio) ? data.turnos_libres_inicio : [];
            const medicoAtiendeEseDia = data?.medico_tiene_horario_regular !== false;
            horasOcupadasActual = Array.isArray(data?.horas_ocupadas) ? data.horas_ocupadas : [];
            duracionTurnoActual = Number(data?.duracion_turno_min) > 0 ? Number(data.duracion_turno_min) : 20;
            renderOcupadas();
            iniciosValidos = [...turnos];
            turnosLibresMedicoActual = [...turnosLibresMedico];
            llenarSelect(
              turnosLibresMedico,
              turnos,
              medicoAtiendeEseDia ? "Sin turnos libres en esta fecha" : "El médico no atiende ese día"
            );
            if (turnosLibresMedico.length > 0) {
              const horaActualInput = String(horaEl.value || "").slice(0, 5);
              const horaValida = conservarHoraActual && turnosLibresMedico.includes(horaActualInput);
              const primeraValida = String(turnos[0] || "").slice(0, 5);
              const primeraLibre = String(turnosLibresMedico[0] || "").slice(0, 5);
              const horaSeleccionada = horaValida
                ? horaActualInput
                : (primeraValida || primeraLibre);
              horaEl.value = horaSeleccionada;
              selectEl.value = horaSeleccionada;
              const libresTxt = `Turnos libres del médico: ${turnosLibresMedico.join(", ")}.`;
              const iniciosTxt = turnos.length > 0
                ? ` Todos los servicios de la cotización se reprograman al mismo horario. Inicios sugeridos: ${turnos.join(", ")}. También puedes ingresar una hora manual; se validará por solape real.`
                : ` No hay horario disponible para reprogramar en esta fecha.`;
              hintEl.textContent = `${libresTxt}${iniciosTxt}`;
            } else {
              const sugerencias = Array.isArray(data?.sugerencias_otras_fechas) ? data.sugerencias_otras_fechas : [];
              const sugerenciasTxt = sugerencias
                .slice(0, 3)
                .map((s) => {
                  const f = String(s?.fecha || "").trim();
                  const hs = Array.isArray(s?.turnos_inicio) ? s.turnos_inicio.slice(0, 4) : [];
                  if (!f || hs.length === 0) return "";
                  return `${formatFecha(f)}: ${hs.join(", ")}`;
                })
                .filter(Boolean)
                .join(" | ");
              const fechaTxt = formatFecha(fecha);
              if (!medicoAtiendeEseDia) {
                hintEl.textContent = `Sin horario regular el ${fechaTxt}.`
                  + (sugerenciasTxt ? ` Próximos días con horario: ${sugerenciasTxt}.` : "")
                  + " Una hora manual se programa como adicional.";
              } else {
                hintEl.textContent = sugerenciasTxt
                  ? `Turnos del ${fechaTxt} ocupados. Próximos días libres: ${sugerenciasTxt}.`
                  : `Turnos del ${fechaTxt} ocupados. Elige otra fecha.`;
              }
            }
          } catch (err) {
            llenarSelect([]);
            hintEl.textContent = err?.message || "No se pudo cargar turnos libres.";
          }
          actualizarAlertaChoque();
        };

        fechaEl.addEventListener("change", () => {
          cargarTurnos(String(fechaEl.value || "").trim(), false);
        });
        horaEl.addEventListener("input", actualizarAlertaChoque);
        horaEl.addEventListener("change", actualizarAlertaChoque);
        selectEl.addEventListener("change", () => {
          const hh = String(selectEl.value || "").slice(0, 5);
          if (hh) {
            horaEl.value = hh;
            actualizarAlertaChoque();
            if (iniciosValidos.includes(hh)) {
              hintEl.textContent = `Turno ${hh} seleccionado: inicio válido de bloque.`;
            } else if (turnosLibresMedicoActual.includes(hh)) {
              hintEl.textContent = `Turno ${hh} está libre, pero no completa el bloque de turnos requerido.`;
            }
          }
        });

        document.querySelectorAll("button[data-rc-dias]").forEach((b) => b.addEventListener("click", () => {
          const d = new Date();
          d.setDate(d.getDate() + Number(b.getAttribute("data-rc-dias")));
          fechaEl.value = d.toLocaleDateString("en-CA");
          cargarTurnos(String(fechaEl.value || "").trim(), true);
        }));

        await cargarTurnos(String(fechaEl.value || "").trim(), true);
      },
      preConfirm: () => {
        const fechaEl = document.getElementById("rc_fecha_reprog");
        const horaEl = document.getElementById("rc_hora_reprog");
        const fecha = fechaEl ? String(fechaEl.value || "").trim() : "";
        const hora = horaEl ? String(horaEl.value || "").trim() : "";
        if (!fecha || !hora) {
          Swal.showValidationMessage("Debes ingresar fecha y hora");
          return null;
        }
        const now = new Date();
        const yyyy = String(now.getFullYear());
        const mm = String(now.getMonth() + 1).padStart(2, "0");
        const dd = String(now.getDate()).padStart(2, "0");
        const hoy = `${yyyy}-${mm}-${dd}`;
        if (fecha < hoy) {
          Swal.showValidationMessage("No se puede reprogramar en una fecha pasada.");
          return null;
        }
        if (fecha === hoy) {
          const [hSel, mSel] = hora.split(":").map((v) => Number(v || 0));
          const minutoSeleccionado = (hSel * 60) + mSel;
          const minutoActual = (now.getHours() * 60) + now.getMinutes();
          if (minutoSeleccionado <= minutoActual) {
            Swal.showValidationMessage("La hora elegida ya pasó para hoy. Elige una hora futura.");
            return null;
          }
        }
        const choqueOcupado = buscarChoqueOcupado(hora);
        if (choqueOcupado) {
          Swal.showValidationMessage(`La hora ${hora} ya está ocupada. Elige otra hora.`);
          return null;
        }
        return { fecha, hora };
      },
    });

    if (!modal.isConfirmed) return false;

    const { fecha, hora } = modal.value || {};
    
    setSavingId(item.id);
    setMensaje("");
    try {
      const enviarReprogramacion = async (forzarAdicional = false) => {
        const res = await authFetch(`api_recordatorios_citas.php`, {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({
            action: "reprogramar_agenda_servicio",
            cotizacion_id: Number(item.cotizacion_id),
            nueva_fecha: fecha,
            nueva_hora: hora,
            forzar_adicional: forzarAdicional ? 1 : 0,
          }),
        });
        return res.json();
      };

      let data = await enviarReprogramacion(false);
      if (!data?.success && Number(data?.diagnostico?.permite_forzar_adicional || 0) === 1) {
        const diag = data?.diagnostico || {};
        const fechaTxt = formatFecha(diag.fecha_solicitada || fecha);
        const horaTxt = String(diag.hora_solicitada || hora).slice(0, 5);
        const motivoTxt = diag.medico_tiene_horario_regular === false
          ? `El médico no tiene horario regular el ${fechaTxt}.`
          : `Las ${horaTxt} quedan fuera del horario regular del médico el ${fechaTxt}.`;
        const otrosDiasTxt = (Array.isArray(diag.sugerencias_otras_fechas) ? diag.sugerencias_otras_fechas : [])
          .slice(0, 3)
          .map((s) => {
            const hs = Array.isArray(s?.turnos_inicio) ? s.turnos_inicio.slice(0, 4) : [];
            return s?.fecha && hs.length > 0 ? `${formatFecha(s.fecha)} (${hs.join(", ")})` : "";
          })
          .filter(Boolean)
          .join(" · ");
        const confirmAdicional = await Swal.fire({
          icon: "question",
          title: "¿Programar como adicional?",
          html: `
            <div style="text-align:left;font-size:14px;line-height:1.5;">
              <p style="margin:0 0 8px 0;">${motivoTxt}</p>
              <p style="margin:0 0 8px 0;">Si el médico lo autoriza, se programará <b>como adicional el ${fechaTxt} a las ${horaTxt}</b>.</p>
              ${otrosDiasTxt ? `<p style="margin:0;color:#64748b;font-size:13px;">Días con horario regular: ${otrosDiasTxt}.</p>` : ""}
            </div>
          `,
          showCancelButton: true,
          confirmButtonText: "Sí, programar adicional",
          cancelButtonText: "No, elegir otra fecha",
        });
        if (!confirmAdicional.isConfirmed) {
          setMensaje("Reprogramación cancelada: elige otra fecha u hora.");
          return false;
        }
        data = await enviarReprogramacion(true);
      }

      if (!data?.success) {
        throw new Error(data?.error || "No se pudo reprogramar");
      }
      const turnoProgramados = Array.isArray(data?.turnos_programados) ? data.turnos_programados : [];
      const horaInicio = String(data?.reprogramada_hora || String(hora).slice(0, 5)).slice(0, 5);
      const horaFin = String(data?.reprogramada_hora_fin || horaInicio).slice(0, 5);
      const turnosRequeridos = Number(data?.turnos_requeridos || turnoProgramados.length || 1);
      setMensaje(
        `Servicios reprogramados para ${fecha} de ${horaInicio} a ${horaFin} (${turnosRequeridos} turno(s)).`
      );

      const horaPorAgenda = new Map();
      const horaPorConsulta = new Map();
      turnoProgramados.forEach((tp) => {
        const tipo = String(tp?.item_tipo || "").trim().toLowerCase();
        const horaTurno = String(tp?.hora || "").slice(0, 5);
        if (!horaTurno) return;
        if (tipo === "consulta") {
          const consultaId = Number(tp?.consulta_id || tp?.item_id || 0);
          if (consultaId > 0) horaPorConsulta.set(consultaId, horaTurno);
          return;
        }
        const agendaId = Number(tp?.agenda_id || tp?.item_id || 0);
        if (agendaId > 0) horaPorAgenda.set(agendaId, horaTurno);
      });
      setItems((prev) => prev.map((row) => {
        const rowCotizacionId = Number(row?.cotizacion_id || 0);
        const itemCotizacionId = Number(item?.cotizacion_id || 0);
        if (rowCotizacionId <= 0 || rowCotizacionId !== itemCotizacionId) return row;
        const esAgendaRow = String(row?.origen_consulta || "") === "agenda_servicio";
        let horaTurno = "";
        if (esAgendaRow) {
          const agendaId = Number(row?.id || 0);
          horaTurno = horaPorAgenda.get(agendaId) || "";
        } else {
          const consultaId = Number(row?.id || 0);
          horaTurno = horaPorConsulta.get(consultaId) || "";
        }
        if (!horaTurno) return row;
        return {
          ...row,
          fecha,
          hora: horaTurno,
          observacion: `Cita reprogramada para ${fecha} ${horaTurno}`,
        };
      }));
      await cargar();
      if (agendaMedicoData) {
        await cargarAgendaPorMedico();
      }
      return true;
    } catch (err) {
      setError(err.message || "No se pudo reprogramar los servicios");
      return false;
    } finally {
      setSavingId(null);
    }
  };

  // Descriptor de la cita de la fila: consulta o servicio agendado (cada cita tiene su propia llegada).
  const descriptorLlegada = (item) => {
    if (esRecordatorioAgendaServicio(item)) {
      return {
        tipo: "servicio",
        cotizacion_id: Number(item?.cotizacion_id || 0),
        servicio_tipo: String(item?.servicio_tipo || ""),
        fecha: String(item?.fecha || "").slice(0, 10),
      };
    }
    return { tipo: "consulta", consulta_id: Number(item?.id || 0) };
  };

  const registrarLlegada = async (item, modo = "uno") => {
    const pacienteId = Number(item?.paciente_id || 0);
    if (pacienteId <= 0) {
      setError("No se pudo registrar la llegada: falta el paciente.");
      return;
    }
    const anular = modo === "anular";
    let motivo = "";
    if (anular) {
      motivo = String(window.prompt("¿Por qué se deshace la llegada? (ej. se marcó por error)") || "").trim();
      if (!motivo) return;
    }
    setMensaje("");
    setError("");
    try {
      const body = modo === "todo"
        ? { accion: "registrar_todo", paciente_id: pacienteId }
        : { accion: anular ? "anular" : "registrar", paciente_id: pacienteId, motivo, ...descriptorLlegada(item) };
      const res = await authFetch(`api_llegadas.php`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(body),
      });
      const data = await res.json();
      if (!data?.success) throw new Error(data?.error || "No se pudo actualizar la llegada");
      if (anular) {
        const clave = String(data?.clave || item?.llegada_clave || "");
        setItems((prev) => prev.map((row) => (clave && row?.llegada_clave === clave ? { ...row, llegada_en: null, espera_min: null } : row)));
        setMensaje("Llegada deshecha.");
      } else {
        const porClave = new Map((data?.llegadas || []).map((l) => [String(l.clave), l]));
        setItems((prev) => prev.map((row) => {
          const l = porClave.get(String(row?.llegada_clave || ""));
          return l ? { ...row, llegada_en: l.llegada_en, espera_min: l.espera_min ?? 0 } : row;
        }));
        const saldoAlLlegar = Number(item?.saldo_pendiente || 0);
        setMensaje(saldoAlLlegar > 0
          ? `Llegada registrada. ⚠ Tiene un saldo de S/ ${saldoAlLlegar.toFixed(2)}: cóbrelo antes de pasar a atención.`
          : (porClave.size > 1 ? `Llegada registrada en ${porClave.size} citas de hoy.` : "Llegada registrada."));
      }
    } catch (err) {
      setError(err?.message || "No se pudo actualizar la llegada");
    }
  };

  const guardarPromesaPago = async (item) => {
    const cotizacionId = Number(item?.cotizacion_id || 0);
    if (cotizacionId <= 0) return;
    const saldo = Number(item?.saldo_pendiente || 0);
    const hoy = new Date();
    const sumar = (d) => { const x = new Date(hoy); x.setDate(x.getDate() + d); return x.toLocaleDateString("en-CA"); };
    const { isConfirmed, isDenied, value } = await Swal.fire({
      title: "¿Cuándo pagaría el saldo?",
      html: `
        <div style="text-align:left;font-size:14px">
          <div style="margin-bottom:6px">Saldo pendiente: <b>S/ ${saldo.toFixed(2)}</b></div>
          <div style="display:flex;gap:6px;flex-wrap:wrap;margin-bottom:8px">
            ${[["Hoy", 0], ["Mañana", 1], ["En 3 días", 3], ["En 7 días", 7]].map(([t, d]) => `<button type="button" data-dias="${d}" class="swal2-styled" style="margin:0;padding:4px 10px;font-size:12px;background:#e0e7ff;color:#3730a3">${t}</button>`).join("")}
          </div>
          <input id="promesa-fecha" type="date" class="swal2-input" style="margin:0 0 8px 0;width:100%" min="${sumar(0)}" value="${item?.promesa_fecha || sumar(1)}">
          <input id="promesa-nota" class="swal2-input" style="margin:0;width:100%" placeholder="Nota (opcional): quién paga, cómo..." value="${String(item?.promesa_nota || "").replace(/"/g, "&quot;")}">
        </div>`,
      showCancelButton: true,
      showDenyButton: Boolean(item?.promesa_fecha),
      confirmButtonText: "Guardar",
      denyButtonText: "Quitar promesa",
      cancelButtonText: "Cancelar",
      didOpen: () => {
        document.querySelectorAll("button[data-dias]").forEach((b) => b.addEventListener("click", () => {
          const input = document.getElementById("promesa-fecha");
          if (input) input.value = sumar(Number(b.getAttribute("data-dias")));
        }));
      },
      preConfirm: () => {
        const fecha = document.getElementById("promesa-fecha")?.value || "";
        if (!fecha) { Swal.showValidationMessage("Elige una fecha"); return null; }
        return { fecha, nota: document.getElementById("promesa-nota")?.value || "" };
      },
    });
    if (!isConfirmed && !isDenied) return;
    try {
      const res = await authFetch("api_promesas_pago.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(isDenied
          ? { accion: "quitar", cotizacion_id: cotizacionId }
          : { accion: "guardar", cotizacion_id: cotizacionId, fecha_promesa: value.fecha, nota: value.nota }),
      });
      const data = await res.json();
      if (!data?.success) throw new Error(data?.error || "No se pudo guardar la promesa");
      setItems((prev) => prev.map((row) => (Number(row?.cotizacion_id || 0) === cotizacionId
        ? { ...row, promesa_fecha: isDenied ? null : data.promesa_fecha, promesa_nota: isDenied ? null : (data.promesa_nota || ""), promesa_vencida: 0 }
        : row)));
      setMensaje(isDenied ? "Promesa de pago quitada." : "Promesa de pago registrada.");
    } catch (err) {
      setError(err?.message || "No se pudo guardar la promesa");
    }
  };

  const actualizarColaMedico = async (item, cambios = {}) => {
    const esAgenda = esRecordatorioAgendaServicio(item);
    const consultaId = esAgenda ? Number(item?.consulta_id_ref || 0) : Number(item?.id || 0);
    const cotizacionId = Number(item?.cotizacion_id || 0);
    const medicoId = Number(item?.medico_id || 0);
    const fecha = String(item?.fecha || "").slice(0, 10);
    if (medicoId <= 0 || !fecha) {
      setError("No se pudo actualizar cola: falta médico o fecha.");
      return false;
    }

    const payload = {
      action: "actualizar_cola_medico",
      consulta_id: consultaId,
      cotizacion_id: cotizacionId,
      medico_id: medicoId,
      fecha,
      estado_cola: String(cambios?.estado_cola || item?.cola_estado || "pendiente"),
      prioridad_cola: String(cambios?.prioridad_cola || item?.cola_prioridad || "normal"),
      prioridad_detalle: String(cambios?.prioridad_detalle || item?.cola_prioridad_detalle || ""),
      es_siguiente: Number(cambios?.es_siguiente ?? item?.cola_es_siguiente ?? 0) === 1 ? 1 : 0,
    };

    setSavingId(`cola-${String(item?._rowKey || item?.id || "")}`);
    setMensaje("");
    setError("");
    try {
      const res = await authFetch(`api_recordatorios_citas.php`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      const data = await res.json();
      if (!data?.success) {
        throw new Error(data?.error || "No se pudo actualizar cola médica");
      }

      const cola = data?.cola || {};
      setItems((prev) => prev.map((row) => {
        const rowEsAgenda = esRecordatorioAgendaServicio(row);
        const rowConsultaId = rowEsAgenda ? Number(row?.consulta_id_ref || 0) : Number(row?.id || 0);
        const rowCotId = Number(row?.cotizacion_id || 0);
        const mismoRegistro = (consultaId > 0 && rowConsultaId === consultaId)
          || (consultaId <= 0 && cotizacionId > 0 && rowCotId === cotizacionId);

        const mismoMedicoFecha = Number(row?.medico_id || 0) === medicoId
          && String(row?.fecha || "").slice(0, 10) === fecha;

        if (!mismoRegistro && !(cola.es_siguiente === 1 && mismoMedicoFecha)) {
          return row;
        }

        if (!mismoRegistro && cola.es_siguiente === 1 && mismoMedicoFecha) {
          return { ...row, cola_es_siguiente: 0 };
        }

        return {
          ...row,
          cola_source_key: String(cola.source_key || ""),
          cola_estado: String(cola.estado_cola || "pendiente"),
          cola_correlativo: Number(cola.correlativo_cola || 0),
          cola_es_siguiente: Number(cola.es_siguiente || 0),
          cola_prioridad: String(cola.prioridad_cola || "normal"),
          cola_prioridad_detalle: String(cola.prioridad_detalle || ""),
          cola_updated_at: new Date().toISOString().slice(0, 19).replace("T", " "),
        };
      }));

      setMensaje("Cola médica actualizada.");
      return true;
    } catch (err) {
      setError(err?.message || "No se pudo actualizar cola médica");
      return false;
    } finally {
      setSavingId(null);
    }
  };

  const crearCotizacion = async (item) => {
    if (item.cotizacion_id) {
      navigate(`/cobrar-cotizacion/${item.cotizacion_id}`);
      return;
    }
    setSavingId(item.id);
    setMensaje("");
    try {
      const res = await authFetch(`api_recordatorios_citas.php`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "crear_cotizacion", consulta_id: item.id }),
      });
      const data = await res.json();
      if (!data.success) throw new Error(data.error || "No se pudo crear la cotización");
      navigate(`/cobrar-cotizacion/${data.cotizacion_id}`);
    } catch (err) {
      setError(err.message || "Error al registrar cobro");
    } finally {
      setSavingId(null);
    }
  };

  const aplicarBusqueda = () => {
    const next = String(busquedaInput || "");
    const unchanged = next === String(busqueda || "");
    if (page !== 1) setPage(1);
    if (!unchanged) {
      setBusqueda(next);
      return;
    }
    cargar();
  };

  return (
    <div className="min-h-screen p-4 sm:p-6" style={{ background: "linear-gradient(145deg, #f8fafc, #eef2ff)" }}>
      {reservando && <ReservaRapida onClose={() => setReservando(false)} volverA="/recordatorios-citas" />}
      {reservandoDisponibilidad && agendaMedicoData && (
        <ReservaRapida onClose={() => setReservandoDisponibilidad(false)} volverA="/recordatorios-citas" medicoId={Number(agendaMedicoData.medico_id)} fecha={String(agendaMedicoData.fecha || "").slice(0, 10)} />
      )}
      <div className="mx-auto max-w-7xl space-y-5">
        <div className="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
          <div className="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
            <div>
              <h1 className="text-2xl font-bold text-slate-800">Recordatorios de proximas citas</h1>
              <p className="mt-1 text-sm text-slate-600">
                Vista operativa para admin y recepcion: llamadas de confirmacion antes de la cita.
              </p>
            </div>
            <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-2 text-sm font-semibold text-rose-700">
              {tipoRecordatorio === "citas"
                ? `Urgentes (hoy/manana sin confirmar): ${pendientesUrgentes}`
                : tipoRecordatorio === "reevaluaciones"
                  ? `Reevaluaciones abiertas: ${reevaluacionesAbiertas}`
                  : `Faltas pendientes por cobrar: ${faltasPendientes}`}
            </div>
          </div>

          <QuickAccessNav keys={["pacientes", "recordatorios", "agendaDia", "listaConsultas", "cotizaciones", "reporteCaja"]} className="mt-4" />

          <div className="mt-4 grid grid-cols-1 gap-3 md:grid-cols-7">
            <div>
              <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-600">Tipo recordatorio</label>
              <select
                className="w-full rounded-lg border border-slate-300 px-3 py-2"
                value={tipoRecordatorio}
                onChange={(e) => setTipoRecordatorio(e.target.value)}
              >
                <option value="todos">Todos</option>
                <option value="citas">Citas</option>
                <option value="falta_cancelar">Falta cancelar</option>
                <option value="reevaluaciones">Reevaluaciones</option>
              </select>
            </div>

            <div>
              <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-600">Horizonte</label>
              <select
                className="w-full rounded-lg border border-slate-300 px-3 py-2"
                value={dias}
                onChange={(e) => setDias(Number(e.target.value))}
              >
                <option value={365}>1 año</option>
                <option value={180}>180 dias</option>
                <option value={90}>90 dias</option>
                <option value={60}>60 dias</option>
                <option value={30}>30 dias</option>
                <option value={14}>14 dias</option>
                <option value={7}>7 dias</option>
                <option value={3}>3 dias</option>
              </select>
            </div>

            <div>
              <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-600">Estado gestion</label>
              <select
                className="w-full rounded-lg border border-slate-300 px-3 py-2"
                value={estadoGestion}
                onChange={(e) => setEstadoGestion(e.target.value)}
              >
                {ESTADOS_GESTION.map((item) => (
                  <option key={item.value || "all"} value={item.value}>{item.label}</option>
                ))}
              </select>
            </div>

            <div>
              <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-600">Origen</label>
              <select
                className="w-full rounded-lg border border-slate-300 px-3 py-2"
                value={origenConsulta}
                onChange={(e) => setOrigenConsulta(e.target.value)}
                  disabled={tipoRecordatorio !== "citas"}
              >
                <option value="">Todos</option>
                <option value="agendada">Agendada</option>
                <option value="hc_proxima">HC proxima</option>
                <option value="hc_reevaluacion">Reevaluación (visita)</option>
                <option value="cotizador">Cotizador</option>
                <option value="reservada_sin_turno">Reservada sin turno</option>
              </select>
            </div>

            <div className="md:col-span-2">
              <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-600">Busqueda</label>
              <input
                className="w-full rounded-lg border border-slate-300 px-3 py-2"
                value={busquedaInput}
                onChange={(e) => setBusquedaInput(e.target.value)}
                placeholder="Paciente, medico, DNI, telefono o ID"
              />
            </div>

            <div>
              <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-600">Orden</label>
              <select
                className="w-full rounded-lg border border-slate-300 px-3 py-2"
                value={ordenCitas}
                onChange={(e) => setOrdenCitas(e.target.value)}
              >
                <option value="prioridad">Por prioridad</option>
                <option value="fecha">Por fecha</option>
              </select>
            </div>

            <div className="flex items-end gap-2">
              <button
                type="button"
                onClick={aplicarBusqueda}
                className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800"
              >
                Buscar
              </button>
              <label className="inline-flex items-center gap-2 text-sm text-slate-700">
                <input
                  type="checkbox"
                  checked={soloSinGestion}
                  onChange={(e) => setSoloSinGestion(e.target.checked)}
                  disabled={tipoRecordatorio !== "citas"}
                />
                Solo pendientes
              </label>
            </div>
          </div>

          <div className="mt-5 rounded-2xl border border-indigo-200 bg-gradient-to-r from-indigo-50 via-sky-50 to-cyan-50 p-4">
            <div className="flex flex-col gap-1 md:flex-row md:items-center md:justify-between">
              <div>
                <h2 className="text-base font-bold text-indigo-900">Disponibilidad por medico y fecha</h2>
                <p className="text-xs text-indigo-700">
                  Vista rapida para recepcion: identifica horas ocupadas y libres para responder llamadas en segundos.
                </p>
              </div>
              {agendaMedicoData && (
                <div className="rounded-xl border border-indigo-200 bg-white/80 px-3 py-1.5 text-xs font-semibold text-indigo-800">
                  Programadas: {Number(agendaMedicoData?.citas?.length || 0)} · {ordenLlegada ? "Por orden de llegada" : `Libres: ${Number(agendaMedicoData?.horas_libres?.length || 0)}`}
                </div>
              )}
            </div>

            <div className="mt-3 grid grid-cols-1 gap-3 lg:grid-cols-6">
              <div className="lg:col-span-1">
                <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-indigo-700">Buscar medico</label>
                <input
                  className="w-full rounded-lg border border-indigo-200 bg-white px-3 py-2 text-sm"
                  value={busquedaMedicoDisponibilidad}
                  onChange={(e) => setBusquedaMedicoDisponibilidad(e.target.value)}
                  placeholder="Ej: perez"
                />
              </div>

              <div className="lg:col-span-2">
                <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-indigo-700">Medico</label>
                <select
                  className="w-full rounded-lg border border-indigo-200 bg-white px-3 py-2 text-sm"
                  value={medicoDisponibilidadId}
                  onChange={(e) => setMedicoDisponibilidadId(e.target.value)}
                >
                  <option value="">Seleccionar medico</option>
                  {medicosDisponibilidadFiltrados.map((m) => (
                    <option key={m.id} value={m.id}>
                      {`${m.nombre || ""} ${m.apellido || ""}`.trim() || `Medico #${m.id}`}
                      {m?.especialidad ? ` - ${m.especialidad}` : " - Sin especialidad"}
                    </option>
                  ))}
                </select>
                <div className="mt-1 text-[11px] text-indigo-700">
                  {medicosDisponibilidadFiltrados.length} medico(s) encontrado(s)
                </div>
              </div>

              <div className="lg:col-span-2">
                <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-indigo-700">Fecha</label>
                <input
                  type="date"
                  className="w-full rounded-lg border border-indigo-200 bg-white px-3 py-2 text-sm"
                  value={fechaDisponibilidad}
                  onChange={(e) => setFechaDisponibilidad(e.target.value)}
                />
              </div>

              <div className="flex items-end">
                <div className="grid w-full grid-cols-1 gap-2">
                  <button
                    type="button"
                    onClick={cargarAgendaPorMedico}
                    disabled={agendaMedicoLoading}
                    className="w-full rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-800 disabled:cursor-not-allowed disabled:opacity-60"
                  >
                    {agendaMedicoLoading ? "Consultando..." : "Consultar"}
                  </button>
                  <button
                    type="button"
                    onClick={copiarMensajeDisponibilidadRapida}
                    disabled={!agendaMedicoData || agendaMedicoLoading}
                    className="w-full rounded-lg border border-indigo-300 bg-white px-4 py-2 text-xs font-semibold text-indigo-800 hover:bg-indigo-50 disabled:cursor-not-allowed disabled:opacity-60"
                  >
                    Copiar respuesta rapida
                  </button>
                  <button
                    type="button"
                    onClick={() => setReservandoDisponibilidad(true)}
                    disabled={!agendaMedicoData || agendaMedicoLoading}
                    className="w-full rounded-lg bg-emerald-600 px-4 py-2 text-xs font-semibold text-white hover:bg-emerald-700 disabled:cursor-not-allowed disabled:opacity-60"
                    title="Reservar una cita con este médico y este día"
                  >
                    ➕ Reservar con este médico
                  </button>
                </div>
              </div>
            </div>

            {agendaMedicoError && (
              <div className="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                {agendaMedicoError}
              </div>
            )}

            {agendaMedicoData && !agendaMedicoError && (
              <div className="mt-4 space-y-3">
                <div className="flex flex-wrap items-center gap-2 rounded-xl border border-indigo-200 bg-white/80 px-3 py-2 text-xs text-indigo-900">
                  {medicoDisponibilidadActual && <AvatarMedico medico={medicoDisponibilidadActual} tamano={32} ampliable />}
                  <span className="font-semibold">Medico:</span>{" "}
                  {medicoDisponibilidadActual
                    ? `${medicoDisponibilidadActual.nombre || ""} ${medicoDisponibilidadActual.apellido || ""}`.trim()
                    : `#${agendaMedicoData.medico_id}`}
                  {medicoDisponibilidadActual?.especialidad ? ` (${medicoDisponibilidadActual.especialidad})` : ""}
                  <span className="mx-2 text-indigo-300">|</span>
                  <span className="font-semibold">Fecha:</span> {formatFecha(agendaMedicoData.fecha)}
                </div>

                <div className="rounded-xl border border-cyan-200 bg-cyan-50 px-3 py-2 text-xs text-cyan-900">
                  {construirMensajeDisponibilidadRapida() || "Sin mensaje disponible."}
                </div>

                <div className="flex flex-wrap items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-3 py-2 text-xs">
                  <span className="font-semibold text-amber-800">Filtro pago:</span>
                  <button
                    type="button"
                    onClick={() => setFiltroPagoDisponibilidad("todos")}
                    className={`rounded-full border px-2.5 py-1 font-semibold ${filtroPagoDisponibilidad === "todos" ? "border-amber-300 bg-white text-amber-800" : "border-amber-200 bg-amber-100 text-amber-700 hover:bg-amber-200"}`}
                  >
                    Todos ({Array.isArray(agendaMedicoData?.citas) ? agendaMedicoData.citas.length : 0})
                  </button>
                  <button
                    type="button"
                    onClick={() => setFiltroPagoDisponibilidad("saldo_pendiente")}
                    className={`rounded-full border px-2.5 py-1 font-semibold ${filtroPagoDisponibilidad === "saldo_pendiente" ? "border-rose-300 bg-white text-rose-700" : "border-rose-200 bg-rose-100 text-rose-700 hover:bg-rose-200"}`}
                  >
                    Solo saldo pendiente ({(Array.isArray(agendaMedicoData?.citas) ? agendaMedicoData.citas : []).filter((cita) => Number(cita?.saldo_pendiente || 0) > 0).length})
                  </button>
                </div>

                <div className="rounded-xl border border-indigo-200 bg-white/80 px-3 py-2 text-xs text-indigo-900">
                  <span className="font-semibold">Importante:</span> el saldo se cobra por cotización (no por cada servicio).
                  <span className="mx-2 text-indigo-300">|</span>
                  Servicios con saldo: <span className="font-semibold">{resumenSaldoDisponibilidad.serviciosConSaldo}</span>
                  <span className="mx-1 text-indigo-300">·</span>
                  Cotizaciones con saldo: <span className="font-semibold">{resumenSaldoDisponibilidad.cotizacionesConSaldo}</span>
                </div>

                {ordenLlegada ? (
                  <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-3 py-3 text-xs text-emerald-900">
                    <b>Atención por orden de llegada:</b> esta clínica no usa turnos con hora fija. Las citas de abajo conservan su hora de referencia;
                    el paciente se atiende según su llegada.
                  </div>
                ) : (
                  <>
                <div className="grid grid-cols-1 gap-3 xl:grid-cols-2">
                  <div className="rounded-xl border border-emerald-200 bg-emerald-50 p-3">
                    <div className="mb-2 flex items-center justify-between gap-2 text-xs">
                      <span className="font-semibold uppercase tracking-wide text-emerald-700">Horas libres</span>
                      {horasLibresResumen.total > horasLibresResumen.limite && (
                        <button
                          type="button"
                          onClick={() => setMostrarTodasHorasLibres((prev) => !prev)}
                          className="rounded-full border border-emerald-300 bg-white px-2 py-0.5 font-semibold text-emerald-700 hover:bg-emerald-100"
                        >
                          {mostrarTodasHorasLibres
                            ? "Ver menos"
                            : `Ver todas (+${horasLibresResumen.ocultas})`}
                        </button>
                      )}
                    </div>
                    {horasLibresResumen.total > 0 ? (
                      <div className="flex flex-wrap gap-2">
                        {horasLibresResumen.visible.map((hora) => (
                          <button
                            key={`libre-${hora}`}
                            type="button"
                            onClick={() => irAAgendarConHora(horaHm(hora))}
                            className="rounded-full border border-emerald-300 bg-white px-2.5 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-100"
                            title="Ir a agendar en esta hora"
                          >
                            {horaHm(hora)}
                          </button>
                        ))}
                        {!mostrarTodasHorasLibres && horasLibresResumen.ocultas > 0 && (
                          <span className="rounded-full border border-emerald-300 bg-emerald-100 px-2.5 py-1 text-xs font-semibold text-emerald-700">
                            +{horasLibresResumen.ocultas} más
                          </span>
                        )}
                      </div>
                    ) : (
                      <div className="text-xs text-emerald-700">No hay turnos con hora fija para esta fecha. Se puede atender sin turno, por orden de llegada.</div>
                    )}
                  </div>

                  <div className="rounded-xl border border-rose-200 bg-rose-50 p-3">
                    <div className="mb-2 flex items-center justify-between gap-2 text-xs">
                      <span className="font-semibold uppercase tracking-wide text-rose-700">Horas ocupadas</span>
                      {horasOcupadasResumen.total > horasOcupadasResumen.limite && (
                        <button
                          type="button"
                          onClick={() => setMostrarTodasHorasOcupadas((prev) => !prev)}
                          className="rounded-full border border-rose-300 bg-white px-2 py-0.5 font-semibold text-rose-700 hover:bg-rose-100"
                        >
                          {mostrarTodasHorasOcupadas
                            ? "Ver menos"
                            : `Ver todas (+${horasOcupadasResumen.ocultas})`}
                        </button>
                      )}
                    </div>
                    {horasOcupadasResumen.total > 0 ? (
                      <div className="flex flex-wrap gap-2">
                        {horasOcupadasResumen.visible.map((hora) => (
                          <span
                            key={`ocupada-${hora}`}
                            className="rounded-full border border-rose-300 bg-white px-2.5 py-1 text-xs font-semibold text-rose-700"
                          >
                            {horaHm(hora)}
                          </span>
                        ))}
                        {!mostrarTodasHorasOcupadas && horasOcupadasResumen.ocultas > 0 && (
                          <span className="rounded-full border border-rose-300 bg-rose-100 px-2.5 py-1 text-xs font-semibold text-rose-700">
                            +{horasOcupadasResumen.ocultas} más
                          </span>
                        )}
                      </div>
                    ) : (
                      <div className="text-xs text-rose-700">No hay horas ocupadas para esta fecha.</div>
                    )}
                  </div>
                </div>

                  </>
                )}

                <div className="rounded-xl border border-indigo-200 bg-white">
                  <div className="border-b border-indigo-100 px-3 py-2 text-[11px] text-indigo-700">
                    Lista compacta: usa scroll dentro de la tabla para ver más filas.
                  </div>
                  <div className="max-h-[430px] overflow-auto">
                  <table className="min-w-full text-xs">
                    <thead className="sticky top-0 z-10 bg-indigo-100 text-indigo-900">
                      <tr>
                        <th className="p-2 text-left">Hora</th>
                        <th className="p-2 text-left">Paciente</th>
                        <th className="p-2 text-left">Servicio</th>
                        <th className="p-2 text-left">Origen</th>
                        <th className="p-2 text-left">Estado</th>
                        <th className="p-2 text-left">Pago</th>
                      </tr>
                    </thead>
                    <tbody>
                      {bloquesDisponibilidad.length === 0 ? (
                        <tr>
                          <td colSpan={6} className="p-3 text-center text-slate-500">
                            {filtroPagoDisponibilidad === "saldo_pendiente"
                              ? "No hay citas con saldo pendiente para este medico en la fecha seleccionada."
                              : "Sin citas programadas para este medico en la fecha seleccionada."}
                          </td>
                        </tr>
                      ) : (
                        bloquesDisponibilidad.map((bloque) => {
                          const citasBloque = Array.isArray(bloque?.citas) ? bloque.citas : [];
                          const cabecera = citasBloque[0] || null;
                          const esGrupoCotizacion = Number(bloque?.cotizacion_id || 0) > 0 && citasBloque.length > 1;
                          const cotizacionesBloque = Array.from(
                            new Set(
                              citasBloque
                                .map((c) => Number(c?.cotizacion_id || 0))
                                .filter((id) => id > 0)
                            )
                          );
                          const esPaqueteFinancieroGrupo = esGrupoCotizacion && cotizacionesBloque.length <= 1;
                          const pagoGrupo = consolidarPagoGrupo(citasBloque, Number(bloque?.cotizacion_id || 0));
                          const estadoCotizacion = String(pagoGrupo?.cotizacion_estado || cabecera?.cotizacion_estado || "").toLowerCase();
                          const estadoGrupo = estadoCotizacion === "pagado" || estadoCotizacion === "pagada"
                            ? "Pagado"
                            : Number(pagoGrupo?.saldo_pendiente || cabecera?.saldo_pendiente || 0) > 0
                              ? "Con saldo pendiente"
                              : "Sin saldo";

                          return (
                            <Fragment key={bloque.key}>
                              {esGrupoCotizacion && cabecera && (
                                <tr className="border-t border-indigo-200 bg-indigo-50/70">
                                  <td className="p-2 font-semibold text-indigo-900">Grupo</td>
                                  <td className="p-2 text-indigo-900">
                                    {Number(cabecera?.paciente_id || 0) > 0 ? (
                                      <button
                                        type="button"
                                        onClick={() => enfocarPacienteRecordatorio(cabecera)}
                                        className="inline-flex items-center gap-1 rounded-md border border-indigo-300 bg-indigo-100 px-2 py-0.5 font-semibold text-indigo-800 hover:border-indigo-500 hover:bg-indigo-200"
                                        title="Ir al recordatorio de este paciente y resaltar su fila"
                                      >
                                        <span>Ver en tabla</span>
                                        <span className="underline">{cabecera.paciente_nombre || "-"}</span>
                                      </button>
                                    ) : (
                                      <span>{cabecera?.paciente_nombre || "-"}</span>
                                    )}
                                  </td>
                                  <td className="p-2 text-indigo-900">
                                    Cotización #{Number(bloque.cotizacion_id)} · {citasBloque.length} servicios
                                  </td>
                                  <td className="p-2 text-indigo-700">Agrupado</td>
                                  <td className="p-2 text-indigo-700">{estadoGrupo}</td>
                                  <td className="p-2">
                                    <span className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${disponibilidadPagoBadge({ ...cabecera, ...pagoGrupo, _saldo_repetido_cotizacion: false })}`}>
                                      {disponibilidadPagoLabel({ ...cabecera, ...pagoGrupo, _saldo_repetido_cotizacion: false })}
                                    </span>
                                  </td>
                                </tr>
                              )}

                              {citasBloque.map((cita) => {
                                const citaRender = (esGrupoCotizacion && esPaqueteFinancieroGrupo)
                                  ? { ...cita, ...pagoGrupo, _saldo_repetido_cotizacion: true }
                                  : { ...cita, _saldo_repetido_cotizacion: false };
                                const pagoFilaLabel = esPaqueteFinancieroGrupo ? "Incluido en paquete" : disponibilidadPagoLabel(citaRender);
                                const pagoFilaBadge = esPaqueteFinancieroGrupo
                                  ? "border-violet-300 bg-violet-50 text-violet-800"
                                  : disponibilidadPagoBadge(citaRender);
                                const pagoFilaTitle = esPaqueteFinancieroGrupo
                                  ? "El cobro se controla a nivel del paquete completo."
                                  : (citaRender?._saldo_repetido_cotizacion ? "Este servicio comparte el mismo saldo de la cotización; no se suma aparte." : "");
                                return (
                                  <tr key={`${cita.origen}-${cita.id}`} className={`border-t border-indigo-50 ${esGrupoCotizacion ? "bg-indigo-50/20" : ""}`}>
                                    <td className="p-2 font-semibold text-indigo-800">{horaHm(cita.hora)}</td>
                                    <td className="p-2 text-slate-700">
                                      {Number(cita?.paciente_id || 0) > 0 ? (
                                        <button
                                          type="button"
                                          onClick={() => enfocarPacienteRecordatorio(cita)}
                                          className="inline-flex items-center gap-1 rounded-md border border-indigo-300 bg-indigo-50 px-2 py-0.5 font-semibold text-indigo-800 hover:border-indigo-500 hover:bg-indigo-100"
                                          title="Ir al recordatorio de este paciente y resaltar su fila"
                                        >
                                          <span>Ver</span>
                                          <span className="underline">{cita.paciente_nombre || "-"}</span>
                                        </button>
                                      ) : (
                                        <span>{cita.paciente_nombre || "-"}</span>
                                      )}
                                    </td>
                                    <td className="p-2 text-slate-700">
                                      <div className="flex flex-wrap items-center gap-1">
                                        <span>
                                          {esGrupoCotizacion ? "• " : ""}
                                          {cita.detalle_base || cita.detalle || cita.servicio || "-"}
                                        </span>
                                        {Number(cita?.es_adicional_dinamico || 0) === 1 && (
                                          <span className="inline-flex rounded-full border border-orange-300 bg-orange-100 px-2 py-0.5 text-[10px] font-semibold text-orange-800">
                                            Adicional autorizado
                                          </span>
                                        )}
                                      </div>
                                    </td>
                                    <td className="p-2 text-slate-600">
                                      {cita.origen === "agenda_servicio" ? "Agenda" : cita.origen === "reevaluacion" ? (
                                        <span className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${REEVALUACION_BADGE_CLASSES}`}>🔄 Reevaluación</span>
                                      ) : "Consulta"}
                                    </td>
                                    <td className="p-2 text-slate-600">{cita.estado || "-"}</td>
                                    <td className="p-2">
                                      <span
                                        className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${pagoFilaBadge}`}
                                        title={pagoFilaTitle}
                                      >
                                        {pagoFilaLabel}
                                      </span>
                                    </td>
                                  </tr>
                                );
                              })}
                            </Fragment>
                          );
                        })
                      )}
                    </tbody>
                  </table>
                  </div>
                </div>
              </div>
            )}
          </div>
        </div>

        {error && (
          <div className="rounded-xl border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-700">{error}</div>
        )}

        {mensaje && (
          <div className="rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-700">{mensaje}</div>
        )}

        <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
          <button
            type="button"
            onClick={() => setVistaRapida("urgentes")}
            className={`rounded-xl border px-4 py-3 text-left ${vistaRapida === "urgentes" ? "border-rose-300 bg-rose-50" : "border-slate-200 bg-white"}`}
          >
            <div className="text-xs text-slate-500">Urgentes</div>
            <div className="text-xl font-bold text-rose-700">{metricas.urgentes}</div>
          </button>
          <button
            type="button"
            onClick={() => setVistaRapida("todas")}
            className={`rounded-xl border px-4 py-3 text-left ${vistaRapida === "todas" ? "border-sky-300 bg-sky-50" : "border-slate-200 bg-white"}`}
          >
            <div className="text-xs text-slate-500">Citas hoy</div>
            <div className="text-xl font-bold text-sky-700">{metricas.hoy}</div>
          </button>
          <button
            type="button"
            onClick={() => setVistaRapida("sin_telefono")}
            className={`rounded-xl border px-4 py-3 text-left ${vistaRapida === "sin_telefono" ? "border-amber-300 bg-amber-50" : "border-slate-200 bg-white"}`}
          >
            <div className="text-xs text-slate-500">Sin telefono</div>
            <div className="text-xl font-bold text-amber-700">{metricas.sinTelefono}</div>
          </button>
          <button
            type="button"
            onClick={() => setVistaRapida("confirmadas")}
            className={`rounded-xl border px-4 py-3 text-left ${vistaRapida === "confirmadas" ? "border-emerald-300 bg-emerald-50" : "border-slate-200 bg-white"}`}
          >
            <div className="text-xs text-slate-500">Confirmadas</div>
            <div className="text-xl font-bold text-emerald-700">{metricas.confirmadas}</div>
          </button>
          <button
            type="button"
            onClick={() => setVistaRapida(vistaRapida === "atendidas" ? "todas" : "atendidas")}
            className={`rounded-xl border px-4 py-3 text-left ${vistaRapida === "atendidas" ? "border-violet-300 bg-violet-50" : "border-slate-200 bg-white"}`}
          >
            <div className="text-xs text-slate-500">Atendidas HC</div>
            <div className="text-xl font-bold text-violet-700">{metricas.atendidas}</div>
          </button>
        </div>

        <div className="rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs text-slate-700 flex flex-wrap gap-3">
          <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-rose-500" /> Critico: {resumenPrioridad.critico}</span>
          <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-amber-500" /> Alto: {resumenPrioridad.alto}</span>
          <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-sky-500" /> Normal: {resumenPrioridad.normal}</span>
          <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-slate-500" /> Bajo: {resumenPrioridad.bajo}</span>
          <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-violet-500" /> Atendido: {resumenPrioridad.atendido}</span>
          <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-emerald-500" /> Resuelto: {resumenPrioridad.resuelto}</span>
          <button
            type="button"
            onClick={() => setVistaRapida(vistaRapida === "criticos" ? "todas" : "criticos")}
            className={`ml-auto rounded-lg border px-3 py-1.5 text-xs font-semibold ${vistaRapida === "criticos" ? "border-rose-300 bg-rose-50 text-rose-700" : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50"}`}
          >
            {vistaRapida === "criticos" ? "Ver todas" : "Solo criticos"}
          </button>
          <button
            type="button"
            onClick={enfocarSiguienteLlamada}
            disabled={!siguienteLlamada}
            className="rounded-lg border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-700 hover:bg-indigo-100 disabled:opacity-50 disabled:cursor-not-allowed"
            title={siguienteLlamada ? `Siguiente: Cita #${siguienteLlamada.id}` : "No hay citas pendientes"}
          >
            Siguiente llamada
          </button>
          <button
            type="button"
            onClick={editarPlantillasWa}
            className="rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-100"
            title="Ver o editar los mensajes de WhatsApp por tipo de servicio"
          >
            Plantillas de WhatsApp
          </button>
          <button
            type="button"
            onClick={() => setReservando(true)}
            className="rounded-lg border border-indigo-600 bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700"
            title="Reservar una cita en pocos pasos"
          >
            ➕ Reservar cita
          </button>
        </div>

        <div className="rounded-xl border border-slate-200 bg-white px-4 py-3 text-xs text-slate-700 flex flex-wrap gap-3">
          <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-emerald-500" /> Pagados: {resumenPago.pagados}</span>
          <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-rose-500" /> Con saldo pendiente: {resumenPago.conSaldo}</span>
          <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-slate-400" /> Sin saldo: {resumenPago.sinSaldo}</span>
          <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-slate-300" /> Sin cobro: {resumenPago.sinCobro}</span>
          {resumenPago.anulados > 0 && (
            <span className="inline-flex items-center gap-1"><span className="h-2.5 w-2.5 rounded-full bg-fuchsia-500" /> Cobro anulado: {resumenPago.anulados}</span>
          )}
        </div>

        <div className="overflow-x-auto rounded-2xl border border-slate-200 bg-white shadow-sm">
          {Number(pacienteFoco?.id || 0) > 0 && (
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-indigo-100 bg-indigo-50 px-4 py-2 text-xs text-indigo-900">
              <span>
                Mostrando recordatorios del paciente: <strong>{pacienteFoco?.nombre || `#${Number(pacienteFoco?.id || 0)}`}</strong>
              </span>
              <button
                type="button"
                onClick={limpiarFocoPaciente}
                className="rounded-md border border-indigo-300 bg-white px-2.5 py-1 font-semibold text-indigo-700 hover:bg-indigo-100"
              >
                Limpiar foco paciente
              </button>
            </div>
          )}
          <table className="min-w-full text-sm">
            <thead className="bg-slate-100 text-slate-700">
              <tr>
                <th className="p-3 text-left">Cita</th>
                <th className="p-3 text-left">Prioridad</th>
                <th className="p-3 text-left">Paciente</th>
                <th className="p-3 text-left">Servicio</th>
                <th className="p-3 text-left">Detalle</th>
                <th className="p-3 text-left">Medico</th>
                <th className="p-3 text-left">Estado gestion</th>
                <th className="p-3 text-left">Intentos</th>
                <th className="p-3 text-left">Observacion</th>
                <th className="p-3 text-left">Acciones</th>
              </tr>
            </thead>
            <tbody className={loading ? "opacity-60 transition-opacity" : ""}>
              {loading && itemsPriorizados.length === 0 ? (
                <tr>
                  <td colSpan={10} className="p-5 text-center text-slate-500">Cargando recordatorios...</td>
                </tr>
              ) : itemsPriorizados.length === 0 ? (
                <tr>
                  <td colSpan={10} className="p-5 text-center text-slate-500">No hay citas para la vista seleccionada.</td>
                </tr>
              ) : (
                itemsPaginados.map((item) => {
                  const diasRestantes = item.diasRestantes;
                  const esHcProxima = esConsultaHcProxima(item);
                  const esFaltaCancelar = esRecordatorioFaltaCancelar(item);
                  const esReevaluacion = esRecordatorioReevaluacion(item);
                  const esVisitaReevaluacion = String(item?.origen_consulta || "") === "hc_reevaluacion";
                  const reevSavingKey = `rev-${Number(item?.id || 0)}`;
                  const esControl = Number(item?.es_control || 0) === 1;
                  const esTipoProgramada = String(item?.tipo_consulta || "").toLowerCase() === "programada";
                  const mostrarBadgeTipo = !(esHcProxima && esTipoProgramada);
                  const estadoCotizacion = String(item?.cotizacion_estado || "").toLowerCase();
                  const cotizacionPagada =
                    estadoCotizacion === "pagado" || estadoCotizacion === "pagada" || estadoCotizacion === "control" || estadoCotizacion === "exonerada";
                  const puedeRegistrarCobro = !item.cotizacion_id
                    && !esControl
                    && (item.estado_consulta === "falta_cancelar" || Number(item.hc_origen_id || 0) > 0);
                  const cotizacionId = Number(item?.cotizacion_id || 0);
                  const cotizacionesDetalle = resolverCotizacionesDetalleRow(item);
                  const esPaqueteFinanciero = esUnidadPaqueteFinanciera(item);
                  const detalleExpanded = Boolean(detalleExpandedRows[item._rowKey]);
                  const detalleLoading = cotizacionesDetalle.some((id) => Boolean(detalleCotizacionLoading[id]));
                  const detalleCaches = cotizacionesDetalle
                    .map((id) => detalleCotizacionCache[id])
                    .filter(Boolean);
                  const detalleErrores = detalleCaches.filter((cache) => cache?.ok === false);
                  const detalleCache = detalleErrores.length > 0
                    ? detalleErrores[0]
                    : { ok: true };
                  const detalleItems = detalleCaches
                    .filter((cache) => cache?.ok && Array.isArray(cache?.items))
                    .flatMap((cache) => cache.items);
                  const detallesPorTipo = detalleItems.reduce((acc, det) => {
                    const key = String(det?.tipo_label || "Servicio");
                    acc[key] = (acc[key] || 0) + 1;
                    return acc;
                  }, {});
                  const tiposDetalle = ordenarTiposDetalle(Object.keys(detallesPorTipo));
                  const filtroDetalleRaw = String(detalleTipoFiltroRows[item._rowKey] || "todos");
                  const filtroDetalleActivo = filtroDetalleRaw === "todos" || tiposDetalle.includes(filtroDetalleRaw)
                    ? filtroDetalleRaw
                    : "todos";
                  const detalleItemsFiltrados = filtroDetalleActivo === "todos"
                    ? detalleItems
                    : detalleItems.filter((det) => String(det?.tipo_label || "") === filtroDetalleActivo);
                  const colaEstado = String(item?.cola_estado || "pendiente").toLowerCase();
                  const colaCorrelativo = Number(item?.cola_correlativo || 0);
                  const colaEsSiguiente = Number(item?.cola_es_siguiente || 0) === 1;
                  const colaPrioridad = String(item?.cola_prioridad || "normal").toLowerCase();
                  const colaSavingKey = `cola-${String(item?._rowKey || item?.id || "")}`;
                  const referenciaOrigen = String(item?.origen_consulta || "") === "agenda_servicio"
                    ? `Ref agenda #${Number(item?.id || 0)}`
                    : esReevaluacion
                      ? `Ref reevaluación #${Number(item?.id || 0)} (consulta #${Number(item?.consulta_origen_id || 0)})`
                      : `Ref consulta #${Number(item?.id || 0)}`;
                  return (
                    <Fragment key={item._rowKey}>
                      <tr
                        id={`rc-row-${item._rowKey}`}
                        className={`border-t border-slate-100 align-top hover:bg-slate-50/70 ${item.prioridad.nivel === "critico" ? "bg-rose-50/30" : ""} ${filaActivaId === item._rowKey ? "ring-2 ring-indigo-400 bg-indigo-50/60" : ""} ${filaFlashId === item._rowKey ? "ring-4 ring-amber-400 bg-amber-100/80 shadow-[0_0_0_4px_rgba(251,191,36,0.25)] animate-pulse" : ""}`}
                      >
                        <td className="p-3">
                          <div className="mt-1 text-[11px] text-slate-500">{referenciaOrigen}</div>
                          <div className="mt-1">
                            {esFaltaCancelar ? (
                              <span className="inline-flex rounded-full border border-amber-200 bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-700">
                                Falta cancelar
                              </span>
                            ) : esReevaluacion || esVisitaReevaluacion ? (
                              <span className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${REEVALUACION_BADGE_CLASSES}`}>
                                🔄 Reevaluación{esVisitaReevaluacion ? " · llegó" : ""}
                              </span>
                            ) : (
                              <span className="inline-flex rounded-full border border-sky-200 bg-sky-50 px-2 py-0.5 text-[11px] font-semibold text-sky-700">
                                Cita
                              </span>
                            )}
                          </div>
                          <div className="text-xs text-slate-600">
                            {esReevaluacion
                              ? formatReevaluacionCuando(item.fecha, item.hora, Number(item?.reevaluacion_sin_hora_fija || 0) === 1)
                              : formatFechaHora(item.fecha, item.hora)}
                          </div>
                          <div className="text-xs font-semibold text-rose-700">
                            {esFaltaCancelar
                              ? "Pendiente cobro"
                              : esReevaluacion && Number.isFinite(diasRestantes) && diasRestantes < 0
                                ? `Atrasada ${Math.abs(diasRestantes)} d`
                                : diasRestantes === 0
                                ? "Hoy"
                                : diasRestantes === 1
                                  ? "Manana"
                                  : `${diasRestantes} dias`}
                          </div>
                        </td>
                        <td className="p-3">
                          <span className={`inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold ${item.prioridad.badge}`}>
                            {item.prioridad.etiqueta}
                          </span>
                        </td>
                        <td className="p-3">
                          <div className="font-semibold text-slate-800">{item.paciente_nombre} {item.paciente_apellido}</div>
                          <HospitalizadoBadge cama={item.hospitalizado_cama} className="mb-0.5" />
                          <div className="text-xs text-slate-600">DNI: {item.paciente_dni || "-"}</div>
                          <div className="text-xs text-slate-600">Tel: {item.paciente_telefono || "Sin telefono"}</div>
                          <div className="mt-1">
                            {mostrarBadgeTipo && (
                              <span className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${tipoConsultaBadge(item)}`}>
                                {tipoConsultaLabel(item)}
                              </span>
                            )}
                            {esHcProxima && (
                              <span className="ml-1 inline-flex rounded-full border border-indigo-200 bg-indigo-100 px-2 py-0.5 text-[11px] font-semibold text-indigo-700">
                                HC proxima
                              </span>
                            )}
                            {esControl && (
                              <span className="ml-1 inline-flex rounded-full border border-sky-200 bg-sky-100 px-2 py-0.5 text-[11px] font-semibold text-sky-700">
                                Sin costo
                              </span>
                            )}
                          </div>
                        </td>
                        <td className="p-3">
                          <span className={`inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold ${esReevaluacion ? REEVALUACION_BADGE_CLASSES : tipoServicioBadge(item)}`}>
                            {tipoServicioLabel(item)}
                          </span>
                          {esReevaluacion && (
                            <div className="mt-1 text-[11px] text-slate-500">
                              Misma atención{item?.consulta_origen_fecha ? ` del ${formatFecha(item.consulta_origen_fecha)}` : ""}
                              {item?.reevaluacion_motivo ? ` · ${item.reevaluacion_motivo}` : ""}
                            </div>
                          )}
                          {String(item?.origen_consulta || "") === "agenda_servicio" && (
                            <div className="mt-1 text-[11px] text-slate-500">Agenda servicio</div>
                          )}
                          {Number(item?.servicios_count || item?.agendas_count || 0) > 1 && (
                            <div className="mt-1 text-[11px] text-slate-500">
                              {esPaqueteFinanciero ? "Paquete" : "Grupo episodio"} · {Number(item.servicios_count || item.agendas_count || 0)} servicios{Number(item?.fechas_count || 0) > 1 ? ` · ${Number(item.fechas_count || 0)} fechas` : ""}
                            </div>
                          )}
                          <div className="mt-1">
                            {esReevaluacion ? (
                              <span className="inline-flex rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">
                                Sin costo (control)
                              </span>
                            ) : (
                              <span className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${pagoServicioBadge(item)}`}>
                                {pagoServicioLabel(item)}
                              </span>
                            )}
                          </div>
                          {!esReevaluacion && (esFaltaCancelar || esPaqueteFinanciero || esCobroAnulado(item)) && (
                            <div className="mt-1">
                              <span className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${origenFinancieroBadge(item)}`}>
                                {origenFinancieroLabel(item)}
                              </span>
                            </div>
                          )}
                        </td>
                        <td className="p-3">
                          {cotizacionId > 0 ? (
                            <button
                              type="button"
                              onClick={() => toggleDetalleRow(item)}
                              className="inline-flex items-center gap-1 rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-100"
                              title={detalleExpanded ? "Ocultar detalle" : "Ver detalle de servicios"}
                            >
                              {detalleExpanded ? "▾" : "▸"} Detalle
                            </button>
                          ) : (
                            <span className="text-xs text-slate-400">Sin detalle</span>
                          )}
                        </td>
                        <td className="p-3 text-slate-700">{esFaltaCancelar ? "-" : (`${item.medico_nombre || ""} ${item.medico_apellido || ""}`.trim() || <span className="text-xs text-slate-400">Sin médico</span>)}</td>
                        <td className="p-3">
                          {esFaltaCancelar ? (
                            <>
                              <span className="inline-flex rounded-full border border-amber-200 bg-amber-100 px-2.5 py-1 text-xs font-semibold text-amber-700">
                                💰 {String(item?.cotizacion_estado || "").toLowerCase() === "parcial" ? "Pago parcial" : "Falta cancelar"}
                              </span>
                              {item?.promesa_fecha && (
                                <div className={`mt-1 text-xs font-semibold ${Number(item.promesa_vencida) === 1 ? "text-red-700" : "text-indigo-700"}`} title={item.promesa_nota || ""}>
                                  {Number(item.promesa_vencida) === 1 ? "⚠ Promesa vencida" : "📅 Pagará"} {formatFecha(item.promesa_fecha)}
                                </div>
                              )}
                            </>
                          ) : (() => {
                            const principal = estadoPrincipalItem(item, colaEstado);
                            const prox = item.fecha_proximo_contacto ? String(item.fecha_proximo_contacto).replace("T", " ").slice(0, 16) : "";
                            const prioridadEspecial = !esReevaluacion && colaPrioridad !== "normal" && colaPrioridad !== "";
                            return (
                              <>
                                {principal.tipo === "llegada" ? (
                                  <LlegadaBadge llegadaEn={item.llegada_en} esperaMin={item.espera_min} />
                                ) : (
                                  <span className={`inline-flex rounded-full border px-2.5 py-1 text-xs font-semibold ${principal.cls}`}>
                                    {principal.texto}
                                  </span>
                                )}
                                {prox && <div className="mt-1 text-xs text-slate-500">Llamar de nuevo:  {prox}</div>}
                                {item?.promesa_fecha && (
                                  <div className={`mt-1 text-xs font-semibold ${Number(item.promesa_vencida) === 1 ? "text-red-700" : "text-indigo-700"}`} title={item.promesa_nota || ""}>
                                    {Number(item.promesa_vencida) === 1 ? "⚠ Promesa vencida" : "📅 Pagará"} {formatFecha(item.promesa_fecha)}
                                  </div>
                                )}
                                {(colaEsSiguiente || prioridadEspecial) && (
                                  <div className="mt-1 flex flex-wrap gap-1">
                                    {colaEsSiguiente && (
                                      <span className="inline-flex rounded-full border border-indigo-200 bg-indigo-100 px-2 py-0.5 text-[11px] font-semibold text-indigo-700">
                                        Siguiente{colaCorrelativo > 0 ? ` · N-${colaCorrelativo}` : ""}
                                      </span>
                                    )}
                                    {prioridadEspecial && (
                                      <span className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${colaPrioridadBadge(colaPrioridad)}`}>
                                        {colaPrioridadLabel(colaPrioridad)}
                                      </span>
                                    )}
                                  </div>
                                )}
                              </>
                            );
                          })()}
                        </td>
                        <td className="p-3 text-slate-700">{item.intentos || 0}</td>
                        <td className="p-3 text-xs text-slate-600">{item.observacion || "-"}</td>
                        <td className="p-3">
                          <div className="flex flex-wrap gap-2">
                            {esFaltaCancelar ? (
                              Number(item?.cotizacion_id || 0) > 0 ? (
                                <>
                                <button
                                  type="button"
                                  onClick={() => navigate(`/cobrar-cotizacion/${Number(item.cotizacion_id)}`)}
                                  className="rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-800 hover:bg-amber-100"
                                >
                                  💰 {Number(item?.saldo_pendiente || 0) > 0 ? `Cobrar saldo S/ ${Number(item.saldo_pendiente).toFixed(2)}` : "Ir a cobrar"}
                                </button>
                                <button
                                  type="button"
                                  onClick={() => enviarWhatsAppCobro(item)}
                                  disabled={!String(item?.paciente_telefono || "").trim()}
                                  className="rounded-lg border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-800 hover:bg-emerald-100 disabled:cursor-not-allowed disabled:opacity-50"
                                  title={!String(item?.paciente_telefono || "").trim() ? "Paciente sin teléfono" : "Recordar el saldo por WhatsApp"}
                                >
                                  WhatsApp
                                </button>
                                <button
                                  type="button"
                                  onClick={() => guardarPromesaPago(item)}
                                  title="Registrar cuándo prometió pagar"
                                  className="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-100"
                                >
                                  📅 {item?.promesa_fecha ? "Cambiar promesa" : "¿Cuándo pagará?"}
                                </button>
                                </>
                              ) : (
                                <span className="text-xs text-slate-500">Sin cotización vinculada</span>
                              )
                            ) : esReevaluacion ? (
                              <>
                                <button
                                  type="button"
                                  onClick={() => marcarLlegadaReevaluacion(item)}
                                  disabled={savingId === reevSavingKey}
                                  className="rounded-lg border border-emerald-500 bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50"
                                  title="El paciente llegó: crea su visita sin costo y la pasa a la cola del médico"
                                >
                                  ✅ Marcar llegada
                                </button>
                                <button
                                  type="button"
                                  onClick={() => enviarRecordatorioWhatsApp(item)}
                                  disabled={!String(item?.paciente_telefono || "").trim() || savingId === reevSavingKey}
                                  className="rounded-lg border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-800 hover:bg-emerald-100 disabled:cursor-not-allowed disabled:opacity-50"
                                  title={!String(item?.paciente_telefono || "").trim() ? "Paciente sin teléfono" : "Enviar recordatorio por WhatsApp"}
                                >
                                  WhatsApp
                                </button>
                                <button
                                  type="button"
                                  onClick={() => guardarGestionReevaluacion(item, "contactado")}
                                  disabled={savingId === reevSavingKey}
                                  className="rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-xs font-semibold text-sky-700 hover:bg-sky-100"
                                >
                                  Llamado
                                </button>
                                <button
                                  type="button"
                                  onClick={() => guardarGestionReevaluacion(item, "confirmado")}
                                  disabled={savingId === reevSavingKey}
                                  className="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-100"
                                >
                                  Confirmo
                                </button>
                                <button
                                  type="button"
                                  onClick={() => guardarGestionReevaluacion(item, "no_contesta")}
                                  disabled={savingId === reevSavingKey}
                                  className="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-700 hover:bg-amber-100"
                                >
                                  No contesta
                                </button>
                                <button
                                  type="button"
                                  onClick={() => reprogramarReevaluacion(item)}
                                  disabled={savingId === reevSavingKey}
                                  className="rounded-lg border border-fuchsia-200 bg-fuchsia-50 px-2.5 py-1 text-xs font-semibold text-fuchsia-700 hover:bg-fuchsia-100"
                                >
                                  Reprogramar
                                </button>
                                <button
                                  type="button"
                                  onClick={() => marcarNoAsistioReevaluacion(item)}
                                  disabled={savingId === reevSavingKey}
                                  className="rounded-lg border border-slate-300 bg-slate-50 px-2.5 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-100"
                                >
                                  No asistió
                                </button>
                                <button
                                  type="button"
                                  onClick={() => cancelarReevaluacion(item)}
                                  disabled={savingId === reevSavingKey}
                                  className="rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs font-semibold text-rose-700 hover:bg-rose-100"
                                >
                                  Cancelar
                                </button>
                              </>
                            ) : esVisitaReevaluacion ? (
                              <button
                                type="button"
                                onClick={() => deshacerLlegadaReevaluacion(item)}
                                disabled={Number(item?.reevaluacion_id || 0) <= 0 || String(item?.reevaluacion_estado || "") !== "en_espera"}
                                className="rounded-lg border border-slate-300 bg-slate-50 px-2.5 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50"
                                title={String(item?.reevaluacion_estado || "") === "en_espera" ? "Anula la visita y devuelve el paciente a pendiente" : "El médico ya inició la revisión"}
                              >
                                ↩ Deshacer llegada
                              </button>
                            ) : (
                              <>
                                <button
                                  type="button"
                                  onClick={() => enviarRecordatorioWhatsApp(item)}
                                  disabled={!String(item?.paciente_telefono || "").trim() || String(item?.estado_gestion || "").toLowerCase() === "cancelado" || consultaAtendidaEnHC(item)}
                                  className="rounded-lg border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-800 hover:bg-emerald-100 disabled:cursor-not-allowed disabled:opacity-50"
                                  title={!String(item?.paciente_telefono || "").trim() ? "Paciente sin teléfono" : "Enviar recordatorio por WhatsApp"}
                                >
                                  WhatsApp
                                </button>
                                {puedeRegistrarCobro && (
                                  <button
                                    type="button"
                                    onClick={() => crearCotizacion(item)}
                                    disabled={savingId === item.id}
                                    className="rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-800 hover:bg-amber-100"
                                  >
                                    💰 Registrar Cobro
                                  </button>
                                )}
                                {esRecordatorioAgendaServicio(item) ? (
                                  // ═══ Flujo AGENDA SERVICIOS ═══
                                  <>
                                    <button
                                      type="button"
                                      onClick={() => guardarGestionAgenda(item, "contactado")}
                                      disabled={savingId === item.id}
                                      className="rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-xs font-semibold text-sky-700 hover:bg-sky-100"
                                    >
                                      Llamado
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() => guardarGestionAgenda(item, "confirmado")}
                                      disabled={savingId === item.id}
                                      className="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-100"
                                    >
                                      Confirmo
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() => guardarGestionAgenda(item, "no_contesta")}
                                      disabled={savingId === item.id}
                                      className="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-700 hover:bg-amber-100"
                                    >
                                      No contesta
                                    </button>
                                    <button
                                      type="button"
                                      onClick={async () => {
                                        await reprogramarAgendaServicio(item);
                                      }}
                                      disabled={savingId === item.id}
                                      className="rounded-lg border border-fuchsia-200 bg-fuchsia-50 px-2.5 py-1 text-xs font-semibold text-fuchsia-700 hover:bg-fuchsia-100"
                                    >
                                      Reprogramar
                                    </button>
                                  </>
                                ) : (
                                  // ═══ Flujo CONSULTAS (EXISTENTE, SIN CAMBIO) ═══
                                  <>
                                    <button
                                      type="button"
                                      onClick={() => guardarGestion(item, "contactado")}
                                      disabled={savingId === item.id}
                                      className="rounded-lg border border-sky-200 bg-sky-50 px-2.5 py-1 text-xs font-semibold text-sky-700 hover:bg-sky-100"
                                    >
                                      Llamado
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() => guardarGestion(item, "confirmado")}
                                      disabled={savingId === item.id}
                                      className="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-100"
                                    >
                                      Confirmo
                                    </button>
                                    <button
                                      type="button"
                                      onClick={() => guardarGestion(item, "no_contesta")}
                                      disabled={savingId === item.id}
                                      className="rounded-lg border border-amber-200 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-700 hover:bg-amber-100"
                                    >
                                      No contesta
                                    </button>
                                    <button
                                      type="button"
                                      onClick={async () => {
                                        if (Number(item?.cotizacion_id || 0) > 0) {
                                          await reprogramarAgendaServicio(item);
                                          return;
                                        }
                                        if (esConsultaHcProxima(item) || esConsultaReservadaSinTurno(item)) {
                                          await reprogramarConsultaDirecta(item);
                                          return;
                                        }
                                        const ok = await guardarGestion(item, "reprogramar");
                                        if (!ok) return;
                                        const params = new URLSearchParams({
                                          paciente_id: String(Number(item.paciente_id || 0)),
                                          consulta_id: String(Number(item.id || 0)),
                                          medico_id: String(Number(item.medico_id || 0)),
                                          fecha: String(item.fecha || "").slice(0, 10),
                                          hora: String(item.hora || "").slice(0, 5),
                                          origen: "recordatorios",
                                          accion: "reprogramar",
                                          back_to: "/recordatorios-citas",
                                        });
                                        navigate(`/agendar-consulta?${params.toString()}`);
                                      }}
                                      disabled={savingId === item.id}
                                      className="rounded-lg border border-fuchsia-200 bg-fuchsia-50 px-2.5 py-1 text-xs font-semibold text-fuchsia-700 hover:bg-fuchsia-100"
                                    >
                                      Reprogramar
                                    </button>
                                  </>
                                )}
                              </>
                            )}

                            {!esFaltaCancelar && !esReevaluacion && (
                              <>
                                {item?.llegada_en ? (
                                  <button
                                    type="button"
                                    onClick={() => registrarLlegada(item, "anular")}
                                    title="Deshacer la llegada (queda registrado el motivo)"
                                    className="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-semibold text-slate-600 hover:bg-slate-100"
                                  >
                                    Deshacer llegada
                                  </button>
                                ) : (
                                  <button
                                    type="button"
                                    onClick={() => registrarLlegada(item)}
                                    className="rounded-lg border border-emerald-300 bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-emerald-700"
                                  >
                                    Llegó
                                  </button>
                                )}
                                {!item?.llegada_en && items.filter((x) => Number(x?.paciente_id || 0) === Number(item?.paciente_id || 0) && x?.llegada_clave && !x?.llegada_en && String(x?.fecha || "").slice(0, 10) === String(item?.fecha || "").slice(0, 10)).length > 1 && (
                                  <button
                                    type="button"
                                    onClick={() => registrarLlegada(item, "todo")}
                                    title="Marca la llegada en todas las citas de hoy de este paciente que aún no la tienen"
                                    className="rounded-lg border border-emerald-300 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-100"
                                  >
                                    Llegó a todo lo de hoy
                                  </button>
                                )}
                                <button
                                  type="button"
                                  onClick={() => actualizarColaMedico(item, { estado_cola: "en_sala" })}
                                  disabled={savingId === colaSavingKey}
                                  className="rounded-lg border border-rose-200 bg-rose-50 px-2.5 py-1 text-xs font-semibold text-rose-700 hover:bg-rose-100"
                                >
                                  En sala
                                </button>
                                <button
                                  type="button"
                                  onClick={() => actualizarColaMedico(item, { es_siguiente: 1, estado_cola: colaEstado === "pendiente" ? "llego" : colaEstado })}
                                  disabled={savingId === colaSavingKey}
                                  className="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-100"
                                >
                                  Siguiente
                                </button>
                                <button
                                  type="button"
                                  onClick={() => actualizarColaMedico(item, { estado_cola: "en_atencion", es_siguiente: 0 })}
                                  disabled={savingId === colaSavingKey}
                                  className="rounded-lg border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-semibold text-emerald-700 hover:bg-emerald-100"
                                >
                                  En atención
                                </button>
                                <button
                                  type="button"
                                  onClick={() => actualizarColaMedico(item, { prioridad_cola: "adulto_mayor" })}
                                  disabled={savingId === colaSavingKey}
                                  className="rounded-lg border border-orange-200 bg-orange-50 px-2.5 py-1 text-xs font-semibold text-orange-700 hover:bg-orange-100"
                                >
                                  Adulto mayor
                                </button>
                                <button
                                  type="button"
                                  onClick={() => actualizarColaMedico(item, { prioridad_cola: "nino" })}
                                  disabled={savingId === colaSavingKey}
                                  className="rounded-lg border border-cyan-200 bg-cyan-50 px-2.5 py-1 text-xs font-semibold text-cyan-700 hover:bg-cyan-100"
                                >
                                  Niño
                                </button>
                                <button
                                  type="button"
                                  onClick={() => actualizarColaMedico(item, { prioridad_cola: "embarazada" })}
                                  disabled={savingId === colaSavingKey}
                                  className="rounded-lg border border-fuchsia-200 bg-fuchsia-50 px-2.5 py-1 text-xs font-semibold text-fuchsia-700 hover:bg-fuchsia-100"
                                >
                                  Embarazada
                                </button>
                                <button
                                  type="button"
                                  onClick={() => actualizarColaMedico(item, { prioridad_cola: "normal", es_siguiente: 0, estado_cola: "pendiente" })}
                                  disabled={savingId === colaSavingKey}
                                  className="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-100"
                                >
                                  Reset cola
                                </button>
                              </>
                            )}
                            {!esFaltaCancelar && Number(item?.cotizacion_id || 0) > 0 && Number(item?.saldo_pendiente || 0) > 0 && !esReevaluacion && (
                              <>
                              <button
                                type="button"
                                onClick={() => navigate(`/cobrar-cotizacion/${Number(item.cotizacion_id)}`)}
                                title="Cobrar el saldo que falta (cancelar la deuda)"
                                className="rounded-lg border border-amber-300 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-800 hover:bg-amber-100"
                              >
                                💰 Cobrar saldo S/ {Number(item.saldo_pendiente).toFixed(2)}
                              </button>
                              <button
                                type="button"
                                onClick={() => guardarPromesaPago(item)}
                                title="Registrar cuándo prometió pagar"
                                className="rounded-lg border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-semibold text-indigo-700 hover:bg-indigo-100"
                              >
                                📅 {item?.promesa_fecha ? "Cambiar promesa" : "¿Cuándo pagará?"}
                              </button>
                              </>
                            )}
                          </div>
                        </td>
                      </tr>
                      {detalleExpanded && (
                        <tr className="border-t border-indigo-100 bg-indigo-50/30">
                          <td colSpan={10} className="p-3">
                            {cotizacionesDetalle.length === 0 ? (
                              <div className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs text-slate-500">
                                Esta fila no tiene cotización vinculada para mostrar detalle.
                              </div>
                            ) : detalleLoading ? (
                              <div className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs text-slate-500">
                                Cargando detalle de cotización...
                              </div>
                            ) : !detalleCache?.ok ? (
                              <div className="rounded-lg border border-rose-200 bg-rose-50 px-3 py-2 text-xs text-rose-700">
                                {String(detalleCache?.error || "No se pudo cargar detalle de cotización")}
                              </div>
                            ) : detalleItems.length === 0 ? (
                              <div className="rounded-lg border border-slate-200 bg-white px-3 py-2 text-xs text-slate-500">
                                La cotización no tiene ítems activos para mostrar.
                              </div>
                            ) : (
                              <div className="rounded-lg border border-indigo-200 bg-white p-3">
                                <div className="mb-2 flex flex-wrap items-center gap-2 text-xs">
                                  <span className="font-semibold text-indigo-700">
                                    {cotizacionesDetalle.length > 1
                                      ? `Grupo episodio: ${cotizacionesDetalle.map((id) => `#${id}`).join(", ")}`
                                      : `Cotización #${cotizacionId}`}
                                  </span>
                                  {esPaqueteFinanciero && (
                                    <span className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${pagoServicioBadge(item)}`}>
                                      {pagoServicioLabel(item)}
                                    </span>
                                  )}
                                  {(() => {
                                    const conSeguimiento = detalleItems.filter((det) => ATENCION_SERVICIO_BADGE[atencionServicios[det.detalle_id]]);
                                    if (conSeguimiento.length === 0) return null;
                                    const atendidos = conSeguimiento.filter((det) => atencionServicios[det.detalle_id] === "atendido").length;
                                    return (
                                      <span className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${atendidos === conSeguimiento.length ? "border-emerald-300 bg-emerald-100 text-emerald-800" : "border-amber-300 bg-amber-50 text-amber-800"}`}>
                                        Atendidos: {atendidos}/{conSeguimiento.length}
                                      </span>
                                    );
                                  })()}
                                  <button
                                    type="button"
                                    onClick={() => cambiarFiltroDetalleRow(item._rowKey, "todos")}
                                    className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${filtroDetalleActivo === "todos" ? "border-indigo-300 bg-indigo-100 text-indigo-700" : "border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100"}`}
                                  >
                                    Todos: {detalleItems.length}
                                  </button>
                                  {tiposDetalle.map((tipo) => (
                                    <button
                                      key={tipo}
                                      type="button"
                                      onClick={() => cambiarFiltroDetalleRow(item._rowKey, tipo)}
                                      className={`inline-flex rounded-full border px-2 py-0.5 text-[11px] font-semibold ${filtroDetalleActivo === tipo ? "border-indigo-300 bg-indigo-100 text-indigo-700" : "border-slate-200 bg-slate-50 text-slate-700 hover:bg-slate-100"}`}
                                    >
                                      {tipo}: {Number(detallesPorTipo[tipo] || 0)}
                                    </button>
                                  ))}
                                </div>
                                <div className="grid grid-cols-1 gap-2 md:grid-cols-2">
                                  {detalleItemsFiltrados.map((det) => (
                                    <div key={det.key} className="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-2 text-xs text-slate-700">
                                      <div className="font-semibold text-slate-800">{det.descripcion}</div>
                                      <div className="mt-1 flex flex-wrap items-center gap-2 text-[11px] text-slate-600">
                                        <span className="inline-flex rounded-full border border-slate-300 bg-white px-2 py-0.5 font-semibold">
                                          {det.tipo_label}
                                        </span>
                                        <span>Cant: {Number(det.cantidad || 1)}</span>
                                        <span>{esPaqueteFinanciero ? "Cobro global del paquete" : pagoServicioLabel(item)}</span>
                                        {ATENCION_SERVICIO_BADGE[atencionServicios[det.detalle_id]] && (
                                          <span className={`inline-flex rounded-full border px-2 py-0.5 font-semibold ${ATENCION_SERVICIO_BADGE[atencionServicios[det.detalle_id]].cls}`}>
                                            {ATENCION_SERVICIO_BADGE[atencionServicios[det.detalle_id]].label}
                                          </span>
                                        )}
                                      </div>
                                    </div>
                                  ))}
                                  {detalleItemsFiltrados.length === 0 && (
                                    <div className="rounded-lg border border-slate-200 bg-slate-50 px-2.5 py-2 text-xs text-slate-500">
                                      No hay ítems para este tipo de servicio.
                                    </div>
                                  )}
                                </div>
                              </div>
                            )}
                          </td>
                        </tr>
                      )}
                    </Fragment>
                  );
                })
              )}
            </tbody>
          </table>
        </div>

        {!loading && itemsPriorizados.length > 0 && (
          <div className="mt-3 flex flex-col gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm shadow-sm md:flex-row md:items-center md:justify-between">
            <div className="flex items-center gap-3 text-slate-600">
              <span>
                Mostrando {itemsPaginados.length} de {totalItemsVista} registro(s)
              </span>
              <div className="flex items-center gap-2">
                <label className="text-xs font-semibold uppercase tracking-wide text-slate-500">Filas</label>
                <select
                  value={rowsPerPage}
                  onChange={(e) => setRowsPerPage(Number(e.target.value))}
                  className="rounded-md border border-slate-300 px-2 py-1 text-sm"
                >
                  <option value={10}>10</option>
                  <option value={20}>20</option>
                  <option value={30}>30</option>
                  <option value={50}>50</option>
                </select>
              </div>
            </div>

            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={() => setPage((prev) => Math.max(1, prev - 1))}
                disabled={page === 1}
                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
              >
                Anterior
              </button>
              <span className="rounded-md bg-slate-100 px-3 py-1.5 text-sm font-semibold text-slate-700">
                Pagina {pageVista} de {totalPagesVista}
              </span>
              <button
                type="button"
                onClick={() => setPage((prev) => Math.min(totalPagesVista, prev + 1))}
                disabled={pageVista === totalPagesVista}
                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-700 hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
              >
                Siguiente
              </button>
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
