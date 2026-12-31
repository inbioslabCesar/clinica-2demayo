import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import { useLocation, useNavigate } from "react-router-dom";
import Swal from "sweetalert2";
import AsistenteAtencion from "../components/asistente/AsistenteAtencion";
import AvatarMedico from "../components/medico/AvatarMedico";
import AvatarPaciente from "../components/paciente/AvatarPaciente";
import AtajosHora from "../components/comunes/AtajosHora";
import SelectorMedicoTarifaGeneral from "../components/cotizacion/SelectorMedicoTarifaGeneral";
import useMedicoPorTarifaGeneral from "../hooks/useMedicoPorTarifaGeneral";
import { BASE_URL, fetchConfigSingleton, getCachedAgendaProgramacionModo, getCachedOrdenLlegada } from "../config/config";
import { useQuoteCart } from "../context/QuoteCartContext";
import { authFetch } from "../utils/apiClient";
import { avisoCorto } from "../utils/avisos";
import {
  aplicarExclusionConsultaDelCarrito,
  buildAgendaGuardEntriesFromDetalles,
  aplicarSugerenciaEnDetalles,
  detectarCruceConCarrito,
  secuenciarDetallesPacienteSinCruce,
  validarAgendaAntesDeCotizar,
} from "../utils/agendaGuardCotizacion";
import { EVENTO_ABRIR_CARRITO, chocaConOtroPaciente, preguntarCarritoOtroPaciente } from "../utils/carritoPaciente";
import { getLimaDate, getLimaTime, normalizeAgendaProgramacionModo, normalizeHourHm } from "../utils/dateTime";
import { buildPackageComponents, normalizarPaquetesSecuenciales } from "../utils/paquetesCotizacion";
import { paqueteConMedico } from "../utils/paqueteMedico";
import { precioLineaCarritoFarmacia } from "../utils/farmaciaCarrito";
import { leerInicio, urlAgendarConsulta } from "../utils/inicioAtencion";
import { getReferenceHorarioFromCart } from "../utils/cartScheduling";
import { guardarPreferencia, leerPreferencias, resolverModoMesa } from "../utils/preferenciasUsuario";
import { tipoPermiteCantidad } from "../utils/cantidadCarrito";
import { precioVentaUnidad, unidadesDe, unidadesPorCajaDe } from "../utils/farmaciaVenta";
import { primeraHoraLibreDesde, sumarMinutosHm } from "../utils/horaRapida";
import { nombreCompletoPaciente } from "../utils/nombrePaciente";
import { construirTarifasConsulta } from "../utils/tarifasConsulta";

// Mesa de atención: una sola pantalla para cotizar (buscador único de servicios + carrito fijo a la derecha).
// Usa las mismas reglas que los cotizadores de siempre (agenda, cruces, adicional, contratos, carrito).
// Lo que aún no cubre (laboratorio, farmacia, paquetes, operaciones) se abre en su pantalla de siempre.

const CATEGORIAS = [
  { id: "todo", etiqueta: "Todo", icono: "✨" },
  { id: "consulta", etiqueta: "Consulta", icono: "👨‍⚕️" },
  { id: "ecografia", etiqueta: "Ecografía", icono: "🩺" },
  { id: "rayosx", etiqueta: "Rayos X", icono: "🩻" },
  { id: "procedimiento", etiqueta: "Procedimientos", icono: "🛠️" },
  { id: "operacion", etiqueta: "Operaciones", icono: "🩼" },
];

const ETIQUETA_TIPO = {
  consulta: "Consulta",
  ecografia: "Ecografía",
  rayosx: "Rayos X",
  procedimiento: "Procedimiento",
  operacion: "Operación",
};

const OTROS_SERVICIOS = [
  { id: "laboratorio", etiqueta: "Laboratorio", icono: "🧪", ruta: "cotizar-laboratorio" },
  { id: "farmacia", etiqueta: "Farmacia", icono: "💊", ruta: "cotizar-farmacia" },
  { id: "paquetes", etiqueta: "Paquetes / Perfiles", icono: "📦", ruta: "cotizar-paquetes-perfiles" },
];

const normalizarTexto = (v) => String(v ?? "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").trim();
const tipoTarifa = (t) => {
  const base = String(t?.servicio_tipo || "").toLowerCase().replace(/[^a-z]/g, "");
  if (base === "procedimientos") return "procedimiento";
  if (base === "operaciones") return "operacion";
  return base;
};
const nombreMedico = (m) => `${m?.nombres || m?.nombre || ""} ${m?.apellidos || m?.apellido || ""}`.trim();
const soles = (n) => `S/ ${Number(n || 0).toFixed(2)}`;

function actualizarHorarioEnDescripcion(descripcion, fecha, hora) {
  const base = String(descripcion || "").trim();
  const texto = `(${String(fecha || "").slice(0, 10)} ${String(hora || "").slice(0, 5)})`;
  if (!base) return `Consulta ${texto}`;
  if (/\(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}\)\s*$/.test(base)) return base.replace(/\(\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}\)\s*$/, texto);
  return `${base} ${texto}`;
}

export default function MesaAtencionPage({ usuario = null }) {
  const navigate = useNavigate();
  const location = useLocation();
  const { cart, addItems, replaceCart, clearCart, count: cartCount } = useQuoteCart();
  const qs = useMemo(() => new URLSearchParams(location.search), [location.search]);
  const pacienteId = Number(location.state?.pacienteId ?? qs.get("paciente_id") ?? 0) || 0;
  const pacienteTemporal = location.state?.pacienteTemporal || null;
  const esTemporal = pacienteId <= 0;

  const [paciente, setPaciente] = useState(null);
  const [tarifasBase, setTarifasBase] = useState([]);
  const [medicos, setMedicos] = useState([]);
  const [cargando, setCargando] = useState(true);
  const [errorCarga, setErrorCarga] = useState("");
  const [categoria, setCategoria] = useState("todo");
  const [busqueda, setBusqueda] = useState("");
  const [fecha, setFecha] = useState(() => getLimaDate());
  const [hora, setHora] = useState(""); // vacío = "ahora" al momento de agregar
  const [coberturas, setCoberturas] = useState({}); // { "tipo:id": cobertura }
  const [examenesLab, setExamenesLab] = useState([]);
  const [rankingLab, setRankingLab] = useState([]);
  const [agregando, setAgregando] = useState("");
  // Modo de trabajo: "asistente" (pregunta paso a paso con botones) o "lista" (buscador).
  // Se guarda por usuario en el servidor (sigue al usuario en cualquier equipo); el navegador queda como respaldo y arranque rápido.
  const claveModo = `mesa_modo_v1_${usuario?.id ?? usuario?.usuario ?? "general"}`;
  const [modo, setModo] = useState(() => {
    try { return window.localStorage.getItem(claveModo) === "lista" ? "lista" : "asistente"; } catch { return "asistente"; }
  });
  const [prefListo, setPrefListo] = useState(false); // ya se consultó el modo guardado en el servidor
  const [asistenteAbierto, setAsistenteAbierto] = useState(false);
  const asistenteAutoRef = useRef(false);

  useEffect(() => {
    let cancelado = false;
    leerPreferencias(authFetch).then((prefs) => {
      if (cancelado) return;
      let local = "";
      try { local = window.localStorage.getItem(claveModo) || ""; } catch { /* sin almacenamiento */ }
      const { modo: elegido, subir } = resolverModoMesa({ servidor: prefs?.mesa_modo, local });
      setModo(elegido);
      try { window.localStorage.setItem(claveModo, elegido); } catch { /* sin almacenamiento */ }
      if (subir) guardarPreferencia(authFetch, "mesa_modo", elegido);
      setPrefListo(true);
    });
    return () => { cancelado = true; };
  }, [claveModo]);
  // Si se abrió desde otra pantalla (Dashboard, Recordatorios, Agenda del día), el asistente arranca en consulta o en reserva de cita.
  const inicio = useMemo(() => leerInicio(location.search), [location.search]);
  const modoReserva = inicio?.modo === "reserva";
  const [ordenLlegada, setOrdenLlegada] = useState(() => getCachedOrdenLlegada());
  const buscadorRef = useRef(null);
  const bloqueoRef = useRef(false);

  const nombreTemporal = `${String(pacienteTemporal?.nombre || "").trim()} ${String(pacienteTemporal?.apellido || "").trim()}`.trim();

  // Config (modo por orden de llegada) y catálogos.
  useEffect(() => {
    let cancelado = false;
    fetchConfigSingleton().then(() => { if (!cancelado) setOrdenLlegada(getCachedOrdenLlegada()); }).catch(() => {});
    Promise.all([
      authFetch(`${BASE_URL}api_tarifas.php`, { credentials: "include", cache: "no-store" }).then((r) => r.json()),
      authFetch(`${BASE_URL}api_medicos.php`, { credentials: "include", cache: "no-store" }).then((r) => r.json()),
    ])
      .then(([t, m]) => {
        if (cancelado) return;
        setTarifasBase(Array.isArray(t?.tarifas) ? t.tarifas : []);
        setMedicos(Array.isArray(m?.medicos) ? m.medicos : []);
        if (!t?.success) setErrorCarga("No se pudo cargar el catálogo de servicios.");
      })
      .catch(() => { if (!cancelado) setErrorCarga("No se pudo cargar el catálogo de servicios."); })
      .finally(() => { if (!cancelado) setCargando(false); });
    return () => { cancelado = true; };
  }, []);

  // Exámenes de laboratorio y su ranking (los más pedidos primero).
  useEffect(() => {
    let cancelado = false;
    authFetch(`${BASE_URL}api_examenes_laboratorio.php?modo=cotizador`, { credentials: "include", cache: "no-store" })
      .then((r) => r.json())
      .then((d) => { if (!cancelado) setExamenesLab(Array.isArray(d?.examenes) ? d.examenes : []); })
      .catch(() => {});
    authFetch(`${BASE_URL}api_examenes_laboratorio_ranking.php`, { credentials: "include", cache: "no-store" })
      .then((r) => r.json())
      .then((d) => { if (!cancelado) setRankingLab(Array.isArray(d?.ranking) ? d.ranking : []); })
      .catch(() => {});
    return () => { cancelado = true; };
  }, []);

  useEffect(() => {
    if (pacienteId <= 0) { setPaciente(null); return undefined; }
    let cancelado = false;
    authFetch(`${BASE_URL}api_pacientes.php?id=${pacienteId}`, { credentials: "include", cache: "no-store" })
      .then((r) => r.json())
      .then((d) => { if (!cancelado) setPaciente(d?.success && d?.paciente ? d.paciente : null); })
      .catch(() => { if (!cancelado) setPaciente(null); });
    return () => { cancelado = true; };
  }, [pacienteId]);

  // Tarifas que no son consulta, con el médico elegido cuando la tarifa es general.
  const tarifasOtras = useMemo(
    () => tarifasBase.filter((t) => ["ecografia", "rayosx", "procedimiento", "operacion"].includes(tipoTarifa(t)) && Number(t.activo) === 1),
    [tarifasBase]
  );
  const { tarifas: otrasConMedico, elegirMedico } = useMedicoPorTarifaGeneral(tarifasOtras, [], "");
  const tarifasConsulta = useMemo(() => construirTarifasConsulta(tarifasBase, medicos), [tarifasBase, medicos]);

  // Coberturas de contrato (precio 0) por tipo de servicio.
  useEffect(() => {
    if (pacienteId <= 0 || tarifasBase.length === 0) { setCoberturas({}); return undefined; }
    let cancelado = false;
    const fechaRef = getLimaDate();
    const grupos = {
      consulta: tarifasConsulta.map((t) => Number(t.id)),
      ecografia: tarifasOtras.filter((t) => tipoTarifa(t) === "ecografia").map((t) => Number(t.id)),
      rayosx: tarifasOtras.filter((t) => tipoTarifa(t) === "rayosx").map((t) => Number(t.id)),
      procedimiento: tarifasOtras.filter((t) => tipoTarifa(t) === "procedimiento").map((t) => Number(t.id)),
      operacion: tarifasOtras.filter((t) => tipoTarifa(t) === "operacion").map((t) => Number(t.id)),
      laboratorio: examenesLab.map((e) => Number(e.id)),
    };
    Promise.all(Object.entries(grupos).map(async ([tipo, ids]) => {
      const unicos = Array.from(new Set(ids.filter((id) => id > 0)));
      if (unicos.length === 0) return [];
      try {
        const servicioTipo = tipo === "procedimiento" ? "procedimiento" : tipo;
        const r = await authFetch(
          `${BASE_URL}api_contratos.php?accion=validar_cobertura_lote&paciente_id=${pacienteId}&servicio_tipo=${servicioTipo}&cantidad=1&fecha_ref=${encodeURIComponent(fechaRef)}&servicio_ids=${encodeURIComponent(unicos.join(","))}`,
          { credentials: "include" }
        );
        const d = await r.json();
        if (!d?.success || !d?.coberturas) return [];
        return unicos.map((id) => [`${tipo}:${id}`, d.coberturas[String(id)] || null]);
      } catch {
        return [];
      }
    })).then((listas) => {
      if (!cancelado) setCoberturas(Object.fromEntries(listas.flat()));
    });
    return () => { cancelado = true; };
  }, [pacienteId, tarifasBase, tarifasConsulta, tarifasOtras, examenesLab]);

  const precioDe = useCallback((tipo, tarifa) => (
    String(coberturas[`${tipo}:${Number(tarifa?.id)}`]?.origen_cobro || "") === "contrato" ? 0 : Number(tarifa?.precio_particular || 0)
  ), [coberturas]);
  const cubiertoPorContrato = useCallback((tipo, tarifa) => String(coberturas[`${tipo}:${Number(tarifa?.id)}`]?.origen_cobro || "") === "contrato", [coberturas]);

  // Catálogo unificado.
  const catalogo = useMemo(() => {
    const filas = [];
    for (const t of tarifasConsulta) {
      filas.push({ clave: `consulta:${t.id}:${t.medico_id}`, tipo: "consulta", tarifa: t });
    }
    for (const t of otrasConMedico) {
      filas.push({ clave: `${tipoTarifa(t)}:${t.id}`, tipo: tipoTarifa(t), tarifa: t });
    }
    return filas;
  }, [tarifasConsulta, otrasConMedico]);

  const medicoDe = useCallback((tarifa) => {
    const id = Number(tarifa?.medico_id || 0);
    if (id <= 0) return "";
    const m = medicos.find((x) => Number(x.id) === id);
    if (m) return nombreMedico(m);
    return `${tarifa?.medico_nombre || ""} ${tarifa?.medico_apellido || ""}`.trim();
  }, [medicos]);

  const resultados = useMemo(() => {
    const texto = normalizarTexto(busqueda);
    const palabras = texto.split(/\s+/).filter(Boolean);
    return catalogo
      .filter((f) => categoria === "todo" || f.tipo === categoria)
      .filter((f) => {
        if (palabras.length === 0) return true;
        const pajar = normalizarTexto(`${f.tarifa.descripcion || f.tarifa.nombre || ""} ${medicoDe(f.tarifa)} ${f.tarifa.especialidad || ""} ${ETIQUETA_TIPO[f.tipo] || ""}`);
        return palabras.every((p) => pajar.includes(p));
      })
      .sort((a, b) => {
        const ca = cubiertoPorContrato(a.tipo, a.tarifa);
        const cb = cubiertoPorContrato(b.tipo, b.tarifa);
        if (ca !== cb) return ca ? -1 : 1;
        return String(a.tarifa.descripcion || "").localeCompare(String(b.tarifa.descripcion || ""));
      });
  }, [catalogo, categoria, busqueda, medicoDe, cubiertoPorContrato]);

  const conteoCategoria = useMemo(() => {
    const out = { todo: catalogo.length };
    for (const f of catalogo) out[f.tipo] = (out[f.tipo] || 0) + 1;
    return out;
  }, [catalogo]);

  // Cantidad ya en el carrito por servicio (para marcar las filas).
  const enCarrito = useMemo(() => {
    const mapa = {};
    for (const it of cart?.items || []) {
      const k = `${String(it.serviceType || "").toLowerCase()}:${Number(it.serviceId || 0)}`;
      mapa[k] = (mapa[k] || 0) + Number(it.quantity || 1);
    }
    return mapa;
  }, [cart?.items]);

  // Atajo "/" para ir al buscador.
  useEffect(() => {
    const onKey = (e) => {
      const tag = String(e.target?.tagName || "").toLowerCase();
      if (e.key === "/" && !["input", "textarea", "select"].includes(tag)) {
        e.preventDefault();
        buscadorRef.current?.focus();
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, []);

  const nombrePaciente = paciente ? nombreCompletoPaciente(paciente) : (nombreTemporal || "Particular");

  const volver = () => {
    navigate(inicio?.volverA || "/pacientes");
  };

  // Reservar una cita: se continúa en "Agendar consulta" (con todas sus validaciones) con médico, día, hora y canal ya elegidos.
  const reservarDesdeAsistente = ({ fila, fecha: dia, hora: hh, canal }) => {
    setAsistenteAbierto(false);
    navigate(urlAgendarConsulta({ pacienteId, medicoId: Number(fila.tarifa.medico_id), fecha: dia, hora: hh, canal, volverA: inicio?.volverA || "/recordatorios-citas" }));
  };

  const abrirServicioClasico = (ruta) => {
    navigate(`/${ruta}/${pacienteId}`, { state: esTemporal ? { pacienteTemporal: pacienteTemporal || { nombre: nombrePaciente, apellido: "", dni: "" } } : undefined });
  };

  const abrirModoClasico = () => {
    navigate(`/seleccionar-servicio?paciente_id=${pacienteId}&clasico=1`, { state: { pacienteId, ...(esTemporal ? { pacienteTemporal } : {}) } });
  };

  // ---- Agregar al carrito -------------------------------------------------------------------------------------------------
  const horaElegidaOAhora = () => String(hora || getLimaTime() || "").slice(0, 5);

  const resolverCarritoPaciente = async () => {
    if (!chocaConOtroPaciente(cart, pacienteId)) return { ok: true, items: cart?.items };
    const decision = await preguntarCarritoOtroPaciente(Swal, cart);
    if (decision === "ver") window.dispatchEvent(new CustomEvent(EVENTO_ABRIR_CARRITO));
    if (decision !== "limpiar") return { ok: false, items: cart?.items };
    clearCart();
    return { ok: true, items: [] };
  };

  const agregarConsulta = async (fila, opciones = null) => {
    const tarifa = fila.tarifa;
    const medicoId = Number(tarifa.medico_id || 0);
    if (medicoId <= 0) { avisoCorto(Swal, "Esta consulta no tiene médico asignado", { icono: "warning" }); return false; }

    const carritoPaciente = await resolverCarritoPaciente();
    if (!carritoPaciente.ok) return false;
    const itemsCarrito = carritoPaciente.items;

    const yaEsta = (itemsCarrito || []).some((it) => String(it?.serviceType || "").toLowerCase() === "consulta" && Number(it?.serviceId || 0) === Number(tarifa.id) && Number(it?.medicoId || 0) === medicoId);
    if (yaEsta) { avisoCorto(Swal, "Esa consulta ya está en el carrito", { icono: "info" }); return false; }

    const fechaProg = String(opciones?.fecha || fecha || getLimaDate()).slice(0, 10);
    const hoy = getLimaDate();
    let tipoConsulta = "programada";
    let horaProg = String(opciones?.hora || horaElegidaOAhora()).slice(0, 5);

    if (opciones?.tipoConsulta) {
      // El asistente ya decidió el tipo, el día y la hora.
      tipoConsulta = opciones.tipoConsulta;
    } else {

      // Horarios del médico para decidir el tipo de consulta (igual que "Agendar consulta").
      let disponibles = [];
      let ocupadas = [];
      try {
        const r = await authFetch(`${BASE_URL}api_horarios_disponibles.php?medico_id=${medicoId}&fecha=${encodeURIComponent(fechaProg)}`, { credentials: "include", cache: "no-store" });
        const d = await r.json();
        if (d?.success) {
          disponibles = (d.horarios_disponibles || []).map((h) => normalizeHourHm(h?.hora)).filter(Boolean);
          ocupadas = (Array.isArray(d.horarios_ocupados) ? d.horarios_ocupados : []).map((h) => normalizeHourHm(h)).filter(Boolean);
        }
      } catch { /* sin horarios: se atiende como espontánea o reservada sin turno */ }

      const sinTurnos = getCachedOrdenLlegada() || disponibles.length === 0;
      if (sinTurnos && fechaProg === hoy) {
        tipoConsulta = "espontanea";
        horaProg = primeraHoraLibreDesde(horaProg, getCachedOrdenLlegada() ? [] : ocupadas);
      } else if (sinTurnos && fechaProg > hoy) {
        tipoConsulta = "reservada_sin_turno";
      } else if (sinTurnos) {
        avisoCorto(Swal, "No se puede agendar una consulta en una fecha pasada", { icono: "warning" });
        return false;
      } else if (!disponibles.includes(horaProg)) {
        // Con turnos: la hora debe ser uno de los horarios del médico; se toma el siguiente libre.
        const siguiente = disponibles.find((h) => h >= horaProg) || disponibles[0];
        horaProg = siguiente;
      }
    }

    const precio = precioDe("consulta", tarifa);
    const medicoNombre = medicoDe(tarifa);
    let fechaFinal = fechaProg;
    let horaFinal = horaProg;
    let adicionalAutorizado = false;

    const cruce = detectarCruceConCarrito({
      cartItems: itemsCarrito,
      nuevosDetalles: [{ servicio_tipo: "consulta", medico_id: medicoId, fecha_programada: fechaFinal, hora_programada: horaFinal }],
    });
    if (cruce) {
      await Swal.fire("Cruce en carrito", `Ya hay un servicio en el carrito para el mismo médico y horario (${fechaFinal} ${horaFinal}). Cambia la hora y vuelve a agregar.`, "warning");
      return false;
    }

    const check = await validarAgendaAntesDeCotizar({
      authFetch,
      baseUrl: BASE_URL,
      Swal,
      entries: [{
        tipo: "consulta",
        medicoId,
        fecha: fechaFinal,
        hora: horaFinal,
        cotizacionIdExcluir: 0,
        omitirAlertaFueraHorario: tipoConsulta === "espontanea" || tipoConsulta === "reservada_sin_turno",
      }],
      onApplySuggestion: (_entry, nuevaHora, nuevaFecha, meta = {}) => {
        fechaFinal = String(nuevaFecha || fechaFinal).slice(0, 10);
        horaFinal = String(nuevaHora || horaFinal).slice(0, 5);
        adicionalAutorizado = Boolean(meta?.isAdicional);
      },
    });
    if (!check?.ok) return false;

    const ok = await addItems({
      patientId: pacienteId,
      patientName: nombrePaciente,
      patientDni: paciente?.dni || pacienteTemporal?.dni || "",
      items: [{
        serviceType: "consulta",
        serviceId: Number(tarifa.id || 0),
        description: `${tarifa.descripcion || "Consulta médica"} - ${medicoNombre || "Sin médico"} (${fechaFinal} ${horaFinal})${adicionalAutorizado ? " · Adicional autorizado" : ""}`,
        quantity: 1,
        unitPrice: precio,
        source: "consulta",
        adicionalAutorizado,
        observacionProgramacion: adicionalAutorizado ? "Adicional autorizado por recepción" : "",
        medicoId,
        fechaProgramada: fechaFinal,
        horaProgramada: horaFinal,
        consultaMedicoId: medicoId,
        consultaFecha: fechaFinal,
        consultaHora: horaFinal,
        consultaTipoConsulta: tipoConsulta,
        consultaId: null,
      }],
    });
    if (ok) avisoCorto(Swal, `Consulta agregada · ${horaFinal}`);
    return Boolean(ok);
  };

  // Uno o varios servicios (ecografía, rayos X, procedimientos) a la vez: todos quedan en el mismo horario de la atención.
  const agregarServiciosAgendables = async (filas, opciones = null) => {
    const lista = Array.isArray(filas) ? filas : [filas];
    if (lista.length === 0) return false;
    const tiposLista = Array.from(new Set(lista.map((f) => f.tipo)));
    const etiqueta = tiposLista.length === 1 ? (ETIQUETA_TIPO[tiposLista[0]] || "Servicio") : "Servicio";

    const carritoPaciente = await resolverCarritoPaciente();
    if (!carritoPaciente.ok) return false;
    const itemsCarrito = carritoPaciente.items;

    // Con `opciones` (día y hora elegidos en el asistente) todos los servicios van a ese horario; sin ellas se usa la barra
    // "Atención" y, si el carrito ya tiene una atención, se hereda su horario (atención agrupada).
    const fechaBase = String(opciones?.fecha || fecha || getLimaDate()).slice(0, 10);
    const horaBase = String(opciones?.hora || horaElegidaOAhora()).slice(0, 5);
    // Los servicios de cantidad fija (ecografía, rayos X) no se repiten: si ya están en el carrito se omiten.
    const yaEnCarrito = (f) => !tipoPermiteCantidad(f.tipo) && (itemsCarrito || []).some((it) => (
      String(it?.serviceType || "").toLowerCase() === f.tipo && Number(it?.serviceId || 0) === Number(f.tarifa.id)
    ));
    const nuevas = lista.filter((f) => !yaEnCarrito(f));
    if (nuevas.length === 0) { avisoCorto(Swal, "Ya está en el carrito", { icono: "info" }); return false; }
    const detallesIniciales = nuevas.map((fila) => {
      const tarifa = fila.tarifa;
      const tipo = fila.tipo;
      const precio = precioDe(tipo, tarifa);
      const medicoId = Number(tarifa.medico_id || 0);
      return {
        servicio_tipo: tipo,
        servicio_id: Number(tarifa.id),
        descripcion: tarifa.descripcion || tarifa.nombre || ETIQUETA_TIPO[tipo] || "Servicio",
        cantidad: 1,
        precio_unitario: precio,
        subtotal: precio,
        medico_id: medicoId > 0 ? medicoId : "",
        medico_nombre: medicoDe(tarifa),
        paciente_id: pacienteId,
        fecha_programada: fechaBase,
        hora_programada: horaBase,
      };
    });

    const detalles = opciones
      ? detallesIniciales.map((d) => ({ ...d }))
      : secuenciarDetallesPacienteSinCruce({
        detalles: detallesIniciales,
        cartItems: itemsCarrito,
        fallbackFecha: fechaBase,
        fallbackHora: horaBase,
      });

    // La hora nunca debe frenar a recepción: ni "fuera de horario regular" ni "horario ocupado" piden confirmación para estos servicios.
    // Si el horario elegido a mano coincide con otra atención del médico, se pasa solo al siguiente minuto libre.
    const conMedico = detalles.filter((d) => Number(d.medico_id || 0) > 0);
    conMedico.forEach((d) => {
      d.omitir_alerta_fuera_horario = 1;
      d.permitir_cruce_horario_base = 1;
      d.omitir_si_sin_horario_regular = 1;
      d.sin_horario_medico = true;
    });
    if (conMedico.length > 0 && !getCachedOrdenLlegada()) {
      const ocupadas = new Set();
      await Promise.all(Array.from(new Set(conMedico.map((d) => `${d.medico_id}|${String(d.fecha_programada).slice(0, 10)}`))).map(async (clave) => {
        const [mid, dia] = clave.split("|");
        try {
          const r = await authFetch(`${BASE_URL}api_horarios_disponibles.php?medico_id=${mid}&fecha=${encodeURIComponent(dia)}`, { credentials: "include", cache: "no-store" });
          const d = await r.json();
          (d?.horarios_ocupados || []).forEach((h) => { const hm = normalizeHourHm(h); if (hm) ocupadas.add(`${mid}|${dia}|${hm}`); });
        } catch { /* sin datos de ocupación: se registra la hora elegida */ }
      }));
      const choca = (hm) => conMedico.some((d) => ocupadas.has(`${d.medico_id}|${String(d.fecha_programada).slice(0, 10)}|${hm}`));
      if (opciones && choca(horaBase)) {
        let hm = horaBase;
        for (let i = 0; i < 240 && choca(hm); i += 1) hm = sumarMinutosHm(hm, 1);
        detalles.forEach((d) => { d.hora_programada = hm; });
      }
    }
    // Cruce con otro servicio ya en el carrito (mismo médico y hora fuera de la atención agrupada): se pasa al siguiente minuto libre.
    for (let i = 0; i < 120 && detectarCruceConCarrito({ cartItems: itemsCarrito, nuevosDetalles: detalles }); i += 1) {
      detalles.forEach((d) => { d.hora_programada = sumarMinutosHm(String(d.hora_programada).slice(0, 5), 1); });
    }

    const consultaShiftsByKey = new Map();
    const entradas = aplicarExclusionConsultaDelCarrito(buildAgendaGuardEntriesFromDetalles(detalles), itemsCarrito);
    const check = await validarAgendaAntesDeCotizar({
      authFetch,
      baseUrl: BASE_URL,
      Swal,
      entries: entradas,
      onApplySuggestion: (entry, nuevaHora, nuevaFecha, meta = {}) => {
        detalles.forEach((d) => {
          const mid = Number(d?.medico_id || 0);
          const fechaDet = String(d?.fecha_programada || "").slice(0, 10);
          const horaDet = String(d?.hora_programada || "").slice(0, 5);
          if (mid !== Number(entry.medicoId) || fechaDet !== entry.fecha || horaDet !== entry.hora) return;
          if (String(nuevaFecha || "").slice(0, 10)) d.fecha_programada = String(nuevaFecha).slice(0, 10);
          if (meta?.isAdicional) {
            const nuevaHoraHm = String(nuevaHora || "").slice(0, 5);
            const consultaRelacionada = (itemsCarrito || []).find((it) => (
              String(it?.serviceType || "").toLowerCase() === "consulta"
              && Number(it?.medicoId || 0) === Number(entry.medicoId)
              && String(it?.fechaProgramada || "").slice(0, 10) === entry.fecha
              && String(it?.horaProgramada || "").slice(0, 5) === horaDet
            ));
            if (consultaRelacionada?.key) {
              consultaShiftsByKey.set(String(consultaRelacionada.key), { fecha: String(nuevaFecha || "").slice(0, 10) || entry.fecha, hora: nuevaHoraHm });
            }
            d.hora_programada = nuevaHoraHm;
            d.adicional_autorizado = true;
            d.observacion_programacion = "Adicional autorizado por recepción";
            if (!/adicional autorizado/i.test(String(d.descripcion || ""))) d.descripcion = `${String(d.descripcion || etiqueta).trim()} · Adicional autorizado`;
          } else {
            d.hora_programada = String(nuevaHora || "").slice(0, 5);
          }
        });
      },
    });
    if (!check?.ok) return false;

    const nuevos = detalles.map((d) => ({
      serviceType: d.servicio_tipo,
      serviceId: Number(d.servicio_id || 0),
      description: d.descripcion || etiqueta,
      quantity: Number(d.cantidad || 1),
      unitPrice: Number(d.precio_unitario || 0),
      source: d.servicio_tipo,
      medicoId: Number(d.medico_id || 0) || null,
      fechaProgramada: String(d.fecha_programada || ""),
      horaProgramada: String(d.hora_programada || ""),
      observacionProgramacion: String(d.observacion_programacion || ""),
      adicionalAutorizado: Boolean(d.adicional_autorizado),
      sinHorarioMedico: Boolean(d.sin_horario_medico),
    }));

    if (consultaShiftsByKey.size > 0 && Array.isArray(itemsCarrito) && itemsCarrito.length > 0) {
      const actualizados = itemsCarrito.map((it) => {
        const shift = consultaShiftsByKey.get(String(it?.key || ""));
        if (!shift) return it;
        const f = String(shift.fecha || it.fechaProgramada || "").slice(0, 10);
        const h = String(shift.hora || it.horaProgramada || "").slice(0, 5);
        const desc = actualizarHorarioEnDescripcion(it.description, f, h);
        return {
          ...it,
          fechaProgramada: f,
          horaProgramada: h,
          consultaFecha: f,
          consultaHora: h,
          description: /adicional autorizado/i.test(desc) ? desc : `${desc} · Adicional autorizado`,
          observacionProgramacion: "Adicional autorizado por recepción",
          adicionalAutorizado: true,
        };
      });
      replaceCart({ patientId: pacienteId, patientName: nombrePaciente, patientDni: String(cart?.patientDni || paciente?.dni || ""), items: [...actualizados, ...nuevos] });
      avisoCorto(Swal, detalles.length > 1 ? `${detalles.length} servicios agregados` : `${etiqueta} agregada`);
      return true;
    }

    const ok = await addItems({ patientId: pacienteId, patientName: nombrePaciente, patientDni: paciente?.dni || pacienteTemporal?.dni || "", items: nuevos });
    if (ok) avisoCorto(Swal, detalles.length > 1 ? `${detalles.length} servicios agregados` : `${etiqueta} agregada`);
    return Boolean(ok);
  };

  // Laboratorio: varios exámenes a la vez, cada uno con su derivación opcional (mismas reglas que el cotizador de laboratorio).
  const agregarLaboratorio = async (lista) => {
    if (!Array.isArray(lista) || lista.length === 0) return false;
    const carritoPaciente = await resolverCarritoPaciente();
    if (!carritoPaciente.ok) return false;
    const itemsCarrito = carritoPaciente.items;

    const mismaDerivacion = (it, d) => (
      Boolean(it?.derivado) === Boolean(d.derivado)
      && String(it?.tipoDerivacion || "").toLowerCase() === String(d.tipo_derivacion || "").toLowerCase()
      && Number(it?.valorDerivacion || 0) === Number(d.valor_derivacion || 0)
      && String(it?.laboratorioReferencia || "").trim().toLowerCase() === String(d.laboratorio_referencia || "").trim().toLowerCase()
    );
    const base = lista.map(({ examen, derivacion }) => {
      const precio = String(coberturas[`laboratorio:${Number(examen.id)}`]?.origen_cobro || "") === "contrato" ? 0 : Number(examen.precio_publico || 0);
      const medicoIdDetalle = Number(examen.medico_id || 0);
      return {
        servicio_tipo: "laboratorio",
        servicio_id: Number(examen.id),
        descripcion: examen.nombre && examen.nombre !== "0" ? examen.nombre : "Examen sin nombre",
        cantidad: 1,
        precio_unitario: precio,
        subtotal: precio,
        medico_id: medicoIdDetalle > 0 ? medicoIdDetalle : null,
        derivado: Boolean(derivacion?.derivado),
        tipo_derivacion: derivacion?.derivado ? derivacion.tipo || "" : "",
        valor_derivacion: derivacion?.derivado ? Number(derivacion.valor || 0) : 0,
        laboratorio_referencia: derivacion?.derivado ? derivacion.laboratorio || "" : "",
        fecha_programada: String(fecha || getLimaDate()).slice(0, 10),
        hora_programada: horaElegidaOAhora(),
      };
    });
    const nuevos = base.filter((d) => !(itemsCarrito || []).some((it) => (
      String(it?.serviceType || "").toLowerCase() === "laboratorio" && Number(it?.serviceId || 0) === d.servicio_id
      && Number(it?.unitPrice || 0) === d.precio_unitario && mismaDerivacion(it, d)
    )));
    if (nuevos.length === 0) { avisoCorto(Swal, "Esos exámenes ya están en el carrito", { icono: "info" }); return false; }

    const detalles = secuenciarDetallesPacienteSinCruce({
      detalles: nuevos,
      cartItems: itemsCarrito,
      fallbackFecha: nuevos[0].fecha_programada,
      fallbackHora: nuevos[0].hora_programada,
    });
    const cruce = detectarCruceConCarrito({ cartItems: itemsCarrito, nuevosDetalles: detalles });
    if (cruce) {
      await Swal.fire("Cruce en carrito", `Ya hay un servicio en el carrito para el mismo médico y horario (${cruce.nuevo.fecha} ${cruce.nuevo.hora}). Cambia la hora y vuelve a agregar.`, "warning");
      return false;
    }
    const check = await validarAgendaAntesDeCotizar({
      authFetch,
      baseUrl: BASE_URL,
      Swal,
      entries: aplicarExclusionConsultaDelCarrito(buildAgendaGuardEntriesFromDetalles(detalles), itemsCarrito),
      onApplySuggestion: aplicarSugerenciaEnDetalles(detalles),
    });
    if (!check?.ok) return false;

    const ok = await addItems({
      patientId: pacienteId,
      patientName: nombrePaciente,
      patientDni: paciente?.dni || pacienteTemporal?.dni || "",
      items: detalles.map((d) => ({
        serviceType: "laboratorio",
        serviceId: d.servicio_id,
        description: d.descripcion,
        quantity: Number(d.cantidad || 1),
        unitPrice: Number(d.precio_unitario || 0),
        source: "laboratorio",
        medicoId: Number(d.medico_id || 0) || null,
        fechaProgramada: String(d.fecha_programada || ""),
        horaProgramada: String(d.hora_programada || ""),
        derivado: Boolean(d.derivado),
        tipoDerivacion: d.tipo_derivacion || "",
        valorDerivacion: Number(d.valor_derivacion || 0),
        laboratorioReferencia: d.laboratorio_referencia || "",
      })),
    });
    if (ok) avisoCorto(Swal, `${detalles.length} examen(es) agregado(s)`);
    return Boolean(ok);
  };

  // Paquetes y perfiles (el servidor limita a 100: se busca por texto).
  const cargarPaquetes = async (texto) => {
    const params = new URLSearchParams({ accion: "activos", include_items: "1", limit: "100" });
    if (String(texto || "").trim()) params.set("q", String(texto).trim());
    const r = await authFetch(`${BASE_URL}api_paquetes_perfiles.php?${params.toString()}`, { credentials: "include", cache: "no-store" });
    const d = await r.json();
    if (!d?.success) throw new Error(d?.error || "No se pudo cargar paquetes y perfiles");
    return Array.isArray(d.rows) ? d.rows : [];
  };

  // Mismas reglas que el cotizador de paquetes: médico del paquete, componentes en bloque (mismo día y hora), cruces y agenda.
  const agregarPaquete = async (rowBase, medicoId = 0) => {
    const row = paqueteConMedico(rowBase, medicoId);
    if (row.requiere_medico_paquete && !(row.medico_paquete_id > 0)) {
      avisoCorto(Swal, "Falta elegir el médico del paquete", { icono: "warning" });
      return false;
    }
    const carritoPaciente = await resolverCarritoPaciente();
    if (!carritoPaciente.ok) return false;
    const itemsCarrito = carritoPaciente.items;
    const yaEsta = (itemsCarrito || []).some((it) => (
      Number(it?.serviceId || 0) === Number(row.id) && ["paquete", "perfil"].includes(String(it?.serviceType || "").toLowerCase())
    ));
    if (yaEsta) { avisoCorto(Swal, "Ese paquete ya está en el carrito", { icono: "info" }); return false; }

    const fechaBase = String(fecha || getLimaDate()).slice(0, 10);
    const horaBase = horaElegidaOAhora();
    const tipoItem = String(row.tipo || "paquete").toLowerCase() === "perfil" ? "perfil" : "paquete";
    const itemBase = {
      serviceType: tipoItem,
      serviceId: Number(row.id),
      description: String(row.nombre || "Paquete/Perfil"),
      quantity: 1,
      unitPrice: Number(row.precio_global_venta || 0),
      source: "paquete",
      packageId: Number(row.id),
      packageCode: String(row.codigo || ""),
      packageType: String(row.tipo || "paquete"),
      componentes: buildPackageComponents(row, 0),
      cotizacionId: null,
      fechaProgramada: fechaBase,
      horaProgramada: horaBase,
    };
    const detailItems = normalizarPaquetesSecuenciales([itemBase], itemsCarrito, fechaBase, horaBase);
    const detallesPaquete = detailItems.map((it) => ({
      servicio_tipo: it.serviceType,
      servicio_id: it.serviceId,
      descripcion: it.description,
      cantidad: Number(it.quantity || 1),
      precio_unitario: Number(it.unitPrice || 0),
      subtotal: Number(it.unitPrice || 0),
      paquete_id: it.packageId,
      paquete_codigo: it.packageCode,
      paquete_tipo: it.packageType,
      componentes: Array.isArray(it.componentes) ? it.componentes : [],
      fecha_programada: String(it.fechaProgramada || ""),
      hora_programada: String(it.horaProgramada || ""),
    }));

    const cruce = detectarCruceConCarrito({ cartItems: itemsCarrito, nuevosDetalles: detallesPaquete });
    if (cruce) {
      await Swal.fire("Cruce en carrito", `Ya hay un servicio en el carrito para el mismo médico y horario (${cruce.nuevo.fecha} ${cruce.nuevo.hora}). Cambia la hora y vuelve a agregar.`, "warning");
      return false;
    }

    if (normalizeAgendaProgramacionModo(getCachedAgendaProgramacionModo()) !== "free" && !getCachedOrdenLlegada()) {
      const check = await validarAgendaAntesDeCotizar({
        authFetch,
        baseUrl: BASE_URL,
        Swal,
        entries: aplicarExclusionConsultaDelCarrito(buildAgendaGuardEntriesFromDetalles(detallesPaquete), itemsCarrito),
        onApplySuggestion: (entry, nuevaHora, nuevaFecha) => {
          const horaNueva = String(nuevaHora || "").slice(0, 5);
          const fechaNueva = String(nuevaFecha || entry?.fecha || "").slice(0, 10);
          detallesPaquete.forEach((detalle) => {
            if (String(detalle?.fecha_programada || "").slice(0, 10) === entry.fecha && String(detalle?.hora_programada || "").slice(0, 5) === entry.hora) {
              detalle.fecha_programada = fechaNueva || detalle.fecha_programada;
              detalle.hora_programada = horaNueva;
            }
            (Array.isArray(detalle?.componentes) ? detalle.componentes : []).forEach((comp) => {
              const fechaComp = String(comp?.fecha_programada || detalle?.fecha_programada || "").slice(0, 10);
              const horaComp = String(comp?.hora_programada || detalle?.hora_programada || "").slice(0, 5);
              if (Number(comp?.medico_id || 0) === Number(entry.medicoId) && fechaComp === entry.fecha && horaComp === entry.hora) {
                comp.fecha_programada = fechaNueva || fechaComp;
                comp.hora_programada = horaNueva;
              }
            });
          });
        },
      });
      if (!check?.ok) return false;
    }

    const ajustados = normalizarPaquetesSecuenciales(
      detailItems.map((it, i) => ({
        ...it,
        fechaProgramada: String(detallesPaquete[i]?.fecha_programada || it.fechaProgramada || ""),
        horaProgramada: String(detallesPaquete[i]?.hora_programada || it.horaProgramada || ""),
        componentes: Array.isArray(detallesPaquete[i]?.componentes) ? detallesPaquete[i].componentes : it.componentes,
      })),
      itemsCarrito,
      fechaBase,
      horaBase
    );
    const ok = await addItems({ patientId: pacienteId, patientName: nombrePaciente, patientDni: paciente?.dni || pacienteTemporal?.dni || "", items: ajustados });
    if (ok) avisoCorto(Swal, `${tipoItem === "perfil" ? "Perfil" : "Paquete"} agregado`);
    return Boolean(ok);
  };

  // Medicamentos: búsqueda en el servidor (la lista es grande) y venta por unidad o por caja respetando el stock.
  const buscarMedicamentos = async (texto) => {
    const q = String(texto || "").trim();
    const params = new URLSearchParams({ limite: "60" });
    if (q.length >= 2) params.set("busqueda", q);
    else params.set("pagina", "1");
    const r = await authFetch(`${BASE_URL}api_medicamentos.php?${params.toString()}`, { credentials: "include", cache: "no-store" });
    const d = await r.json();
    const lista = d?.medicamentos || d || [];
    return Array.isArray(lista) ? lista : [];
  };

  const agregarFarmacia = async (lista) => {
    if (!Array.isArray(lista) || lista.length === 0) return false;
    const carritoPaciente = await resolverCarritoPaciente();
    if (!carritoPaciente.ok) return false;
    const itemsCarrito = carritoPaciente.items || [];

    // El stock no puede quedar excedido por lo que ya hay en el carrito del mismo medicamento.
    for (const { med, presentacion, cantidad } of lista) {
      const yaEnCarrito = itemsCarrito
        .filter((it) => String(it?.serviceType || "").toLowerCase() === "farmacia" && Number(it?.serviceId || 0) === Number(med.id))
        .reduce((acc, it) => acc + unidadesDe(med, String(it?.presentation || "unidad"), Number(it?.quantity || 0)), 0);
      const pedidas = unidadesDe(med, presentacion, cantidad);
      if (yaEnCarrito + pedidas > Number(med.stock || 0)) {
        await Swal.fire("Stock insuficiente", `${med.nombre}: hay ${Number(med.stock || 0)} unidad(es) y el carrito ya tiene ${yaEnCarrito}. No se puede agregar ${pedidas} más.`, "warning");
        return false;
      }
    }

    const ok = await addItems({
      patientId: pacienteId,
      patientName: nombrePaciente,
      patientDni: paciente?.dni || pacienteTemporal?.dni || "",
      items: lista.map(({ med, presentacion, cantidad }) => {
        const nombre = med.nombre && med.nombre !== "0" ? med.nombre : "Medicamento sin nombre";
        return {
          serviceType: "farmacia",
          serviceId: Number(med.id),
          description: `${nombre} (${presentacion === "caja" ? "Caja" : "Unidad"})`,
          quantity: Number(cantidad),
          unitPrice: precioLineaCarritoFarmacia({ precioUnidad: precioVentaUnidad(med), presentacion, unidadesPorCaja: unidadesPorCajaDe(med) }),
          presentation: presentacion,
          source: "farmacia",
        };
      }),
    });
    if (ok) avisoCorto(Swal, `${lista.length} medicamento(s) agregado(s)`);
    return Boolean(ok);
  };

  const agregar = async (fila) => {
    if (bloqueoRef.current) return;
    bloqueoRef.current = true;
    setAgregando(fila.clave);
    try {
      if (fila.tipo === "consulta") await agregarConsulta(fila);
      else await agregarServiciosAgendables([fila]);
    } catch (e) {
      Swal.fire("No se pudo agregar", e?.message || "Intenta de nuevo.", "error");
    } finally {
      bloqueoRef.current = false;
      setAgregando("");
    }
  };

  const cambiarModo = (nuevo) => {
    setModo(nuevo);
    try { window.localStorage.setItem(claveModo, nuevo); } catch { /* sin almacenamiento */ }
    guardarPreferencia(authFetch, "mesa_modo", nuevo);
    setAsistenteAbierto(nuevo === "asistente");
  };

  const consultasCatalogo = useMemo(() => catalogo.filter((f) => f.tipo === "consulta"), [catalogo]);
  const serviciosCatalogo = useMemo(() => catalogo.filter((f) => f.tipo !== "consulta"), [catalogo]);

  const agregarDesdeAsistente = async (fn) => {
    if (bloqueoRef.current) return false;
    bloqueoRef.current = true;
    try {
      return Boolean(await fn());
    } catch (e) {
      Swal.fire("No se pudo agregar", e?.message || "Intenta de nuevo.", "error");
      return false;
    } finally {
      bloqueoRef.current = false;
    }
  };

  // Al entrar a la Mesa en modo asistente, se abre solo (una vez, cuando ya cargó el catálogo).
  useEffect(() => {
    if (!prefListo || (modo !== "asistente" && !inicio) || cargando || asistenteAutoRef.current || catalogo.length === 0) return;
    asistenteAutoRef.current = true;
    setAsistenteAbierto(true);
  }, [prefListo, modo, inicio, cargando, catalogo.length]);

  const alEnterBuscador = (e) => {
    if (e.key !== "Enter") return;
    e.preventDefault();
    if (resultados.length === 1) agregar(resultados[0]);
  };

  const esHoy = fecha === getLimaDate();
  const etiquetaCuando = `${esHoy ? "Hoy" : fecha}${hora ? ` · ${hora}` : " · ahora"}`;
  const datosPaciente = [
    paciente?.dni ? `DNI ${paciente.dni}` : (pacienteTemporal?.dni ? `DNI ${pacienteTemporal.dni}` : ""),
    paciente?.historia_clinica && paciente.historia_clinica !== "-" ? `HC ${paciente.historia_clinica}` : "",
    paciente?.tipo_seguro ? paciente.tipo_seguro : "",
  ].filter(Boolean).join(" · ");

  return (
    <div className="w-full max-w-[1100px] mx-auto py-4 space-y-4">
      {/* Paciente */}
      <header className="flex flex-wrap items-center gap-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
        <AvatarPaciente pacienteId={pacienteId} nombre={paciente?.nombre || nombreTemporal} apellido={paciente?.apellido || ""} tamano={48} ampliable />
        <div className="min-w-0 flex-1">
          <div className="truncate text-lg font-bold text-slate-900">{nombrePaciente}</div>
          <div className="truncate text-sm text-slate-500">{datosPaciente || (esTemporal ? "Paciente sin registrar (cotización informativa)" : "Cargando…")}</div>
        </div>
        <div className="flex flex-wrap gap-2">
          <div className="inline-flex overflow-hidden rounded-lg border border-slate-300 text-sm font-semibold" role="group" aria-label="Modo de trabajo">
            <button type="button" onClick={() => cambiarModo("asistente")} className={`px-3 py-2 ${modo === "asistente" ? "text-white" : "bg-white text-slate-600 hover:bg-slate-50"}`} style={modo === "asistente" ? { backgroundColor: "var(--color-primary)" } : undefined}>Asistente</button>
            <button type="button" onClick={() => cambiarModo("lista")} className={`px-3 py-2 ${modo === "lista" ? "text-white" : "bg-white text-slate-600 hover:bg-slate-50"}`} style={modo === "lista" ? { backgroundColor: "var(--color-primary)" } : undefined}>Lista rápida</button>
          </div>
          <button type="button" onClick={volver} className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">Cambiar paciente</button>
          <button type="button" onClick={abrirModoClasico} className="rounded-lg px-3 py-2 text-sm font-semibold text-slate-500 hover:bg-slate-100" title="Pantalla de servicios de siempre">Modo clásico</button>
        </div>
      </header>

      {/* Cuándo */}
      <section className="rounded-2xl border border-slate-200 bg-white px-4 py-3 shadow-sm">
        <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
          <div className="text-sm font-semibold text-slate-700">Atención:</div>
          <input
            type="date"
            value={fecha}
            min={getLimaDate()}
            onChange={(e) => { setFecha(e.target.value || getLimaDate()); setHora(""); }}
            className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm"
            aria-label="Fecha de atención"
          />
          <input
            type="time"
            value={hora}
            onChange={(e) => setHora(e.target.value)}
            className="rounded-lg border border-slate-300 px-2.5 py-1.5 text-sm"
            aria-label="Hora de atención"
          />
          <AtajosHora fecha={fecha} hora={hora} onElegir={setHora} />
          <span className="ml-auto rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-600">{etiquetaCuando}</span>
        </div>
        <p className="mt-2 text-xs text-slate-500">
          {ordenLlegada
            ? "Modo por orden de llegada: no hay choques de hora; se atiende según el orden de llegada."
            : "Los servicios que agregues quedan en el mismo horario de esta atención. Sin hora elegida se usa el momento actual."}
        </p>
      </section>

      {modo === "lista" && (
        <div className="flex justify-end">
          <button type="button" onClick={() => setAsistenteAbierto(true)} className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50">🧭 Abrir el asistente</button>
        </div>
      )}

      {/* Buscador y categorías */}
      <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div className="relative">
          <span className="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" aria-hidden="true">🔎</span>
          <input
            ref={buscadorRef}
            type="search"
            value={busqueda}
            onChange={(e) => setBusqueda(e.target.value)}
            onKeyDown={alEnterBuscador}
            placeholder="Buscar servicio, médico o especialidad…  (tecla / para buscar)"
            className="w-full rounded-xl border border-slate-300 py-3 pl-10 pr-3 text-base outline-none focus:border-[color:var(--color-primary)] focus:ring-2 focus:ring-[color:var(--color-primary-light)]"
            autoFocus
          />
        </div>
        <div className="mt-3 flex flex-wrap gap-2" role="tablist" aria-label="Tipo de servicio">
          {CATEGORIAS.map((c) => {
            const activa = categoria === c.id;
            return (
              <button
                key={c.id}
                type="button"
                role="tab"
                aria-selected={activa}
                onClick={() => setCategoria(c.id)}
                className={`inline-flex items-center gap-1.5 rounded-full border px-3.5 py-1.5 text-sm font-semibold transition-colors ${activa ? "border-transparent text-white" : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50"}`}
                style={activa ? { backgroundColor: "var(--color-primary)" } : undefined}
              >
                <span aria-hidden="true">{c.icono}</span>
                {c.etiqueta}
                <span className={`rounded-full px-1.5 text-xs ${activa ? "bg-white/25" : "bg-slate-100 text-slate-500"}`}>{conteoCategoria[c.id] || 0}</span>
              </button>
            );
          })}
        </div>

        <div className="mt-3 divide-y divide-slate-100 overflow-y-auto rounded-xl border border-slate-200" style={{ maxHeight: "52vh" }}>
          {cargando && <div className="p-6 text-center text-sm text-slate-500">Cargando servicios…</div>}
          {!cargando && errorCarga && <div className="p-6 text-center text-sm text-red-600">{errorCarga}</div>}
          {!cargando && !errorCarga && resultados.length === 0 && (
            <div className="p-6 text-center text-sm text-slate-500">No hay servicios que coincidan con la búsqueda.</div>
          )}
          {resultados.map((fila) => {
            const t = fila.tarifa;
            const contrato = cubiertoPorContrato(fila.tipo, t);
            const medicoTxt = medicoDe(t);
            const enCar = Number(enCarrito[`${fila.tipo}:${Number(t.id)}`] || 0);
            const ocupado = agregando === fila.clave;
            return (
              <div key={fila.clave} className="flex flex-wrap items-center gap-3 px-3 py-2.5 hover:bg-slate-50">
                {Number(t.medico_id || 0) > 0 && (
                  <AvatarMedico medico={medicos.find((x) => Number(x.id) === Number(t.medico_id))} nombre={medicoTxt} tamano={40} />
                )}
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="rounded-md bg-slate-100 px-1.5 py-0.5 text-[11px] font-semibold uppercase tracking-wide text-slate-500">{ETIQUETA_TIPO[fila.tipo]}</span>
                    <span className="font-semibold text-slate-900">{t.descripcion || t.nombre}</span>
                    {contrato && <span className="rounded-md bg-emerald-100 px-1.5 py-0.5 text-[11px] font-semibold text-emerald-700">Cubierto por contrato</span>}
                    {enCar > 0 && <span className="rounded-md bg-indigo-100 px-1.5 py-0.5 text-[11px] font-semibold text-indigo-700">En carrito ×{enCar}</span>}
                  </div>
                  {medicoTxt ? (
                    <div className="text-xs text-slate-500">{medicoTxt}{t.especialidad ? ` · ${t.especialidad}` : ""}</div>
                  ) : fila.tipo !== "consulta" && t.medico_general ? (
                    <SelectorMedicoTarifaGeneral tarifa={t} medicos={medicos} onChange={elegirMedico} opcional />
                  ) : null}
                  {medicoTxt && fila.tipo !== "consulta" && t.medico_general && (
                    <SelectorMedicoTarifaGeneral tarifa={t} medicos={medicos} onChange={elegirMedico} opcional />
                  )}
                </div>
                <div className="w-24 text-right text-sm font-bold text-slate-900">{contrato ? <span className="text-emerald-700">Sin costo</span> : soles(precioDe(fila.tipo, t))}</div>
                <button
                  type="button"
                  onClick={() => agregar(fila)}
                  disabled={Boolean(agregando)}
                  className="inline-flex min-w-[104px] items-center justify-center gap-1 rounded-lg px-3 py-2 text-sm font-semibold text-white transition-opacity disabled:opacity-50"
                  style={{ backgroundColor: "var(--color-primary)" }}
                >
                  {ocupado ? "Agregando…" : "+ Agregar"}
                </button>
              </div>
            );
          })}
        </div>
      </section>

      {/* Otros servicios */}
      <section className="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
        <div className="mb-2 text-sm font-semibold text-slate-700">Otros servicios</div>
        <div className="grid grid-cols-2 gap-2 md:grid-cols-4">
          {OTROS_SERVICIOS.map((o) => (
            <button
              key={o.id}
              type="button"
              onClick={() => abrirServicioClasico(o.ruta)}
              className="flex items-center justify-center gap-2 rounded-xl border border-slate-300 bg-white px-3 py-3 text-sm font-semibold text-slate-700 hover:bg-slate-50"
            >
              <span aria-hidden="true">{o.icono}</span>
              {o.etiqueta}
            </button>
          ))}
        </div>
        <p className="mt-2 text-xs text-slate-500">Estos servicios se agregan desde su pantalla; el carrito se conserva al volver.</p>
      </section>

      {asistenteAbierto && (
        <AsistenteAtencion
          inicio={inicio}
          modoReserva={modoReserva}
          onReservar={reservarDesdeAsistente}
          nombrePaciente={nombrePaciente}
          pacienteId={pacienteId}
          consultas={consultasCatalogo}
          catalogoServicios={serviciosCatalogo}
          medicoDe={medicoDe}
          precioDe={precioDe}
          cubiertoPorContrato={cubiertoPorContrato}
          cartCount={cartCount}
          onAgregarConsulta={(fila, opciones) => agregarDesdeAsistente(() => agregarConsulta(fila, opciones))}
          onAgregarServicios={(filas, opciones) => agregarDesdeAsistente(() => agregarServiciosAgendables(filas, opciones))}
          cartReferencia={getReferenceHorarioFromCart(cart?.items)}
          examenesLab={examenesLab}
          rankingLab={rankingLab}
          precioExamen={(ex) => (String(coberturas[`laboratorio:${Number(ex.id)}`]?.origen_cobro || "") === "contrato" ? 0 : Number(ex.precio_publico || 0))}
          examenCubierto={(ex) => String(coberturas[`laboratorio:${Number(ex.id)}`]?.origen_cobro || "") === "contrato"}
          onAgregarLaboratorio={(lista) => agregarDesdeAsistente(() => agregarLaboratorio(lista))}
          medicosLista={medicos}
          buscarMedicamentos={buscarMedicamentos}
          onAgregarFarmacia={(lista) => agregarDesdeAsistente(() => agregarFarmacia(lista))}
          cargarPaquetes={cargarPaquetes}
          onAgregarPaquete={(row, medicoId) => agregarDesdeAsistente(() => agregarPaquete(row, medicoId))}
          onAbrirServicioClasico={(ruta) => { setAsistenteAbierto(false); abrirServicioClasico(ruta); }}
          onVerCarrito={() => { setAsistenteAbierto(false); window.dispatchEvent(new CustomEvent(EVENTO_ABRIR_CARRITO)); }}
          onCerrar={() => { setAsistenteAbierto(false); if (modoReserva) navigate(inicio?.volverA || "/recordatorios-citas"); }}
        />
      )}

      {cartCount === 0 && (
        <p className="text-center text-sm text-slate-500">Agrega servicios y el carrito aparecerá a la derecha para registrar y cobrar.</p>
      )}
    </div>
  );
}
