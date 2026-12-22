import { nombreCompletoPaciente } from "../utils/nombrePaciente";
import { useState, useEffect } from "react";
import Swal from "sweetalert2";
import { useLocation, useNavigate } from "react-router-dom";
import { authFetch } from "../utils/apiClient";
import { useQuoteCart } from "../context/QuoteCartContext";
import {
  etiquetaVolver,
  guardarOrigenPacientes,
  leerOrigenPacientes,
  olvidarOrigenPacientes,
  resolverRutaVolver,
} from "../utils/rutaVolverServicios";

export default function SeleccionarServicioPage() {
  const themeGradient = {
    backgroundImage: "linear-gradient(135deg, var(--color-primary) 0%, var(--color-secondary) 100%)",
  };
  const themePrimarySoft = {
    backgroundColor: "var(--color-primary-light)",
    color: "var(--color-primary-dark)",
  };
  const themePrimaryBorder = {
    borderColor: "var(--color-primary-light)",
  };
  const normalizarServicio = (value) => {
    const base = String(value || "").toLowerCase().trim();
    if (!base) return "otros";
    if (base === "rayos_x" || base === "rayos x") return "rayosx";
    if (base === "operaciones") return "operacion";
    if (base === "procedimientos") return "procedimiento";
    return base;
  };

  const labelServicio = (tipo) => {
    const t = normalizarServicio(tipo);
    if (t === "laboratorio") return "Laboratorio";
    if (t === "farmacia") return "Farmacia";
    if (t === "rayosx") return "Rayos X";
    if (t === "ecografia") return "Ecografía";
    if (t === "procedimiento") return "Procedimientos";
    if (t === "operacion") return "Operaciones";
    if (t === "consulta") return "Consulta";
    if (t === "paquete") return "Paquetes";
    if (t === "perfil") return "Perfiles";
    return "Otros";
  };

  const location = useLocation();
  const navigate = useNavigate();
  const { cart } = useQuoteCart();
  const [paciente, setPaciente] = useState(null);
  const [pacienteTemporalInferido, setPacienteTemporalInferido] = useState(null);
  const [resumenServicios, setResumenServicios] = useState([]);
  const [paquetesResumenNombres, setPaquetesResumenNombres] = useState([]);
  const [totalCotizacion, setTotalCotizacion] = useState(0);
  const [loadingResumen, setLoadingResumen] = useState(false);
  const qs = new URLSearchParams(location.search);
  const pacienteId = location.state?.pacienteId ?? qs.get('paciente_id');
  const pacienteIdNum = Number(pacienteId || 0);
  const nombreCarrito = String(cart?.patientName || '').trim();
  const carritoEsPacienteTemporal = pacienteIdNum <= 0 && Number(cart?.patientId ?? -1) === 0;
  const nombreCarritoEsGenerico = !nombreCarrito || /^paciente\s*#?0$/i.test(nombreCarrito);
  const pacienteTemporal = location.state?.pacienteTemporal || pacienteTemporalInferido || (pacienteIdNum <= 0 ? {
    nombre: carritoEsPacienteTemporal && !nombreCarritoEsGenerico ? nombreCarrito : 'Particular',
    apellido: '',
    dni: '',
  } : null);
  const esPacienteTemporal = pacienteIdNum <= 0 && Boolean(
    String(pacienteTemporal?.nombre || '').trim()
    || String(pacienteTemporal?.apellido || '').trim()
    || String(pacienteTemporal?.dni || '').trim()
  );
  const pacienteMostrado = paciente || (esPacienteTemporal
    ? {
        id: 0,
        nombre: String(pacienteTemporal?.nombre || 'Particular').trim() || 'Particular',
        apellido: String(pacienteTemporal?.apellido || '').trim(),
        dni: String(pacienteTemporal?.dni || '-').trim() || '-',
        fecha_nacimiento: '-',
        sexo: '-',
        direccion: '-',
        telefono: '-',
        email: '-',
        tipo_seguro: 'Particular',
        historia_clinica: '-',
        edad: null,
        procedencia: '-',
      }
    : null);
  const cobroId = qs.get('cobro_id');
  const cotizacionId = location.state?.cotizacionId || qs.get('cotizacion_id');
  const isEditCotizacion = Boolean(cotizacionId);
  const modoRaw = String(location.state?.modo || qs.get('modo') || 'editar').toLowerCase().trim();
  const modoCotizacion = (modoRaw === 'adenda' || modoRaw === 'editar') ? modoRaw : 'editar';
  const editSuffix = isEditCotizacion ? `?cotizacion_id=${cotizacionId}&modo=${modoCotizacion}&back_to=/seleccionar-servicio` : '';
  const consultaSuffix = isEditCotizacion
    ? `?paciente_id=${paciente?.id || pacienteId}&cotizacion_id=${cotizacionId}&modo=${modoCotizacion}&back_to=/cotizaciones`
    : (cobroId ? `?cobro_id=${cobroId}` : '');
  const origenExplicito = String(location.state?.backTo || location.state?.from || qs.get('back_to') || '').trim();
  const rutaVolver = resolverRutaVolver({
    state: location.state,
    query: qs.get('back_to'),
    pacienteId,
    guardada: leerOrigenPacientes(window.sessionStorage, pacienteIdNum),
  });
  const textoVolver = etiquetaVolver(rutaVolver);

  // Los módulos regresan aquí sin el origen: se recuerda la lista de Pacientes (con sus filtros) durante la visita.
  useEffect(() => {
    guardarOrigenPacientes(window.sessionStorage, pacienteIdNum, origenExplicito);
  }, [pacienteIdNum, origenExplicito]);

  const volverAlOrigen = () => {
    if (isEditCotizacion) {
      navigate('/cotizaciones');
      return;
    }
    olvidarOrigenPacientes(window.sessionStorage, pacienteIdNum);
    navigate(rutaVolver);
  };

    const [procedimientos, setProcedimientos] = useState([]);

    useEffect(() => {
      // Obtener servicios de tarifas activos y filtrar los excluidos
      authFetch("api_tarifas.php")
        .then(r => r.json())
        .then(data => {
          if (data.success && Array.isArray(data.tarifas)) {
            const EXCLUIR_SERVICIOS = ["consulta", "laboratorio", "farmacia", "ecografia", "rayosx"];
            const proc = data.tarifas.filter(t =>
              t.activo === 1 && !EXCLUIR_SERVICIOS.includes(t.servicio_tipo)
            ).map(t => ({
              key: t.servicio_tipo + "_" + t.id,
              label: t.descripcion,
              tarifaId: t.id
            }));
            setProcedimientos(proc);
          }
        });
    }, []);

  useEffect(() => {
    if (Number(pacienteId || 0) > 0) {
      authFetch(`api_pacientes.php?id=${pacienteId}`, {
        cache: "no-store",
      })
        .then(r => r.json())
        .then(data => {
          if (data.success && data.paciente) {
            setPaciente(data.paciente);
          } else {
            setPaciente(null);
          }
        })
        .catch(() => {
          setPaciente(null);
        });
    } else {
      setPaciente(null);
    }
  }, [pacienteId]);

  useEffect(() => {
    if (!isEditCotizacion || !cotizacionId) {
      setPacienteTemporalInferido(null);
      setResumenServicios([]);
      setPaquetesResumenNombres([]);
      setTotalCotizacion(0);
      return;
    }

    setLoadingResumen(true);
    const incluirCadenaAdendas = modoCotizacion === "adenda" ? "&include_cadena=1" : "";
    authFetch(`api_cotizaciones.php?cotizacion_id=${Number(cotizacionId)}${incluirCadenaAdendas}`)
      .then((r) => r.json())
      .then((data) => {
        const cot = data?.cotizacion;
        if (!data?.success || !cot) {
          setPacienteTemporalInferido(null);
          setResumenServicios([]);
          setPaquetesResumenNombres([]);
          setTotalCotizacion(0);
          return;
        }

        if (Number(cot?.paciente_id || 0) <= 0) {
          const nombre = String(cot?.nombre || '').trim();
          const apellido = String(cot?.apellido || '').trim();
          const dni = String(cot?.dni || '').trim();
          setPacienteTemporalInferido({
            nombre: [nombre, apellido].filter(Boolean).join(' ').trim() || 'Particular',
            apellido: '',
            dni,
          });
        } else {
          setPacienteTemporalInferido(null);
        }

        let detalles = Array.isArray(cot.detalles) ? cot.detalles : [];
        if (modoCotizacion === "adenda") {
          const detallesCadena = Array.isArray(cot?.detalles_cadena) ? cot.detalles_cadena : [];
          if (detallesCadena.length > 0) {
            detalles = detallesCadena;
          }
        }

        const parseSnapshotJson = (raw) => {
          if (raw && typeof raw === "object" && !Array.isArray(raw)) return raw;
          const txt = String(raw || "").trim();
          if (!txt) return null;
          try {
            const parsed = JSON.parse(txt);
            return parsed && typeof parsed === "object" && !Array.isArray(parsed) ? parsed : null;
          } catch {
            return null;
          }
        };

        const map = {};
        const paquetesSet = new Set();
        for (const d of detalles) {
          const tipo = normalizarServicio(d?.servicio_tipo);
          if (!map[tipo]) {
            map[tipo] = { tipo, label: labelServicio(tipo), items: 0, total: 0, nombres: [] };
          }
          map[tipo].items += 1;
          map[tipo].total += Number(d?.subtotal || 0);

          const descripcion = String(d?.descripcion || "").trim();
          if (descripcion && !map[tipo].nombres.includes(descripcion)) {
            map[tipo].nombres.push(descripcion);
          }

          const snapshot = parseSnapshotJson(d?.snapshot_json);
          const nombrePaquete = String(
            d?.paquete_nombre
            || snapshot?.paquete_nombre
            || d?.paquete_codigo
            || snapshot?.paquete_codigo
            || ""
          ).trim();
          if (nombrePaquete) {
            paquetesSet.add(nombrePaquete);
          }
        }

        const resumen = Object.values(map).sort((a, b) => a.label.localeCompare(b.label));
        setResumenServicios(resumen);
        setPaquetesResumenNombres(Array.from(paquetesSet));
        if (modoCotizacion === "adenda") {
          const totalCadena = Number(cot?.total_cadena || 0);
          if (Number.isFinite(totalCadena) && totalCadena > 0) {
            setTotalCotizacion(totalCadena);
          } else {
            const totalResumen = resumen.reduce((acc, item) => acc + Number(item?.total || 0), 0);
            setTotalCotizacion(totalResumen);
          }
        } else {
          setTotalCotizacion(Number(cot?.total || 0));
        }
      })
      .catch(() => {
        setPacienteTemporalInferido(null);
        setResumenServicios([]);
        setPaquetesResumenNombres([]);
        setTotalCotizacion(0);
      })
      .finally(() => setLoadingResumen(false));
  }, [isEditCotizacion, cotizacionId, modoCotizacion]);

  // Aquí puedes mostrar los servicios disponibles
  // Por ejemplo: Consulta médica, Laboratorio, Farmacia, etc.
  // Al seleccionar uno, navega a la página correspondiente y pasa el pacienteId

  return (
    <div className="min-h-screen bg-gray-50">
      <div className="w-full max-w-[1500px] mx-auto px-4 lg:px-6 py-4">
        <div className="rounded-t-xl p-5 md:p-6 mb-0" style={themeGradient}>
          <h2 className="text-xl font-bold text-white flex items-center gap-2"><span>🗂️</span> Atención en Recepción</h2>
          <p className="text-white text-sm">Gestión de pacientes y servicios</p>
        </div>
        <div className="bg-white rounded-b-xl shadow p-4 md:p-5">
          <div className="mb-4 flex flex-wrap gap-2">
            <button
              className="text-white px-4 py-2 rounded font-bold"
              style={themeGradient}
              onClick={volverAlOrigen}
            >{isEditCotizacion ? 'Volver a Atenciones' : textoVolver}</button>
          </div>
          {pacienteMostrado ? (
            <div className="rounded-lg p-4 md:p-5 mb-4" style={themePrimarySoft}>
              <div className="font-bold mb-2" style={{ color: "var(--color-primary-dark)" }}>Paciente encontrado:</div>
              <div className="grid grid-cols-1 lg:grid-cols-2 gap-4 lg:gap-8 text-sm md:text-base">
                <div>
                  <div><b>Nombre:</b> {pacienteMostrado.nombre}</div>
                  <div><b>Apellido:</b> {pacienteMostrado.apellido}</div>
                  <div><b>DNI:</b> {pacienteMostrado.dni}</div>
                  <div><b>Fecha de nacimiento:</b> {pacienteMostrado.fecha_nacimiento}</div>
                  <div><b>Sexo:</b> {pacienteMostrado.sexo}</div>
                  <div><b>Dirección:</b> {pacienteMostrado.direccion}</div>
                  <div><b>Teléfono:</b> {pacienteMostrado.telefono}</div>
                  <div><b>Email:</b> {pacienteMostrado.email}</div>
                  <div><b>Tipo de seguro:</b> {pacienteMostrado.tipo_seguro}</div>
                </div>
                <div>
                  <div><b>Historia Clínica:</b> {pacienteMostrado.historia_clinica}</div>
                  <div><b>Edad:</b> {/* Muestra edad si existe, si no la calcula */}
                    {pacienteMostrado.edad
                      ? pacienteMostrado.edad + ' años'
                      : pacienteMostrado.fecha_nacimiento
                        ? (() => {
                            const fecha = new Date(pacienteMostrado.fecha_nacimiento);
                            return !isNaN(fecha)
                              ? Math.floor((new Date() - fecha) / (365.25 * 24 * 60 * 60 * 1000)) + ' años'
                              : 'Edad no disponible';
                          })()
                        : 'Edad no disponible'}
                  </div>
                  <div><b>Procedencia:</b> {pacienteMostrado.procedencia}</div>
                </div>
              </div>
            </div>
          ) : (
            <div className="text-center text-gray-500 mb-4">Busca un paciente por DNI para mostrar los servicios.</div>
          )}
          {pacienteMostrado && (
            <div className="rounded-lg p-4 md:p-5 mb-2" style={themePrimarySoft}>
              <div className="font-semibold mb-2 flex items-center gap-2" style={{ color: "var(--color-primary-dark)" }}><span>🔽</span> Seleccionar Servicio para: <span className="text-black">{nombreCompletoPaciente(pacienteMostrado)}</span></div>
              {isEditCotizacion && (
                <div className="mb-3 text-xs bg-yellow-100 text-yellow-800 px-3 py-2 rounded border border-yellow-300">
                  Editando cotización #{cotizacionId}. Puedes navegar entre servicios para agregar o quitar ítems en la misma cotización.
                </div>
              )}
              {isEditCotizacion && (
                <div className="mb-4 bg-white border rounded-lg p-3" style={themePrimaryBorder}>
                  <div className="flex items-center justify-between mb-2">
                    <div className="text-sm font-semibold" style={{ color: "var(--color-primary-dark)" }}>Resumen actual de servicios</div>
                    <div className="text-xs font-semibold text-green-700">Total: S/ {Number(totalCotizacion || 0).toFixed(2)}</div>
                  </div>
                  {loadingResumen ? (
                    <div className="text-xs text-gray-500">Cargando resumen...</div>
                  ) : resumenServicios.length === 0 ? (
                    <div className="text-xs text-gray-500">Sin ítems en la cotización.</div>
                  ) : (
                    <div className="space-y-2">
                      {paquetesResumenNombres.length > 0 && (
                        <div className="text-xs">
                          <span className="font-semibold text-indigo-700">Paquete:</span>{" "}
                          <span className="text-indigo-700">{paquetesResumenNombres.join(" | ")}</span>
                        </div>
                      )}
                      <div className="flex flex-wrap gap-2">
                        {resumenServicios.map((s) => (
                          <span key={s.tipo} className="text-xs border rounded px-2 py-1" style={{ ...themePrimarySoft, ...themePrimaryBorder }}>
                            <b>{s.label}</b>: {Array.isArray(s.nombres) && s.nombres.length > 0 ? s.nombres.join(", ") : `${s.items} item(s)`}
                          </span>
                        ))}
                      </div>
                    </div>
                  )}
                </div>
              )}
              <div className="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-4 gap-3 md:gap-4 auto-rows-fr">
                <button
                  className="h-full flex items-center gap-2 justify-center border rounded-lg min-h-[64px] py-3 px-3 bg-white font-semibold text-sm md:text-[15px] leading-tight text-center"
                  style={themePrimaryBorder}
                  onClick={() => navigate(`/agendar-consulta${consultaSuffix}`, {
                    state: {
                      pacienteId: Number(pacienteMostrado.id || 0),
                      ...(esPacienteTemporal ? { pacienteTemporal } : {}),
                      cotizacionId: isEditCotizacion ? Number(cotizacionId) : null,
                      backTo: isEditCotizacion ? "/cotizaciones" : undefined,
                      modo: isEditCotizacion ? "editar" : undefined,
                    },
                  })}
                ><span>👨‍⚕️</span><span className="whitespace-normal">Consulta Médica</span></button>
                <button
                  className="h-full flex items-center gap-2 justify-center border rounded-lg min-h-[64px] py-3 px-3 bg-white hover:bg-green-100 font-semibold text-sm md:text-[15px] leading-tight text-center"
                  onClick={() => navigate(`/cotizar-laboratorio/${Number(pacienteMostrado.id || 0)}${editSuffix}`, { state: esPacienteTemporal ? { pacienteTemporal } : undefined })}
                ><span>🧪</span><span className="whitespace-normal">Laboratorio</span> <span className="text-yellow-500">💰</span></button>
                <button
                  className="h-full flex items-center gap-2 justify-center border rounded-lg min-h-[64px] py-3 px-3 bg-white hover:bg-purple-100 font-semibold text-sm md:text-[15px] leading-tight text-center"
                  onClick={() => navigate(`/cotizar-farmacia/${Number(pacienteMostrado.id || 0)}${editSuffix}`, { state: esPacienteTemporal ? { pacienteTemporal } : undefined })}
                ><span>💊</span><span className="whitespace-normal">Farmacia</span> <span className="text-yellow-500">💰</span></button>
                <button
                  className="h-full flex items-center gap-2 justify-center border rounded-lg min-h-[64px] py-3 px-3 bg-white font-semibold text-sm md:text-[15px] leading-tight text-center"
                  style={themePrimaryBorder}
                  onClick={() => navigate(`/cotizar-rayosx/${Number(pacienteMostrado.id || 0)}${editSuffix}`, { state: esPacienteTemporal ? { pacienteTemporal } : undefined })}
                ><span>🩻</span><span className="whitespace-normal">Rayos X</span> <span className="text-yellow-500">💰</span></button>
                <button
                  className="h-full flex items-center gap-2 justify-center border rounded-lg min-h-[64px] py-3 px-3 bg-white font-semibold text-sm md:text-[15px] leading-tight text-center"
                  style={themePrimaryBorder}
                  onClick={() => navigate(`/cotizar-ecografia/${Number(pacienteMostrado.id || 0)}${editSuffix}`, { state: esPacienteTemporal ? { pacienteTemporal } : undefined })}
                ><span>🩺</span><span className="whitespace-normal">Ecografías</span> <span className="text-yellow-500">💰</span></button>
                <button
                  className="h-full flex items-center gap-2 justify-center border rounded-lg min-h-[64px] py-3 px-3 bg-white hover:bg-orange-100 font-semibold text-sm md:text-[15px] leading-tight text-center"
                  onClick={() => navigate(`/cotizar-procedimientos/${Number(pacienteMostrado.id || 0)}${editSuffix}`, { state: esPacienteTemporal ? { pacienteTemporal } : undefined })}
                ><span>🛠️</span><span className="whitespace-normal">Procedimientos</span> <span className="text-yellow-500">💰</span></button>
                <button
                  className="h-full flex items-center gap-2 justify-center border rounded-lg min-h-[64px] py-3 px-3 bg-white hover:bg-indigo-100 font-semibold text-sm md:text-[15px] leading-tight text-center"
                  onClick={() => navigate(`/cotizar-paquetes-perfiles/${Number(pacienteMostrado.id || 0)}${editSuffix}`, { state: esPacienteTemporal ? { pacienteTemporal } : undefined })}
                ><span>📦</span><span className="whitespace-normal">Paquetes/Perfiles</span> <span className="text-yellow-500">💰</span></button>
                <button
                  className="h-full flex items-center gap-2 justify-center border rounded-lg min-h-[64px] py-3 px-3 bg-white font-semibold text-sm md:text-[15px] leading-tight text-center"
                  style={themePrimaryBorder}
                  onClick={() => navigate(`/cotizar-operacion/${Number(pacienteMostrado.id || 0)}${editSuffix}`, { state: esPacienteTemporal ? { pacienteTemporal } : undefined })}
                ><span>🩼</span><span className="whitespace-normal">Operaciones/Cirugías Mayores</span> <span className="text-yellow-500">💰</span></button>

              </div>
              <div className="mt-2 text-xs text-gray-500 flex gap-4 items-center">
                <span>💰 = Requiere pago previo</span>
                <span>📅 = Agendar primero, cobrar después</span>
              </div>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
