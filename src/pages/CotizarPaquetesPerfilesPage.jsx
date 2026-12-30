import { avisoCorto } from "../utils/avisos";
import { nombreCompletoPaciente } from "../utils/nombrePaciente";
import { authFetch } from "../utils/apiClient";
import React, { useEffect, useMemo, useRef, useState } from "react";
import { useLocation, useNavigate, useParams } from "react-router-dom";
import Swal from "sweetalert2";
import { BASE_URL, fetchConfigSingleton, getCachedAgendaProgramacionModo, getCachedAgendaSlotMinutes } from "../config/config";
import { useQuoteCart } from "../context/QuoteCartContext";
import { aplicarExclusionConsultaDelCarrito as aplicarExclusionConsultaDelCarritoShared, buildAgendaGuardEntriesFromDetalles, detectarCruceConCarrito, validarAgendaAntesDeCotizar } from "../utils/agendaGuardCotizacion";
import { getReferenceHorarioFromCart, suggestNextHorarioFromCart } from "../utils/cartScheduling";
import useAgendaAvailabilityByTargets from "../hooks/useAgendaAvailabilityByTargets";
import useSubmitGuard from "../hooks/useSubmitGuard";
import { itemUsaMedicoPaquete, paqueteConMedico } from "../utils/paqueteMedico";
import BotonVolverServicio from "../components/comunes/BotonVolverServicio";
import { getLimaDate, getLimaTime as getDefaultTime, normalizeAgendaProgramacionModo, normalizeDateYmd, normalizeHourHm } from "../utils/dateTime";

const SERVICE_TYPE_LABELS = {
  consulta: "Consulta",
  ecografia: "Ecografia",
  rayosx: "Rayos X",
  procedimiento: "Procedimiento",
  operacion: "Operacion",
  laboratorio: "Laboratorio",
  farmacia: "Farmacia",
};

const COMPONENT_FILTER_OPTIONS = [
  { value: "consulta", label: "Incluye Consulta" },
  { value: "ecografia", label: "Incluye Ecografia" },
  { value: "rayosx", label: "Incluye Rayos X" },
  { value: "procedimiento", label: "Incluye Procedimiento" },
  { value: "operacion", label: "Incluye Operacion" },
  { value: "laboratorio", label: "Incluye Laboratorio" },
  { value: "farmacia", label: "Incluye Farmacia" },
];

const LIST_INITIAL_VISIBLE = 12;
const LIST_LOAD_STEP = 12;
const PRESENTIAL_AGENDABLE_TYPES = new Set(["consulta", "ecografia", "rayosx", "procedimiento", "operacion"]);

function resolveAgendaStepMinutes(stepMinutes) {
  const configured = Number(getCachedAgendaSlotMinutes() || 30);
  const requested = Number(stepMinutes || 0);
  const source = Number.isFinite(requested) && requested > 0 && requested !== 30
    ? requested
    : configured;
  return Math.max(5, Math.min(120, Math.round(source)));
}

function normalizeServiceType(value) {
  const base = String(value || "").toLowerCase().trim();
  if (!base) return "procedimiento";
  if (base === "rayos_x" || base === "rayos x" || base === "rx") return "rayosx";
  if (base === "operaciones") return "operacion";
  if (base === "procedimientos") return "procedimiento";
  return base;
}

function isPresentialAgendableType(value) {
  return PRESENTIAL_AGENDABLE_TYPES.has(normalizeServiceType(value));
}

function aplicarExclusionConsultaDelCarrito(entries, cartItems) {
  return aplicarExclusionConsultaDelCarritoShared(entries, cartItems);
}

function secuenciarComponentesPaquete({
  componentes,
  fechaBase,
  horaBase,
}) {
  const cloned = Array.isArray(componentes) ? componentes.map((c) => ({ ...c })) : [];
  const fechaInicial = normalizeDateYmd(fechaBase);
  const horaInicial = normalizeHourHm(horaBase);
  if (!fechaInicial || !horaInicial) {
    return { componentes: cloned, startFecha: fechaInicial, startHora: horaInicial };
  }

  cloned.forEach((comp, idx) => {
    if (!isPresentialAgendableType(comp?.servicio_tipo || comp?.source_type)) return;
    cloned[idx] = {
      ...cloned[idx],
      fecha_programada: fechaInicial,
      hora_programada: horaInicial,
    };
  });

  return {
    componentes: cloned,
    startFecha: fechaInicial,
    startHora: horaInicial,
  };
}

function normalizarPaquetesSecuenciales(detailItems, cartItems, fallbackDate, fallbackTime) {
  const referencia = getReferenceHorarioFromCart(cartItems);
  const primerPaqueteProgramado = (Array.isArray(detailItems) ? detailItems : []).find((item) => (
    normalizeDateYmd(item?.fechaProgramada || item?.fecha_programada || "")
    && normalizeHourHm(item?.horaProgramada || item?.hora_programada || "")
  ));
  const fechaGrupo = normalizeDateYmd(
    referencia?.fecha
    || primerPaqueteProgramado?.fechaProgramada
    || primerPaqueteProgramado?.fecha_programada
    || fallbackDate
    || ""
  );
  const horaGrupo = normalizeHourHm(
    referencia?.hora
    || primerPaqueteProgramado?.horaProgramada
    || primerPaqueteProgramado?.hora_programada
    || fallbackTime
    || ""
  );

  const out = [];
  for (const item of Array.isArray(detailItems) ? detailItems : []) {
    const scheduled = secuenciarComponentesPaquete({
      componentes: item?.componentes,
      fechaBase: fechaGrupo,
      horaBase: horaGrupo,
    });
    out.push({
      ...item,
      componentes: scheduled.componentes,
      fechaProgramada: String(scheduled.startFecha || fechaGrupo || "").slice(0, 10),
      horaProgramada: String(scheduled.startHora || horaGrupo || "").slice(0, 5),
    });
  }
  return out;
}

function parsePackageMeta(metaRaw) {
  if (metaRaw && typeof metaRaw === "object" && !Array.isArray(metaRaw)) return metaRaw;
  if (typeof metaRaw === "string" && metaRaw.trim()) {
    try {
      const parsed = JSON.parse(metaRaw);
      if (parsed && typeof parsed === "object" && !Array.isArray(parsed)) return parsed;
    } catch {
      return {};
    }
  }
  return {};
}

function buildPackageComponents(pkg, cotizacionId) {
  const items = Array.isArray(pkg?.items) ? pkg.items : [];
  const meta = parsePackageMeta(pkg?.meta);
  const montoClinicaFijo = Number(meta?.reparto_campana?.monto_clinica_fijo || 0);
  return items
    .map((it) => {
      const cantidad = Math.max(1, Number(it.cantidad || 1));
      const precio = Number(it.precio_lista_snapshot || 0);
      const subtotalBase = Number(it.subtotal_snapshot || precio * cantidad);
      return {
        source_type: String(it.source_type || "procedimiento"),
        source_id: Number(it.source_id || 0),
        examen_version_id: Number(it.examen_version_id || 0) || null,
        servicio_tipo: normalizeServiceType(it.source_type),
        servicio_id: Number(it.source_id || 0),
        descripcion_snapshot: String(it.descripcion_snapshot || ""),
        descripcion: String(it.descripcion_snapshot || "Item"),
        cantidad,
        precio_lista_snapshot: precio,
        precio_unitario: precio,
        subtotal_snapshot: Number(subtotalBase.toFixed(2)),
        subtotal: Number(subtotalBase.toFixed(2)),
        es_derivado: Boolean(it.es_derivado),
        derivado: Boolean(it.es_derivado),
        laboratorio_referencia: String(it.laboratorio_referencia || ""),
        tipo_derivacion: String(it.tipo_derivacion || ""),
        valor_derivacion: Number(it.valor_derivacion || 0),
        medico_id: Number(it.medico_id || 0) || null,
        medico_modo: itemUsaMedicoPaquete(it) ? "paquete" : "fijo",
        honorario_regla: it.honorario_regla || null,
        paquete_monto_clinica_fijo: montoClinicaFijo > 0 ? Number(montoClinicaFijo.toFixed(2)) : null,
        cotizacion_id: Number(cotizacionId || 0) || null,
      };
    })
    .filter((it) => it.servicio_id > 0 || String(it.descripcion || "").trim() !== "");
}

function getPackageServiceBadges(pkg) {
  const items = Array.isArray(pkg?.items) ? pkg.items : [];
  const seen = new Set();
  const badges = [];

  for (const it of items) {
    const normalized = normalizeServiceType(it?.source_type || it?.servicio_tipo || "");
    if (!normalized || seen.has(normalized)) continue;
    seen.add(normalized);
    badges.push(SERVICE_TYPE_LABELS[normalized] || normalized);
  }

  return badges;
}

function getPackageServiceTypes(pkg) {
  const items = Array.isArray(pkg?.items) ? pkg.items : [];
  const setTypes = new Set();
  for (const it of items) {
    const normalized = normalizeServiceType(it?.source_type || it?.servicio_tipo || "");
    if (normalized) setTypes.add(normalized);
  }
  return Array.from(setTypes);
}

function resolvePaqueteMedicoId(pkg) {
  const items = Array.isArray(pkg?.items) ? pkg.items : [];
  const medicos = Array.from(
    new Set(
      items
        .map((it) => Number(it?.medico_id || 0))
        .filter((id) => id > 0)
    )
  );
  if (medicos.length !== 1) return 0;
  return medicos[0];
}

function resolvePaqueteMedicoIds(pkg, cotizacionId) {
  const componentes = buildPackageComponents(pkg, cotizacionId);
  return Array.from(new Set(
    componentes
      .map((it) => Number(it?.medico_id || 0))
      .filter((id) => id > 0)
  ));
}

function buildDetalleKey(detalle) {
  const tipo = normalizeServiceType(detalle?.servicio_tipo || detalle?.source_type || "");
  const servicioId = Number(detalle?.servicio_id || detalle?.source_id || 0);
  const examenVersionId = Number(detalle?.examen_version_id || detalle?.version_id || 0);
  const descripcion = String(detalle?.descripcion || detalle?.descripcion_snapshot || "").trim().toLowerCase();
  const cantidad = Number(detalle?.cantidad || 1).toFixed(2);
  const precioUnitario = Number(detalle?.precio_unitario ?? detalle?.precio_lista_snapshot ?? 0).toFixed(2);
  const fechaProgramada = String(detalle?.fecha_programada || "").slice(0, 10);
  const horaProgramada = String(detalle?.hora_programada || "").slice(0, 5);
  return `${tipo}::${servicioId}::${examenVersionId}::${descripcion}::${cantidad}::${precioUnitario}::${fechaProgramada}::${horaProgramada}`;
}

function countPresentialBlocksForPackage(pkg, cotizacionId) {
  const componentes = buildPackageComponents(pkg, cotizacionId);
  const tieneAgenda = componentes.some((it) => isPresentialAgendableType(it?.servicio_tipo || it?.source_type));
  return tieneAgenda ? 1 : 0;
}

function computeValidStartHours(horasLibres) {
  const normalizadas = Array.isArray(horasLibres)
    ? horasLibres
      .map((h) => normalizeHourHm(h))
      .filter(Boolean)
    : [];
  return Array.from(new Set(normalizadas));
}

export default function CotizarPaquetesPerfilesPage() {
  const { pacienteId } = useParams();
  const location = useLocation();
  const navigate = useNavigate();
  const { cart, addItems, count: cartCount } = useQuoteCart();

  const [paciente, setPaciente] = useState(null);
  const [rowsBase, setRows] = useState([]);
  const [medicoPorPaquete, setMedicoPorPaquete] = useState({});
  // Paquetes con el médico elegido inyectado en los componentes "médico del paquete" (agenda, honorarios y carrito lo usan sin más cambios).
  const rows = useMemo(
    () => rowsBase.map((pkg) => paqueteConMedico(pkg, medicoPorPaquete[Number(pkg.id)])),
    [rowsBase, medicoPorPaquete]
  );
  const [selected, setSelected] = useState([]);
  const [quantities, setQuantities] = useState({});
  const [search, setSearch] = useState("");
  const [componentFilters, setComponentFilters] = useState([]);
  const [componentFilterMode, setComponentFilterMode] = useState("any");
  const [loading, setLoading] = useState(false);
  const { saving, run: runGuardedSubmit } = useSubmitGuard("cotizacion");
  const [schemaWarning, setSchemaWarning] = useState(null);
  const [medicos, setMedicos] = useState([]);
  const [visibleCount, setVisibleCount] = useState(LIST_INITIAL_VISIBLE);
  const [programacionPorPaquete, setProgramacionPorPaquete] = useState({});
  const [manualProgramacionByPaquete, setManualProgramacionByPaquete] = useState({});
  const [agendaProgramacionModo, setAgendaProgramacionModo] = useState(() => getCachedAgendaProgramacionModo());
  const loadPackagesRef = useRef(null);

  const sp = useMemo(() => new URLSearchParams(location.search), [location.search]);
  const cotizacionId = Number(sp.get("cotizacion_id") || 0);
  const modoRaw = String(location.state?.modo || sp.get("modo") || "editar").toLowerCase().trim();
  const modoCotizacion = (modoRaw === "adenda" || modoRaw === "editar") ? modoRaw : "editar";
  const isEditingCotizacion = cotizacionId > 0 && !sp.get("cobro_id");
  const isAdendaMode = isEditingCotizacion && modoCotizacion === "adenda";
  const pacienteTemporal = location.state?.pacienteTemporal || null;
  const esCotizacionInformativa = Number(pacienteId || 0) <= 0;
  const nombrePacienteTemporal = `${String(pacienteTemporal?.nombre || "").trim()} ${String(pacienteTemporal?.apellido || "").trim()}`.trim();
  const dniPacienteTemporal = String(pacienteTemporal?.dni || "").trim();

  const getProgramacionPaquete = (paqueteId) => {
    const pid = Number(paqueteId || 0);
    const actual = programacionPorPaquete[pid];
    if (actual?.fecha_programada || actual?.hora_programada) return actual;
    const row = rows.find((r) => Number(r.id) === pid);
    const medicoId = resolvePaqueteMedicoId(row);
    const fechaBase = getLimaDate();
    const sugerida = suggestNextHorarioFromCart(cart?.items, {
      medicoId,
      fechaBase,
      stepMinutes: 30,
    });
    const referencia = getReferenceHorarioFromCart(cart?.items);
    return {
      fecha_programada: String(sugerida?.fecha || referencia?.fecha || fechaBase).slice(0, 10),
      hora_programada: String(sugerida?.hora || referencia?.hora || getDefaultTime()).slice(0, 5),
    };
  };


  useEffect(() => {
    const qParam = String(sp.get("q") || "").trim();
    const matchParam = String(sp.get("match") || "any").toLowerCase();
    const compsRaw = String(sp.get("comp") || "").trim();

    if (qParam) setSearch(qParam);
    if (["any", "all"].includes(matchParam)) setComponentFilterMode(matchParam);
    if (compsRaw) {
      const parsed = compsRaw
        .split(",")
        .map((s) => s.trim())
        .filter((s) => COMPONENT_FILTER_OPTIONS.some((o) => o.value === s));
      if (parsed.length > 0) setComponentFilters(Array.from(new Set(parsed)));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    const next = new URLSearchParams(location.search);
    const qValue = String(search || "").trim();
    if (qValue) next.set("q", qValue);
    else next.delete("q");

    if (componentFilterMode && componentFilterMode !== "any") next.set("match", componentFilterMode);
    else next.delete("match");

    if (componentFilters.length > 0) next.set("comp", componentFilters.join(","));
    else next.delete("comp");

    const current = new URLSearchParams(location.search).toString();
    const upcoming = next.toString();
    if (current !== upcoming) {
      navigate(`${location.pathname}${upcoming ? `?${upcoming}` : ""}`, { replace: true });
    }
  }, [search, componentFilters, componentFilterMode, location.pathname, location.search, navigate]);

  useEffect(() => {
    authFetch(`${BASE_URL}api_pacientes.php?id=${Number(pacienteId)}`, {
      credentials: "include",
      cache: "no-store",
    })
      .then((r) => r.json())
      .then((data) => {
        if (data?.success && data?.paciente) {
          setPaciente(data.paciente);
        }
      })
      .catch(() => {
        setPaciente(null);
      });
  }, [pacienteId]);

  useEffect(() => {
    authFetch(`${BASE_URL}api_medicos.php`, { credentials: "include" })
      .then((r) => r.json())
      .then((data) => {
        const lista = Array.isArray(data?.medicos) ? data.medicos : (Array.isArray(data) ? data : []);
        setMedicos(lista);
      })
      .catch(() => {
        setMedicos([]);
      });
  }, []);

  const loadPackages = async () => {
    setLoading(true);
    try {
      const params = new URLSearchParams();
      params.set("accion", "activos");
      params.set("include_items", "1");
      params.set("limit", "100");
      if (search.trim()) params.set("q", search.trim());

      const res = await authFetch(`${BASE_URL}api_paquetes_perfiles.php?${params.toString()}`, {
        credentials: "include",
        cache: "no-store",
      });
      const data = await res.json();
      if (!data?.success) throw new Error(data?.error || "No se pudo cargar paquetes/perfiles");
      setRows(Array.isArray(data.rows) ? data.rows : []);
      if (data?.schema_ready === false) {
        setSchemaWarning({
          message: data?.warning || "Flujo de perfiles no instalado.",
          missingTables: Array.isArray(data?.missing_tables) ? data.missing_tables : [],
          hint: data?.hint || "",
        });
      } else {
        setSchemaWarning(null);
      }
    } catch (e) {
      setSchemaWarning(null);
      Swal.fire("Error", e?.message || "No se pudo cargar paquetes/perfiles", "error");
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    loadPackagesRef.current = loadPackages;
  });

  useEffect(() => {
    let cancelled = false;
    const applyModeFromPayload = (data) => {
      const mode = normalizeAgendaProgramacionModo(data?.agenda_programacion_modo);
      setAgendaProgramacionModo(mode);
    };

    fetchConfigSingleton().then((result) => {
      if (cancelled) return;
      applyModeFromPayload(result?.data || {});
    });

    const onConfigUpdated = (event) => {
      applyModeFromPayload(event?.detail || {});
    };
    window.addEventListener("clinica-config-updated", onConfigUpdated);
    return () => {
      cancelled = true;
      window.removeEventListener("clinica-config-updated", onConfigUpdated);
    };
  }, []);

  useEffect(() => {
    loadPackages();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    const reloadIfVisible = () => {
      if (document.visibilityState && document.visibilityState !== "visible") return;
      if (typeof loadPackagesRef.current === "function") {
        loadPackagesRef.current();
      }
    };

    window.addEventListener("focus", reloadIfVisible);
    document.addEventListener("visibilitychange", reloadIfVisible);
    return () => {
      window.removeEventListener("focus", reloadIfVisible);
      document.removeEventListener("visibilitychange", reloadIfVisible);
    };
  }, []);

  const toggleSelected = (id) => {
    const nid = Number(id);
    setSelected((prev) => (prev.includes(nid) ? prev.filter((x) => x !== nid) : [...prev, nid]));
    setQuantities((prev) => ({ ...prev, [nid]: Math.max(1, Number(prev[nid] || 1)) }));
  };

  const selectedRows = useMemo(() => {
    return rows.filter((r) => selected.includes(Number(r.id)));
  }, [rows, selected]);

  const selectedAvailabilityTargets = useMemo(() => {
    if (agendaProgramacionModo === "free") return [];
    return selectedRows
      .map((row) => {
        const medicoId = resolvePaqueteMedicoId(row);
        const programacion = programacionPorPaquete[Number(row.id)] || {};
        const fecha = String(programacion?.fecha_programada || "").slice(0, 10);
        const bloques = countPresentialBlocksForPackage(row, cotizacionId);
        if (medicoId <= 0 || !/^\d{4}-\d{2}-\d{2}$/.test(fecha) || bloques <= 0) return null;
        return {
          rowId: Number(row.id),
          medicoId,
          fecha,
          bloquesRequeridos: bloques,
          key: `${medicoId}|${fecha}`,
        };
      })
      .filter(Boolean);
  }, [selectedRows, programacionPorPaquete, cotizacionId, agendaProgramacionModo]);

  const selectedAvailabilityTargetsAllDoctors = useMemo(() => {
    if (agendaProgramacionModo === "free") return [];
    return selectedRows.flatMap((row) => {
      const programacion = programacionPorPaquete[Number(row.id)] || {};
      const fecha = String(programacion?.fecha_programada || "").slice(0, 10);
      if (!/^\d{4}-\d{2}-\d{2}$/.test(fecha)) return [];
      const medicosIds = resolvePaqueteMedicoIds(row, cotizacionId);
      return medicosIds.map((medicoId) => ({
        rowId: Number(row.id),
        medicoId: Number(medicoId),
        fecha,
        key: `${Number(medicoId)}|${fecha}`,
      }));
    });
  }, [selectedRows, programacionPorPaquete, cotizacionId, agendaProgramacionModo]);

  const { availabilityByPair } = useAgendaAvailabilityByTargets({
    targets: selectedAvailabilityTargetsAllDoctors,
    enabled: agendaProgramacionModo !== "free",
  });

  useEffect(() => {
    setProgramacionPorPaquete((prev) => {
      const referencia = getReferenceHorarioFromCart(cart?.items);

      const next = {};
      selectedRows.forEach((row) => {
        const current = prev?.[row.id];
        const fechaBase = String(referencia?.fecha || current?.fecha_programada || getLimaDate()).slice(0, 10);
        const horaBase = String(referencia?.hora || current?.hora_programada || getDefaultTime()).slice(0, 5);
        const components = buildPackageComponents(row, cotizacionId);
        const scheduled = secuenciarComponentesPaquete({
          componentes: components,
          fechaBase,
          horaBase,
        });

        next[row.id] = {
          fecha_programada: String(scheduled.startFecha || fechaBase).slice(0, 10),
          hora_programada: String(scheduled.startHora || horaBase).slice(0, 5),
        };
      });
      return next;
    });
  }, [selectedRows, cart?.items, cotizacionId]);

  useEffect(() => {
    setManualProgramacionByPaquete((prev) => {
      const selectedIds = new Set(selectedRows.map((row) => Number(row.id)));
      const next = {};
      Object.keys(prev || {}).forEach((rawId) => {
        const id = Number(rawId);
        if (selectedIds.has(id)) next[id] = Boolean(prev[rawId]);
      });
      return next;
    });
  }, [selectedRows]);

  useEffect(() => {
    if (agendaProgramacionModo === "free") return;
    if (selectedAvailabilityTargets.length === 0) return;
    const step = resolveAgendaStepMinutes(30);
    setProgramacionPorPaquete((prev) => {
      let changed = false;
      const next = { ...prev };
      selectedAvailabilityTargets.forEach((target) => {
        const avail = availabilityByPair[target.key];
        if (!avail || avail.loading || avail.error) return;
        const iniciosValidos = computeValidStartHours(avail.horasLibres, target.bloquesRequeridos, step);
        if (iniciosValidos.length === 0) return;
        if (manualProgramacionByPaquete[target.rowId]) return;
        const current = String(next[target.rowId]?.hora_programada || "").slice(0, 5);
        if (iniciosValidos.includes(current)) return;
        next[target.rowId] = {
          ...next[target.rowId],
          fecha_programada: target.fecha,
          hora_programada: iniciosValidos[0],
        };
        changed = true;
      });
      return changed ? next : prev;
    });
  }, [selectedAvailabilityTargets, availabilityByPair, agendaProgramacionModo, manualProgramacionByPaquete]);

  const toggleComponentFilter = (typeValue) => {
    const val = String(typeValue || "").trim();
    if (!val) return;
    setComponentFilters((prev) => (
      prev.includes(val)
        ? prev.filter((v) => v !== val)
        : [...prev, val]
    ));
  };

  const filteredRows = useMemo(() => {
    if (componentFilters.length === 0) return rows;
    return rows.filter((r) => {
      const types = getPackageServiceTypes(r);
      if (componentFilterMode === "all") {
        return componentFilters.every((f) => types.includes(f));
      }
      return componentFilters.some((f) => types.includes(f));
    });
  }, [rows, componentFilters, componentFilterMode]);

  const visibleRows = useMemo(() => filteredRows.slice(0, visibleCount), [filteredRows, visibleCount]);

  const total = useMemo(() => {
    return selectedRows.reduce((acc, row) => {
      const qty = Math.max(1, Number(quantities[row.id] || 1));
      return acc + Number(row.precio_global_venta || 0) * qty;
    }, 0);
  }, [selectedRows, quantities]);

  const actualizarHoraProgramadaPaquete = (row, horaValue, options = {}) => {
    const rowId = Number(row?.id || 0);
    if (rowId <= 0) return;
    const modo = normalizeAgendaProgramacionModo(agendaProgramacionModo);
    const shouldCheckOccupied = modo !== "free" && !options.skipOccupiedCheck;
    const horaNorm = normalizeHourHm(horaValue);
    const current = getProgramacionPaquete(rowId);
    const fecha = String(current?.fecha_programada || "").slice(0, 10);
    const medicoIds = resolvePaqueteMedicoIds(row, cotizacionId);

    if (shouldCheckOccupied && horaNorm) {
      for (const medicoId of medicoIds) {
        const availabilityKey = `${Number(medicoId)}|${fecha}`;
        const ocupadas = Array.isArray(availabilityByPair?.[availabilityKey]?.horasOcupadas)
          ? availabilityByPair[availabilityKey].horasOcupadas
          : [];
        if (!ocupadas.includes(horaNorm)) continue;
        const medico = medicos.find((m) => Number(m?.id || 0) === Number(medicoId));
        const medicoNombre = medico
          ? `${medico?.nombres || medico?.nombre || ""} ${medico?.apellidos || medico?.apellido || ""}`.trim()
          : `Médico #${medicoId}`;
        Swal.fire("Horario ocupado", `La hora ${horaNorm} ya está ocupada para ${medicoNombre} en ${fecha}. Elige otra hora para evitar choque.`, "warning");
        return;
      }
    }

    setProgramacionPorPaquete((prev) => ({
      ...prev,
      [rowId]: {
        ...getProgramacionPaquete(rowId),
        hora_programada: String(horaValue || "").slice(0, 5),
      },
    }));
  };

  useEffect(() => {
    setVisibleCount(LIST_INITIAL_VISIBLE);
  }, [rows, search, componentFilters, componentFilterMode]);

  const buildSelectedPackageEntries = () => {
    return selectedRows.map((row) => {
      const qty = Math.max(1, Number(quantities[row.id] || 1));
      const price = Number(row.precio_global_venta || 0);
      const programacion = getProgramacionPaquete(row.id);
      const components = buildPackageComponents(row, cotizacionId).map((it) => ({
        ...it,
        fecha_programada: programacion.fecha_programada,
        hora_programada: programacion.hora_programada,
      }));

      return {
        serviceType: String(row.tipo || "paquete").toLowerCase() === "perfil" ? "perfil" : "paquete",
        serviceId: Number(row.id),
        description: String(row.nombre || "Paquete/Perfil"),
        quantity: qty,
        unitPrice: price,
        source: "paquete",
        packageId: Number(row.id),
        packageCode: String(row.codigo || ""),
        packageType: String(row.tipo || "paquete"),
        componentes: components,
        cotizacionId,
        fechaProgramada: programacion.fecha_programada,
        horaProgramada: programacion.hora_programada,
      };
    });
  };

  const getFechaRefPaquetes = (paquetesSeleccionados) => {
    const fechas = (Array.isArray(paquetesSeleccionados) ? paquetesSeleccionados : [])
      .map((it) => String(it?.fechaProgramada || "").slice(0, 10))
      .filter((f) => /^\d{4}-\d{2}-\d{2}$/.test(f))
      .sort();
    return fechas[0] || getLimaDate();
  };

  const addToCart = async () => {
    if (selectedRows.length === 0) {
      Swal.fire("Atencion", "Selecciona al menos un paquete/perfil.", "info");
      return;
    }

    const sinMedico = selectedRows.filter((r) => r.requiere_medico_paquete && !(r.medico_paquete_id > 0));
    if (sinMedico.length > 0) {
      Swal.fire("Falta el médico", `Selecciona el médico del paquete: ${sinMedico.map((r) => r.nombre).join(", ")}.`, "warning");
      return;
    }

    const existsInCart = (row) => {
      return Array.isArray(cart?.items) && cart.items.some((it) => (
        Number(it?.serviceId || 0) === Number(row.id)
        && ["paquete", "perfil"].includes(String(it?.serviceType || "").toLowerCase())
      ));
    };

    const detailItemsBase = buildSelectedPackageEntries().filter((row) => !existsInCart({ id: row.serviceId }));
    const detailItems = normalizarPaquetesSecuenciales(
      detailItemsBase,
      cart?.items,
      getLimaDate(),
      getDefaultTime()
    );

    if (detailItems.length === 0) {
      Swal.fire("Atencion", "Los paquetes seleccionados ya estan en el carrito.", "info");
      return;
    }

    const detallesPaquete = detailItems.map((it) => ({
      servicio_tipo: it.serviceType,
      servicio_id: it.serviceId,
      descripcion: it.description,
      cantidad: Number(it.quantity || 1),
      precio_unitario: Number(it.unitPrice || 0),
      subtotal: Number((Number(it.quantity || 1) * Number(it.unitPrice || 0)).toFixed(2)),
      paquete_id: it.packageId,
      paquete_codigo: it.packageCode,
      paquete_tipo: it.packageType,
      componentes: Array.isArray(it.componentes) ? it.componentes : [],
      fecha_programada: String(it.fechaProgramada || ""),
      hora_programada: String(it.horaProgramada || ""),
      cotizacion_id: Number(it.cotizacionId || 0) || null,
    }));

    const cruceEnCarrito = detectarCruceConCarrito({
      cartItems: cart?.items,
      nuevosDetalles: detallesPaquete,
    });
    if (cruceEnCarrito) {
      const { nuevo } = cruceEnCarrito;
      await Swal.fire(
        "Cruce en carrito",
        `Ya existe un servicio en el carrito para el mismo médico y horario (${nuevo.fecha} ${nuevo.hora}). Ajusta la hora antes de agregar.`,
        "warning"
      );
      return;
    }

    if (normalizeAgendaProgramacionModo(agendaProgramacionModo) !== "free") {
      const agendaEntries = aplicarExclusionConsultaDelCarrito(
        buildAgendaGuardEntriesFromDetalles(detallesPaquete),
        cart?.items
      );
      const agendaCheck = await validarAgendaAntesDeCotizar({
        authFetch,
        baseUrl: BASE_URL,
        Swal,
        entries: agendaEntries,
        onApplySuggestion: (entry, nuevaHora, nuevaFecha) => {
          const horaNueva = String(nuevaHora || "").slice(0, 5);
          const fechaNueva = String(nuevaFecha || entry?.fecha || "").slice(0, 10);
          detallesPaquete.forEach((detalle) => {
            const fechaDet = String(detalle?.fecha_programada || "").slice(0, 10);
            const horaDet = String(detalle?.hora_programada || "").slice(0, 5);
            if (fechaDet === entry.fecha && horaDet === entry.hora) {
              detalle.fecha_programada = fechaNueva || fechaDet;
              detalle.hora_programada = horaNueva;
            }

            const componentes = Array.isArray(detalle?.componentes) ? detalle.componentes : [];
            componentes.forEach((comp) => {
              const medicoIdComp = Number(comp?.medico_id || 0);
              const fechaComp = String(comp?.fecha_programada || detalle?.fecha_programada || "").slice(0, 10);
              const horaComp = String(comp?.hora_programada || detalle?.hora_programada || "").slice(0, 5);
              if (medicoIdComp === Number(entry.medicoId) && fechaComp === entry.fecha && horaComp === entry.hora) {
                comp.fecha_programada = fechaNueva || fechaComp;
                comp.hora_programada = horaNueva;
              }
            });
          });
        },
      });
      if (!agendaCheck?.ok) {
        return;
      }
    }

    const detailItemsAjustadosBase = detailItems.map((it, idx) => ({
      ...it,
      fechaProgramada: String(detallesPaquete[idx]?.fecha_programada || it?.fechaProgramada || ""),
      horaProgramada: String(detallesPaquete[idx]?.hora_programada || it?.horaProgramada || ""),
      componentes: Array.isArray(detallesPaquete[idx]?.componentes) ? detallesPaquete[idx].componentes : (Array.isArray(it?.componentes) ? it.componentes : []),
    }));
    const detailItemsAjustados = normalizarPaquetesSecuenciales(
      detailItemsAjustadosBase,
      cart?.items,
      getLimaDate(),
      getDefaultTime()
    );

    const carritoActualizado = await addItems({
      patientId: Number(pacienteId),
      patientName: paciente
        ? nombreCompletoPaciente(paciente)
        : `Paciente #${pacienteId}`,
      items: detailItemsAjustados,
    });
    if (!carritoActualizado) return;

    avisoCorto(Swal, `Se agregaron ${detailItemsAjustados.length} paquete(s)/perfil(es) al carrito`);
  };

  const registrarCotizacion = ({ irACobro = false } = {}) => {
    if (selectedRows.length === 0) {
      Swal.fire("Atencion", "Selecciona al menos un paquete/perfil.", "info");
      return undefined;
    }
    const fingerprint = JSON.stringify({
      paciente: Number(pacienteId),
      cotizacion: Number(cotizacionId || 0),
      paquetes: buildSelectedPackageEntries(),
    });
    return runGuardedSubmit(
      (clientRequestId, releaseRequestId) => ejecutarRegistroCotizacion({ irACobro, clientRequestId, releaseRequestId }),
      fingerprint
    );
  };

  const ejecutarRegistroCotizacion = async ({ irACobro = false, clientRequestId = "", releaseRequestId = () => {} } = {}) => {
    if (selectedRows.length === 0) {
      Swal.fire("Atencion", "Selecciona al menos un paquete/perfil.", "info");
      return;
    }

    try {
      const paquetesSeleccionadosBase = buildSelectedPackageEntries();
      const paquetesSeleccionados = normalizarPaquetesSecuenciales(
        paquetesSeleccionadosBase,
        cart?.items,
        getLimaDate(),
        getDefaultTime()
      );
      const fechaRef = getFechaRefPaquetes(paquetesSeleccionados);
      const detallesPaquete = paquetesSeleccionados.map((it) => ({
        servicio_tipo: it.serviceType,
        servicio_id: it.serviceId,
        descripcion: it.description,
        cantidad: Number(it.quantity || 1),
        precio_unitario: Number(it.unitPrice || 0),
        subtotal: Number((Number(it.quantity || 1) * Number(it.unitPrice || 0)).toFixed(2)),
        paquete_id: it.packageId,
        paquete_codigo: it.packageCode,
        paquete_tipo: it.packageType,
        componentes: Array.isArray(it.componentes) ? it.componentes : [],
        fecha_programada: String(it.fechaProgramada || ""),
        hora_programada: String(it.horaProgramada || ""),
        cotizacion_id: Number(it.cotizacionId || 0) || null,
      }));

      if (normalizeAgendaProgramacionModo(agendaProgramacionModo) !== "free") {
        const agendaEntries = aplicarExclusionConsultaDelCarrito(
          buildAgendaGuardEntriesFromDetalles(detallesPaquete),
          cart?.items
        );
        const agendaCheck = await validarAgendaAntesDeCotizar({
          authFetch,
          baseUrl: BASE_URL,
          Swal,
          entries: agendaEntries,
          onApplySuggestion: (entry, nuevaHora, nuevaFecha) => {
            const horaNueva = String(nuevaHora || "").slice(0, 5);
            const fechaNueva = String(nuevaFecha || entry?.fecha || "").slice(0, 10);
            detallesPaquete.forEach((detalle) => {
              const fechaDet = String(detalle?.fecha_programada || "").slice(0, 10);
              const horaDet = String(detalle?.hora_programada || "").slice(0, 5);
              if (fechaDet === entry.fecha && horaDet === entry.hora) {
                detalle.fecha_programada = fechaNueva || fechaDet;
                detalle.hora_programada = horaNueva;
              }

              const componentes = Array.isArray(detalle?.componentes) ? detalle.componentes : [];
              componentes.forEach((comp) => {
                const medicoIdComp = Number(comp?.medico_id || 0);
                const fechaComp = String(comp?.fecha_programada || detalle?.fecha_programada || "").slice(0, 10);
                const horaComp = String(comp?.hora_programada || detalle?.hora_programada || "").slice(0, 5);
                if (medicoIdComp === Number(entry.medicoId) && fechaComp === entry.fecha && horaComp === entry.hora) {
                  comp.fecha_programada = fechaNueva || fechaComp;
                  comp.hora_programada = horaNueva;
                }
              });
            });
          },
        });
        if (!agendaCheck?.ok) {
          return;
        }
      }

      const paquetesRehidratados = paquetesSeleccionados.map((it, idx) => ({
        ...it,
        fechaProgramada: String(detallesPaquete[idx]?.fecha_programada || it?.fechaProgramada || ""),
        horaProgramada: String(detallesPaquete[idx]?.hora_programada || it?.horaProgramada || ""),
        componentes: Array.isArray(detallesPaquete[idx]?.componentes) ? detallesPaquete[idx].componentes : (Array.isArray(it?.componentes) ? it.componentes : []),
      }));
      const paquetesSeleccionadosNormalizados = normalizarPaquetesSecuenciales(
        paquetesRehidratados,
        cart?.items,
        getLimaDate(),
        getDefaultTime()
      );
      const detallesPaqueteNormalizados = paquetesSeleccionadosNormalizados.map((it) => ({
        servicio_tipo: it.serviceType,
        servicio_id: it.serviceId,
        descripcion: it.description,
        cantidad: Number(it.quantity || 1),
        precio_unitario: Number(it.unitPrice || 0),
        subtotal: Number((Number(it.quantity || 1) * Number(it.unitPrice || 0)).toFixed(2)),
        paquete_id: it.packageId,
        paquete_codigo: it.packageCode,
        paquete_tipo: it.packageType,
        componentes: Array.isArray(it.componentes) ? it.componentes : [],
        fecha_programada: String(it.fechaProgramada || ""),
        hora_programada: String(it.horaProgramada || ""),
        cotizacion_id: Number(it.cotizacionId || 0) || null,
      }));

      let detallesFinales = detallesPaqueteNormalizados;
      if (isEditingCotizacion && cotizacionId > 0) {
        const resGet = await authFetch(`${BASE_URL}api_cotizaciones.php?cotizacion_id=${Number(cotizacionId)}`, {
          credentials: "include",
        });
        const dataGet = await resGet.json();
        if (!dataGet?.success || !dataGet?.cotizacion) {
          throw new Error(dataGet?.error || "No se pudo cargar la cotizacion para actualizar");
        }
        const base = Array.isArray(dataGet.cotizacion.detalles) ? dataGet.cotizacion.detalles : [];

        const consultasBaseActivas = base.filter((d) => (
          normalizeServiceType(d?.servicio_tipo || "") === "consulta"
          && String(d?.estado_item || "activo").toLowerCase() !== "eliminado"
        ));
        const consultaBasePorMedico = new Map();
        consultasBaseActivas.forEach((d) => {
          const medicoId = Number(d?.medico_id || 0);
          if (medicoId <= 0 || consultaBasePorMedico.has(medicoId)) return;
          consultaBasePorMedico.set(medicoId, d);
        });

        const detallesPaqueteConReferencia = detallesPaqueteNormalizados.map((detalle) => {
          const componentes = Array.isArray(detalle?.componentes) ? detalle.componentes : [];
          const componentesAjustados = componentes.map((comp) => {
            if (normalizeServiceType(comp?.servicio_tipo || comp?.source_type || "") !== "consulta") {
              return comp;
            }
            const medicoConsulta = Number(comp?.medico_id || 0);
            if (medicoConsulta <= 0) return comp;
            const refConsulta = consultaBasePorMedico.get(medicoConsulta);
            if (!refConsulta) return comp;

            const fechaRef = String(refConsulta?.fecha_programada || "").slice(0, 10);
            const horaRef = String(refConsulta?.hora_programada || "").slice(0, 5);
            const consultaIdRef = Number(refConsulta?.consulta_id || 0);

            return {
              ...comp,
              consulta_id: consultaIdRef > 0 ? consultaIdRef : (Number(comp?.consulta_id || 0) > 0 ? Number(comp.consulta_id) : undefined),
              fecha_programada: fechaRef || String(comp?.fecha_programada || ""),
              hora_programada: horaRef || String(comp?.hora_programada || ""),
            };
          });
          return {
            ...detalle,
            componentes: componentesAjustados,
          };
        });

        const componentKeys = new Set();
        for (const p of detallesPaqueteConReferencia) {
          const comps = Array.isArray(p?.componentes) ? p.componentes : [];
          for (const c of comps) {
            componentKeys.add(buildDetalleKey(c));
          }
        }

        const consultaIdsEntrantes = new Set();
        const consultaMedicosEntrantes = new Set();
        for (const p of detallesPaqueteConReferencia) {
          const comps = Array.isArray(p?.componentes) ? p.componentes : [];
          for (const c of comps) {
            if (normalizeServiceType(c?.servicio_tipo || c?.source_type || "") !== "consulta") continue;
            const consultaId = Number(c?.consulta_id || 0);
            const medicoId = Number(c?.medico_id || 0);
            if (consultaId > 0) consultaIdsEntrantes.add(consultaId);
            if (medicoId > 0) consultaMedicosEntrantes.add(medicoId);
          }
        }

        const baseSinComponentesRepetidos = base.filter((d) => {
          if (componentKeys.has(buildDetalleKey(d))) return false;

          if (normalizeServiceType(d?.servicio_tipo || "") !== "consulta") return true;

          const consultaIdBase = Number(d?.consulta_id || 0);
          if (consultaIdBase > 0 && consultaIdsEntrantes.has(consultaIdBase)) return false;

          const medicoIdBase = Number(d?.medico_id || 0);
          if (medicoIdBase > 0 && consultaMedicosEntrantes.has(medicoIdBase)) return false;

          return true;
        });
        detallesFinales = [...baseSinComponentesRepetidos, ...detallesPaqueteConReferencia];
      }

      const totalFinal = detallesFinales.reduce((acc, d) => acc + Number(d?.subtotal || 0), 0);
      if (!isEditingCotizacion && detallesFinales.length > 1) {
        const resumenPreview = detallesFinales
          .map((detalle, idx) => {
            const titulo = String(detalle?.descripcion || `Paquete/Perfil ${idx + 1}`);
            const fecha = String(detalle?.fecha_programada || "").slice(0, 10) || "-";
            const hora = String(detalle?.hora_programada || "").slice(0, 5) || "-";
            const totalItem = Number(detalle?.subtotal || 0).toFixed(2);
            return `<div style="padding:6px 0;border-bottom:1px solid #f1f5f9"><b>Atención ${idx + 1}</b>: ${titulo}<br/><span style="color:#475569">Fecha/Hora sugerida: ${fecha} ${hora} · Total: S/ ${totalItem}</span></div>`;
          })
          .join("");
        const confirmSplit = await Swal.fire({
          title: "Previsualización de split",
          html: `<div style="text-align:left;font-size:13px;max-height:280px;overflow:auto">${resumenPreview}</div>`,
          icon: "info",
          showCancelButton: true,
          confirmButtonText: "Registrar separado",
          cancelButtonText: "Cancelar",
        });
        if (!confirmSplit.isConfirmed) {
          return;
        }

        const payloadSplit = {
          accion: "registrar_split",
          client_request_id: clientRequestId,
          paciente_id: Number(pacienteId),
          paciente_nombre: esCotizacionInformativa ? nombrePacienteTemporal : undefined,
          paciente_dni: esCotizacionInformativa ? dniPacienteTemporal : undefined,
          modo_cotizacion: esCotizacionInformativa ? "informativa" : undefined,
          solo_ticket: esCotizacionInformativa ? 1 : undefined,
          observaciones: esCotizacionInformativa
            ? "Cotización informativa separada por paquete/perfil"
            : "Cotizacion separada por paquete/perfil",
          grupos: detallesFinales.map((detalle) => ({
            detalles: [detalle],
            total: Number(Number(detalle?.subtotal || 0).toFixed(2)),
            fecha_ref: String(detalle?.fecha_programada || fechaRef || ""),
          })),
        };
        const resSplit = await authFetch(`${BASE_URL}api_cotizaciones.php`, {
          method: "POST",
          credentials: "include",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify(payloadSplit),
        });
        const dataSplit = await resSplit.json();
        const cotizacionesSeparadas = Array.isArray(dataSplit?.cotizacion_ids)
          ? dataSplit.cotizacion_ids.map((id) => Number(id)).filter((id) => Number.isFinite(id) && id > 0)
          : [];
        if (!dataSplit?.success || cotizacionesSeparadas.length === 0) {
          throw new Error(dataSplit?.error || "No se pudo registrar el split de cotizaciones");
        }
        releaseRequestId();

        Swal.fire(
          "Listo",
          `Se registraron ${cotizacionesSeparadas.length} cotizaciones separadas por paquete/perfil.`,
          "success"
        ).then(() => {
          if (irACobro && cotizacionesSeparadas.length > 0) {
            const principal = cotizacionesSeparadas[0];
            navigate(`/cobrar-cotizacion/${principal}?ids=${encodeURIComponent(cotizacionesSeparadas.join(","))}`);
            return;
          }
          navigate("/cotizaciones");
        });
        return;
      }

      const payload = isEditingCotizacion && cotizacionId > 0
        ? {
            accion: isAdendaMode ? "adenda" : "editar",
            cotizacion_id: Number(cotizacionId),
            detalles: detallesFinales,
            total: Number(totalFinal.toFixed(2)),
            fecha_ref: fechaRef,
            motivo: isAdendaMode
              ? "Adenda desde cotizador de Paquetes/Perfiles"
              : "Edicion desde cotizador de Paquetes/Perfiles",
          }
        : {
            client_request_id: clientRequestId,
            paciente_id: Number(pacienteId),
            paciente_nombre: esCotizacionInformativa ? nombrePacienteTemporal : undefined,
            paciente_dni: esCotizacionInformativa ? dniPacienteTemporal : undefined,
            modo_cotizacion: esCotizacionInformativa ? "informativa" : undefined,
            solo_ticket: esCotizacionInformativa ? 1 : undefined,
            detalles: detallesFinales,
            total: Number(totalFinal.toFixed(2)),
            fecha_ref: fechaRef,
            observaciones: esCotizacionInformativa
              ? "Cotización informativa registrada desde cotizador de Paquetes/Perfiles"
              : "Cotizacion registrada desde cotizador de Paquetes/Perfiles",
          };

      const res = await authFetch(`${BASE_URL}api_cotizaciones.php`, {
        method: "POST",
        credentials: "include",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      const data = await res.json();
      if (!data?.success) {
        throw new Error(data?.error || "No se pudo registrar la cotizacion");
      }
      releaseRequestId();

      const cotizacionDestino = Number(data?.cotizacion_id || cotizacionId || 0);
      Swal.fire(
        "Listo",
        isEditingCotizacion
          ? (isAdendaMode ? "Adenda registrada." : "Cotizacion actualizada.")
          : "Cotizacion registrada.",
        "success"
      ).then(() => {
        if (irACobro && cotizacionDestino > 0) {
          navigate(`/cobrar-cotizacion/${cotizacionDestino}`);
          return;
        }

        if (isEditingCotizacion && cotizacionDestino > 0) {
          navigate(`/seleccionar-servicio?paciente_id=${Number(pacienteId)}&cotizacion_id=${cotizacionDestino}&modo=${modoCotizacion}&back_to=/cotizaciones`, {
            state: { pacienteId: Number(pacienteId), cotizacionId: cotizacionDestino, backTo: "/cotizaciones", modo: modoCotizacion },
          });
          return;
        }

        navigate("/cotizaciones");
      });
    } catch (e) {
      Swal.fire("Error", e?.message || "No se pudo registrar la cotizacion", "error");
    }
  };

  return (
    <div className={`max-w-7xl mx-auto p-6 bg-white rounded-xl shadow-lg mt-8 transition-all ${cartCount > 0 ? "xl:mr-[22rem]" : ""}`}>
      <div className="flex items-center justify-between mb-6">
        <div className="flex items-center gap-3">
          <span className="text-3xl">📦</span>
          <h2 className="text-2xl font-bold text-blue-800">Cotizador de Paquetes y Perfiles</h2>
          {isEditingCotizacion && (
            <span className="text-xs bg-yellow-100 text-yellow-800 px-2 py-1 rounded border border-yellow-300">
              {isAdendaMode ? `Adenda sobre cotización #${cotizacionId}` : `Editando cotizacion #${cotizacionId}`}
            </span>
          )}
        </div>
        <BotonVolverServicio
          pacienteId={pacienteId}
          cotizacionId={isEditingCotizacion ? cotizacionId : undefined}
          modo={modoCotizacion}
        />
      </div>

      <div className="mb-4 text-gray-700">
        <b>Paciente:</b> {paciente ? nombreCompletoPaciente(paciente) : `ID ${pacienteId}`}
      </div>

      <div className="grid grid-cols-1 md:grid-cols-4 gap-3 mb-4">
        <input
          type="text"
          className="border rounded px-3 py-2 md:col-span-2"
          placeholder="Buscar paquete/perfil por nombre o codigo"
          value={search}
          onChange={(e) => setSearch(e.target.value)}
        />
        <select
          className="border rounded px-3 py-2"
          value={componentFilterMode}
          onChange={(e) => setComponentFilterMode(String(e.target.value || "any"))}
        >
          <option value="any">Coincide con cualquiera</option>
          <option value="all">Debe incluir todos</option>
        </select>
        <button
          type="button"
          className="bg-blue-600 text-white rounded px-3 py-2 hover:bg-blue-700"
          onClick={loadPackages}
        >
          {loading ? "Buscando..." : "Buscar"}
        </button>
      </div>

      <div className="mb-4 flex flex-wrap items-center gap-2">
        <span className="text-xs text-gray-600">Filtro rapido por componente:</span>
        {COMPONENT_FILTER_OPTIONS.map((opt) => {
          const isActive = componentFilters.includes(opt.value);
          return (
            <button
              key={opt.value}
              type="button"
              onClick={() => toggleComponentFilter(opt.value)}
              className={`text-xs px-2.5 py-1 rounded border transition-colors ${isActive ? "bg-indigo-600 text-white border-indigo-600" : "bg-white text-gray-700 border-gray-300 hover:bg-gray-50"}`}
            >
              {opt.label.replace("Incluye ", "")}
            </button>
          );
        })}
        {componentFilters.length > 0 && (
          <button
            type="button"
            onClick={() => setComponentFilters([])}
            className="text-xs px-2.5 py-1 rounded border border-gray-300 bg-gray-100 text-gray-700 hover:bg-gray-200"
          >
            Limpiar filtros
          </button>
        )}
      </div>

      {schemaWarning && (
        <div className="mb-4 rounded border border-amber-300 bg-amber-50 px-3 py-2 text-amber-900 text-sm">
          <div className="font-semibold">Esquema de paquetes/perfiles pendiente</div>
          <div>{schemaWarning.message}</div>
          {schemaWarning.missingTables.length > 0 && (
            <div>Tablas faltantes: {schemaWarning.missingTables.join(", ")}</div>
          )}
          {schemaWarning.hint && <div>Sugerencia: {schemaWarning.hint}</div>}
        </div>
      )}

      <div className="flex flex-col gap-8 md:flex-row">
        <div className="w-full flex-1">
          <div className="bg-white rounded-lg shadow border border-gray-200 max-h-[68vh] overflow-y-auto">
            {loading ? (
              <div className="p-6 text-center text-gray-500">Cargando...</div>
            ) : filteredRows.length === 0 ? (
              <div className="p-6 text-center text-gray-500">No hay paquetes/perfiles activos.</div>
            ) : (
              <>
              <div className="px-4 py-2 text-xs text-gray-500 border-b bg-gray-50">
                Mostrando {Math.min(visibleRows.length, filteredRows.length)} de {filteredRows.length} resultado(s)
              </div>
              <ul className="divide-y divide-gray-100">
                {visibleRows.map((row) => {
                  const isChecked = selected.includes(Number(row.id));
                  const qty = Math.max(1, Number(quantities[row.id] || 1));
                  const componentCount = Array.isArray(row.items) ? row.items.length : Number(row.items_total || 0);
                  const badges = getPackageServiceBadges(row);
                  const visibleBadges = badges.slice(0, 3);
                  const hiddenBadges = Math.max(0, badges.length - visibleBadges.length);
                  return (
                    <li key={row.id} className="flex items-center gap-3 px-4 py-3 hover:bg-blue-50">
                      <input
                        type="checkbox"
                        checked={isChecked}
                        onChange={() => toggleSelected(row.id)}
                        className="w-5 h-5 accent-blue-600"
                      />
                      <div className="flex-1 min-w-0">
                        <div className="font-semibold text-gray-800 truncate">{row.nombre}</div>
                        <div className="text-xs text-gray-500 flex gap-2 flex-wrap">
                          <span>{row.codigo}</span>
                          <span>| {row.tipo}</span>
                          <span>| {componentCount} item(s)</span>
                        </div>
                        <div className="mt-1 flex flex-wrap gap-1">
                          {visibleBadges.map((badge) => (
                            <span key={`${row.id}-${badge}`} className="text-[10px] px-2 py-0.5 rounded bg-indigo-100 text-indigo-800 border border-indigo-200">
                              {badge}
                            </span>
                          ))}
                          {hiddenBadges > 0 && (
                            <span className="text-[10px] px-2 py-0.5 rounded bg-gray-100 text-gray-700 border border-gray-200">
                              +{hiddenBadges} mas
                            </span>
                          )}
                        </div>
                      </div>
                      {isChecked && row.requiere_medico_paquete && (
                        <label className="flex flex-col text-[11px] text-gray-600">
                          <span className="font-semibold">Médico del paquete</span>
                          <select
                            value={row.medico_paquete_id > 0 ? String(row.medico_paquete_id) : ""}
                            onChange={(e) => setMedicoPorPaquete((prev) => ({ ...prev, [Number(row.id)]: Number(e.target.value) || 0 }))}
                            className={`border rounded-lg px-2 py-1 bg-white max-w-[220px] text-sm ${row.medico_paquete_id > 0 ? "border-gray-300" : "border-amber-400 ring-1 ring-amber-300"}`}
                          >
                            <option value="">Seleccionar médico…</option>
                            {medicos.map((m) => (
                              <option key={m.id} value={String(m.id)}>
                                {`${m.nombres || m.nombre || ""} ${m.apellidos || m.apellido || ""}`.replace(/\s+/g, " ").trim()}
                              </option>
                            ))}
                          </select>
                        </label>
                      )}
                      <div className="font-bold text-green-700">S/ {Number(row.precio_global_venta || 0).toFixed(2)}</div>
                      {isChecked && (
                        <input
                          type="number"
                          min={1}
                          value={qty}
                          onChange={(e) => setQuantities((prev) => ({
                            ...prev,
                            [row.id]: Math.max(1, Number(e.target.value || 1)),
                          }))}
                          className="border rounded-lg px-2 w-16 bg-white"
                        />
                      )}
                    </li>
                  );
                })}
              </ul>
              {visibleCount < filteredRows.length && (
                <div className="p-3 border-t bg-white flex justify-center">
                  <button
                    type="button"
                    onClick={() => setVisibleCount((prev) => prev + LIST_LOAD_STEP)}
                    className="px-4 py-2 rounded bg-gray-100 text-gray-700 hover:bg-gray-200"
                  >
                    Cargar mas
                  </button>
                </div>
              )}
              </>
            )}
          </div>
        </div>

        {selectedRows.length > 0 && (
          <div className="w-full md:sticky md:top-8 h-fit md:max-w-xl">
            <h4 className="font-semibold text-gray-700 mb-2">Lista seleccionada</h4>
            <ul className="divide-y divide-gray-200 bg-gray-50 rounded-lg shadow p-4 max-h-[68vh] overflow-y-auto">
              {selectedRows.map((row) => {
                const qty = Math.max(1, Number(quantities[row.id] || 1));
                const subtotal = Number(row.precio_global_venta || 0) * qty;
                const programacion = getProgramacionPaquete(row.id);
                const medicoId = resolvePaqueteMedicoId(row);
                const medicoIdsPaquete = resolvePaqueteMedicoIds(row, cotizacionId);
                const bloquesRequeridos = countPresentialBlocksForPackage(row, cotizacionId);
                const availabilityKey = `${medicoId}|${String(programacion.fecha_programada || "").slice(0, 10)}`;
                const availability = availabilityByPair[availabilityKey] || null;
                const disponibilidadPorMedico = medicoIdsPaquete.map((mid) => {
                  const key = `${Number(mid)}|${String(programacion.fecha_programada || "").slice(0, 10)}`;
                  return {
                    medicoId: Number(mid),
                    availability: availabilityByPair[key] || null,
                  };
                });
                const iniciosValidos = computeValidStartHours(
                  availability?.horasLibres || [],
                  bloquesRequeridos,
                  30
                );
                const modo = normalizeAgendaProgramacionModo(agendaProgramacionModo);
                const isModeFree = modo === "free";
                const isModeMixed = modo === "mixed";
                const isModeStrict = modo === "strict";
                const manualEnabled = Boolean(manualProgramacionByPaquete[row.id]) && isModeMixed;
                const horasOcupadas = Array.isArray(availability?.horasOcupadas) ? availability.horasOcupadas : [];
                return (
                  <li key={`sel-${row.id}`} className="py-2 flex flex-col gap-2">
                    <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                      <div>
                        <div className="font-medium text-gray-900">{row.nombre}</div>
                        <div className="text-xs text-gray-500">{row.codigo} | {row.tipo} | x{qty}</div>
                        <div className="mt-1 flex flex-wrap gap-1">
                          {getPackageServiceBadges(row).map((badge) => (
                            <span key={`sel-${row.id}-${badge}`} className="text-[10px] px-2 py-0.5 rounded bg-indigo-100 text-indigo-800 border border-indigo-200">
                              {badge}
                            </span>
                          ))}
                        </div>
                      </div>
                      <div className="font-bold text-green-700 text-right">S/ {subtotal.toFixed(2)}</div>
                    </div>
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-2 text-sm">
                      <label className="flex flex-col gap-1">
                        <span className="text-xs font-semibold text-gray-600">Fecha programada</span>
                        <input
                          type="date"
                          value={programacion.fecha_programada}
                          onChange={(e) => setProgramacionPorPaquete((prev) => ({
                            ...prev,
                            [row.id]: {
                              ...getProgramacionPaquete(row.id),
                              fecha_programada: e.target.value,
                            },
                          }))}
                          className="border rounded-lg px-2 py-1 bg-white"
                        />
                      </label>
                      <label className="flex flex-col gap-1">
                        <span className="text-xs font-semibold text-gray-600">Hora programada</span>
                        {isModeFree ? (
                          <input
                            type="time"
                            value={programacion.hora_programada}
                            onChange={(e) => actualizarHoraProgramadaPaquete(row, e.target.value, { skipOccupiedCheck: true })}
                            className="border rounded-lg px-2 py-1 bg-white"
                          />
                        ) : (iniciosValidos.length > 0 && !manualEnabled) ? (
                          <select
                            value={iniciosValidos.includes(programacion.hora_programada) ? programacion.hora_programada : iniciosValidos[0]}
                            onChange={(e) => setProgramacionPorPaquete((prev) => ({
                              ...prev,
                              [row.id]: {
                                ...getProgramacionPaquete(row.id),
                                hora_programada: String(e.target.value || "").slice(0, 5),
                              },
                            }))}
                            className="border rounded-lg px-2 py-1 bg-white"
                          >
                            {iniciosValidos.map((hora) => (
                              <option key={`${row.id}-${hora}`} value={hora}>{hora}</option>
                            ))}
                          </select>
                        ) : (
                          <input
                            type="time"
                            value={programacion.hora_programada}
                            onChange={(e) => actualizarHoraProgramadaPaquete(row, e.target.value)}
                            className="border rounded-lg px-2 py-1 bg-white"
                            disabled={isModeStrict && iniciosValidos.length === 0}
                          />
                        )}
                      </label>
                    </div>
                    {isModeMixed && medicoId > 0 && (
                      <div className="flex justify-end">
                        <button
                          type="button"
                          onClick={() => setManualProgramacionByPaquete((prev) => ({
                            ...prev,
                            [row.id]: !prev[row.id],
                          }))}
                          className={`text-xs px-3 py-1.5 rounded border ${manualEnabled ? "border-amber-300 bg-amber-50 text-amber-700" : "border-slate-200 bg-white text-slate-700 hover:bg-slate-50"}`}
                        >
                          {manualEnabled ? "Usando hora manual/fuera de horario" : "Permitir hora manual/fuera de horario"}
                        </button>
                      </div>
                    )}
                    <div className="text-[11px] text-slate-600 space-y-1">
                      <div>
                        <span className="font-semibold">Bloques requeridos:</span> {bloquesRequeridos}
                        <span className="text-slate-500"> ({resolveAgendaStepMinutes(30)} min c/u)</span>
                      </div>
                      <div>
                        <span className="font-semibold">Modo agenda:</span>{" "}
                        {isModeStrict ? "Estricto" : isModeFree ? "Libre" : "Mixto"}
                      </div>
                      {medicoId <= 0 && (
                        <div className="text-amber-700">Este paquete tiene múltiples médicos o no define médico único; se muestra disponibilidad por médico.</div>
                      )}
                      {isModeFree && (
                        <div className="text-slate-500">Modo libre activo: se permite seleccionar hora manual sin depender del horario regular del médico.</div>
                      )}
                      {!isModeFree && medicoId > 0 && availability?.loading && (
                        <div className="text-slate-500">Consultando horas libres del médico...</div>
                      )}
                      {!isModeFree && medicoId > 0 && !availability?.loading && availability?.error && (
                        <div className="text-rose-700">No se pudo cargar disponibilidad: {availability.error}</div>
                      )}
                      {!isModeFree && medicoId > 0 && !availability?.loading && !availability?.error && (
                        <>
                          <div>
                            <span className="font-semibold">Horas libres:</span>{" "}
                            {Array.isArray(availability?.horasLibres) && availability.horasLibres.length > 0
                              ? availability.horasLibres.join(", ")
                              : "sin horas libres"}
                          </div>
                          <div>
                            <span className="font-semibold">Horas ocupadas:</span>{" "}
                            {horasOcupadas.length > 0 ? horasOcupadas.join(", ") : "sin horas ocupadas"}
                          </div>
                          <div>
                            <span className="font-semibold">Inicios válidos para este paquete:</span>{" "}
                            {iniciosValidos.length > 0 ? iniciosValidos.join(", ") : "sin bloque regular consecutivo"}
                          </div>
                          {isModeStrict && iniciosValidos.length === 0 && (
                            <div className="text-amber-700">Modo estricto: cambia fecha para encontrar bloque regular consecutivo.</div>
                          )}
                          {isModeMixed && manualEnabled && (
                            <div className="text-amber-700">Hora manual habilitada: si queda fuera de horario regular se marcará como adicional autorizado en la validación.</div>
                          )}
                        </>
                      )}
                      {!isModeFree && medicoId <= 0 && medicoIdsPaquete.length > 0 && (
                        <div className="space-y-1">
                          <div className="font-semibold">Disponibilidad por médico del paquete:</div>
                          {disponibilidadPorMedico.map(({ medicoId: mid, availability: medAvail }) => {
                            const medico = medicos.find((m) => Number(m?.id || 0) === Number(mid));
                            const medicoNombre = medico
                              ? `${medico?.nombres || medico?.nombre || ""} ${medico?.apellidos || medico?.apellido || ""}`.trim()
                              : `Médico #${mid}`;
                            if (medAvail?.loading) {
                              return <div key={`disp-${row.id}-${mid}`} className="text-slate-500">• {medicoNombre}: consultando...</div>;
                            }
                            if (medAvail?.error) {
                              return <div key={`disp-${row.id}-${mid}`} className="text-rose-700">• {medicoNombre}: error de disponibilidad ({medAvail.error})</div>;
                            }
                            const libres = Array.isArray(medAvail?.horasLibres) ? medAvail.horasLibres : [];
                            const ocupadas = Array.isArray(medAvail?.horasOcupadas) ? medAvail.horasOcupadas : [];
                            return (
                              <div key={`disp-${row.id}-${mid}`}>
                                <span className="font-semibold">• {medicoNombre}:</span>{" "}
                                libres {libres.length > 0 ? libres.join(", ") : "sin horas libres"}; ocupadas {ocupadas.length > 0 ? ocupadas.join(", ") : "sin horas ocupadas"}.
                              </div>
                            );
                          })}
                        </div>
                      )}
                    </div>
                  </li>
                );
              })}
            </ul>
            <div className="mt-4 text-lg font-bold text-right">
              Total: <span className="text-green-600">S/ {total.toFixed(2)}</span>
            </div>
            <div className="flex gap-3 mt-4 justify-end">
              <button
                onClick={() => {
                  setSelected([]);
                  setQuantities({});
                  setProgramacionPorPaquete({});
                }}
                className="bg-gray-100 text-gray-700 px-4 py-2 rounded hover:bg-gray-200"
              >
                Limpiar seleccion
              </button>
              <button
                onClick={addToCart}
                className="bg-violet-600 text-white px-4 py-2 rounded hover:bg-violet-700"
              >
                Agregar al carrito
              </button>
              <button
                onClick={() => registrarCotizacion()}
                disabled={saving}
                className="bg-blue-600 text-white px-4 py-2 rounded hover:bg-blue-700 disabled:opacity-60 disabled:cursor-not-allowed"
              >
                {saving ? "Registrando..." : (isEditingCotizacion ? "Actualizar cotizacion" : "Registrar cotizacion")}
              </button>
              {!isEditingCotizacion && (
                <button
                  onClick={() => registrarCotizacion({ irACobro: true })}
                  disabled={saving}
                  className="bg-green-600 text-white px-4 py-2 rounded hover:bg-green-700 disabled:opacity-60 disabled:cursor-not-allowed"
                >
                  Registrar y cobrar
                </button>
              )}
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
