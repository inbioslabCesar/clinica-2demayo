import { avisoCorto } from "../../utils/avisos";
import { EVENTO_ABRIR_CARRITO, chocaConOtroPaciente, preguntarCarritoOtroPaciente } from "../../utils/carritoPaciente";
import { nombreCompletoPaciente } from "../../utils/nombrePaciente";
import { authFetch } from "../../utils/apiClient";
import { construirTarifasConsulta } from "../../utils/tarifasConsulta";
import { especialidadesDelMedico, resolverTarifaSeleccionada } from "../../utils/especialidadTarifa";
import React, { useEffect, useRef, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import { BASE_URL } from "../../config/config";
import { detectarCruceConCarrito, validarAgendaAntesDeCotizar } from "../../utils/agendaGuardCotizacion";
import DisponibilidadMedicos from "../medico/DisponibilidadMedicos";
import FormularioAgendarConsulta from "./FormularioAgendarConsulta";
import ResumenConsultaAgendada from "../comunes/ResumenConsultaAgendada";
import BotonVolver from "../comunes/BotonVolver";
import { useQuoteCart } from "../../context/QuoteCartContext";
import {
  FaCalendarAlt,
  FaUserMd,
  FaClipboardList,
  FaUser,
  FaRegClock,
} from "react-icons/fa";
import Swal from "sweetalert2";
import withReactContent from "sweetalert2-react-content";
import { getLimaDate, getLimaTime, normalizeHourHm } from "../../utils/dateTime";
import { primeraHoraLibreDesde } from "../../utils/horaRapida";
import { getCachedOrdenLlegada } from "../../config/config";

function waitMs(ms) {
  return new Promise((resolve) => window.setTimeout(resolve, ms));
}

async function fetchJsonWithRetry(url, options = {}, { attempts = 3, baseDelayMs = 220 } = {}) {
  let lastError = null;
  for (let attempt = 1; attempt <= attempts; attempt += 1) {
    try {
      const response = await authFetch(url, options);
      const status = Number(response?.status || 0);
      const retryableStatus = status === 429 || status >= 500;
      let data = null;
      try {
        data = await response.json();
      } catch {
        data = null;
      }

      if (response?.ok) {
        return data || {};
      }

      const message = String(data?.error || data?.message || `HTTP ${status || "desconocido"}`);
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

function AgendarConsulta({ pacienteId, pacienteTemporal = null, consultaId = null, cotizacionId = null, isEditIntent = false }) {
  const location = useLocation();
  const navigate = useNavigate();
  const qs = new URLSearchParams(location.search);
  const cotizacionIdNum = Number(cotizacionId || qs.get("cotizacion_id") || 0);
  const origenFlujo = String(qs.get("origen") || "");
  const accionFlujo = String(qs.get("accion") || "");
  const backTo = String(qs.get("back_to") || "");
  const medicoIdPrefill = Number(qs.get("medico_id") || 0);
  const fechaPrefill = String(qs.get("fecha") || "").trim();
  const horaPrefill = String(qs.get("hora") || "").trim().slice(0, 5);
  const modoQuery = String(qs.get("modo") || "").toLowerCase();
  const hasEditIntent = Boolean(
    isEditIntent ||
    consultaId ||
    ((modoQuery === "editar" || modoQuery === "adenda") && cotizacionIdNum > 0)
  );
  const isAdendaMode = String(qs.get("modo") || "").toLowerCase() === "adenda";
  const pacienteIdNum = Number(pacienteId || 0);
  const esPacienteTemporal = pacienteIdNum <= 0;
  const nombrePacienteTemporal = `${String(pacienteTemporal?.nombre || "").trim()} ${String(pacienteTemporal?.apellido || "").trim()}`.trim();
  const pacienteTemporalInfo = esPacienteTemporal
    ? {
        id: 0,
        nombre: String(pacienteTemporal?.nombre || "Particular").trim() || "Particular",
        apellido: String(pacienteTemporal?.apellido || "").trim(),
        dni: String(pacienteTemporal?.dni || "").trim(),
      }
    : null;
  const [resolvedConsultaId, setResolvedConsultaId] = useState(Number(consultaId || 0));
  const consultaIdNum = Number(resolvedConsultaId || 0);
  const isEditingConsulta = hasEditIntent;
  const [tipoConsulta, setTipoConsulta] = useState("programada");
  // El tipo se elige solo según la agenda del médico ese día (turnos -> programada; sin turnos: hoy -> espontánea, día posterior ->
  // reservada sin turno). Si el usuario lo cambia a mano, el sistema ya no lo toca.
  const [tipoAutomatico, setTipoAutomatico] = useState(false);
  const [horariosKey, setHorariosKey] = useState("");
  const setTipoConsultaManual = (valor) => {
    setTipoAutomatico(false);
    setTipoConsulta(valor);
  };
  const esReservaSinTurno = tipoConsulta === "reservada_sin_turno";
  const tipoConsultaPersistible = esReservaSinTurno ? "programada" : tipoConsulta;
  const resolverOrigenCreacion = (origenFallback = "agendada") => (
    esReservaSinTurno ? "reservada_sin_turno" : origenFallback
  );
  const [detallesConsulta, setDetallesConsulta] = useState([]);
  const [totalConsulta, setTotalConsulta] = useState(0);
  const [medicos, setMedicos] = useState([]);
  const [medicosConTarifa, setMedicosConTarifa] = useState([]);
  // Médico con varias especialidades: con cuál se atiende esta consulta ('' = la principal)
  const [especialidadConsulta, setEspecialidadConsulta] = useState("");
  // Entrada de la lista elegida (médico + tarifa): un médico puede tener varias consultas con precios distintos
  const [tarifaIdConsulta, setTarifaIdConsulta] = useState("");
  const [tarifasConsulta, setTarifasConsulta] = useState([]);
  const [coverageByTarifa, setCoverageByTarifa] = useState({});
  const [medicoId, setMedicoId] = useState("");
  const [horariosDisponibles, setHorariosDisponibles] = useState([]);
  const [horariosOcupados, setHorariosOcupados] = useState([]);
  // Inicializar fecha con la fecha actual de Lima
  const [fecha, setFecha] = useState(getLimaDate());
  const [hora, setHora] = useState("");
  const [msg, setMsg] = useState("");
  const [consultaCreada, setConsultaCreada] = useState(null);
  const [mostrarCobro, setMostrarCobro] = useState(false);
  const [pacienteInfo, setPacienteInfo] = useState(null);
  const [cargandoHorarios, setCargandoHorarios] = useState(false);
  const [refreshDisponibilidadKey, setRefreshDisponibilidadKey] = useState(0);
  const [processingAction, setProcessingAction] = useState("");
  const [cargandoConsultaEdicion, setCargandoConsultaEdicion] = useState(false);
  const [consultasDisponibles, setConsultasDisponibles] = useState([]);
  const [modoAgregarConsulta, setModoAgregarConsulta] = useState(false);
  const [adendaReferencia, setAdendaReferencia] = useState(null);
  const [precioConsultaReferencia, setPrecioConsultaReferencia] = useState(null);
  const coberturaConsultaCacheRef = useRef(new Map());
  const medicosRef = useRef([]);
  const actionLockRef = useRef(false);
  const adendaPrefillAplicadoRef = useRef(false);
  const vieneDeReprogramacionRecordatorios = (origenFlujo === "recordatorios" && accionFlujo === "reprogramar");
  const { cart, addItems, clearCart, count: cartCount } = useQuoteCart();
  const MySwal = withReactContent(Swal);
  const hayEpisodioFijo = Boolean(isAdendaMode && adendaReferencia?.desdeServicios);
  const episodioFijo = hayEpisodioFijo
    ? { fecha: adendaReferencia.fecha, hora: adendaReferencia.hora }
    : null;
  const medicoIdNormalizado = Number.parseInt(String(medicoId || "").trim(), 10) || 0;
  const medicoIdRespaldo = medicoIdNormalizado > 0 ? medicoIdNormalizado : medicoIdPrefill;
  const medicoActualObj = medicos.find((m) => Number(m.id) === medicoIdNormalizado) || null;
  const opcionesEspecialidad = especialidadesDelMedico(medicoActualObj);
  // Solo hay elección si el médico tiene más de una especialidad; si lo elegido ya no vale para este médico, rige la principal.
  const especialidadEfectiva = opcionesEspecialidad.length > 1
    ? (opcionesEspecialidad.some((e) => e === especialidadConsulta) ? especialidadConsulta : (medicoActualObj?.especialidad || opcionesEspecialidad[0]))
    : "";
  const horasLibresNormalizadas = Array.from(new Set(
    (Array.isArray(horariosDisponibles) ? horariosDisponibles : [])
      .map((h) => normalizeHourHm(h?.hora || h?.hora_db || h))
      .filter(Boolean)
  ));
  const horasOcupadasNormalizadas = Array.from(new Set(
    (Array.isArray(horariosOcupados) ? horariosOcupados : [])
      .map((h) => normalizeHourHm(h))
      .filter(Boolean)
  ));

  useEffect(() => {
    medicosRef.current = Array.isArray(medicos) ? medicos : [];
  }, [medicos]);

  const sincronizarRecordatorioPostReprogramacion = async (consultaIdFinal, opts = {}) => {
    if (!vieneDeReprogramacionRecordatorios || Number(consultaIdFinal || 0) <= 0) return { ok: true, skipped: true };

    const fechaObs = String(opts?.fecha || fecha || "").slice(0, 10);
    const horaObs = String(opts?.hora || hora || "").slice(0, 5);
    const observacionBase = `Cita reprogramada para ${fechaObs} ${horaObs}.`;
    const response = await authFetch(`${BASE_URL}api_recordatorios_citas.php`, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      credentials: "include",
      body: JSON.stringify({
        consulta_id: Number(consultaIdFinal),
        estado: "pendiente",
        observacion: observacionBase,
        fecha_proximo_contacto: "",
      }),
    });

    const result = await response.json();
    if (!result?.success) {
      throw new Error(result?.error || "No se pudo sincronizar el recordatorio tras reprogramar");
    }
    return { ok: true };
  };

  const iniciarAccion = (accion) => {
    if (actionLockRef.current) return false;
    actionLockRef.current = true;
    setProcessingAction(String(accion || "procesando"));
    return true;
  };

  const finalizarAccion = () => {
    actionLockRef.current = false;
    setProcessingAction("");
  };

  useEffect(() => {
    const fromProp = Number(consultaId || 0);
    if (fromProp > 0) {
      setResolvedConsultaId(fromProp);
    }
  }, [consultaId]);

  const obtenerTarifaConsulta = async (medicoIdSeleccionado) => {
    // La tarifa de la especialidad con la que se atiende (médicos con varias); si no hay, la propia del médico o la general de siempre.
    const tarifasLocales = Array.isArray(tarifasConsulta) ? tarifasConsulta : [];
    let tarifa = resolverTarifaSeleccionada(tarifasLocales, medicoIdSeleccionado, tarifaIdConsulta, especialidadEfectiva);
    if (tarifa && Number(tarifa.medico_id) === Number(medicoIdSeleccionado)) return tarifa;

    const r = await authFetch(BASE_URL + "api_tarifas.php", { credentials: "include" });
    const data = await r.json();
    if (!data.success || !Array.isArray(data.tarifas)) {
      throw new Error("No se pudo obtener la tarifa de consulta");
    }

    tarifa = resolverTarifaSeleccionada(data.tarifas, medicoIdSeleccionado, tarifaIdConsulta, especialidadEfectiva);
    if (!tarifa) {
      throw new Error("No hay tarifa activa para la consulta seleccionada");
    }

    return tarifa;
  };

  const getCoberturaTarifaConsulta = (tarifaId) => coverageByTarifa[Number(tarifaId)] || null;

  const getPrecioConsultaNeto = (tarifa) => {
    const cobertura = getCoberturaTarifaConsulta(tarifa?.id);
    if (String(cobertura?.origen_cobro || "") === "contrato") {
      return 0;
    }
    return Number(tarifa?.precio_particular || 0);
  };

  const construirDetalleConsulta = (tarifa, consultaInfo, adicionalAutorizado = false) => {
    const precio = getPrecioConsultaNeto(tarifa);
    if (!Number.isFinite(precio) || precio < 0) {
      throw new Error("La tarifa de consulta no tiene un precio válido");
    }

    return {
      servicio_tipo: "consulta",
      servicio_id: Number(tarifa.id) || null,
      tarifa_id: Number(tarifa.id) || null,
      descripcion: adicionalAutorizado ? `${tarifa.descripcion || "Consulta médica"} · Adicional autorizado` : (tarifa.descripcion || "Consulta médica"),
      adicional_autorizado: adicionalAutorizado,
      observacion_programacion: adicionalAutorizado ? "Adicional autorizado por recepción" : "",
      cantidad: 1,
      precio_unitario: precio,
      subtotal: precio,
      consulta_id: consultaInfo.id,
      medico_id: consultaInfo.medico_id,
      medico_nombre: consultaInfo.medico_nombre,
      medico_especialidad: consultaInfo.medico_especialidad,
      paciente_id: consultaInfo.paciente_id,
      fecha: consultaInfo.fecha,
    };
  };

  const registrarCotizacionConsulta = async (consultaInfo, detalle, total) => {
    const response = await authFetch(`${BASE_URL}api_cotizaciones.php`, {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        paciente_id: Number(consultaInfo.paciente_id),
        total: Number(total),
        detalles: [detalle],
        observaciones: `Cotización de consulta #${consultaInfo.id} (${consultaInfo.fecha} ${consultaInfo.hora})`,
      }),
    });

    const result = await response.json();
    if (!result?.success || !result?.cotizacion_id) {
      throw new Error(result?.error || "No se pudo registrar la cotización de la consulta");
    }

    return Number(result.cotizacion_id);
  };

  const obtenerMontoCobro = async (cobroId, fallbackMonto = 0) => {
    try {
      const response = await authFetch(`${BASE_URL}api_cobros.php?cobro_id=${Number(cobroId)}`, {
        credentials: "include",
      });
      const result = await response.json();
      const monto = Number(result?.cobro?.total);
      if (result?.success && Number.isFinite(monto) && monto > 0) {
        return monto;
      }
    } catch {
      // usar fallback
    }
    return Number(fallbackMonto) > 0 ? Number(fallbackMonto) : 0;
  };

  const registrarAbonoCotizacion = async (cotizacionId, cobroId, monto) => {
    const usuarioSesion = JSON.parse(sessionStorage.getItem("usuario") || "{}");
    const usuarioId = Number(usuarioSesion?.id || 0);
    const response = await authFetch(`${BASE_URL}api_cotizaciones.php`, {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        accion: "registrar_abono",
        cotizacion_id: Number(cotizacionId),
        usuario_id: usuarioId > 0 ? usuarioId : undefined,
        cobro_id: Number(cobroId),
        monto: Number(monto),
        descripcion: `Abono por cobro de consulta #${consultaCreada?.id || ""}`.trim(),
      }),
    });

    const result = await response.json();
    if (!result?.success) {
      throw new Error(result?.error || "No se pudo registrar el abono de la cotización");
    }
  };

  const cancelarConsultaAgendada = async (consultaId, motivo = "") => {
    const response = await authFetch(`${BASE_URL}api_consultas.php`, {
      method: "PUT",
      credentials: "include",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        id: Number(consultaId),
        estado: "cancelada",
        motivo_estado: motivo || "Cancelación manual de cita antes del pago",
        origen_cambio: "paciente:agendar_consulta",
      }),
    });

    const result = await response.json();
    if (!result?.success) {
      throw new Error(result?.error || "No se pudo cancelar la consulta agendada");
    }
  };

  const anularCotizacionConsulta = async (cotizacionId, motivo = "Cancelación de consulta antes del pago") => {
    if (!cotizacionId) return;

    const response = await authFetch(`${BASE_URL}api_cotizaciones.php`, {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({
        accion: "anular",
        cotizacion_id: Number(cotizacionId),
        motivo,
      }),
    });

    const result = await response.json();
    if (!result?.success) {
      throw new Error(result?.error || "No se pudo anular la cotización de la consulta");
    }
  };

  useEffect(() => {
    let cancelled = false;
    const load = async () => {
      const [medicosData, tarifasData] = await Promise.all([
        fetchJsonWithRetry(BASE_URL + "api_medicos.php", { credentials: "include", cache: "no-store" }, { attempts: 3, baseDelayMs: 240 }).catch(() => null),
        fetchJsonWithRetry(BASE_URL + "api_tarifas.php", { credentials: "include", cache: "no-store" }, { attempts: 3, baseDelayMs: 240 }).catch(() => null),
      ]);
      if (cancelled) return;

      const medicosList = Array.isArray(medicosData?.medicos) ? medicosData.medicos : [];
      // Tarifas propias de cada médico + tarifas generales expandidas en una entrada por médico que puede atender.
      const tarifasConsultaFiltradas = construirTarifasConsulta(
        Array.isArray(tarifasData?.tarifas) ? tarifasData.tarifas : [],
        medicosList.length > 0 ? medicosList : medicosRef.current
      );

      if (medicosList.length > 0) {
        setMedicos(medicosList);
      }
      if (Array.isArray(tarifasData?.tarifas)) {
        setTarifasConsulta(tarifasConsultaFiltradas);
      }

      const baseMedicos = medicosList.length > 0 ? medicosList : medicosRef.current;
      if (tarifasConsultaFiltradas.length > 0) {
        const idsMedicosConTarifa = tarifasConsultaFiltradas.map(t => String(t.medico_id));
        const filtrados = baseMedicos.filter(m => idsMedicosConTarifa.includes(String(m.id)));
        setMedicosConTarifa(filtrados.length > 0 ? filtrados : baseMedicos);
      } else if (medicosList.length > 0) {
        setMedicosConTarifa(medicosList);
      }
    };

    load();
    return () => {
      cancelled = true;
    };
  }, []);

  useEffect(() => {
    let cancelled = false;

    const cargarCoberturaConsulta = async () => {
      const tarifas = Array.isArray(tarifasConsulta) ? tarifasConsulta : [];
      if (!pacienteId || tarifas.length === 0 || !fecha || medicoIdRespaldo <= 0) {
        if (!cancelled) setCoverageByTarifa({});
        return;
      }

      const tarifaSeleccionada = resolverTarifaSeleccionada(tarifas, medicoIdRespaldo, tarifaIdConsulta, especialidadEfectiva)
        || tarifas.find((tarifa) => Number(tarifa?.medico_id || 0) === Number(medicoIdRespaldo));
      const tarifaId = Number(tarifaSeleccionada?.id || 0);
      if (tarifaId <= 0) {
        if (!cancelled) setCoverageByTarifa({});
        return;
      }

      const fechaKey = String(fecha).slice(0, 10);
      const cacheKey = `${Number(pacienteId)}|${tarifaId}|${fechaKey}`;

      if (coberturaConsultaCacheRef.current.has(cacheKey)) {
        const cached = coberturaConsultaCacheRef.current.get(cacheKey);
        if (!cancelled) {
          setCoverageByTarifa({ [tarifaId]: cached });
        }
        return;
      }

      try {
        const res = await authFetch(
          `${BASE_URL}api_contratos.php?accion=validar_cobertura&paciente_id=${Number(pacienteId)}&servicio_tipo=consulta&servicio_id=${tarifaId}&cantidad=1&fecha_ref=${encodeURIComponent(fechaKey)}`,
          { credentials: "include" }
        );
        const data = await res.json();
        const cobertura = data?.cobertura || null;
        coberturaConsultaCacheRef.current.set(cacheKey, cobertura);
        if (!cancelled) {
          setCoverageByTarifa({ [tarifaId]: cobertura });
        }
      } catch {
        if (!cancelled) {
          setCoverageByTarifa({ [tarifaId]: null });
        }
      }
    };

    cargarCoberturaConsulta();
    return () => { cancelled = true; };
  }, [pacienteId, tarifasConsulta, fecha, medicoIdRespaldo, tarifaIdConsulta, especialidadEfectiva]);

  // Tipo de consulta automático según la disponibilidad del médico en la fecha elegida.
  useEffect(() => {
    if (isEditingConsulta || hayEpisodioFijo || cargandoHorarios) return;
    const key = `${medicoIdRespaldo}|${String(fecha).slice(0, 10)}`;
    if (!(medicoIdRespaldo > 0) || horariosKey !== key) return; // aún no llegaron los horarios de este médico y fecha
    const puedeAutomatizar = tipoAutomatico || tipoConsulta === "programada";
    if (!puedeAutomatizar) return;
    const hoy = getLimaDate();
    const dia = String(fecha).slice(0, 10);
    // Por orden de llegada no hay turnos: hoy es espontánea y los días posteriores reservada sin turno, tenga o no horario el médico.
    const sinTurnos = getCachedOrdenLlegada() || (Array.isArray(horariosDisponibles) ? horariosDisponibles.length : 0) === 0;
    let objetivo = "programada";
    if (sinTurnos && dia === hoy) objetivo = "espontanea";
    else if (sinTurnos && dia > hoy) objetivo = "reservada_sin_turno";
    if (objetivo === tipoConsulta) {
      if (objetivo === "programada" && tipoAutomatico) setTipoAutomatico(false);
      return;
    }
    setTipoConsulta(objetivo);
    setTipoAutomatico(objetivo !== "programada");
  }, [isEditingConsulta, hayEpisodioFijo, cargandoHorarios, medicoIdRespaldo, fecha, horariosKey, horariosDisponibles, tipoConsulta, tipoAutomatico]);

  // Cargar horarios disponibles cuando se selecciona médico y fecha
  useEffect(() => {
    if (!(medicoIdRespaldo > 0 && fecha)) {
      setHorariosDisponibles([]);
      setHorariosOcupados([]);
      return undefined;
    }

    const controller = new AbortController();
    const debounceId = window.setTimeout(() => {
      setCargandoHorarios(true);

      const params = new URLSearchParams({
        medico_id: String(medicoIdRespaldo),
        fecha: String(fecha),
      });
      if (isEditingConsulta && consultaIdNum > 0) {
        params.set("consulta_id", String(consultaIdNum));
      }
      if (cotizacionIdNum > 0) {
        params.set("cotizacion_id_excluir", String(cotizacionIdNum));
      }

      authFetch(`${BASE_URL}api_horarios_disponibles.php?${params.toString()}`, {
        credentials: "include",
        cache: "no-store",
        signal: controller.signal,
      })
        .then((r) => r.json())
        .then((data) => {
          if (data.success) {
            setHorariosDisponibles(data.horarios_disponibles || []);
            setHorariosOcupados(Array.isArray(data.horarios_ocupados) ? data.horarios_ocupados : []);
            setHorariosKey(`${medicoIdRespaldo}|${String(fecha).slice(0, 10)}`);
          } else {
            setHorariosDisponibles([]);
            setHorariosOcupados([]);
            console.error("Error:", data.error);
          }
        })
        .catch((error) => {
          if (error?.name === "AbortError") return;
          console.error("Error:", error);
          setHorariosDisponibles([]);
          setHorariosOcupados([]);
        })
        .finally(() => setCargandoHorarios(false));
    }, 250);

    return () => {
      window.clearTimeout(debounceId);
      controller.abort();
    };
  }, [medicoIdRespaldo, fecha, refreshDisponibilidadKey, isEditingConsulta, consultaIdNum, cotizacionIdNum]);

  // Consulta espontánea: la hora ya viene puesta (ahora, o el siguiente minuto libre si ese está ocupado); no hace falta tocarla.
  useEffect(() => {
    if (tipoConsulta !== "espontanea" || isEditingConsulta || hayEpisodioFijo || cargandoHorarios) return;
    if (String(hora || "").trim() !== "") return;
    if (String(fecha || "").slice(0, 10) !== getLimaDate()) return;
    const key = `${medicoIdRespaldo}|${String(fecha).slice(0, 10)}`;
    if (!(medicoIdRespaldo > 0) || horariosKey !== key) return;
    const ahoraHm = String(getLimaTime() || "").slice(0, 5);
    if (/^\d{2}:\d{2}$/.test(ahoraHm)) setHora(primeraHoraLibreDesde(ahoraHm, getCachedOrdenLlegada() ? [] : horasOcupadasNormalizadas));
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [tipoConsulta, isEditingConsulta, hayEpisodioFijo, cargandoHorarios, hora, fecha, medicoIdRespaldo, horariosKey]);

  const setHoraConGuardia = (value) => {
    const horaNorm = normalizeHourHm(value);
    if (!getCachedOrdenLlegada() && tipoConsulta !== "programada" && horaNorm && horasOcupadasNormalizadas.includes(horaNorm)) {
      MySwal.fire({
        icon: "warning",
        title: "Horario ocupado",
        text: `La hora ${horaNorm} ya está ocupada para este médico en ${String(fecha || "").slice(0, 10)}. Elige otra hora para evitar choque.`,
      });
      return;
    }
    setHora(value);
  };

  useEffect(() => {
    // Cargar información del paciente
    if (pacienteId) {
      authFetch(`${BASE_URL}api_pacientes.php?id=${pacienteId}`, {
        credentials: "include",
        cache: "no-store",
      })
        .then((r) => r.json())
        .then((data) => {
          if (data.success && data.paciente) {
            setPacienteInfo(data.paciente);
          }
        })
        .catch(() => {
          setPacienteInfo(null);
        });
    }
  }, [pacienteId]);

  useEffect(() => {
    if (!isEditingConsulta) return;

    const resolverConsultaDesdeCotizacion = async () => {
      if (consultaIdNum > 0 || cotizacionIdNum <= 0) return;

      setCargandoConsultaEdicion(true);
      setMsg("");
      try {
        // Cargar todos los detalles de la cotización para ver cuántas consultas hay
        const resCot = await authFetch(`${BASE_URL}api_cotizaciones.php?cotizacion_id=${cotizacionIdNum}`, {
          credentials: "include",
        });
        const dataCot = await resCot.json();
        const detalles = dataCot?.cotizacion?.detalles || [];
        const detallesConsulta = detalles.filter(
          (d) => String(d.servicio_tipo || "").toLowerCase() === "consulta"
        );

        if (detallesConsulta.length === 0) return;

        if (detallesConsulta.length === 1) {
          // Solo una consulta: carga directa
          const det = detallesConsulta[0];
          const cId = Number(det.consulta_id || 0);
          if (cId > 0) {
            setResolvedConsultaId(cId);
          } else {
            const mId = Number(det.medico_id || 0);
            if (mId > 0) setMedicoId(String(mId));
            const m = String(det.descripcion || "").match(/\((\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2})\)/);
            if (m) { setFecha(m[1]); setHora(m[2]); }
          }
        } else {
          // Múltiples consultas: mostrar selector
          setConsultasDisponibles(detallesConsulta);
        }
      } catch (error) {
        setMsg(error?.message || "No se pudo resolver la consulta vinculada a la cotización");
      } finally {
        setCargandoConsultaEdicion(false);
      }
    };

    resolverConsultaDesdeCotizacion();
  }, [consultaIdNum, cotizacionIdNum, isEditingConsulta]);

  useEffect(() => {
    if (!isEditingConsulta || consultaIdNum <= 0) return;

    const cargarConsulta = async () => {
      setCargandoConsultaEdicion(true);
      setMsg("");
      try {
        const res = await authFetch(`${BASE_URL}api_consultas.php?consulta_id=${consultaIdNum}`, {
          credentials: "include",
        });
        const data = await res.json();
        const consulta = data?.consultas?.[0];

        if (!data?.success || !consulta) {
          throw new Error(data?.error || "No se encontró la consulta a editar");
        }

        const estadoConsulta = String(consulta.estado || "").toLowerCase().trim();
        if (["cancelada", "cancelado", "anulada", "anulado"].includes(estadoConsulta)) {
          await MySwal.fire({
            icon: "info",
            title: "Consulta anulada",
            text: `La consulta #${consultaIdNum} fue cancelada (cobro anulado o devuelto) y ya no se puede editar. Para atender al paciente, genera una nueva cotización.`,
          });
          navigate(backTo || -1, { replace: true });
          return;
        }

        const medicoConsulta = Number.parseInt(String(consulta.medico_id || "").trim(), 10) || 0;
        setMedicoId(String(medicoConsulta > 0 ? medicoConsulta : (medicoIdPrefill || "")));
        setFecha(String(consulta.fecha || "").slice(0, 10));
        setHora(String(consulta.hora || "").slice(0, 5));
        setTipoConsulta(consulta.tipo_consulta || "programada");
      } catch (error) {
        setMsg(error?.message || "No se pudo cargar la consulta para edición");
      } finally {
        setCargandoConsultaEdicion(false);
      }
    };

    cargarConsulta();
  }, [consultaIdNum, isEditingConsulta, medicoIdPrefill]);

  useEffect(() => {
    if (isEditingConsulta) return;
    if (medicoIdPrefill > 0) {
      setMedicoId(String(medicoIdPrefill));
    }
    if (/^\d{4}-\d{2}-\d{2}$/.test(fechaPrefill)) {
      setFecha(fechaPrefill);
    }
    if (/^\d{2}:\d{2}$/.test(horaPrefill)) {
      setHora(horaPrefill);
    }
  }, [isEditingConsulta, medicoIdPrefill, fechaPrefill, horaPrefill]);

  useEffect(() => {
    if (!isAdendaMode || cotizacionIdNum <= 0) return;
    if (adendaPrefillAplicadoRef.current) return;

    let cancelado = false;
    adendaPrefillAplicadoRef.current = true;

    const hidratarReferenciaAdenda = async () => {
      try {
        const resCot = await authFetch(`${BASE_URL}api_cotizaciones.php?cotizacion_id=${cotizacionIdNum}`, {
          credentials: "include",
          cache: "no-store",
        });
        const dataCot = await resCot.json();
        const cot = dataCot?.cotizacion || {};
        const detalles = Array.isArray(cot?.detalles) ? cot.detalles : [];

        let consultaRef = Number(cot?.consulta_ref_id || 0);
        let medicoRef = 0;
        let fechaRef = "";
        let horaRef = "";

        const detalleConsulta = detalles.find((d) => String(d?.servicio_tipo || "").toLowerCase() === "consulta");
        const detalleConConsulta = detalles.find((d) => Number(d?.consulta_id || 0) > 0);
        const detalleRef = detalleConsulta || detalleConConsulta || null;
        const subtotalRef = Number(detalleRef?.subtotal ?? detalleRef?.precio_unitario);

        if (consultaRef <= 0 && detalleRef) {
          consultaRef = Number(detalleRef?.consulta_id || 0);
        }

        if (consultaRef > 0) {
          const resConsulta = await authFetch(`${BASE_URL}api_consultas.php?consulta_id=${consultaRef}`, {
            credentials: "include",
            cache: "no-store",
          });
          const dataConsulta = await resConsulta.json();
          const consulta = dataConsulta?.consultas?.[0] || null;
          if (consulta) {
            medicoRef = Number(consulta?.medico_id || 0);
            fechaRef = String(consulta?.fecha || "").slice(0, 10);
            horaRef = String(consulta?.hora || "").slice(0, 5);
          }
        }

        if ((!fechaRef || !horaRef) && detalleRef) {
          const match = String(detalleRef?.descripcion || "").match(/\((\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2})\)/);
          if (match) {
            if (!fechaRef) fechaRef = match[1];
            if (!horaRef) horaRef = match[2];
          }
        }
        if (!medicoRef && detalleRef) {
          medicoRef = Number(detalleRef?.medico_id || 0);
        }

        // Sin consulta previa: la consulta nueva se agrega al episodio con la fecha, hora y médico de los servicios ya cotizados.
        let desdeServicios = false;
        if (consultaRef <= 0 && !detalleRef) {
          const conAgenda = detalles.filter((d) => (
            /^\d{4}-\d{2}-\d{2}$/.test(String(d?.fecha_programada || "").slice(0, 10))
            && /^\d{2}:\d{2}/.test(String(d?.hora_programada || ""))
          ));
          const detalleServicio = conAgenda.find((d) => Number(d?.medico_id || 0) > 0) || conAgenda[0] || null;
          if (detalleServicio) {
            desdeServicios = true;
            fechaRef = String(detalleServicio.fecha_programada).slice(0, 10);
            horaRef = String(detalleServicio.hora_programada).slice(0, 5);
            medicoRef = Number(detalleServicio.medico_id || 0);
          }
        }

        if (!cancelado) {
          setAdendaReferencia({
            consultaId: consultaRef > 0 ? consultaRef : 0,
            medicoId: medicoRef > 0 ? medicoRef : 0,
            fecha: fechaRef,
            hora: horaRef,
            desdeServicios,
            estadoCotizacion: String(cot?.estado || "").toLowerCase(),
          });
          setPrecioConsultaReferencia(Number.isFinite(subtotalRef) && subtotalRef >= 0 ? subtotalRef : null);

          if (!medicoIdPrefill && medicoRef > 0) setMedicoId(String(medicoRef));
          if (!fechaPrefill && /^\d{4}-\d{2}-\d{2}$/.test(fechaRef)) setFecha(fechaRef);
          if (!horaPrefill && /^\d{2}:\d{2}$/.test(horaRef)) setHora(horaRef);
        }
      } catch {
        if (!cancelado) setAdendaReferencia(null);
      }
    };

    hidratarReferenciaAdenda();
    return () => {
      cancelado = true;
    };
  }, [isAdendaMode, cotizacionIdNum, medicoIdPrefill, fechaPrefill, horaPrefill]);

  useEffect(() => {
    if (!isAdendaMode || !isEditingConsulta || cotizacionIdNum <= 0) return;

    let cancelado = false;
    const hidratarPrecioReferencia = async () => {
      try {
        const resCot = await authFetch(`${BASE_URL}api_cotizaciones.php?cotizacion_id=${cotizacionIdNum}`, {
          credentials: "include",
          cache: "no-store",
        });
        const dataCot = await resCot.json();
        const detalles = Array.isArray(dataCot?.cotizacion?.detalles) ? dataCot.cotizacion.detalles : [];
        const detallesConsulta = detalles.filter((d) => String(d?.servicio_tipo || "").toLowerCase() === "consulta");
        if (detallesConsulta.length === 0) {
          if (!cancelado) setPrecioConsultaReferencia(null);
          return;
        }

        let detalleRef = null;
        if (consultaIdNum > 0) {
          detalleRef = detallesConsulta.find((d) => Number(d?.consulta_id || 0) === Number(consultaIdNum)) || null;
        }
        if (!detalleRef) detalleRef = detallesConsulta[0];

        const subtotalRef = Number(detalleRef?.subtotal ?? detalleRef?.precio_unitario);
        if (!cancelado) {
          setPrecioConsultaReferencia(Number.isFinite(subtotalRef) && subtotalRef >= 0 ? subtotalRef : null);
        }
      } catch {
        if (!cancelado) setPrecioConsultaReferencia(null);
      }
    };

    hidratarPrecioReferencia();
    return () => {
      cancelado = true;
    };
  }, [isAdendaMode, isEditingConsulta, cotizacionIdNum, consultaIdNum]);

  useEffect(() => {
    if (tipoConsulta !== "espontanea" || hayEpisodioFijo) return;
    const hoy = getLimaDate();
    if (String(fecha || "").slice(0, 10) !== hoy) {
      setFecha(hoy);
    }
  }, [tipoConsulta, fecha, hayEpisodioFijo]);

  const seleccionarConsultaParaEditar = (detalle) => {
    setConsultasDisponibles([]);
    setModoAgregarConsulta(false);
    const cId = Number(detalle.consulta_id || 0);
    if (cId > 0) {
      setResolvedConsultaId(cId);
    } else {
      const mId = Number(detalle.medico_id || 0);
      if (mId > 0) setMedicoId(String(mId));
      const m = String(detalle.descripcion || "").match(/\((\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2})\)/);
      if (m) { setFecha(m[1]); setHora(m[2]); }
    }
  };

  const recargarConsultasDisponibles = async () => {
    if (cotizacionIdNum <= 0) return;
    try {
      const res = await authFetch(`${BASE_URL}api_cotizaciones.php?cotizacion_id=${cotizacionIdNum}`, {
        credentials: "include",
      });
      const data = await res.json();
      const detalles = data?.cotizacion?.detalles || [];
      const detallesActivos = detalles.filter(
        (d) =>
          String(d.servicio_tipo || "").toLowerCase() === "consulta" &&
          String(d.estado_item || "activo").toLowerCase() !== "eliminado"
      );
      if (detallesActivos.length === 0) {
        setConsultasDisponibles([]);
        setModoAgregarConsulta(false);
      } else if (detallesActivos.length === 1) {
        // Si solo queda una, mostrar el selector igual para que el usuario decida
        setConsultasDisponibles(detallesActivos);
      } else {
        setConsultasDisponibles(detallesActivos);
      }
    } catch {
      // ignorar error de recarga silenciosa
    }
  };

  const eliminarConsultaDeSelector = async (detalle) => {
    const especialidad = String(detalle.descripcion || "Consulta")
      .replace(/\s*-\s*.+?\s*\(\d{4}-\d{2}-\d{2}[^)]*\)\s*$/, "")
      .trim();
    const result = await MySwal.fire({
      icon: "warning",
      title: "¿Eliminar esta consulta?",
      html: `<p>Se eliminará <strong>${especialidad}</strong> de la cotización y el monto se descontará del total.</p>`,
      showCancelButton: true,
      confirmButtonColor: "#ef4444",
      cancelButtonColor: "#6b7280",
      confirmButtonText: "Sí, eliminar",
      cancelButtonText: "Cancelar",
    });
    if (!result.isConfirmed) return;

    try {
      const res = await authFetch(`${BASE_URL}api_cotizaciones.php`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        credentials: "include",
        body: JSON.stringify({
          accion: "eliminar_detalle",
          cotizacion_id: cotizacionIdNum,
          detalle_id: Number(detalle.id || 0),
          motivo: "Eliminación de consulta desde edición",
        }),
      });
      const data = await res.json();
      if (!data.success) throw new Error(data.error || "No se pudo eliminar la consulta");

      await MySwal.fire({
        icon: "success",
        title: "Consulta eliminada",
        text: `Nuevo total: S/ ${Number(data.nuevo_total || 0).toFixed(2)}`,
        confirmButtonText: "Aceptar",
        confirmButtonColor: "#2563eb",
      });
      await recargarConsultasDisponibles();
    } catch (err) {
      MySwal.fire({ icon: "error", title: "Error", text: err.message });
    }
  };

  const agregarNuevaConsultaACotizacion = async () => {
    if (!pacienteId || !medicoId || !fecha || !hora) {
      setMsg("Completa todos los campos para agregar la consulta");
      return;
    }
    if (!iniciarAccion("agregar")) return;
    setMsg("");
    try {
      const tarifa = await obtenerTarifaConsulta(medicoId);
      const precio = getPrecioConsultaNeto(tarifa);
      if (!Number.isFinite(precio) || precio < 0) {
        throw new Error("La tarifa de consulta no tiene un precio válido");
      }

      // Crear la consulta clínica
      const resConsulta = await authFetch(`${BASE_URL}api_consultas.php`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        credentials: "include",
        body: JSON.stringify({
          accion: "crear",
          paciente_id: Number(pacienteId),
          medico_id: Number(medicoId),
          fecha,
          hora,
          tipo_consulta: tipoConsultaPersistible || "programada",
          origen_creacion: resolverOrigenCreacion("cotizador"),
          ...(especialidadEfectiva ? { especialidad: especialidadEfectiva } : {}),
        }),
      });
      const dataConsulta = await resConsulta.json();
      if (!dataConsulta.success && !dataConsulta.consulta_id && !dataConsulta.id) {
        throw new Error(dataConsulta.error || "No se pudo crear la consulta");
      }
      const nuevaConsultaId = Number(dataConsulta.consulta_id || dataConsulta.id || 0);

      const medicoSeleccionado = medicos.find((m) => String(m.id) === String(medicoId));
      const medicoNombre = `${medicoSeleccionado?.nombre || medicoSeleccionado?.nombres || ""} ${
        medicoSeleccionado?.apellido || medicoSeleccionado?.apellidos || ""
      }`.trim();

      const descripcion = `${tarifa.descripcion || "Consulta médica"} - ${medicoNombre} (${fecha} ${hora})`;

      // Agregar el detalle a la cotización
      const resDetalle = await authFetch(`${BASE_URL}api_cotizaciones.php`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        credentials: "include",
        body: JSON.stringify({
          accion: "agregar_detalle",
          cotizacion_id: cotizacionIdNum,
          motivo: "Agregar consulta desde edición",
          detalle: {
            servicio_tipo: "consulta",
            servicio_id: Number(tarifa.id || 0),
            descripcion,
            cantidad: 1,
            precio_unitario: precio,
            subtotal: precio,
            consulta_id: nuevaConsultaId,
            medico_id: Number(medicoId),
          },
        }),
      });
      const dataDetalle = await resDetalle.json();
      if (!dataDetalle.success) throw new Error(dataDetalle.error || "No se pudo agregar la consulta a la cotización");

      await MySwal.fire({
        icon: "success",
        title: "Consulta agregada",
        text: `La consulta fue agregada. Nuevo total: S/ ${Number(dataDetalle.nuevo_total || 0).toFixed(2)}`,
        confirmButtonText: "Aceptar",
        confirmButtonColor: "#2563eb",
      });

      setModoAgregarConsulta(false);
      setMedicoId("");
      setFecha(getLimaDate());
      setHora("");
      await recargarConsultasDisponibles();
    } catch (err) {
      setMsg(err.message || "Error al agregar la consulta");
    } finally {
      finalizarAccion();
    }
  };

  const actualizarConsultaExistente = async (accion = "cotizar") => {
    if (!pacienteId || !medicoId || !fecha || !hora) {
      setMsg("Completa todos los campos");
      return;
    }
    if (!iniciarAccion("editar")) return;

    let fechaSeleccionada = String(fecha || "").slice(0, 10);
    let horaSeleccionada = String(hora || "").slice(0, 5);
    const agendaCheck = await validarAgendaAntesDeCotizar({
      authFetch,
      baseUrl: BASE_URL,
      Swal: MySwal,
      useCartSessionFilter: false,
      entries: [{
        tipo: "consulta",
        medicoId: Number(medicoId),
        fecha: fechaSeleccionada,
        hora: horaSeleccionada,
        consultaIdExcluir: consultaIdNum > 0 ? Number(consultaIdNum) : 0,
        cotizacionIdExcluir: cotizacionIdNum > 0 ? Number(cotizacionIdNum) : 0,
      }],
      onApplySuggestion: (_entry, nuevaHora, nuevaFecha) => {
        if (nuevaFecha) {
          fechaSeleccionada = String(nuevaFecha).slice(0, 10);
          setFecha(fechaSeleccionada);
        }
        if (nuevaHora) {
          horaSeleccionada = String(nuevaHora).slice(0, 5);
          setHora(horaSeleccionada);
        }
      },
    });
    if (!agendaCheck?.ok) {
      return;
    }
    setMsg("");
    try {
      let consultaFinalId = consultaIdNum;

      if (consultaIdNum <= 0) {
        // No hay consulta vinculada: crear una nueva y vincularla a la cotización
        const resCrear = await authFetch(`${BASE_URL}api_consultas.php`, {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          credentials: "include",
          body: JSON.stringify({
            paciente_id: Number(pacienteId),
            medico_id: Number(medicoId),
            fecha: fechaSeleccionada,
            hora: horaSeleccionada,
            tipo_consulta: tipoConsultaPersistible,
            origen_creacion: resolverOrigenCreacion("cotizador"),
            ...(especialidadEfectiva ? { especialidad: especialidadEfectiva } : {}),
          }),
        });
        const dataCrear = await resCrear.json();
        if (!dataCrear?.success || !dataCrear?.id) {
          throw new Error(dataCrear?.error || "No se pudo agendar la consulta");
        }
        consultaFinalId = Number(dataCrear.id);

        // Vincular la consulta al detalle de la cotización
        if (cotizacionIdNum > 0) {
          await authFetch(`${BASE_URL}api_cotizaciones.php`, {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            credentials: "include",
            body: JSON.stringify({
              accion: "vincular_consulta",
              cotizacion_id: cotizacionIdNum,
              consulta_id: consultaFinalId,
              medico_id: Number(medicoId),
            }),
          });
        }

        setRefreshDisponibilidadKey((prev) => prev + 1);
        await MySwal.fire({
          icon: "success",
          title: "Consulta agendada",
          text: `Se agendó la consulta #${consultaFinalId} y se vinculó a la cotización #${cotizacionIdNum}.`,
          confirmButtonText: "Aceptar",
          confirmButtonColor: "#2563eb",
        });
        try {
          await sincronizarRecordatorioPostReprogramacion(consultaFinalId);
        } catch {
          // No bloquear la navegación principal por falla de sincronización de recordatorio.
        }
        navigate(backTo || (cotizacionIdNum > 0 ? "/cotizaciones" : "/lista-consultas"));
        return;
      }

      const response = await authFetch(`${BASE_URL}api_consultas.php`, {
        method: "PUT",
        headers: { "Content-Type": "application/json" },
        credentials: "include",
        body: JSON.stringify({
          id: consultaIdNum,
          cotizacion_id: cotizacionIdNum > 0 ? cotizacionIdNum : undefined,
          medico_id: Number(medicoId),
            fecha: fechaSeleccionada,
            hora: horaSeleccionada,
          tipo_consulta: tipoConsultaPersistible,
        }),
      });

      const result = await response.json();
      if (!result?.success) {
        throw new Error(result?.error || "No se pudo actualizar la consulta");
      }

      const cotizacionSync = result?.cotizacion_sync;
      const syncFallida = cotizacionIdNum > 0 && cotizacionSync && cotizacionSync.ok === false;

      setRefreshDisponibilidadKey((prev) => prev + 1);

      await MySwal.fire({
        icon: "success",
        title: "Consulta actualizada",
        text: syncFallida
          ? `Se actualizó la consulta #${consultaIdNum}, pero no se pudo sincronizar el precio de la cotización (${cotizacionSync?.reason || "sin detalle"}).`
          : accion === "cobrar" && Number(cotizacionSync?.saldo_pendiente || 0) > 0
          ? `Se actualizó la consulta #${consultaIdNum}. Quedó un saldo pendiente de S/ ${Number(cotizacionSync?.saldo_pendiente || 0).toFixed(2)} y se abrirá el cobro.`
          : accion === "cobrar"
          ? `Se actualizó la consulta #${consultaIdNum}. No quedó diferencia por cobrar.`
          : Number(cotizacionSync?.saldo_pendiente || 0) > 0
          ? `Se actualizó la consulta #${consultaIdNum}. Saldo pendiente actual: S/ ${Number(cotizacionSync?.saldo_pendiente || 0).toFixed(2)}.`
          : `Se actualizó la consulta #${consultaIdNum} correctamente.`,
        confirmButtonText: "Aceptar",
        confirmButtonColor: "#2563eb",
      });

      try {
        await sincronizarRecordatorioPostReprogramacion(consultaIdNum, {
          fecha: fechaSeleccionada,
          hora: horaSeleccionada,
          turnoAntes: Number(result?.turno_antes || 0),
          turnoAhora: Number(result?.turno_ahora || 0),
        });
      } catch (e) {
        await MySwal.fire({
          icon: "warning",
          title: "Consulta reprogramada con observación",
          text: e?.message || "No se pudo sincronizar el recordatorio automáticamente.",
          confirmButtonText: "Entendido",
        });
      }

      const saldoPendiente = Number(cotizacionSync?.saldo_pendiente || 0);
      if (!syncFallida && accion === "cobrar" && cotizacionIdNum > 0 && saldoPendiente > 0) {
        navigate(`/cobrar-cotizacion/${cotizacionIdNum}`);
        return;
      }

      navigate(backTo || (cotizacionIdNum > 0 ? "/cotizaciones" : "/lista-consultas"));
    } catch (error) {
      setMsg(error?.message || "Error al actualizar la consulta");
    } finally {
      finalizarAccion();
    }
  };

  const validarCajaParaEspontanea = async () => {
    if (tipoConsulta !== "espontanea" || esReservaSinTurno) return true;

    const usuario = JSON.parse(sessionStorage.getItem('usuario') || '{}');
    const usuarioSesionId = Number(usuario?.id || 0);
    let cajaAbierta = null;
    try {
      const cajaRes = await authFetch(BASE_URL + "api_caja_actual.php", { credentials: "include" });
      const cajaData = await cajaRes.json();
      const usuarioCajaId = Number(cajaData?.caja?.usuario_id || 0);
      if (cajaData.success && cajaData.caja && usuarioSesionId > 0 && usuarioCajaId === usuarioSesionId) {
        cajaAbierta = cajaData.caja;
      }
    } catch {
      cajaAbierta = null;
    }

    if (!cajaAbierta) {
      setMsg("Debes abrir tu caja antes de agendar una consulta espontánea.");
      return false;
    }

    return true;
  };

  const crearConsultaYDetalle = async ({ horaProgramadaOverride = "", adicionalAutorizado = false } = {}) => {
    const horaProgramada = String(horaProgramadaOverride || hora || "").slice(0, 5);
    const res = await authFetch(BASE_URL + "api_consultas.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      credentials: "include",
      body: JSON.stringify({
        paciente_id: pacienteId,
        medico_id: medicoId,
        fecha,
        hora: horaProgramada,
        tipo_consulta: tipoConsultaPersistible,
        origen_creacion: resolverOrigenCreacion("agendada"),
        adicional_autorizado: adicionalAutorizado,
      }),
    });

    const data = await res.json();
    if (!data.success) {
      throw new Error(data.error || "Error al agendar");
    }

    // Refrescar disponibilidad inmediatamente para reflejar cupos consumidos
    setRefreshDisponibilidadKey((prev) => prev + 1);

    // Canal por el que se reservó (viene de la Reserva rápida): se guarda sin bloquear la reserva si falla.
    const canalReserva = String(qs.get("canal") || "").trim().toLowerCase();
    const consultaNuevaId = Number(data.consulta_id || data.id || 0);
    if (canalReserva && consultaNuevaId > 0) {
      authFetch(BASE_URL + "api_canal_cita.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        credentials: "include",
        body: JSON.stringify({ tipo: "consulta", consulta_id: consultaNuevaId, canal: canalReserva }),
      }).catch(() => {});
    }

    const medicoSeleccionado = medicos.find(
      (m) => String(m.id) === String(medicoId)
    );
    const nombreCompleto = `${medicoSeleccionado?.nombre} ${
      medicoSeleccionado?.apellido || ""
    }`.trim();
    const consultaInfo = {
      id: data.consulta_id || data.id,
      medico_id: medicoId,
      medico_nombre: nombreCompleto,
      tipo_consulta: tipoConsulta,
      medico_especialidad: medicoSeleccionado?.especialidad,
      fecha,
      hora: horaProgramada,
      paciente_id: pacienteId,
    };

    const tarifa = await obtenerTarifaConsulta(medicoId);
    const detalleConsulta = construirDetalleConsulta(tarifa, consultaInfo, adicionalAutorizado);
    const total = Number(detalleConsulta.subtotal || 0);

    return { consultaInfo, detalleConsulta, total };
  };

  const procesarAgendaConsulta = async (accion = "cobrar") => {
    setMsg("");
    if (!pacienteId || !medicoId || !fecha || !hora) {
      setMsg("Completa todos los campos");
      return;
    }
    if (!iniciarAccion(accion)) return;

    let horaSeleccionada = String(hora || "").slice(0, 5);
    let adicionalAutorizado = false;
    const agendaCheck = await validarAgendaAntesDeCotizar({
      authFetch,
      baseUrl: BASE_URL,
      Swal: MySwal,
      useCartSessionFilter: false,
      entries: [{
        tipo: "consulta",
        medicoId: Number(medicoId),
        fecha: String(fecha || "").slice(0, 10),
        hora: horaSeleccionada,
        // Espontánea o reservada sin turno ya son el camino para atender fuera de agenda: no preguntar "adicional".
        omitirAlertaFueraHorario: tipoConsulta === "espontanea" || esReservaSinTurno,
      }],
      onApplySuggestion: (_entry, nuevaHora, _nuevaFecha, meta = {}) => {
        horaSeleccionada = String(nuevaHora || horaSeleccionada).slice(0, 5);
        adicionalAutorizado = Boolean(meta?.isAdicional);
        setHora(horaSeleccionada);
      },
    });
    if (!agendaCheck?.ok) {
      finalizarAccion();
      return;
    }

    if (!(await validarCajaParaEspontanea())) {
      finalizarAccion();
      return;
    }
    try {
      const { consultaInfo, detalleConsulta, total } = await crearConsultaYDetalle({
        horaProgramadaOverride: horaSeleccionada,
        adicionalAutorizado,
      });
      const cotizacionId = await registrarCotizacionConsulta(
        consultaInfo,
        detalleConsulta,
        total
      );

      setDetallesConsulta([detalleConsulta]);
      setTotalConsulta(total);
      setConsultaCreada({ ...consultaInfo, cotizacion_id: cotizacionId });

      if (accion === "cobrar" && Number(total) <= 0) {
        setMsg("");
        await MySwal.fire({
          icon: "success",
          title: "Consulta agendada",
          html: `
            <div class="text-left">
              <p><strong>Consulta ID:</strong> ${consultaInfo.id}</p>
              <p><strong>Cotización ID:</strong> ${cotizacionId}</p>
              <p><strong>Total:</strong> S/ 0.00</p>
              <p>La consulta quedó registrada sin cobro manual.</p>
            </div>
          `,
          confirmButtonText: "Aceptar",
          confirmButtonColor: "#2563eb",
        });
        navigate(backTo || "/lista-consultas");
        return;
      }

      if (accion === "cotizar") {
        setMsg("");

        await MySwal.fire({
          icon: "success",
          title: "Consulta agendada y cotizada",
          html: `
            <div class="text-left">
              <p><strong>Consulta ID:</strong> ${consultaInfo.id}</p>
              <p><strong>Cotización ID:</strong> ${cotizacionId}</p>
              <p><strong>Médico:</strong> ${consultaInfo.medico_nombre}</p>
              <p><strong>Fecha:</strong> ${consultaInfo.fecha}</p>
              <p><strong>Hora:</strong> ${consultaInfo.hora}</p>
            </div>
          `,
          confirmButtonText: "Aceptar",
          confirmButtonColor: "#2563eb",
        });

        navigate("/cotizaciones");
        return;
      }

      setMostrarCobro(true);
      setMsg("");
    } catch (error) {
      console.error("Error:", error);
      setMsg(error?.message || "Error de conexión");
    } finally {
      finalizarAccion();
    }
  };

  // Consulta nueva dentro de un episodio ya cotizado: pendiente/parcial se edita; pagada genera adenda.
  const registrarConsultaEnEpisodio = async (irACobro = false) => {
    if (!pacienteId || !medicoId || !fecha || !hora) {
      setMsg("Completa todos los campos");
      return;
    }
    if (!iniciarAccion(irACobro ? "cobrar" : "editar")) return;
    setMsg("");

    try {
      const fechaProgramada = String(episodioFijo?.fecha || fecha).slice(0, 10);
      let horaProgramada = String(episodioFijo?.hora || hora).slice(0, 5);
      let adicionalAutorizado = false;

      const agendaCheck = await validarAgendaAntesDeCotizar({
        authFetch,
        baseUrl: BASE_URL,
        Swal: MySwal,
        useCartSessionFilter: false,
        entries: [{
          tipo: "consulta",
          medicoId: Number(medicoId),
          fecha: fechaProgramada,
          hora: horaProgramada,
          cotizacionIdExcluir: cotizacionIdNum,
        }],
        onApplySuggestion: (_entry, nuevaHora, _nuevaFecha, meta = {}) => {
          horaProgramada = String(nuevaHora || horaProgramada).slice(0, 5);
          adicionalAutorizado = Boolean(meta?.isAdicional);
          setHora(horaProgramada);
        },
      });
      if (!agendaCheck?.ok) return;

      const tarifa = await obtenerTarifaConsulta(medicoId);
      const precio = getPrecioConsultaNeto(tarifa);
      if (!Number.isFinite(precio) || precio < 0) {
        throw new Error("La tarifa de consulta no tiene un precio válido");
      }

      const medicoSeleccionado = medicos.find((m) => String(m.id) === String(medicoId));
      const medicoNombre = `${medicoSeleccionado?.nombre || medicoSeleccionado?.nombres || ""} ${
        medicoSeleccionado?.apellido || medicoSeleccionado?.apellidos || ""
      }`.trim();
      const descripcionBase = `${tarifa.descripcion || "Consulta médica"} - ${medicoNombre || "Sin médico"} (${fechaProgramada} ${horaProgramada})`;
      const detalle = {
        servicio_tipo: "consulta",
        servicio_id: Number(tarifa.id || 0),
        descripcion: adicionalAutorizado ? `${descripcionBase} · Adicional autorizado` : descripcionBase,
        cantidad: 1,
        precio_unitario: precio,
        subtotal: precio,
        medico_id: Number(medicoId),
        fecha_programada: fechaProgramada,
        hora_programada: horaProgramada,
        adicional_autorizado: adicionalAutorizado,
        observacion_programacion: adicionalAutorizado ? "Adicional autorizado por recepción" : "",
      };

      const esAdenda = !["pendiente", "parcial"].includes(String(adendaReferencia?.estadoCotizacion || ""));
      const confirmacion = await MySwal.fire({
        icon: "question",
        title: "Actualizar cotización",
        text: esAdenda
          ? `La cotización #${cotizacionIdNum} ya está pagada: se creará una adenda con la consulta (S/ ${Number(precio).toFixed(2)}) el ${fechaProgramada} a las ${horaProgramada}.`
          : `Se agregará la consulta (S/ ${Number(precio).toFixed(2)}) a la cotización #${cotizacionIdNum} el ${fechaProgramada} a las ${horaProgramada}.`,
        showCancelButton: true,
        confirmButtonText: "Actualizar",
        cancelButtonText: "Cancelar",
      });
      if (!confirmacion.isConfirmed) return;

      const respuesta = await authFetch(`${BASE_URL}api_cotizaciones.php`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        credentials: "include",
        body: JSON.stringify(
          esAdenda
            ? {
              accion: "adenda",
              cotizacion_id: cotizacionIdNum,
              fecha_ref: fechaProgramada,
              detalles: [detalle],
              total: precio,
              motivo: "Consulta agregada al episodio desde Agendar consulta",
            }
            : {
              accion: "agregar_detalle",
              cotizacion_id: cotizacionIdNum,
              detalle,
              motivo: "Consulta agregada al episodio desde Agendar consulta",
            }
        ),
      });
      const data = await respuesta.json();
      if (!data?.success) {
        throw new Error(data?.error || "No se pudo actualizar la cotización");
      }

      const cotizacionDestino = Number(data?.cotizacion_id || cotizacionIdNum);
      setRefreshDisponibilidadKey((prev) => prev + 1);
      await MySwal.fire({
        icon: "success",
        title: "Cotización actualizada",
        text: esAdenda ? `Se creó la adenda #${cotizacionDestino} con la consulta.` : "La consulta se agregó a la cotización.",
        confirmButtonText: "Aceptar",
        confirmButtonColor: "#2563eb",
      });
      navigate(irACobro ? `/cobrar-cotizacion/${cotizacionDestino}` : (backTo || "/cotizaciones"));
    } catch (error) {
      setMsg(error?.message || "No se pudo actualizar la cotización");
    } finally {
      finalizarAccion();
    }
  };

  const handleCotizar = async () => {
    if (esPacienteTemporal && !isEditingConsulta) {
      await MySwal.fire({
        icon: "info",
        title: "Paciente temporal",
        text: "Para paciente temporal usa 'Agregar al carrito' y registra la cotización desde el carrito global.",
        confirmButtonText: "Entendido",
      });
      return;
    }
    if (modoAgregarConsulta) {
      await agregarNuevaConsultaACotizacion();
      return;
    }
    if (hayEpisodioFijo) {
      await registrarConsultaEnEpisodio(false);
      return;
    }
    if (isEditingConsulta) {
      await actualizarConsultaExistente("cotizar");
      return;
    }
    await procesarAgendaConsulta("cotizar");
  };

  const handleSubmit = async (e) => {
    e.preventDefault();
    if (esPacienteTemporal && !isEditingConsulta) {
      await MySwal.fire({
        icon: "info",
        title: "Paciente temporal",
        text: "Para paciente temporal usa 'Agregar al carrito' y registra la cotización desde el carrito global.",
        confirmButtonText: "Entendido",
      });
      return;
    }
    if (modoAgregarConsulta) {
      await agregarNuevaConsultaACotizacion();
      return;
    }
    if (hayEpisodioFijo) {
      await registrarConsultaEnEpisodio(true);
      return;
    }
    if (isEditingConsulta) {
      await actualizarConsultaExistente("cobrar");
      return;
    }
    await procesarAgendaConsulta("cobrar");
  };

  const agregarConsultaAlCarrito = async () => {
    if (!iniciarAccion("carrito")) return;
    setMsg("");

    if (!medicoId || !fecha || !hora) {
      setMsg("Completa todos los campos para agregar al carrito");
      finalizarAccion();
      return;
    }

    // Un carrito sin servicios no bloquea. Con servicios de otro paciente se pregunta qué hacer (limpiar o ver el carrito).
    const pacienteActualId = Number(pacienteId || 0);
    let carritoItemsActuales = cart?.items;
    if (chocaConOtroPaciente(cart, pacienteActualId)) {
      const decision = await preguntarCarritoOtroPaciente(MySwal, cart);
      if (decision === "ver") {
        window.dispatchEvent(new CustomEvent(EVENTO_ABRIR_CARRITO));
        finalizarAccion();
        return;
      }
      if (decision !== "limpiar") {
        finalizarAccion();
        return;
      }
      clearCart();
      carritoItemsActuales = [];
    }

    try {
      const tarifa = await obtenerTarifaConsulta(medicoId);
      const precio = getPrecioConsultaNeto(tarifa);
      if (!Number.isFinite(precio) || precio < 0) {
        throw new Error("La tarifa de consulta no tiene un precio válido");
      }

      const medicoSeleccionado = medicos.find((m) => String(m.id) === String(medicoId));
      const medicoNombre = `${medicoSeleccionado?.nombre || medicoSeleccionado?.nombres || ""} ${
        medicoSeleccionado?.apellido || medicoSeleccionado?.apellidos || ""
      }`.trim();

      const descripcionServicio = tarifa.descripcion || "Consulta médica";

      const existeEnCarrito = Array.isArray(carritoItemsActuales) && carritoItemsActuales.some((it) => (
        String(it?.serviceType || "").toLowerCase() === "consulta" &&
        Number(it?.serviceId || 0) === Number(tarifa.id || 0) &&
        Number(it?.unitPrice || 0) === Number(precio || 0)
      ));

      if (cotizacionIdNum > 0 && existeEnCarrito) {
        await MySwal.fire({
          icon: "info",
          title: "Sin cambios",
          text: "La consulta seleccionada ya está en el carrito para esta edición.",
          confirmButtonText: "Aceptar",
        });
        return;
      }

      let fechaProgramada = String(fecha || "").slice(0, 10);
      let horaProgramada = String(hora || "").slice(0, 5);
      const cruceEnCarrito = detectarCruceConCarrito({
        cartItems: carritoItemsActuales,
        nuevosDetalles: [{
          servicio_tipo: "consulta",
          medico_id: Number(medicoId || 0),
          fecha_programada: fechaProgramada,
          hora_programada: horaProgramada,
        }],
      });
      if (cruceEnCarrito) {
        await MySwal.fire({
          icon: "warning",
          title: "Cruce en carrito",
          text: `Ya existe un servicio en el carrito para el mismo médico y horario (${fechaProgramada} ${horaProgramada}). Ajusta la hora antes de agregar.`,
          confirmButtonText: "Entendido",
        });
        return;
      }

      let adicionalAutorizado = false;
      const agendaCheck = await validarAgendaAntesDeCotizar({
        authFetch,
        baseUrl: BASE_URL,
        Swal: MySwal,
        entries: [
          {
            tipo: "consulta",
            medicoId: Number(medicoId || 0),
            fecha: fechaProgramada,
            hora: horaProgramada,
            cotizacionIdExcluir: cotizacionIdNum > 0 ? Number(cotizacionIdNum) : 0,
            // Espontánea y reservada sin turno ya son el camino fuera de agenda: no preguntar "adicional".
            omitirAlertaFueraHorario: tipoConsulta === "espontanea" || esReservaSinTurno,
          },
        ],
        onApplySuggestion: (_entry, nuevaHora, nuevaFecha, meta = {}) => {
          fechaProgramada = String(nuevaFecha || fechaProgramada || "").slice(0, 10);
          horaProgramada = String(nuevaHora || horaProgramada || "").slice(0, 5);
          adicionalAutorizado = Boolean(meta?.isAdicional);
          setFecha(fechaProgramada);
          setHora(horaProgramada);
        },
      });
      if (!agendaCheck?.ok) {
        finalizarAccion();
        return;
      }

      const carritoActualizado = await addItems({
        patientId: pacienteActualId,
        patientName: pacienteInfo
          ? nombreCompletoPaciente(pacienteInfo)
          : (nombrePacienteTemporal || `Paciente #${pacienteActualId}`),
        items: [
          {
            serviceType: "consulta",
            serviceId: Number(tarifa.id || 0),
            description: `${descripcionServicio} - ${medicoNombre || "Sin médico"} (${fechaProgramada} ${horaProgramada})${adicionalAutorizado ? " · Adicional autorizado" : ""}`,
            quantity: 1,
            unitPrice: Number(precio),
            source: "consulta",
            adicionalAutorizado,
            observacionProgramacion: adicionalAutorizado ? "Adicional autorizado por recepción" : "",
            medicoId: Number(medicoId || 0),
            fechaProgramada,
            horaProgramada,
            consultaMedicoId: Number(medicoId),
            consultaFecha: fechaProgramada,
            consultaHora: horaProgramada,
            consultaTipoConsulta: tipoConsulta,
            consultaId: consultaIdNum > 0 ? Number(consultaIdNum) : null,
          },
        ],
      });
      if (!carritoActualizado) return;

      avisoCorto(MySwal, cotizacionIdNum > 0 ? "Consulta agregada al carrito (actualiza la cotización)" : "Consulta agregada al carrito");
    } catch (error) {
      setMsg(error?.message || "No se pudo agregar la consulta al carrito");
    } finally {
      finalizarAccion();
    }
  };

  const manejarCobroCompleto = async (cobroId, _servicio, cobroResumen = null) => {
    let cotizacionId = consultaCreada?.cotizacion_id
      ? Number(consultaCreada.cotizacion_id)
      : null;
    let errorCotizacion = null;

    try {
      if (cotizacionId) {
        const montoResumen = Number(cobroResumen?.total_cobrado);
        const montoCobrado = Number.isFinite(montoResumen)
          ? Math.max(0, montoResumen)
          : await obtenerMontoCobro(cobroId, totalConsulta);
        if (montoCobrado > 0) {
          await registrarAbonoCotizacion(cotizacionId, cobroId, montoCobrado);
        }
      }
    } catch (error) {
      errorCotizacion = error?.message || "No se pudo sincronizar la cotización con el cobro";
    }

    if (errorCotizacion) {
      await MySwal.fire({
        icon: "warning",
        title: "Pago registrado con observación",
        text: `${errorCotizacion}. Revisa la cotización de esta consulta en el módulo de Atenciones.`,
        confirmButtonText: "Entendido",
      });

      navigate("/cotizaciones", { replace: true });
      return;
    }

    await MySwal.fire({
      icon: "success",
      title: "¡Consulta Agendada y Pagada!",
      html: `
        <div class="text-left">
          <p><strong>Consulta:</strong> ${consultaCreada.medico_nombre}</p>
          <p><strong>Especialidad:</strong> ${consultaCreada.medico_especialidad}</p>
          <p><strong>Fecha:</strong> ${consultaCreada.fecha}</p>
          <p><strong>Hora:</strong> ${consultaCreada.hora}</p>
          <p><strong>Cobro ID:</strong> ${cobroId}</p>
          ${cotizacionId ? `<p><strong>Cotización ID:</strong> ${cotizacionId}</p>` : ""}
        </div>
      `,
      confirmButtonColor: "#22c55e",
      confirmButtonText: "Aceptar",
    });

    navigate("/cotizaciones", { replace: true });
  };

  const manejarCobrarDespues = () => {
    const consultaId = consultaCreada?.id;
    const cotizacionId = consultaCreada?.cotizacion_id;
    const fechaCita = consultaCreada?.fecha || "";
    const horaCita = consultaCreada?.hora || "";
    const saldo = Number(totalConsulta || 0);

    MySwal.fire({
      title: "Dejar pendiente de pago",
      html: `
        <div class="text-left text-sm">
          <p>La cita <strong>se mantiene agendada</strong> y el horario sigue reservado.</p>
          <p class="mt-2"><strong>Fecha:</strong> ${fechaCita} - <strong>Hora:</strong> ${horaCita}</p>
          <p><strong>Saldo pendiente:</strong> S/ ${saldo.toFixed(2)}</p>
          <p class="mt-2">Podrás cobrarla luego desde <strong>Atenciones</strong> o cuando el paciente llegue.</p>
        </div>
      `,
      icon: "info",
      showCancelButton: true,
      confirmButtonText: "Sí, dejar pendiente",
      cancelButtonText: "Volver al cobro",
      confirmButtonColor: "#2563eb",
    }).then(async (decision) => {
      if (!decision.isConfirmed) return;

      setMostrarCobro(false);
      setDetallesConsulta([]);
      setTotalConsulta(0);
      setConsultaCreada(null);

      await MySwal.fire({
        icon: "success",
        title: "Cita agendada y pendiente de pago",
        html: `
          <div class="text-left">
            <p><strong>Consulta ID:</strong> ${consultaId || "-"}</p>
            ${cotizacionId ? `<p><strong>Cotización ID:</strong> ${cotizacionId}</p>` : ""}
            <p><strong>Fecha:</strong> ${fechaCita} - <strong>Hora:</strong> ${horaCita}</p>
            <p class="mt-2">El horario queda reservado. La cotización aparece como pendiente en Atenciones.</p>
          </div>
        `,
        confirmButtonText: "Aceptar",
        confirmButtonColor: "#2563eb",
      });

      navigate("/cotizaciones", { replace: true });
    });
  };

  const manejarCancelarCobro = () => {
    const fechaCita = consultaCreada?.fecha || "";
    const horaCita = consultaCreada?.hora || "";

    MySwal.fire({
      title: "¿Cancelar la cita?",
      html: `
        <div class="text-left text-sm">
          <p>Esta acción <strong>elimina la cita de la agenda</strong> y <strong>libera el horario ${horaCita}</strong> del ${fechaCita}.</p>
          <p class="mt-2">También se anulará la cotización asociada.</p>
          <p class="mt-2 text-amber-700"><strong>¿Solo querías dejarla pendiente de pago?</strong> Vuelve y usa <strong>Cobrar después</strong>: la cita se conserva.</p>
        </div>
      `,
      icon: "warning",
      showCancelButton: true,
      confirmButtonText: "Sí, cancelar la cita",
      cancelButtonText: "Volver",
      confirmButtonColor: "#dc2626",
    }).then(async (decision) => {
      if (!decision.isConfirmed) return;

      const consultaId = consultaCreada?.id;
      const cotizacionId = consultaCreada?.cotizacion_id;
      let errorProceso = null;

      try {
        if (consultaId) {
          await cancelarConsultaAgendada(consultaId);
        }
        if (cotizacionId) {
          await anularCotizacionConsulta(
            cotizacionId,
            `Cancelación de consulta #${consultaId || ""} antes del pago`.trim()
          );
        }
      } catch (error) {
        errorProceso = error?.message || "No se pudo completar la cancelación automática";
      }

      setMostrarCobro(false);
      setDetallesConsulta([]);
      setTotalConsulta(0);
      setConsultaCreada(null);
      setHora("");
      setMedicoId("");

      // Refrescar disponibilidad para devolver el cupo liberado tras cancelación
      setRefreshDisponibilidadKey((prev) => prev + 1);

      if (errorProceso) {
        await MySwal.fire({
          title: "Cancelación parcial",
          text: `${errorProceso}. Revisa manualmente consulta/cotización para completar la reversa.`,
          icon: "warning",
          confirmButtonText: "Entendido",
        });
        return;
      }

      await MySwal.fire({
        title: "Cita cancelada",
        text: "La cita fue cancelada, el horario quedó libre y la cotización fue anulada.",
        icon: "success",
        confirmButtonText: "Entendido",
      });
    });
  };

  // Si se está mostrando el módulo de cobro, renderizar el resumen y cobro
  if (!isEditingConsulta && mostrarCobro && consultaCreada && pacienteInfo) {
    return (
      <ResumenConsultaAgendada
        consultaCreada={consultaCreada}
        pacienteInfo={pacienteInfo}
        detallesConsulta={detallesConsulta}
        totalConsulta={totalConsulta}
        manejarCobroCompleto={manejarCobroCompleto}
        manejarCancelarCobro={manejarCancelarCobro}
        manejarCobrarDespues={manejarCobrarDespues}
      />
    );
  }

  return (
    <div className={`w-full flex flex-col py-4 px-2 md:px-0 bg-gradient-to-br from-gray-50 to-blue-50 min-h-[80vh] transition-all`}>
      {!(new URLSearchParams(window.location.search).get('cobro_id') || new URLSearchParams(window.location.search).get('cotizacion_id')) && (
        <BotonVolver
          ariaLabel="Volver al selector de servicios"
          className="self-start mb-3"
          onClick={() => navigate('/seleccionar-servicio', {
            state: {
              pacienteId: pacienteIdNum,
              ...(pacienteTemporalInfo ? { pacienteTemporal: pacienteTemporalInfo } : {}),
            },
          })}
        >
          Volver
        </BotonVolver>
      )}
      <div className={`w-full max-w-[1500px] mx-auto grid grid-cols-1 ${cartCount > 0 ? "2xl:grid-cols-[minmax(0,1fr)_420px]" : "xl:grid-cols-[minmax(0,1fr)_420px]"} gap-5 xl:gap-6 items-start`}>
        {/* Tarjeta disponibilidad */}
        <div className="w-full min-w-0">
          <div className="bg-white rounded-2xl shadow-xl border border-blue-200 p-4 md:p-5 lg:p-6 w-full transition-all">
            <div className="flex items-center gap-2 mb-4">
              <FaUserMd className="text-2xl text-blue-600" />
              <h3 className="text-xl font-bold text-blue-700">
                Disponibilidad de Médicos
              </h3>
            </div>
            <DisponibilidadMedicos refreshKey={refreshDisponibilidadKey} />
          </div>
        </div>
        {/* Tarjeta formulario / selector */}
        <div className="w-full xl:max-w-[430px]">
          {isAdendaMode && episodioFijo && (
            <div className="mb-3 rounded border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs text-indigo-800">
              <div className="font-semibold mb-1">Consulta del mismo episodio</div>
              <div>
                Se usa la fecha y hora de los servicios ya cotizados ({episodioFijo.fecha} {episodioFijo.hora}) para que todo quede asociado a la consulta.
              </div>
            </div>
          )}
          {isAdendaMode && !episodioFijo && (
            <div className="mb-3 rounded border border-indigo-200 bg-indigo-50 px-3 py-2 text-xs text-indigo-800">
              <div className="font-semibold mb-1">Cambio de médico (migración de consulta)</div>
              <div>
                {adendaReferencia?.fecha && adendaReferencia?.hora
                  ? `Horario original: ${adendaReferencia.fecha} ${adendaReferencia.hora}.`
                  : "Se mantiene el horario previo cuando existe referencia de consulta."}
              </div>
              <div className="mt-1">
                Al guardar, el sistema valida turnos/cruces del médico nuevo. Si no tiene turno libre, puedes cambiar a una hora libre o usar hora manual con autorización.
              </div>
            </div>
          )}
          {isEditingConsulta && cargandoConsultaEdicion && (
            <div className="mb-3 rounded border border-blue-200 bg-blue-50 text-blue-800 px-3 py-2 text-sm">
              Cargando datos de la consulta para edición...
            </div>
          )}
          {isEditingConsulta && consultasDisponibles.length > 0 && !modoAgregarConsulta ? (
            <div className="bg-white rounded-2xl shadow-xl border border-blue-200 p-5">
              <h3 className="text-lg font-bold text-blue-700 mb-1">Consultas en esta cotización</h3>
              <p className="text-sm text-gray-500 mb-4">Esta cotización tiene {consultasDisponibles.length} consulta{consultasDisponibles.length !== 1 ? "s" : ""}. Selecciona una acción.</p>
              <div className="flex flex-col gap-3">
                {consultasDisponibles.map((d, i) => {
                  const medico = String(d.medico_nombre_completo || "").trim();
                  const desc = String(d.descripcion || "Consulta");
                  const especialidad = desc.replace(/\s*-\s*.+?\s*\(\d{4}-\d{2}-\d{2}[^)]*\)\s*$/, "").trim() || desc;
                  const fechaMatch = desc.match(/\((\d{4}-\d{2}-\d{2})\s+(\d{2}:\d{2})\)/);
                  const precio = Number(d.subtotal || d.precio_unitario || 0);
                  return (
                    <div key={i} className="border border-blue-100 rounded-xl p-4 bg-blue-50/40">
                      <div className="font-semibold text-blue-900 text-sm mb-1">{especialidad}</div>
                      {medico && (
                        <div className="text-xs text-gray-600 mb-0.5">👨‍⚕️ {medico}</div>
                      )}
                      {fechaMatch && (
                        <div className="text-xs text-gray-500 mb-0.5">📅 {fechaMatch[1]} a las {fechaMatch[2]}</div>
                      )}
                      {precio > 0 && (
                        <div className="text-xs text-green-700 font-medium mb-2">S/ {precio.toFixed(2)}</div>
                      )}
                      <div className="flex gap-2 mt-1">
                        <button
                          onClick={() => seleccionarConsultaParaEditar(d)}
                          className="flex-1 bg-blue-600 hover:bg-blue-700 text-white text-sm font-bold py-2 px-3 rounded-lg transition-colors"
                        >
                          Editar
                        </button>
                        <button
                          onClick={() => eliminarConsultaDeSelector(d)}
                          className="flex-1 bg-red-500 hover:bg-red-600 text-white text-sm font-bold py-2 px-3 rounded-lg transition-colors"
                        >
                          Eliminar
                        </button>
                      </div>
                    </div>
                  );
                })}
              </div>
              <button
                onClick={() => {
                  setModoAgregarConsulta(true);
                  setMedicoId("");
                  setFecha(getLimaDate());
                  setHora("");
                  setMsg("");
                }}
                className="mt-4 w-full bg-green-600 hover:bg-green-700 text-white text-sm font-bold py-2.5 px-4 rounded-lg transition-colors"
              >
                + Agregar otra consulta
              </button>
            </div>
          ) : (
          <>
            {modoAgregarConsulta && (
              <div className="mb-3">
                <button
                  onClick={() => { setModoAgregarConsulta(false); setMsg(""); }}
                  className="text-sm text-blue-600 hover:text-blue-800 flex items-center gap-1 font-medium"
                >
                  ← Volver al selector de consultas
                </button>
                <p className="text-xs text-gray-500 mt-1">Completa el formulario para agregar una nueva consulta a esta cotización.</p>
              </div>
            )}
          <FormularioAgendarConsulta
            tipoConsulta={tipoConsulta}
            setTipoConsulta={setTipoConsultaManual}
            medicos={medicosConTarifa}
            tarifas={tarifasConsulta}
            coverageByTarifa={coverageByTarifa}
            medicoId={medicoId}
            setMedicoId={setMedicoId}
            fecha={fecha}
            setFecha={setFecha}
            fechaHoy={getLimaDate()}
            bloquearCambioFecha={tipoConsulta === "espontanea" && !tipoAutomatico}
            episodioFijo={episodioFijo}
            hora={hora}
            setHora={setHora}
            onHoraManualChange={setHoraConGuardia}
            horariosDisponibles={horariosDisponibles}
            horasLibres={horasLibresNormalizadas}
            horasOcupadas={horasOcupadasNormalizadas}
            cargandoHorarios={cargandoHorarios}
            handleSubmit={handleSubmit}
            onCotizar={handleCotizar}
            onAgregarCarrito={agregarConsultaAlCarrito}
            isEditingConsulta={isEditingConsulta && !modoAgregarConsulta}
            isEditingCotizacion={cotizacionIdNum > 0}
            isAdendaMode={isAdendaMode}
            precioReferenciaConsulta={precioConsultaReferencia}
            processingAction={processingAction}
            msg={msg}
            especialidades={opcionesEspecialidad}
            especialidad={especialidadEfectiva}
            setEspecialidad={setEspecialidadConsulta}
            tarifaId={tarifaIdConsulta}
            setTarifaId={setTarifaIdConsulta}
          />
          </>
          )}
        </div>
      </div>
    </div>
  );
}

export default AgendarConsulta;
