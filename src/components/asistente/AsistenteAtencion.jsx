import { useCallback, useEffect, useMemo, useRef, useState } from "react";
import Swal from "sweetalert2";
import { BASE_URL, getCachedOrdenLlegada } from "../../config/config";
import { authFetch } from "../../utils/apiClient";
import { decidirTipoConsulta, horasVigentes, opcionesDia, ordenarMedicos, pasosConsulta, sumarDias, validarDerivacion } from "../../utils/asistenteAtencion";
import { getLimaDate, getLimaTime, normalizeHourHm } from "../../utils/dateTime";
import { primeraHoraLibreDesde, sumarMinutosHm } from "../../utils/horaRapida";
import { opcionesHoraServicios } from "../../utils/horasServicios";
import { esTarifaGeneral, filaConMedico, medicosElegiblesParaServicio } from "../../utils/medicoServicio";
import { coincideEspecialidad, especialidadesDeMedicos, ordenarPorTurno, resumenTurno } from "../../utils/medicosDeTurno";
import { getPackageServiceBadges } from "../../utils/paquetesCotizacion";
import AvatarMedico from "../medico/AvatarMedico";
import AvatarPaciente from "../paciente/AvatarPaciente";
import useMedicosPorId from "../../hooks/useMedicosPorId";
import useHorarioClinica from "../../hooks/useHorarioClinica";
import { horarioDelDia, horasReferencia } from "../../utils/horarioAtencion";
import MiniaturaMedicamento from "../comunes/MiniaturaMedicamento";
import { precioLineaCarritoFarmacia } from "../../utils/farmaciaCarrito";
import { cantidadMaxima, precioVentaUnidad, presentacionInicial, stockDe, unidadesPorCajaDe } from "../../utils/farmaciaVenta";
import { paqueteUsaMedicoPaquete } from "../../utils/paqueteMedico";

// Asistente de atención: el sistema pregunta una sola cosa a la vez, con botones grandes.
// No registra nada por su cuenta: cada "Agregar" usa las mismas funciones y validaciones de la Mesa (agenda, cruces, carrito).

const ESTILO = `
@keyframes asistentePaso { from { opacity: 0; transform: translateY(8px); } to { opacity: 1; transform: none; } }
.asistente-paso { animation: asistentePaso .18s ease-out; }
`;

const SERVICIOS = [
  { id: "ecografia", etiqueta: "Ecografía", icono: "🩺" },
  { id: "rayosx", etiqueta: "Rayos X", icono: "🩻" },
  { id: "procedimiento", etiqueta: "Procedimiento", icono: "🛠️" },
  { id: "operacion", etiqueta: "Operaciones", icono: "🩼" },
  { id: "laboratorio", etiqueta: "Laboratorio", icono: "🧪" },
  { id: "paquetes", etiqueta: "Paquetes / Perfiles", icono: "📦" },
  { id: "farmacia", etiqueta: "Farmacia", icono: "💊" },
];
const OTROS = [
];
// Servicios que ocupan la agenda de un médico (los atiende un médico a una hora): imagenología, procedimientos y operaciones.
const TIPOS_AGENDABLES = new Set(["ecografia", "rayosx", "procedimiento", "operacion"]);
const esAgendable = (f) => TIPOS_AGENDABLES.has(f?.tipo) && Number(f?.tarifa?.medico_id || 0) > 0;

const norm = (v) => String(v ?? "").toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "").trim();
const soles = (n) => `S/ ${Number(n || 0).toFixed(2)}`;
const etiquetaFecha = (fecha, hoy) => {
  if (fecha === hoy) return "Hoy";
  const [y, m, d] = String(fecha).split("-");
  return y ? `${d}/${m}/${y}` : "";
};

function Opcion({ numero, titulo, detalle, derecha, onClick, destacada = false, deshabilitada = false, icono = null }) {
  return (
    <button
      type="button"
      onClick={onClick}
      disabled={deshabilitada}
      className={`group flex w-full items-center gap-3 rounded-2xl border px-4 py-3.5 text-left transition-colors disabled:opacity-50 ${destacada ? "border-transparent text-white" : "border-slate-300 bg-white hover:border-slate-400 hover:bg-slate-50"}`}
      style={destacada ? { backgroundColor: "var(--color-primary)" } : undefined}
    >
      {numero ? (
        <span className={`flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs font-bold ${destacada ? "bg-white/25" : "bg-slate-100 text-slate-500"}`}>{numero}</span>
      ) : null}
      {icono}
      <span className="min-w-0 flex-1">
        <span className="block truncate text-lg font-semibold">{titulo}</span>
        {detalle ? <span className={`block truncate text-sm ${destacada ? "text-white/85" : "text-slate-500"}`}>{detalle}</span> : null}
      </span>
      {derecha ? <span className="shrink-0 text-base font-bold">{derecha}</span> : null}
    </button>
  );
}

export default function AsistenteAtencion({
  nombrePaciente,
  pacienteId,
  consultas,
  catalogoServicios,
  medicoDe,
  precioDe,
  cubiertoPorContrato,
  cartCount,
  onAgregarConsulta,
  onAgregarServicios,
  examenesLab = [],
  rankingLab = [],
  precioExamen = () => 0,
  examenCubierto = () => false,
  onAgregarLaboratorio,
  medicosLista = [],
  cargarPaquetes,
  onAgregarPaquete,
  buscarMedicamentos,
  onAgregarFarmacia,
  onAbrirServicioClasico,
  onVerCarrito,
  inicio = null,
  cartReferencia = null, // { fecha, hora } de la atención que ya está en el carrito (si hay)
  modoReserva = false,
  onReservar,
  onCerrar,
}) {
  const hoy = getLimaDate();
  const ordenLlegada = getCachedOrdenLlegada();
  const primerNombre = String(nombrePaciente || "").trim().split(/\s+/)[0] || "el paciente";
  const medicosPorId = useMedicosPorId();
  const horarioClinica = useHorarioClinica();
  // Horas de referencia (sin turno) según el horario de atención de la clínica para ese día.
  const horasSinTurnoDe = (ymd) => horasReferencia(horarioDelDia(horarioClinica, ymd));
  const avatarDe = (medicoId, nombre = "", tamano = 44) => {
    const id = Number(medicoId || 0);
    return id > 0 ? <AvatarMedico medico={medicosPorId[id]} nombre={nombre} tamano={tamano} /> : null;
  };

  const [paso, setPaso] = useState(() => (inicio || modoReserva ? "medico" : "que"));
  const [rama, setRama] = useState(() => (inicio || modoReserva ? "consulta" : ""));
  const [canal, setCanal] = useState("whatsapp");
  const inicioAplicadoRef = useRef({ medico: false, fecha: false });
  const [medicoId, setMedicoId] = useState(0);
  const [fila, setFila] = useState(null);
  const [fecha, setFecha] = useState("");
  const [hora, setHora] = useState("");
  const [tipoConsulta, setTipoConsulta] = useState("");
  const [mensaje, setMensaje] = useState("");
  const [busquedaMedico, setBusquedaMedico] = useState("");
  const [tipoServicio, setTipoServicio] = useState("");
  const [busquedaServicio, setBusquedaServicio] = useState("");
  const [seleccionServ, setSeleccionServ] = useState({}); // { [clave]: fila }
  const [ranking, setRanking] = useState({});
  const [deTurno, setDeTurno] = useState({}); // médicos con horario cargado para la fecha: { [id]: bloques[] }
  const [espFiltro, setEspFiltro] = useState(""); // ficha de especialidad elegida en la lista de médicos
  const [porServicio, setPorServicio] = useState({}); // médicos más usados por tipo de servicio
  const [medicoServ, setMedicoServ] = useState({}); // { [clave del servicio]: id del médico elegido (tarifa general) }
  const [verTodosMedicos, setVerTodosMedicos] = useState({});
  const [buscarMedicoServ, setBuscarMedicoServ] = useState("");
  const [atendidoAntes, setAtendidoAntes] = useState([]);
  const [horarios, setHorarios] = useState(null); // { clave, cargando, disponibles, ocupadas }
  const [rapido, setRapido] = useState(null); // camino de un clic
  const [ocupado, setOcupado] = useState(false);
  const [fechaManual, setFechaManual] = useState(false);
  const [fechaBorrador, setFechaBorrador] = useState(""); // fecha escrita a mano: se usa al confirmar, no mientras se teclea el año
  const [svcFecha, setSvcFecha] = useState("");
  const [svcDatos, setSvcDatos] = useState({ cargando: false, porMedico: {} });
  const [horaBorrador, setHoraBorrador] = useState(""); // hora escrita a mano: se usa al confirmar, no al primer dígito de los minutos
  const [seleccionLab, setSeleccionLab] = useState({}); // { [examenId]: { derivado, laboratorio, tipo, valor } }
  const [busquedaLab, setBusquedaLab] = useState("");
  const [categoriaLab, setCategoriaLab] = useState("");
  const [paquetes, setPaquetes] = useState([]);
  const [cargandoPaq, setCargandoPaq] = useState(false);
  const [errorPaq, setErrorPaq] = useState("");
  const [busquedaPaq, setBusquedaPaq] = useState("");
  const [paqueteElegido, setPaqueteElegido] = useState(null);
  const [medsFarm, setMedsFarm] = useState([]);
  const [cargandoFarm, setCargandoFarm] = useState(false);
  const [errorFarm, setErrorFarm] = useState("");
  const [busquedaFarm, setBusquedaFarm] = useState("");
  const [seleccionFarm, setSeleccionFarm] = useState({}); // { [id]: { med, presentacion, cantidad } }
  const opcionesRef = useRef([]);
  const buscadorLabRef = useRef(null);
  const buscadorServRef = useRef(null);
  const buscadorFarmRef = useRef(null);
  const horariosCacheRef = useRef(new Map());

  // Ranking de médicos (ayuda: si falla, se ordena por nombre).
  useEffect(() => {
    let cancelado = false;
    authFetch(`${BASE_URL}api_mesa_ranking.php?paciente_id=${Number(pacienteId || 0)}`, { credentials: "include", cache: "no-store" })
      .then((r) => r.json())
      .then((d) => {
        if (cancelado || !d?.success) return;
        setRanking(d.ranking || {});
        setPorServicio(d.por_servicio || {});
        setAtendidoAntes(Array.isArray(d.atendido_antes) ? d.atendido_antes : []);
      })
      .catch(() => {});
    return () => { cancelado = true; };
  }, [pacienteId]);

  // Médicos de turno (con horario cargado) para el día de la atención: hoy, o el día con el que se abrió el asistente.
  const fechaTurno = inicio?.fecha && inicio.fecha >= hoy ? inicio.fecha : hoy;
  useEffect(() => {
    let cancelado = false;
    authFetch(`${BASE_URL}api_medicos_de_turno.php?fecha=${encodeURIComponent(fechaTurno)}`, { credentials: "include", cache: "no-store" })
      .then((r) => r.json())
      .then((d) => { if (!cancelado && d?.success) setDeTurno(d.medicos || {}); })
      .catch(() => {});
    return () => { cancelado = true; };
  }, [fechaTurno]);

  const consultarHorarios = useCallback(async (mid, dia) => {
    const clave = `${mid}|${dia}`;
    if (horariosCacheRef.current.has(clave)) return horariosCacheRef.current.get(clave);
    let datos = { disponibles: [], ocupadas: [] };
    try {
      const r = await authFetch(`${BASE_URL}api_horarios_disponibles.php?medico_id=${mid}&fecha=${encodeURIComponent(dia)}`, { credentials: "include", cache: "no-store" });
      const d = await r.json();
      if (d?.success) {
        datos = {
          disponibles: (d.horarios_disponibles || []).map((h) => normalizeHourHm(h?.hora)).filter(Boolean),
          ocupadas: (Array.isArray(d.horarios_ocupados) ? d.horarios_ocupados : []).map((h) => normalizeHourHm(h)).filter(Boolean),
        };
      }
    } catch { /* sin horarios: se tratará como sin turnos */ }
    horariosCacheRef.current.set(clave, datos);
    return datos;
  }, []);

  // Médicos con consulta y sus consultas (tarifas).
  const medicos = useMemo(() => {
    const mapa = new Map();
    for (const f of consultas || []) {
      const id = Number(f.tarifa?.medico_id || 0);
      if (id <= 0) continue;
      if (!mapa.has(id)) mapa.set(id, { id, nombre: medicoDe(f.tarifa) || `Médico ${id}`, especialidad: f.tarifa?.medico_especialidad || f.tarifa?.especialidad || "", filas: [] });
      mapa.get(id).filas.push(f);
    }
    return Array.from(mapa.values());
  }, [consultas, medicoDe]);
  // Orden: los de turno primero; dentro de cada grupo, con quien ya se atendió el paciente, los más solicitados y por nombre.
  const medicosOrdenados = useMemo(() => ordenarPorTurno(ordenarMedicos(medicos, ranking, atendidoAntes), deTurno).lista, [medicos, ranking, atendidoAntes, deTurno]);
  const hayMedicosDeTurno = useMemo(() => medicosOrdenados.some((m) => (deTurno[m.id] || []).length > 0), [medicosOrdenados, deTurno]);
  const medicoActual = medicos.find((m) => m.id === Number(medicoId)) || null;

  // Camino de un clic: el médico principal con una sola consulta y su próxima hora de hoy.
  useEffect(() => {
    if (paso !== "medico" || medicosOrdenados.length === 0) { setRapido(null); return undefined; }
    const m = medicosOrdenados[0];
    if (m.filas.length !== 1) { setRapido(null); return undefined; }
    let cancelado = false;
    (async () => {
      const datos = await consultarHorarios(m.id, hoy);
      if (cancelado) return;
      const ahora = String(getLimaTime() || "").slice(0, 5);
      const decision = decidirTipoConsulta({ fecha: hoy, hoy, hayTurnos: datos.disponibles.length > 0, ordenLlegada });
      if (decision.tipo === "programada") {
        const primera = horasVigentes(datos.disponibles, true, ahora)[0];
        setRapido(primera ? { medico: m, fila: m.filas[0], tipo: "programada", hora: primera } : null);
      } else if (decision.tipo === "espontanea") {
        setRapido({ medico: m, fila: m.filas[0], tipo: "espontanea", hora: primeraHoraLibreDesde(ahora, ordenLlegada ? [] : datos.ocupadas) });
      } else {
        setRapido(null);
      }
    })();
    return () => { cancelado = true; };
  }, [paso, medicosOrdenados, consultarHorarios, hoy, ordenLlegada]);

  // Horarios del médico para el día elegido (pasos hora y confirmar).
  useEffect(() => {
    if (!(medicoId > 0 && fecha) || !["hora", "confirmar"].includes(paso)) return undefined;
    const clave = `${medicoId}|${fecha}`;
    let cancelado = false;
    setHorarios({ clave, cargando: true, disponibles: [], ocupadas: [] });
    consultarHorarios(medicoId, fecha).then((datos) => { if (!cancelado) setHorarios({ clave, cargando: false, ...datos }); });
    return () => { cancelado = true; };
  }, [medicoId, fecha, paso, consultarHorarios]);

  const hayTurnos = (horarios?.disponibles || []).length > 0;
  const decision = useMemo(() => {
    if (!fecha || !horarios || horarios.cargando) return null;
    return decidirTipoConsulta({ fecha, hoy, hayTurnos, ordenLlegada });
  }, [fecha, hoy, hayTurnos, ordenLlegada, horarios]);
  const ahoraHm = String(getLimaTime() || "").slice(0, 5);
  const horasLibres = useMemo(() => horasVigentes(horarios?.disponibles || [], fecha === hoy, ahoraHm), [horarios, fecha, hoy, ahoraHm]);

  // Si el día es espontáneo (hoy sin turnos u orden de llegada), la hora es el momento actual y se pasa a confirmar.
  useEffect(() => {
    if (paso !== "hora" || !decision || decision.tipo !== "espontanea" || tipoConsulta === "programada") return;
    setTipoConsulta("espontanea");
    setHora(primeraHoraLibreDesde(ahoraHm, ordenLlegada ? [] : horarios?.ocupadas || []));
    setPaso("confirmar");
  }, [paso, decision, tipoConsulta, ahoraHm, ordenLlegada, horarios]);

  const reiniciarDesde = (desde) => {
    if (desde === "que") { setRama(""); }
    if (["que", "medico"].includes(desde)) { setMedicoId(0); setFila(null); }
    if (["que", "medico", "tipo"].includes(desde)) { setFecha(""); setFechaManual(false); setFechaBorrador(""); }
    setHora("");
    setHoraBorrador("");
    setTipoConsulta("");
    setMensaje("");
  };

  const irA = (destinoPedido) => {
    const destino = modoReserva && destinoPedido === "que" ? "medico" : destinoPedido;
    if (destino === "que") reiniciarDesde("que");
    else if (destino === "medico") reiniciarDesde("medico");
    else if (destino === "tipo") reiniciarDesde("tipo");
    else if (destino === "cuando") { setHora(""); setTipoConsulta(""); }
    setPaso(destino);
  };

  const hayRespuestas = Boolean(rama && paso !== "mas");
  const cerrar = async () => {
    if (hayRespuestas && (medicoId > 0 || fila)) {
      const r = await Swal.fire({ icon: "question", title: "¿Cerrar el asistente?", text: "Se perderán las respuestas de esta consulta.", showCancelButton: true, confirmButtonText: "Cerrar", cancelButtonText: "Seguir" });
      if (!r.isConfirmed) return;
    }
    onCerrar();
  };

  const atras = () => {
    if (paso === "que" || paso === "mas" || (modoReserva && paso === "medico")) { cerrar(); return; }
    if (paso === "laboratorio" || paso === "paquete" || paso === "farmacia") { irA("mas"); return; }
    if (paso === "svcMisma" || paso === "svcCuando") { setPaso("servicio"); return; }
    if (paso === "svcHora") { setPaso("svcCuando"); return; }
    if (paso === "medicoPaquete") { setPaso("paquete"); return; }
    if (paso === "medico" || paso === "servicio") { irA(paso === "servicio" ? "mas" : "que"); return; }
    if (paso === "tipo") { irA("medico"); return; }
    if (paso === "cuando") { irA(medicoActual && medicoActual.filas.length > 1 ? "tipo" : "medico"); return; }
    if (paso === "hora") { irA("cuando"); return; }
    if (paso === "confirmar") { setPaso(tipoConsulta === "programada" || tipoConsulta === "reservada_sin_turno" ? "hora" : "cuando"); return; }
  };

  // Teclado: 1-9 eligen la opción visible, Esc retrocede.
  useEffect(() => {
    const onKey = (e) => {
      const tag = String(e.target?.tagName || "").toLowerCase();
      if (e.key === "Escape") { e.preventDefault(); atras(); return; }
      if (["input", "textarea", "select"].includes(tag)) return;
      if (/^[1-9]$/.test(e.key)) {
        const accion = opcionesRef.current[Number(e.key) - 1];
        if (typeof accion === "function") { e.preventDefault(); accion(); }
      }
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  });

  // Paquetes y perfiles: se buscan en el servidor mientras se escribe.
  useEffect(() => {
    if (paso !== "paquete" || typeof cargarPaquetes !== "function") return undefined;
    let cancelado = false;
    setCargandoPaq(true);
    const id = window.setTimeout(() => {
      cargarPaquetes(busquedaPaq)
        .then((rows) => { if (!cancelado) { setPaquetes(rows); setErrorPaq(""); } })
        .catch((e) => { if (!cancelado) { setPaquetes([]); setErrorPaq(e?.message || "No se pudo cargar"); } })
        .finally(() => { if (!cancelado) setCargandoPaq(false); });
    }, 250);
    return () => { cancelado = true; window.clearTimeout(id); };
  }, [paso, busquedaPaq, cargarPaquetes]);

  // Medicamentos: se buscan en el servidor mientras se escribe.
  useEffect(() => {
    if (paso !== "farmacia" || typeof buscarMedicamentos !== "function") return undefined;
    let cancelado = false;
    setCargandoFarm(true);
    const id = window.setTimeout(() => {
      buscarMedicamentos(busquedaFarm)
        .then((lista) => { if (!cancelado) { setMedsFarm(lista); setErrorFarm(""); } })
        .catch(() => { if (!cancelado) { setMedsFarm([]); setErrorFarm("No se pudo cargar los medicamentos."); } })
        .finally(() => { if (!cancelado) setCargandoFarm(false); });
    }, 250);
    return () => { cancelado = true; window.clearTimeout(id); };
  }, [paso, busquedaFarm, buscarMedicamentos]);

  // Horarios de los médicos de los servicios elegidos para el día escogido.
  useEffect(() => {
    if (paso !== "svcHora" || !svcFecha) return undefined;
    const ids = Array.from(new Set(filasEfectivas().filter(esAgendable).map((f) => Number(f.tarifa.medico_id))));
    let cancelado = false;
    setSvcDatos({ cargando: true, porMedico: {} });
    Promise.all(ids.map(async (id) => [id, await consultarHorarios(id, svcFecha)])).then((pares) => {
      if (!cancelado) setSvcDatos({ cargando: false, porMedico: Object.fromEntries(pares) });
    });
    return () => { cancelado = true; };
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [paso, svcFecha, seleccionServ, medicoServ, consultarHorarios]);

  // ---- Acciones -----------------------------------------------------------------------------------------------------------
  const elegirMedico = (m) => {
    setMedicoId(m.id);
    setHora(""); setTipoConsulta(""); setFecha(""); setFechaManual(false);
    if (m.filas.length === 1) { setFila(m.filas[0]); setPaso("cuando"); }
    else { setFila(null); setPaso("tipo"); }
  };
  const elegirFecha = (dia) => { setFecha(dia); setHora(""); setTipoConsulta(""); setPaso("hora"); };
  const elegirHoraTurno = (h) => { setTipoConsulta("programada"); setHora(h); setPaso("confirmar"); };
  // Sin turno: hoy y hora ya llegada (o sin hora) = espontánea; hora posterior o otro día = reservada sin turno (hora de referencia).
  const tipoSinTurno = (f, h) => (f === hoy && (!h || h <= ahoraHm) ? "espontanea" : "reservada_sin_turno");
  const elegirSinTurno = (h) => {
    const esHoy = fecha === hoy;
    const hh = h || (esHoy ? primeraHoraLibreDesde(ahoraHm, ordenLlegada ? [] : horarios?.ocupadas || []) : horarioDelDia(horarioClinica, fecha).inicio);
    setTipoConsulta(tipoSinTurno(fecha, h ? hh : ""));
    setHora(hh);
    setPaso("confirmar");
  };
  // Cambiar la hora desde la confirmación (atención sin turno): nunca bloquea.
  const cambiarHoraConfirmacion = (h) => {
    if (!/^\d{2}:\d{2}$/.test(h)) return;
    setHora(h);
    setTipoConsulta(tipoSinTurno(fecha, h));
    setHoraBorrador("");
  };

  // Hora escrita a mano: si coincide con un turno libre se programa; si no, se atiende/reserva sin turno. Nunca bloquea.
  const usarHoraManual = (h) => { if (horasLibres.includes(h)) elegirHoraTurno(h); else elegirSinTurno(h); };

  const buscarProximoDia = async () => {
    if (!medicoId) return;
    setOcupado(true);
    const dias = Array.from({ length: 14 }, (_, i) => sumarDias(hoy, i + 1));
    const resultados = await Promise.all(dias.map((d) => consultarHorarios(medicoId, d).then((x) => [d, x])));
    setOcupado(false);
    const encontrado = resultados.find(([, x]) => x.disponibles.length > 0);
    if (encontrado) elegirFecha(encontrado[0]);
    else Swal.fire({ icon: "info", title: "Sin turnos próximos", text: "El médico no tiene turnos en los próximos 14 días. Puedes reservar sin turno." });
  };

  const agregarConsultaActual = async () => {
    if (!fila || !tipoConsulta || !hora || ocupado) return;
    setOcupado(true);
    try {
      const ok = await onAgregarConsulta(fila, { fecha, hora, tipoConsulta });
      if (ok) {
        setMensaje(`Consulta con ${medicoActual?.nombre || "el médico"} agregada (${etiquetaFecha(fecha, hoy)} ${hora})`);
        reiniciarDesde("que");
        setRama("consulta");
        setPaso("mas");
      }
    } finally { setOcupado(false); }
  };

  // Reservar una cita: no usa el carrito; continúa en "Agendar consulta" con médico, día, hora y canal ya elegidos.
  const reservarActual = () => {
    if (!fila || !tipoConsulta || !hora || ocupado) return;
    onReservar?.({ fila, fecha, hora, tipoConsulta, canal });
  };

  // Al abrir con un médico y/o un día ya elegidos (desde Recordatorios o la Agenda), el asistente salta esos pasos.
  useEffect(() => {
    if (!inicio?.medicoId || inicioAplicadoRef.current.medico || paso !== "medico") return;
    const m = medicos.find((x) => x.id === Number(inicio.medicoId));
    if (!m) return;
    inicioAplicadoRef.current.medico = true;
    elegirMedico(m);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [inicio, medicos, paso]);
  useEffect(() => {
    if (!inicio?.fecha || inicioAplicadoRef.current.fecha || paso !== "cuando" || inicio.fecha < hoy) return;
    inicioAplicadoRef.current.fecha = true;
    elegirFecha(inicio.fecha);
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [inicio, paso, hoy]);

  const agregarRapido = async () => {
    if (!rapido || ocupado) return;
    setOcupado(true);
    try {
      const ok = await onAgregarConsulta(rapido.fila, { fecha: hoy, hora: rapido.hora, tipoConsulta: rapido.tipo });
      if (ok) {
        setMensaje(`Consulta con ${rapido.medico.nombre} agregada (Hoy ${rapido.hora})`);
        setRama("consulta");
        setPaso("mas");
      }
    } finally { setOcupado(false); }
  };

  // Ecografía, rayos X y procedimientos: se eligen varios (como en laboratorio) y se agregan juntos.
  const elegirServicioYSeguir = (f) => {
    setSeleccionServ((prev) => (prev[f.clave] ? prev : { ...prev, [f.clave]: f }));
    setBusquedaServicio("");
    window.setTimeout(() => buscadorServRef.current?.focus(), 0);
  };
  const quitarServicio = (clave) => {
    setSeleccionServ((prev) => {
      const sig = { ...prev };
      delete sig[clave];
      return sig;
    });
    setMedicoServ((prev) => { const sig = { ...prev }; delete sig[clave]; return sig; });
  };
  // Servicios elegidos con el médico que se les asignó al cotizar (tarifa general); sin elección, igual que la fila original.
  const filasEfectivas = () => Object.values(seleccionServ).map((f) => filaConMedico(f, medicoServ[f.clave]));
  const elegirMedicoDeServicio = (clave, medicoId) => setMedicoServ((prev) => ({ ...prev, [clave]: Number(medicoId) || 0 }));

  // Agrega los servicios elegidos. `opciones` = { fecha, hora } cuando se eligió el día y la hora; sin ellas se hereda la atención del carrito.
  const confirmarServicios = async (opciones) => {
    const filas = filasEfectivas();
    if (filas.length === 0 || ocupado) return;
    setOcupado(true);
    try {
      const ok = await onAgregarServicios(filas, opciones);
      if (ok) {
        setMensaje(filas.length === 1 ? `${filas[0].tarifa.descripcion || filas[0].tarifa.nombre} agregado` : `${filas.length} servicios agregados`);
        setSeleccionServ({});
        setMedicoServ({});
        setVerTodosMedicos({});
        setBusquedaServicio("");
        setSvcFecha("");
        setHoraBorrador("");
        setPaso("mas");
      }
    } finally { setOcupado(false); }
  };

  // Con servicios de un médico (imagenología, procedimientos, operaciones) se pregunta "¿Para cuándo?" igual que en la consulta.
  const agregarServiciosElegidos = () => {
    const filas = filasEfectivas();
    if (filas.length === 0 || ocupado) return;
    if (!filas.some(esAgendable)) { confirmarServicios(null); return; }
    setHoraBorrador("");
    setPaso(cartReferencia?.fecha && cartReferencia?.hora ? "svcMisma" : "svcCuando");
  };
  const elegirFechaSvc = (dia) => { setSvcFecha(dia); setHoraBorrador(""); setPaso("svcHora"); };

  const elegirPaquete = async (row) => {
    if (ocupado) return;
    if (paqueteUsaMedicoPaquete(row)) { setPaqueteElegido(row); setPaso("medicoPaquete"); return; }
    await agregarPaqueteConMedico(row, 0);
  };
  const agregarPaqueteConMedico = async (row, medicoId) => {
    setOcupado(true);
    try {
      const ok = await onAgregarPaquete(row, medicoId);
      if (ok) {
        setMensaje(`${row.nombre} agregado`);
        setPaqueteElegido(null);
        setBusquedaPaq("");
        setPaso("mas");
      }
    } finally { setOcupado(false); }
  };

  // Farmacia: se eligen varios medicamentos, cada uno por unidad o por caja, con tope de stock.
  const elegirMedicamentoYSeguir = (med) => {
    const presentacion = presentacionInicial(med);
    if (!presentacion) return; // sin stock
    setSeleccionFarm((prev) => (prev[med.id] ? prev : { ...prev, [med.id]: { med, presentacion, cantidad: 1 } }));
    setBusquedaFarm("");
    window.setTimeout(() => buscadorFarmRef.current?.focus(), 0);
  };
  const quitarMedicamento = (id) => setSeleccionFarm((prev) => {
    const sig = { ...prev };
    delete sig[id];
    return sig;
  });
  const cambiarPresentacionFarm = (id, presentacion) => setSeleccionFarm((prev) => {
    const actual = prev[id];
    if (!actual) return prev;
    const max = cantidadMaxima(actual.med, presentacion);
    if (max <= 0) return prev;
    return { ...prev, [id]: { ...actual, presentacion, cantidad: Math.max(1, Math.min(actual.cantidad, max)) } };
  });
  const cambiarCantidadFarm = (id, cantidad) => setSeleccionFarm((prev) => {
    const actual = prev[id];
    if (!actual) return prev;
    const max = cantidadMaxima(actual.med, actual.presentacion);
    const n = Math.max(1, Math.min(Math.floor(Number(cantidad) || 1), max));
    return { ...prev, [id]: { ...actual, cantidad: n } };
  });
  const agregarMedicamentos = async () => {
    const lista = Object.values(seleccionFarm);
    if (lista.length === 0 || ocupado) return;
    setOcupado(true);
    try {
      const ok = await onAgregarFarmacia(lista);
      if (ok) {
        setMensaje(`${lista.length} medicamento(s) agregado(s)`);
        setSeleccionFarm({});
        setBusquedaFarm("");
        setPaso("mas");
      }
    } finally { setOcupado(false); }
  };

  const abrirServicio = (s) => {
    if (s.id === "laboratorio") { setPaso("laboratorio"); return; }
    if (s.id === "paquetes") { setPaso("paquete"); return; }
    if (s.id === "farmacia") { setPaso("farmacia"); return; }
    setTipoServicio(s.id);
    setBusquedaServicio("");
    setSeleccionServ({});
    setMedicoServ({});
    setVerTodosMedicos({});
    setPaso("servicio");
  };

  // Al elegir un examen (clic o Enter) se limpia la búsqueda y el cursor vuelve al buscador para escribir el siguiente.
  const elegirExamenYSeguir = (ex) => {
    setSeleccionLab((prev) => (prev[ex.id] ? prev : { ...prev, [ex.id]: { derivado: false, laboratorio: "", tipo: "", valor: "" } }));
    setBusquedaLab("");
    window.setTimeout(() => buscadorLabRef.current?.focus(), 0);
  };

  const alternarExamen = (ex) => {
    setSeleccionLab((prev) => {
      const sig = { ...prev };
      if (sig[ex.id]) delete sig[ex.id];
      else sig[ex.id] = { derivado: false, laboratorio: "", tipo: "", valor: "" };
      return sig;
    });
  };
  const cambiarDerivacion = (id, cambios) => setSeleccionLab((prev) => ({ ...prev, [id]: { ...prev[id], ...cambios } }));

  const agregarExamenes = async () => {
    const ids = Object.keys(seleccionLab);
    if (ids.length === 0 || ocupado) return;
    const lista = ids.map((id) => ({ examen: examenesLab.find((e) => String(e.id) === String(id)), derivacion: seleccionLab[id] })).filter((x) => x.examen);
    for (const { examen, derivacion } of lista) {
      const error = validarDerivacion(derivacion, examen.nombre);
      if (error) { Swal.fire({ icon: "warning", title: "Falta un dato", text: error }); return; }
    }
    setOcupado(true);
    try {
      const ok = await onAgregarLaboratorio(lista);
      if (ok) {
        setMensaje(`${lista.length} examen(es) de laboratorio agregado(s)`);
        setSeleccionLab({});
        setBusquedaLab("");
        setPaso("mas");
      }
    } finally { setOcupado(false); }
  };

  // ---- Migas (respuestas ya dadas; cada una se puede tocar para cambiarla) -----------------------------------------------
  const migas = [];
  if (rama === "consulta" && paso !== "mas") {
    migas.push({ clave: "rama", texto: "Consulta", ir: () => irA("que") });
    if (medicoActual) migas.push({ clave: "medico", texto: medicoActual.nombre, ir: () => irA("medico") });
    if (fila && medicoActual && medicoActual.filas.length > 1) migas.push({ clave: "tipo", texto: fila.tarifa.descripcion, ir: () => irA("tipo") });
    if (fecha) migas.push({ clave: "fecha", texto: `${etiquetaFecha(fecha, hoy)}${hora ? ` · ${hora}` : ""}`, ir: () => irA("cuando") });
  }

  const pasosProgreso = pasosConsulta({ tarifasDelMedico: medicoActual?.filas.length || 0, pideHora: tipoConsulta !== "espontanea" });
  const indiceProgreso = Math.max(0, pasosProgreso.indexOf(paso));
  const mostrarProgreso = rama === "consulta" && pasosProgreso.includes(paso);

  // ---- Contenido de cada paso -------------------------------------------------------------------------------------------------
  const acciones = [];
  let titulo = "";
  let subtitulo = "";
  let contenido = null;
  let accionPie = null; // botón principal del paso: queda fijo abajo, siempre visible

  if (paso === "que") {
    titulo = `¿Qué necesita hoy ${primerNombre}?`;
    const irConsulta = () => { reiniciarDesde("que"); setRama("consulta"); setPaso("medico"); };
    const irServicio = () => { reiniciarDesde("que"); setRama("servicio"); setPaso("mas"); };
    acciones.push(irConsulta, irServicio);
    contenido = (
      <div className="grid gap-3 sm:grid-cols-2">
        <button type="button" onClick={irConsulta} className="rounded-2xl border border-slate-300 bg-white p-6 text-left hover:border-slate-400 hover:bg-slate-50">
          <div className="text-4xl" aria-hidden="true">👨‍⚕️</div>
          <div className="mt-3 text-xl font-bold text-slate-900"><span className="mr-2 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-500">1</span>Consulta médica</div>
          <div className="text-sm text-slate-500">Elegir médico, día y hora</div>
        </button>
        <button type="button" onClick={irServicio} className="rounded-2xl border border-slate-300 bg-white p-6 text-left hover:border-slate-400 hover:bg-slate-50">
          <div className="text-4xl" aria-hidden="true">🧪</div>
          <div className="mt-3 text-xl font-bold text-slate-900"><span className="mr-2 rounded-full bg-slate-100 px-2 py-0.5 text-xs text-slate-500">2</span>Servicio / Examen</div>
          <div className="text-sm text-slate-500">Ecografía, rayos X, laboratorio, farmacia…</div>
        </button>
      </div>
    );
  }

  if (paso === "medico") {
    titulo = "¿Con qué médico desea atenderse?";
    const especialidades = especialidadesDeMedicos(medicosOrdenados);
    const lista = medicosOrdenados
      .filter((m) => coincideEspecialidad(m, espFiltro))
      .filter((m) => {
        const q = norm(busquedaMedico);
        return !q || norm(`${m.nombre} ${m.especialidad}`).includes(q) || m.filas.some((f) => norm(f.tarifa.descripcion).includes(q));
      });
    const enTurno = (m) => (deTurno[m.id] || []).length > 0;
    const listaTurno = lista.filter(enTurno);
    const listaOtros = lista.filter((m) => !enTurno(m));
    const etiquetaDiaTurno = fechaTurno === hoy ? "hoy" : etiquetaFecha(fechaTurno, hoy);
    const hayRapido = Boolean(rapido) && !busquedaMedico && !modoReserva && !espFiltro;
    if (hayRapido) acciones.push(agregarRapido);
    lista.forEach((m) => acciones.push(() => elegirMedico(m)));
    const tarjeta = (m, i) => {
      const numero = (hayRapido ? 2 : 1) + i;
      const esAntes = atendidoAntes.includes(m.id);
      const esTop = Number(ranking?.[m.id] || 0) > 0 && i < 3 && !busquedaMedico && !hayMedicosDeTurno;
      const turno = resumenTurno(deTurno[m.id], ahoraHm);
      const marcaTurno = turno.ahora ? " · Atiende ahora" : (turno.texto ? ` · De turno ${turno.texto}` : "");
      return (
        <Opcion
          key={m.id}
          numero={numero <= 9 ? String(numero) : ""}
          icono={avatarDe(m.id, m.nombre, 44)}
          titulo={m.nombre}
          detalle={`${m.especialidad || "Medicina"}${marcaTurno}${esAntes ? " · Atendido antes" : esTop ? " · Más solicitado" : ""}`}
          onClick={() => elegirMedico(m)}
        />
      );
    };
    const encabezado = (texto) => <div className="pt-1 text-xs font-semibold uppercase tracking-wide text-slate-500">{texto}</div>;
    contenido = (
      <div className="space-y-3">
        {hayRapido && (
          <Opcion
            destacada
            numero="1"
            icono={avatarDe(rapido.medico.id, rapido.medico.nombre, 44)}
            titulo={`⚡ ${rapido.medico.nombre} · hoy ${rapido.hora}`}
            detalle={`${rapido.fila.tarifa.descripcion} · ${rapido.tipo === "programada" ? "próximo turno" : "atención sin turno"} · se agrega al carrito`}
            derecha={soles(precioDe("consulta", rapido.fila.tarifa))}
            onClick={agregarRapido}
            deshabilitada={ocupado}
          />
        )}
        {medicosOrdenados.length > 6 && (
          <input
            type="search"
            value={busquedaMedico}
            onChange={(e) => setBusquedaMedico(e.target.value)}
            placeholder="Buscar médico o especialidad…"
            className="w-full rounded-xl border border-slate-300 px-3 py-2.5 text-base"
            autoFocus
          />
        )}
        {especialidades.length > 1 && (
          <div className="flex flex-wrap gap-1.5" role="tablist" aria-label="Especialidad">
            {[{ clave: "", etiqueta: "Todas" }, ...especialidades].map((e) => {
              const activa = espFiltro === e.clave;
              return (
                <button key={e.clave || "todas"} type="button" role="tab" aria-selected={activa} onClick={() => setEspFiltro(e.clave)} className={`rounded-full border px-3 py-1 text-xs font-semibold ${activa ? "border-transparent text-white" : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50"}`} style={activa ? { backgroundColor: "var(--color-primary)" } : undefined}>
                  {e.etiqueta}{e.cantidad ? <span className={`ml-1 ${activa ? "text-white/80" : "text-slate-400"}`}>{e.cantidad}</span> : null}
                </button>
              );
            })}
          </div>
        )}
        {hayMedicosDeTurno && listaTurno.length > 0 && encabezado(`De turno ${etiquetaDiaTurno}`)}
        <div className="grid gap-2 sm:grid-cols-2">{listaTurno.map((m, i) => tarjeta(m, i))}</div>
        {hayMedicosDeTurno && listaTurno.length > 0 && listaOtros.length > 0 && encabezado("Otros médicos")}
        <div className="grid gap-2 sm:grid-cols-2">{listaOtros.map((m, i) => tarjeta(m, listaTurno.length + i))}</div>
        {lista.length === 0 && <div className="py-6 text-center text-sm text-slate-500">No hay médicos con consulta que coincidan.</div>}
      </div>
    );
  }

  if (paso === "tipo" && medicoActual) {
    titulo = `¿Qué tipo de consulta con ${medicoActual.nombre}?`;
    medicoActual.filas.forEach((f) => acciones.push(() => { setFila(f); setPaso("cuando"); }));
    contenido = (
      <div className="grid gap-2">
        {medicoActual.filas.map((f, i) => (
          <Opcion
            key={`${f.tarifa.id}-${i}`}
            numero={i < 9 ? String(i + 1) : ""}
            titulo={f.tarifa.descripcion}
            detalle={f.tarifa.especialidad || ""}
            derecha={cubiertoPorContrato("consulta", f.tarifa) ? "Sin costo" : soles(precioDe("consulta", f.tarifa))}
            onClick={() => { setFila(f); setPaso("cuando"); }}
          />
        ))}
      </div>
    );
  }

  if (paso === "cuando" && medicoActual) {
    titulo = "¿Para cuándo desea la cita?";
    const dias = opcionesDia(hoy);
    dias.forEach((d) => acciones.push(() => elegirFecha(d.fecha)));
    contenido = (
      <div className="space-y-3">
        <div className="grid gap-2 sm:grid-cols-3">
          {dias.map((d, i) => (
            <Opcion key={d.id} numero={String(i + 1)} titulo={d.etiqueta} detalle={etiquetaFecha(d.fecha, hoy) === "Hoy" ? "Ahora o el próximo turno" : etiquetaFecha(d.fecha, hoy)} onClick={() => elegirFecha(d.fecha)} />
          ))}
        </div>
        <div className="flex flex-wrap items-center gap-2">
          {!fechaManual ? (
            <button type="button" onClick={() => setFechaManual(true)} className="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">📅 Elegir fecha</button>
          ) : (
            <>
              <input
                type="date"
                min={hoy}
                value={fechaBorrador}
                autoFocus
                onChange={(e) => setFechaBorrador(e.target.value)}
                onKeyDown={(e) => { if (e.key === "Enter" && /^\d{4}-\d{2}-\d{2}$/.test(fechaBorrador) && fechaBorrador >= hoy) { e.preventDefault(); elegirFecha(fechaBorrador); } }}
                className="rounded-xl border border-slate-300 px-3 py-2.5 text-base"
                aria-label="Fecha de la cita"
              />
              <button
                type="button"
                onClick={() => elegirFecha(fechaBorrador)}
                disabled={!(/^\d{4}-\d{2}-\d{2}$/.test(fechaBorrador) && fechaBorrador >= hoy)}
                className="rounded-xl px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-40"
                style={{ backgroundColor: "var(--color-primary)" }}
              >
                Usar esta fecha
              </button>
              {/^\d{4}-\d{2}-\d{2}$/.test(fechaBorrador) && fechaBorrador < hoy && fechaBorrador.slice(0, 4) >= "1900" && (
                <span className="text-xs text-red-600">La fecha no puede ser anterior a hoy.</span>
              )}
            </>
          )}
          {!ordenLlegada && (
            <button type="button" onClick={buscarProximoDia} disabled={ocupado} className="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">
              {ocupado ? "Buscando…" : "➡️ Próximo día con turnos"}
            </button>
          )}
        </div>
      </div>
    );
  }

  if (paso === "hora" && medicoActual) {
    titulo = fecha === hoy ? "¿A qué hora lo atendemos hoy?" : `¿A qué hora el ${etiquetaFecha(fecha, hoy)}?`;
    if (!horarios || horarios.cargando || !decision) {
      contenido = (
        <div className="grid gap-2 sm:grid-cols-3" aria-busy="true">
          {[0, 1, 2, 3, 4, 5].map((i) => <div key={i} className="h-14 animate-pulse rounded-2xl bg-slate-100" />)}
        </div>
      );
    } else if (decision.error === "pasada") {
      contenido = <div className="rounded-xl bg-red-50 p-4 text-sm text-red-700">Esa fecha ya pasó. Elige otro día.</div>;
    } else if (decision.tipo === "programada") {
      const primera = horasLibres[0];
      if (primera) acciones.push(() => elegirHoraTurno(primera));
      horasLibres.slice(primera ? 1 : 0).forEach((h) => acciones.push(() => elegirHoraTurno(h)));
      contenido = (
        <div className="space-y-3">
          {horasLibres.length === 0 ? (
            <div className="rounded-xl bg-amber-50 p-4 text-sm text-amber-800">
              {fecha === hoy ? "Ya no quedan turnos libres hoy con este médico." : "No quedan turnos libres ese día."}
            </div>
          ) : (
            <>
              <Opcion destacada numero="1" titulo={`Lo antes posible · ${primera}`} detalle="Siguiente turno libre" onClick={() => elegirHoraTurno(primera)} />
              <div className="grid grid-cols-3 gap-2 sm:grid-cols-4">
                {horasLibres.slice(1).map((h) => (
                  <button key={h} type="button" onClick={() => elegirHoraTurno(h)} className="rounded-2xl border border-slate-300 bg-white py-3.5 text-lg font-semibold text-slate-800 hover:border-slate-400 hover:bg-slate-50">{h}</button>
                ))}
              </div>
            </>
          )}
          <div className="flex flex-wrap gap-2 pt-1">
            <button type="button" onClick={() => elegirSinTurno("")} className="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
              {fecha === hoy ? "Atender sin turno (ahora)" : "Reservar sin turno"}
            </button>
            {fecha === hoy && !ordenLlegada && (
              <button type="button" onClick={buscarProximoDia} disabled={ocupado} className="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-50">➡️ Otro día con turnos</button>
            )}
          </div>
          <div className="flex flex-wrap items-center gap-2 text-sm text-slate-600">
            <label className="flex items-center gap-2">Otra hora:
              <input
                type="time"
                value={horaBorrador}
                onChange={(e) => setHoraBorrador(e.target.value)}
                onKeyDown={(e) => { if (e.key === "Enter" && /^\d{2}:\d{2}$/.test(horaBorrador)) { e.preventDefault(); usarHoraManual(horaBorrador); } }}
                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
              />
            </label>
            <button
              type="button"
              onClick={() => usarHoraManual(horaBorrador)}
              disabled={!/^\d{2}:\d{2}$/.test(horaBorrador)}
              className="rounded-lg px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-40"
              style={{ backgroundColor: "var(--color-primary)" }}
            >
              Usar esta hora
            </button>
          </div>
        </div>
      );
    } else if (decision.tipo === "reservada_sin_turno") {
      horasSinTurnoDe(fecha).forEach((h) => acciones.push(() => elegirSinTurno(h)));
      contenido = (
        <div className="space-y-3">
          <div className="rounded-xl bg-slate-50 p-3 text-sm text-slate-600">
            {ordenLlegada ? "Se atiende por orden de llegada." : "El médico no tiene turnos ese día: se reserva sin turno y se atiende por orden de llegada."} Elige una hora de referencia.
          </div>
          <div className="grid grid-cols-3 gap-2 sm:grid-cols-6">
            {horasSinTurnoDe(fecha).map((h) => (
              <button key={h} type="button" onClick={() => elegirSinTurno(h)} className="rounded-2xl border border-slate-300 bg-white py-3.5 text-lg font-semibold text-slate-800 hover:border-slate-400 hover:bg-slate-50">{h}</button>
            ))}
          </div>
          <div className="flex flex-wrap items-center gap-2 text-sm text-slate-600">
            <label className="flex items-center gap-2">Otra hora:
              <input
                type="time"
                value={horaBorrador}
                onChange={(e) => setHoraBorrador(e.target.value)}
                onKeyDown={(e) => { if (e.key === "Enter" && /^\d{2}:\d{2}$/.test(horaBorrador)) { e.preventDefault(); elegirSinTurno(horaBorrador); } }}
                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
              />
            </label>
            <button
              type="button"
              onClick={() => elegirSinTurno(horaBorrador)}
              disabled={!/^\d{2}:\d{2}$/.test(horaBorrador)}
              className="rounded-lg px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-40"
              style={{ backgroundColor: "var(--color-primary)" }}
            >
              Usar esta hora
            </button>
          </div>
        </div>
      );
    } else {
      contenido = <div className="py-6 text-center text-sm text-slate-500">Preparando…</div>;
    }
  }

  if (paso === "confirmar" && fila && medicoActual) {
    titulo = modoReserva ? `Reservar la cita de ${primerNombre}, ¿confirmamos?` : `Así queda la atención de ${primerNombre}, ¿confirmamos?`;
    acciones.push(modoReserva ? reservarActual : agregarConsultaActual);
    const etiquetaTipo = { programada: "Programada (con turno)", espontanea: "Espontánea (sin turno, hoy)", reservada_sin_turno: "Reservada sin turno (se atiende por orden de llegada)" }[tipoConsulta] || "";
    const contrato = cubiertoPorContrato("consulta", fila.tarifa);
    contenido = (
      <div className="space-y-4">
        <dl className="divide-y divide-slate-100 rounded-2xl border border-slate-200 bg-white text-base">
          {[
            ["Paciente", nombrePaciente],
            ["Médico", medicoActual.nombre],
            ["Consulta", fila.tarifa.descripcion],
            [tipoConsulta === "reservada_sin_turno" ? "Cuándo (hora de referencia)" : "Cuándo", `${etiquetaFecha(fecha, hoy)} · ${hora}`],
            ["Tipo", etiquetaTipo],
            ["Precio", contrato ? "Sin costo (contrato)" : soles(precioDe("consulta", fila.tarifa))],
          ].map(([k, v]) => (
            <div key={k} className="flex items-center justify-between gap-3 px-4 py-3">
              <dt className="text-slate-500">{k}</dt>
              <dd className="text-right font-semibold text-slate-900">{v}</dd>
            </div>
          ))}
        </dl>
        {tipoConsulta !== "programada" && (
          <div className="space-y-2 rounded-2xl border border-slate-200 bg-slate-50 p-3 text-sm text-slate-600">
            <div className="font-semibold text-slate-700">¿Otra hora? <span className="font-normal text-slate-500">Atención sin turno: la hora nunca bloquea.</span></div>
            <div className="flex flex-wrap gap-2">
              {[["Ahora", ahoraHm], ["+1 h", sumarMinutosHm(ahoraHm, 60)], ["15:00", "15:00"], ["17:00", "17:00"]]
                .filter(([et, h]) => fecha !== hoy ? /^\d/.test(et) : (et === "Ahora" || h > ahoraHm))
                .map(([et, h]) => (
                  <button key={et} type="button" onClick={() => cambiarHoraConfirmacion(h)} className="rounded-xl border border-slate-300 bg-white px-3 py-1.5 font-semibold text-slate-700 hover:bg-slate-100">{et === "Ahora" ? `Ahora · ${h}` : et === "+1 h" ? `+1 h · ${h}` : et}</button>
                ))}
            </div>
            <div className="flex flex-wrap items-center gap-2">
              <label className="flex items-center gap-2">Otra hora:
                <input
                  type="time"
                  value={horaBorrador}
                  onChange={(e) => setHoraBorrador(e.target.value)}
                  onKeyDown={(e) => { if (e.key === "Enter" && /^\d{2}:\d{2}$/.test(horaBorrador)) { e.preventDefault(); e.stopPropagation(); cambiarHoraConfirmacion(horaBorrador); } }}
                  className="rounded-lg border border-slate-300 px-2.5 py-1.5"
                />
              </label>
              <button type="button" onClick={() => cambiarHoraConfirmacion(horaBorrador)} disabled={!/^\d{2}:\d{2}$/.test(horaBorrador)} className="rounded-lg px-3 py-1.5 font-semibold text-white disabled:opacity-40" style={{ backgroundColor: "var(--color-primary)" }}>Usar esta hora</button>
            </div>
          </div>
        )}
        {modoReserva && (
          <div className="space-y-2">
            <div className="text-sm font-semibold text-slate-700">¿Por qué canal llegó la cita?</div>
            <div className="grid grid-cols-3 gap-2">
              {[["whatsapp", "WhatsApp"], ["llamada", "Llamada"], ["presencial", "Presencial"]].map(([val, et]) => (
                <button key={val} type="button" onClick={() => setCanal(val)} className={`rounded-xl border px-3 py-3 text-sm font-semibold ${canal === val ? "border-transparent text-white" : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50"}`} style={canal === val ? { backgroundColor: "var(--color-primary)" } : undefined}>{et}</button>
              ))}
            </div>
          </div>
        )}
        {modoReserva ? (
          <Opcion destacada numero="1" titulo="Continuar a reservar" detalle="Se abre Agendar consulta con todo ya lleno" onClick={reservarActual} deshabilitada={ocupado} />
        ) : (
          <Opcion destacada numero="1" titulo={ocupado ? "Agregando…" : "Agregar al carrito"} detalle="Luego puedes agregar más servicios o cobrar" onClick={agregarConsultaActual} deshabilitada={ocupado} />
        )}
      </div>
    );
  }

  if (paso === "mas") {
    const primeraVez = !mensaje && cartCount === 0;
    titulo = primeraVez ? "¿Qué servicio necesita?" : "¿Qué más agregamos?";
    SERVICIOS.forEach((s) => acciones.push(() => abrirServicio(s)));
    OTROS.forEach((o) => acciones.push(() => onAbrirServicioClasico(o.ruta)));
    acciones.push(() => { reiniciarDesde("que"); setRama("consulta"); setPaso("medico"); });
    if (cartCount > 0) acciones.push(onVerCarrito);
    const caja = "flex flex-col items-center justify-center gap-1 rounded-2xl border border-slate-300 bg-white px-3 py-4 text-center text-base font-semibold text-slate-800 hover:border-slate-400 hover:bg-slate-50";
    contenido = (
      <div className="space-y-4">
        {mensaje && <div className="rounded-xl bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800">✓ {mensaje}</div>}
        <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
          {SERVICIOS.map((s, i) => (
            <button key={s.id} type="button" className={caja} onClick={() => abrirServicio(s)}>
              <span className="text-2xl" aria-hidden="true">{s.icono}</span>
              <span><span className="mr-1 text-xs text-slate-400">{i + 1}</span>{s.etiqueta}</span>
            </button>
          ))}
          {OTROS.map((o, i) => (
            <button key={o.id} type="button" className={caja} onClick={() => onAbrirServicioClasico(o.ruta)}>
              <span className="text-2xl" aria-hidden="true">{o.icono}</span>
              <span><span className="mr-1 text-xs text-slate-400">{i + SERVICIOS.length + 1}</span>{o.etiqueta}</span>
            </button>
          ))}
          <button type="button" className={caja} onClick={() => { reiniciarDesde("que"); setRama("consulta"); setPaso("medico"); }}>
            <span className="text-2xl" aria-hidden="true">👨‍⚕️</span>
            <span><span className="mr-1 text-xs text-slate-400">{SERVICIOS.length + OTROS.length + 1}</span>Otra consulta</span>
          </button>
        </div>
        {cartCount > 0 && (
          <Opcion destacada numero={String(SERVICIOS.length + OTROS.length + 2)} titulo="Listo · ver el carrito y cobrar" detalle={`${cartCount} servicio(s) en el carrito`} onClick={onVerCarrito} />
        )}
      </div>
    );
  }

  if (paso === "servicio") {
    const info = SERVICIOS.find((x) => x.id === tipoServicio);
    titulo = info ? `${info.icono} ${info.etiqueta}` : "Servicio";
    const q = norm(busquedaServicio).split(/\s+/).filter(Boolean);
    const lista = (catalogoServicios || [])
      .filter((f) => f.tipo === tipoServicio)
      .filter((f) => q.length === 0 || q.every((pal) => norm(`${f.tarifa.descripcion || f.tarifa.nombre} ${medicoDe(f.tarifa)}`).includes(pal)))
      .sort((x, y) => String(x.tarifa.descripcion || "").localeCompare(String(y.tarifa.descripcion || "")));
    subtitulo = "Escribe y pulsa Enter para elegir el primero; puedes elegir varios.";
    lista.slice(0, 9).forEach((f) => acciones.push(() => elegirServicioYSeguir(f)));
    const elegidas = Object.values(seleccionServ);
    const totalSel = elegidas.reduce((acc, f) => acc + precioDe(f.tipo, f.tarifa), 0);
    accionPie = {
      titulo: elegidas.length === 0 ? "Elige al menos un servicio" : ocupado ? "Agregando…" : (filasEfectivas().some(esAgendable) ? `Continuar con ${elegidas.length} · elegir día y hora` : `Agregar ${elegidas.length} al carrito`),
      detalle: elegidas.length > 0 ? `Total ${soles(totalSel)}` : "",
      onClick: agregarServiciosElegidos,
      deshabilitada: elegidas.length === 0 || ocupado,
    };
    contenido = (
      <div className="space-y-3">
        <input
          ref={buscadorServRef}
          type="search"
          value={busquedaServicio}
          onChange={(e) => setBusquedaServicio(e.target.value)}
          onKeyDown={(e) => { if (e.key === "Enter" && lista.length > 0 && q.length > 0) { e.preventDefault(); elegirServicioYSeguir(lista[0]); } }}
          placeholder="Buscar…"
          className="sticky top-0 z-10 w-full rounded-xl border border-slate-300 bg-white px-3 py-3 text-base shadow-sm"
          autoFocus
        />
        {elegidas.length > 0 && (
          <div className="space-y-2 rounded-2xl border border-emerald-300 bg-emerald-50 p-2">
            <div className="px-1 text-xs font-semibold uppercase tracking-wide text-emerald-800">Elegidos ({elegidas.length})</div>
            {elegidas.map((f) => {
              const general = esTarifaGeneral(f.tarifa);
              const elegido = Number(medicoServ[f.clave] || 0);
              const elegibles = general ? ordenarPorTurno(medicosElegiblesParaServicio(f.tarifa, medicosLista, porServicio[f.tipo] || {}), deTurno).lista : [];
              const ver = Boolean(verTodosMedicos[f.clave]);
              const q = norm(buscarMedicoServ);
              const visibles = ver ? elegibles.filter((m) => !q || norm(`${m.nombre} ${m.apellido} ${m.especialidad}`).includes(q)) : elegibles.slice(0, 6);
              const nombreCorto = (m) => `${m.nombres || m.nombre || ""} ${m.apellidos || m.apellido || ""}`.trim();
              return (
                <div key={f.clave} className="rounded-xl bg-white px-3 py-2.5">
                  <div className="flex items-center justify-between gap-2">
                    <span className="min-w-0 truncate text-sm font-semibold text-slate-900">{f.tarifa.descripcion || f.tarifa.nombre}</span>
                    <button type="button" onClick={() => quitarServicio(f.clave)} className="shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold text-slate-500 hover:bg-slate-100" aria-label="Quitar">✕ Quitar</button>
                  </div>
                  {general ? (
                    <div className="mt-2">
                      <div className="mb-1 text-xs text-slate-500">¿Quién lo atiende? (opcional)</div>
                      <div className="flex flex-wrap gap-1.5">
                        <button type="button" onClick={() => elegirMedicoDeServicio(f.clave, 0)} className={`rounded-full border px-3 py-1.5 text-xs font-semibold ${elegido === 0 ? "border-transparent text-white" : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50"}`} style={elegido === 0 ? { backgroundColor: "var(--color-primary)" } : undefined}>Asignar después</button>
                        {visibles.map((m) => (
                          <button key={m.id} type="button" onClick={() => elegirMedicoDeServicio(f.clave, m.id)} className={`inline-flex items-center gap-1.5 rounded-full border py-1 pl-1 pr-3 text-xs font-semibold ${elegido === Number(m.id) ? "border-transparent text-white" : "border-slate-300 bg-white text-slate-700 hover:bg-slate-50"}`} style={elegido === Number(m.id) ? { backgroundColor: "var(--color-primary)" } : undefined}>
                            <AvatarMedico medico={medicosPorId[Number(m.id)] || m} tamano={22} />
                            {(deTurno[m.id] || []).length > 0 && <span className="text-emerald-500" title="De turno">●</span>}
                            {nombreCorto(m)}
                          </button>
                        ))}
                        {elegibles.length > 6 && (
                          <button type="button" onClick={() => setVerTodosMedicos((prev) => ({ ...prev, [f.clave]: !ver }))} className="rounded-full border border-slate-300 bg-slate-50 px-3 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-100">{ver ? "Ver menos" : `Ver todos (${elegibles.length})`}</button>
                        )}
                      </div>
                      {ver && elegibles.length > 8 && (
                        <input type="search" value={buscarMedicoServ} onChange={(e) => setBuscarMedicoServ(e.target.value)} placeholder="Buscar médico…" className="mt-2 w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                      )}
                      {elegido > 0 && elegidas.filter((x) => esTarifaGeneral(x.tarifa)).length > 1 && (
                        <button type="button" onClick={() => setMedicoServ((prev) => { const sig = { ...prev }; elegidas.filter((x) => esTarifaGeneral(x.tarifa)).forEach((x) => { sig[x.clave] = elegido; }); return sig; })} className="mt-2 text-xs font-semibold text-emerald-700 underline hover:text-emerald-900">Usar este médico para todos</button>
                      )}
                    </div>
                  ) : (medicoDe(f.tarifa) ? <div className="mt-1 text-xs text-slate-500">{medicoDe(f.tarifa)}</div> : null)}
                </div>
              );
            })}
          </div>
        )}
        <div className="space-y-2">
          {lista.length === 0 && <div className="py-6 text-center text-sm text-slate-500">No hay servicios que coincidan.</div>}
          {lista.slice(0, 80).map((f, i) => {
            const sel = Boolean(seleccionServ[f.clave]);
            return (
              <button
                key={f.clave}
                type="button"
                onClick={() => (sel ? quitarServicio(f.clave) : elegirServicioYSeguir(f))}
                className={`flex w-full items-center gap-3 rounded-2xl border px-4 py-3 text-left ${sel ? "border-emerald-500 bg-emerald-50" : "border-slate-300 bg-white hover:border-slate-400 hover:bg-slate-50"}`}
              >
                <span className={`flex h-6 w-6 shrink-0 items-center justify-center rounded-md border text-sm font-bold ${sel ? "border-emerald-600 bg-emerald-600 text-white" : "border-slate-300 bg-white text-transparent"}`} aria-hidden="true">✓</span>
                {avatarDe(f.tarifa.medico_id, medicoDe(f.tarifa), 34)}
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-base font-semibold text-slate-900">{i < 9 ? <span className="mr-2 text-xs text-slate-400">{i + 1}</span> : null}{f.tarifa.descripcion || f.tarifa.nombre}</span>
                  {medicoDe(f.tarifa) ? <span className="block truncate text-xs text-slate-500">{medicoDe(f.tarifa)}</span> : null}
                </span>
                <span className="shrink-0 text-base font-bold">{cubiertoPorContrato(f.tipo, f.tarifa) ? "Sin costo" : soles(precioDe(f.tipo, f.tarifa))}</span>
              </button>
            );
          })}
        </div>
      </div>
    );
  }

  if (paso === "laboratorio") {
    titulo = "🧪 Laboratorio";
    subtitulo = "Toca los exámenes que necesita; puedes elegir varios.";
    const rankIdx = new Map((rankingLab || []).map((r, i) => [Number(r?.id), i]));
    const q = norm(busquedaLab).split(/\s+/).filter(Boolean);
    const categorias = Array.from(new Set((examenesLab || []).map((e) => e?.categoria).filter(Boolean))).sort();
    const lista = (examenesLab || [])
      .filter((e) => !categoriaLab || e.categoria === categoriaLab)
      .filter((e) => q.length === 0 || q.every((p) => norm(e.nombre).includes(p)))
      .sort((a, b) => {
        const ca = examenCubierto(a); const cb = examenCubierto(b);
        if (ca !== cb) return ca ? -1 : 1;
        const ia = rankIdx.has(Number(a.id)) ? rankIdx.get(Number(a.id)) : Infinity;
        const ib = rankIdx.has(Number(b.id)) ? rankIdx.get(Number(b.id)) : Infinity;
        if (ia !== ib) return ia - ib;
        return String(a.nombre || "").localeCompare(String(b.nombre || ""));
      });
    lista.slice(0, 9).forEach((e) => acciones.push(() => alternarExamen(e)));
    const idsSel = Object.keys(seleccionLab);
    const totalSel = idsSel.reduce((acc, id) => {
      const ex = (examenesLab || []).find((e) => String(e.id) === String(id));
      return acc + (ex ? precioExamen(ex) : 0);
    }, 0);
    accionPie = {
      titulo: idsSel.length === 0 ? "Elige al menos un examen" : ocupado ? "Agregando…" : `Agregar ${idsSel.length} examen(es) al carrito`,
      detalle: idsSel.length > 0 ? `Total ${soles(totalSel)}` : "",
      onClick: agregarExamenes,
      deshabilitada: idsSel.length === 0 || ocupado,
    };
    contenido = (
      <div className="space-y-3">
        <input
          ref={buscadorLabRef}
          type="search"
          value={busquedaLab}
          onChange={(e) => setBusquedaLab(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === "Enter" && lista.length > 0 && q.length > 0) { e.preventDefault(); elegirExamenYSeguir(lista[0]); }
          }}
          placeholder="Escribe el examen y pulsa Enter para elegir el primero…"
          className="sticky top-0 z-10 w-full rounded-xl border border-slate-300 bg-white px-3 py-3 text-base shadow-sm"
          autoFocus
        />
        {categorias.length > 1 && (
          <div className="flex flex-wrap gap-1.5">
            {["", ...categorias].map((c) => (
              <button key={c || "todas"} type="button" onClick={() => setCategoriaLab(c)} className={`rounded-full border px-3 py-1 text-xs font-semibold ${categoriaLab === c ? "border-transparent text-white" : "border-slate-300 bg-white text-slate-600 hover:bg-slate-50"}`} style={categoriaLab === c ? { backgroundColor: "var(--color-primary)" } : undefined}>
                {c || "Todas"}
              </button>
            ))}
          </div>
        )}
        {idsSel.length > 0 && (
          <div className="space-y-2 rounded-2xl border border-emerald-300 bg-emerald-50 p-2">
            <div className="px-1 text-xs font-semibold uppercase tracking-wide text-emerald-800">Elegidos ({idsSel.length})</div>
            {idsSel.map((id) => {
              const e = (examenesLab || []).find((x) => String(x.id) === String(id));
              const sel = seleccionLab[id];
              if (!e || !sel) return null;
              return (
                <div key={id} className="rounded-xl bg-white px-3 py-2.5">
                  <div className="flex items-center justify-between gap-2">
                    <span className="min-w-0 truncate text-sm font-semibold text-slate-900">{e.nombre}</span>
                    <span className="shrink-0 text-sm font-bold">{examenCubierto(e) ? "Sin costo" : soles(precioExamen(e))}</span>
                    <button type="button" onClick={() => alternarExamen(e)} className="shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold text-slate-500 hover:bg-slate-100" aria-label="Quitar">✕ Quitar</button>
                  </div>
                  <div className="mt-2">
                    <button type="button" onClick={() => cambiarDerivacion(e.id, { derivado: !sel.derivado })} className={`rounded-lg border px-3 py-1.5 text-xs font-semibold ${sel.derivado ? "border-amber-500 bg-amber-100 text-amber-800" : "border-slate-300 bg-white text-slate-600 hover:bg-slate-50"}`}>
                      {sel.derivado ? "↗ Derivado a laboratorio externo (quitar)" : "↗ Derivar a laboratorio externo"}
                    </button>
                    {sel.derivado && (
                      <div className="mt-2 grid gap-2 sm:grid-cols-[1fr_auto_110px]">
                        <input type="text" value={sel.laboratorio} onChange={(ev) => cambiarDerivacion(e.id, { laboratorio: ev.target.value })} placeholder="Laboratorio de referencia" className="rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                        <div className="inline-flex overflow-hidden rounded-lg border border-slate-300 text-sm font-semibold">
                          {[["monto", "S/ fijo"], ["porcentaje", "%"]].map(([val, et]) => (
                            <button key={val} type="button" onClick={() => cambiarDerivacion(e.id, { tipo: val })} className={`px-3 py-2 ${sel.tipo === val ? "text-white" : "bg-white text-slate-600"}`} style={sel.tipo === val ? { backgroundColor: "var(--color-primary)" } : undefined}>{et}</button>
                          ))}
                        </div>
                        <input type="number" min="0" step="0.01" value={sel.valor} onChange={(ev) => cambiarDerivacion(e.id, { valor: ev.target.value })} placeholder="Valor" className="rounded-lg border border-slate-300 px-3 py-2 text-sm" />
                      </div>
                    )}
                  </div>
                </div>
              );
            })}
          </div>
        )}
        <div className="space-y-2">
          {lista.length === 0 && <div className="py-6 text-center text-sm text-slate-500">No hay exámenes que coincidan.</div>}
          {lista.slice(0, 80).map((e, i) => {
            const sel = seleccionLab[e.id];
            const orden = rankIdx.has(Number(e.id)) && rankIdx.get(Number(e.id)) < 10;
            return (
              <div key={e.id} className={`rounded-2xl border ${sel ? "border-emerald-500 bg-emerald-50" : "border-slate-300 bg-white"}`}>
                <button type="button" onClick={() => (sel ? alternarExamen(e) : elegirExamenYSeguir(e))} className="flex w-full items-center gap-3 px-4 py-3 text-left">
                  <span className={`flex h-6 w-6 shrink-0 items-center justify-center rounded-md border text-sm font-bold ${sel ? "border-emerald-600 bg-emerald-600 text-white" : "border-slate-300 bg-white text-transparent"}`} aria-hidden="true">✓</span>
                  <span className="min-w-0 flex-1">
                    <span className="block truncate text-base font-semibold text-slate-900">{i < 9 ? <span className="mr-2 text-xs text-slate-400">{i + 1}</span> : null}{e.nombre}</span>
                    <span className="block truncate text-xs text-slate-500">{[e.categoria, orden ? "Más pedido" : "", examenCubierto(e) ? "Cubierto por contrato" : ""].filter(Boolean).join(" · ")}</span>
                  </span>
                  <span className="shrink-0 text-base font-bold">{examenCubierto(e) ? "Sin costo" : soles(precioExamen(e))}</span>
                </button>
              </div>
            );
          })}
        </div>
      </div>
    );
  }

  if (paso === "paquete") {
    titulo = "📦 Paquetes y perfiles";
    subtitulo = "Toca el paquete o perfil para agregarlo.";
    paquetes.slice(0, 9).forEach((row) => acciones.push(() => elegirPaquete(row)));
    contenido = (
      <div className="space-y-3">
        <input type="search" value={busquedaPaq} onChange={(e) => setBusquedaPaq(e.target.value)} placeholder="Buscar paquete o perfil…" className="w-full rounded-xl border border-slate-300 px-3 py-3 text-base" autoFocus />
        <div className="space-y-2">
          {cargandoPaq && paquetes.length === 0 && [0, 1, 2].map((i) => <div key={i} className="h-16 animate-pulse rounded-2xl bg-slate-100" />)}
          {errorPaq && <div className="rounded-xl bg-red-50 p-3 text-sm text-red-700">{errorPaq}</div>}
          {!cargandoPaq && !errorPaq && paquetes.length === 0 && <div className="py-6 text-center text-sm text-slate-500">No hay paquetes ni perfiles que coincidan.</div>}
          {paquetes.map((row, i) => (
            <Opcion
              key={row.id}
              numero={i < 9 ? String(i + 1) : ""}
              titulo={row.nombre}
              detalle={`${String(row.tipo || "paquete").toLowerCase() === "perfil" ? "Perfil" : "Paquete"} · ${getPackageServiceBadges(row).join(", ") || "Sin componentes"}${paqueteUsaMedicoPaquete(row) ? " · pide médico" : ""}`}
              derecha={soles(row.precio_global_venta)}
              onClick={() => elegirPaquete(row)}
              deshabilitada={ocupado}
            />
          ))}
        </div>
      </div>
    );
  }

  if (paso === "medicoPaquete" && paqueteElegido) {
    titulo = "¿Qué médico atiende este paquete?";
    subtitulo = paqueteElegido.nombre;
    const lista = (medicosLista || []).filter((m) => String(m.tipo_profesional || "medico").toLowerCase() !== "otro");
    lista.slice(0, 9).forEach((m) => acciones.push(() => agregarPaqueteConMedico(paqueteElegido, Number(m.id))));
    contenido = (
      <div className="grid gap-2 sm:grid-cols-2">
        {lista.map((m, i) => (
          <Opcion
            key={m.id}
            numero={i < 9 ? String(i + 1) : ""}
            icono={avatarDe(m.id, `${m.nombre || ""} ${m.apellido || ""}`, 40)}
            titulo={`${m.nombres || m.nombre || ""} ${m.apellidos || m.apellido || ""}`.trim()}
            detalle={m.especialidad || ""}
            onClick={() => agregarPaqueteConMedico(paqueteElegido, Number(m.id))}
            deshabilitada={ocupado}
          />
        ))}
      </div>
    );
  }

  if (paso === "farmacia") {
    titulo = "💊 Farmacia";
    subtitulo = "Escribe y pulsa Enter para elegir el primero; elige unidad o caja y la cantidad.";
    const lista = medsFarm;
    lista.slice(0, 9).forEach((m) => acciones.push(() => elegirMedicamentoYSeguir(m)));
    const elegidos = Object.values(seleccionFarm);
    const totalSel = elegidos.reduce((acc, { med, presentacion, cantidad }) => acc + precioLineaCarritoFarmacia({ precioUnidad: precioVentaUnidad(med), presentacion, unidadesPorCaja: unidadesPorCajaDe(med) }) * cantidad, 0);
    accionPie = {
      titulo: elegidos.length === 0 ? "Elige al menos un medicamento" : ocupado ? "Agregando…" : `Agregar ${elegidos.length} al carrito`,
      detalle: elegidos.length > 0 ? `Total ${soles(totalSel)}` : "",
      onClick: agregarMedicamentos,
      deshabilitada: elegidos.length === 0 || ocupado,
    };
    contenido = (
      <div className="space-y-3">
        <input
          ref={buscadorFarmRef}
          type="search"
          value={busquedaFarm}
          onChange={(e) => setBusquedaFarm(e.target.value)}
          onKeyDown={(e) => {
            if (e.key === "Enter" && busquedaFarm.trim().length > 0) {
              const primero = lista.find((m) => presentacionInicial(m));
              if (primero) { e.preventDefault(); elegirMedicamentoYSeguir(primero); }
            }
          }}
          placeholder="Buscar medicamento…"
          className="sticky top-0 z-10 w-full rounded-xl border border-slate-300 bg-white px-3 py-3 text-base shadow-sm"
          autoFocus
        />
        {elegidos.length > 0 && (
          <div className="space-y-2 rounded-2xl border border-emerald-300 bg-emerald-50 p-2">
            <div className="px-1 text-xs font-semibold uppercase tracking-wide text-emerald-800">Elegidos ({elegidos.length})</div>
            {elegidos.map(({ med: m, presentacion, cantidad }) => {
              const pu = precioVentaUnidad(m);
              const linea = precioLineaCarritoFarmacia({ precioUnidad: pu, presentacion, unidadesPorCaja: unidadesPorCajaDe(m) }) * cantidad;
              return (
                <div key={m.id} className="rounded-xl bg-white px-3 py-2.5">
                  <div className="flex items-center justify-between gap-2">
                    <span className="flex min-w-0 items-center gap-2">
                      <MiniaturaMedicamento medicamento={m} tamano={44} />
                      <span className="min-w-0 truncate text-sm font-semibold text-slate-900">{m.nombre}</span>
                    </span>
                    <button type="button" onClick={() => quitarMedicamento(m.id)} className="shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold text-slate-500 hover:bg-slate-100" aria-label="Quitar">✕ Quitar</button>
                  </div>
                  <div className="mt-2 flex flex-wrap items-center gap-3">
                    <div className="inline-flex overflow-hidden rounded-lg border border-slate-300 text-sm font-semibold">
                      {[["unidad", "Unidad"], ["caja", "Caja"]].map(([val, et]) => (
                        <button key={val} type="button" disabled={cantidadMaxima(m, val) <= 0} onClick={() => cambiarPresentacionFarm(m.id, val)} className={`px-4 py-2 disabled:opacity-40 ${presentacion === val ? "text-white" : "bg-white text-slate-600"}`} style={presentacion === val ? { backgroundColor: "var(--color-primary)" } : undefined}>{et}</button>
                      ))}
                    </div>
                    <div className="inline-flex items-center overflow-hidden rounded-lg border border-slate-300 bg-white">
                      <button type="button" onClick={() => cambiarCantidadFarm(m.id, cantidad - 1)} className="px-4 py-2 text-lg font-bold text-slate-600 hover:bg-slate-50" aria-label="Menos">−</button>
                      <input type="number" min="1" max={cantidadMaxima(m, presentacion)} value={cantidad} onChange={(e) => cambiarCantidadFarm(m.id, e.target.value)} className="w-14 border-x border-slate-300 py-2 text-center text-base font-semibold" aria-label="Cantidad" />
                      <button type="button" onClick={() => cambiarCantidadFarm(m.id, cantidad + 1)} className="px-4 py-2 text-lg font-bold text-slate-600 hover:bg-slate-50" aria-label="Más">+</button>
                    </div>
                    <span className="text-xs text-slate-500">máx. {cantidadMaxima(m, presentacion)}</span>
                    <span className="ml-auto text-sm font-bold">{soles(linea)}</span>
                  </div>
                </div>
              );
            })}
          </div>
        )}
        <div className="space-y-2">
          {cargandoFarm && lista.length === 0 && [0, 1, 2].map((i) => <div key={i} className="h-16 animate-pulse rounded-2xl bg-slate-100" />)}
          {errorFarm && <div className="rounded-xl bg-red-50 p-3 text-sm text-red-700">{errorFarm}</div>}
          {!cargandoFarm && !errorFarm && lista.length === 0 && <div className="py-6 text-center text-sm text-slate-500">No hay medicamentos que coincidan.</div>}
          {lista.map((m, i) => {
            const sel = seleccionFarm[m.id];
            const { unidades, cajas } = stockDe(m);
            const sinStock = !presentacionInicial(m);
            const pu = precioVentaUnidad(m);
            const pc = precioLineaCarritoFarmacia({ precioUnidad: pu, presentacion: "caja", unidadesPorCaja: unidadesPorCajaDe(m) });
            return (
              <div key={m.id} className={`rounded-2xl border ${sel ? "border-emerald-500 bg-emerald-50" : "border-slate-300 bg-white"} ${sinStock ? "opacity-60" : ""}`}>
                <button
                  type="button"
                  disabled={sinStock && !sel}
                  onClick={() => (sel ? quitarMedicamento(m.id) : elegirMedicamentoYSeguir(m))}
                  className="flex w-full items-center gap-3 px-4 py-3 text-left disabled:cursor-not-allowed"
                >
                  <span className={`flex h-6 w-6 shrink-0 items-center justify-center rounded-md border text-sm font-bold ${sel ? "border-emerald-600 bg-emerald-600 text-white" : "border-slate-300 bg-white text-transparent"}`} aria-hidden="true">✓</span>
                  <MiniaturaMedicamento medicamento={m} tamano={48} ampliable={false} />
                  <span className="min-w-0 flex-1">
                    <span className="block truncate text-base font-semibold text-slate-900">{i < 9 && !sinStock ? <span className="mr-2 text-xs text-slate-400">{i + 1}</span> : null}{m.nombre}</span>
                    <span className="block truncate text-xs text-slate-500">{sinStock ? "Sin stock" : `${cajas} caja(s) · ${unidades} unidad(es)`}</span>
                  </span>
                  <span className="shrink-0 text-right text-sm font-bold">
                    {soles(pu)} <span className="font-normal text-slate-500">/ unidad</span>
                    <span className="block text-xs font-normal text-slate-500">{soles(pc)} / caja</span>
                  </span>
                </button>
              </div>
            );
          })}
        </div>
      </div>
    );
  }

  if (paso === "svcMisma") {
    titulo = "¿Para cuándo?";
    subtitulo = "Estos servicios los atiende un médico: elige el día y la hora, o déjalos con la atención que ya está en el carrito.";
    acciones.push(() => confirmarServicios(null), () => { setHoraBorrador(""); setPaso("svcCuando"); });
    contenido = (
      <div className="space-y-2">
        <Opcion destacada numero="1" titulo={`Misma atención · ${etiquetaFecha(cartReferencia.fecha, hoy)} ${cartReferencia.hora}`} detalle="Igual que lo que ya está en el carrito" onClick={() => confirmarServicios(null)} deshabilitada={ocupado} />
        <Opcion numero="2" titulo="Elegir otro día u hora" detalle="Hoy, mañana, otro día; con los turnos del médico" onClick={() => { setHoraBorrador(""); setPaso("svcCuando"); }} />
      </div>
    );
  }

  if (paso === "svcCuando") {
    titulo = "¿Para cuándo desea la atención?";
    const dias = opcionesDia(hoy);
    dias.forEach((d) => acciones.push(() => elegirFechaSvc(d.fecha)));
    contenido = (
      <div className="space-y-3">
        <div className="grid gap-2 sm:grid-cols-3">
          {dias.map((d, i) => (
            <Opcion key={d.id} numero={String(i + 1)} titulo={d.etiqueta} detalle={etiquetaFecha(d.fecha, hoy) === "Hoy" ? "Ahora o el próximo turno" : etiquetaFecha(d.fecha, hoy)} onClick={() => elegirFechaSvc(d.fecha)} />
          ))}
        </div>
        <div className="flex flex-wrap items-center gap-2">
          {!fechaManual ? (
            <button type="button" onClick={() => setFechaManual(true)} className="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">📅 Elegir fecha</button>
          ) : (
            <>
              <input
                type="date"
                min={hoy}
                value={fechaBorrador}
                autoFocus
                onChange={(e) => setFechaBorrador(e.target.value)}
                onKeyDown={(e) => { if (e.key === "Enter" && /^\d{4}-\d{2}-\d{2}$/.test(fechaBorrador) && fechaBorrador >= hoy) { e.preventDefault(); elegirFechaSvc(fechaBorrador); } }}
                className="rounded-xl border border-slate-300 px-3 py-2.5 text-base"
                aria-label="Fecha de la atención"
              />
              <button type="button" onClick={() => elegirFechaSvc(fechaBorrador)} disabled={!(/^\d{4}-\d{2}-\d{2}$/.test(fechaBorrador) && fechaBorrador >= hoy)} className="rounded-xl px-4 py-2.5 text-sm font-semibold text-white disabled:opacity-40" style={{ backgroundColor: "var(--color-primary)" }}>Usar esta fecha</button>
            </>
          )}
        </div>
      </div>
    );
  }

  if (paso === "svcHora") {
    const esHoySvc = svcFecha === hoy;
    titulo = esHoySvc ? "¿A qué hora lo atendemos hoy?" : `¿A qué hora el ${etiquetaFecha(svcFecha, hoy)}?`;
    const idsMedicos = Array.from(new Set(filasEfectivas().filter(esAgendable).map((f) => Number(f.tarifa.medico_id))));
    const confirmarHora = (h) => confirmarServicios({ fecha: svcFecha, hora: h });
    if (svcDatos.cargando) {
      contenido = (
        <div className="grid gap-2 sm:grid-cols-3" aria-busy="true">
          {[0, 1, 2, 3, 4, 5].map((i) => <div key={i} className="h-14 animate-pulse rounded-2xl bg-slate-100" />)}
        </div>
      );
    } else {
      const op = opcionesHoraServicios({ medicosIds: idsMedicos, datosPorMedico: svcDatos.porMedico, ordenLlegada, esHoy: esHoySvc, ahoraHm });
      const ocup = ordenLlegada ? [] : op.ocupadas;
      const rapidas = op.modo === "turnos"
        ? op.libres.slice(0, 1).map((h) => ({ etiqueta: `Lo antes posible · ${h}`, detalle: "Siguiente hora libre de todos los médicos", hora: h, principal: true }))
        : (esHoySvc
          ? [["Ahora", ahoraHm], ["+15 min", sumarMinutosHm(ahoraHm, 15)], ["+30 min", sumarMinutosHm(ahoraHm, 30)]].map(([et, h], i) => ({ etiqueta: `${et} · ${primeraHoraLibreDesde(h, ocup)}`, detalle: i === 0 ? "Atención sin turno, por orden de llegada" : "", hora: primeraHoraLibreDesde(h, ocup), principal: i === 0 }))
          : []);
      rapidas.forEach((r) => acciones.push(() => confirmarHora(r.hora)));
      const grilla = op.modo === "turnos" ? op.libres.slice(1) : (esHoySvc ? [] : horasSinTurnoDe(svcFecha));
      contenido = (
        <div className="space-y-3">
          <div className="rounded-xl bg-slate-50 p-3 text-sm text-slate-600">
            {op.modo === "turnos"
              ? (idsMedicos.length > 1 ? "Estas son las horas libres para todos los médicos a la vez." : "Estos son los turnos libres del médico.")
              : (ordenLlegada ? "Se atiende por orden de llegada." : "El médico no tiene turnos ese día: se atiende sin turno, por orden de llegada.")}
            {" "}La hora nunca bloquea: puedes elegir cualquiera.
          </div>
          {rapidas.map((r, i) => (
            <Opcion key={r.etiqueta} destacada={r.principal} numero={String(i + 1)} titulo={r.etiqueta} detalle={r.detalle} onClick={() => confirmarHora(r.hora)} deshabilitada={ocupado} />
          ))}
          {grilla.length > 0 && (
            <div className="grid grid-cols-3 gap-2 sm:grid-cols-4">
              {grilla.map((h) => (
                <button key={h} type="button" onClick={() => confirmarHora(h)} disabled={ocupado} className="rounded-2xl border border-slate-300 bg-white py-3.5 text-lg font-semibold text-slate-800 hover:border-slate-400 hover:bg-slate-50 disabled:opacity-50">{h}</button>
              ))}
            </div>
          )}
          <div className="flex flex-wrap items-center gap-2 text-sm text-slate-600">
            <label className="flex items-center gap-2">Otra hora:
              <input
                type="time"
                value={horaBorrador}
                onChange={(e) => setHoraBorrador(e.target.value)}
                onKeyDown={(e) => { if (e.key === "Enter" && /^\d{2}:\d{2}$/.test(horaBorrador)) { e.preventDefault(); confirmarHora(horaBorrador); } }}
                className="rounded-lg border border-slate-300 px-2.5 py-1.5"
              />
            </label>
            <button type="button" onClick={() => confirmarHora(horaBorrador)} disabled={ocupado || !/^\d{2}:\d{2}$/.test(horaBorrador)} className="rounded-lg px-3 py-1.5 text-sm font-semibold text-white disabled:opacity-40" style={{ backgroundColor: "var(--color-primary)" }}>Usar esta hora</button>
          </div>
        </div>
      );
    }
  }

  opcionesRef.current = acciones;

  return (
    <div className="fixed inset-0 z-[60] flex items-end justify-center bg-slate-900/50 sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-label="Asistente de atención">
      <style>{ESTILO}</style>
      <div className="flex max-h-[94vh] w-full flex-col overflow-hidden rounded-t-3xl bg-slate-50 shadow-2xl sm:max-w-2xl sm:rounded-3xl">
        {/* Encabezado */}
        <div className="border-b border-slate-200 bg-white px-5 pb-3 pt-4">
          <div className="flex items-center justify-between gap-2">
            <div className="flex items-center gap-2 text-sm font-semibold text-slate-500">
              <AvatarPaciente pacienteId={pacienteId} nombre={nombrePaciente} tamano={28} />
              <span>{modoReserva ? "Reservar cita" : "Asistente de atención"} · {nombrePaciente}</span>
            </div>
            <button type="button" onClick={cerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100" aria-label="Cerrar asistente">✕ Cerrar</button>
          </div>
          {mostrarProgreso && (
            <div className="mt-2 flex gap-1.5" aria-hidden="true">
              {pasosProgreso.map((p, i) => (
                <span key={p} className="h-1.5 flex-1 rounded-full" style={{ backgroundColor: i <= indiceProgreso ? "var(--color-primary)" : "#e2e8f0" }} />
              ))}
            </div>
          )}
          {migas.length > 0 && (
            <div className="mt-2 flex flex-wrap gap-1.5">
              {migas.map((m) => (
                <button key={m.clave} type="button" onClick={m.ir} className="rounded-full bg-slate-100 px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-200" title="Cambiar esta respuesta">
                  {m.texto} <span aria-hidden="true">✎</span>
                </button>
              ))}
            </div>
          )}
        </div>

        {/* Pregunta */}
        <div className="flex-1 overflow-y-auto px-5 py-5">
          <div key={paso} className="asistente-paso">
            <h2 className="text-2xl font-bold leading-tight text-slate-900">{titulo}</h2>
            {subtitulo && <p className="mt-1 text-sm text-slate-500">{subtitulo}</p>}
            <div className="mt-4">{contenido}</div>
          </div>
        </div>

        {/* Pie */}
        {accionPie && (
          <div className="border-t border-slate-200 bg-white px-5 pt-3">
            <Opcion destacada titulo={accionPie.titulo} detalle={accionPie.detalle} onClick={accionPie.onClick} deshabilitada={accionPie.deshabilitada} />
          </div>
        )}
        <div className="flex items-center justify-between gap-2 border-t border-slate-200 bg-white px-5 py-3">
          <button type="button" onClick={atras} className="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 hover:bg-slate-50">
            {paso === "que" || paso === "mas" ? "Cerrar" : "← Atrás"}
          </button>
          <div className="text-xs text-slate-400">Teclas 1-9 para elegir · Esc para volver</div>
          {cartCount > 0 ? (
            <button type="button" onClick={onVerCarrito} className="rounded-xl px-4 py-2.5 text-sm font-semibold text-white" style={{ backgroundColor: "var(--color-primary)" }}>🛒 Carrito ({cartCount})</button>
          ) : <span className="w-24" />}
        </div>
      </div>
    </div>
  );
}
