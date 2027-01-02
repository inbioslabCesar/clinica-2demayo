import { authFetch } from "../utils/apiClient";

const API = "api_hospitalizacion.php";

async function leer(res) {
  const data = await res.json().catch(() => ({}));
  if (!res.ok || data?.success === false) throw new Error(data?.error || "No se pudo completar la operación");
  return data;
}

export const cargarTablero = () => authFetch(`${API}?accion=tablero`, { cache: "no-store" }).then(leer);
export const buscarPaciente = (q) => authFetch(`${API}?accion=buscar_paciente&q=${encodeURIComponent(q)}`, { cache: "no-store" }).then(leer);
export const enviarAccion = (cuerpo) => authFetch(API, { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify(cuerpo) }).then(leer);
export const cargarCuenta = (id) => authFetch(`${API}?accion=cuenta&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const lineasParaCotizar = (id) => authFetch(`${API}?accion=para_cotizar&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const estadoPaciente = (pacienteId) => authFetch(`${API}?accion=estado_paciente&paciente_id=${pacienteId}`, { cache: "no-store" }).then(leer);
export const saldosAntesDelAlta = (id) => authFetch(`${API}?accion=saldos&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const cargarControles = (id) => authFetch(`${API}?accion=controles&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const cargarEvoluciones = (id) => authFetch(`${API}?accion=evoluciones&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const misHospitalizados = () => authFetch(`${API}?accion=mis_hospitalizados`, { cache: "no-store" }).then(leer);
export const cargarEpicrisis = (id) => authFetch(`${API}?accion=epicrisis&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const egresosRecientes = () => authFetch(`${API}?accion=egresos_recientes`, { cache: "no-store" }).then(leer);
export const urlDocumento = (tipo, id) => `api_hospitalizacion_pdf.php?tipo=${tipo}&hospitalizacion_id=${id}`;
export const cargarMedicamentos = (id) => authFetch(`${API}?accion=medicamentos&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const cargarNotas = (id) => authFetch(`${API}?accion=notas_enfermeria&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const cargarConsentimientos = (id) => authFetch(`${API}?accion=consentimientos&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const cargarAccesos = (id) => authFetch(`${API}?accion=accesos&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const urlConsentimiento = (id) => `api_hospitalizacion_pdf.php?tipo=consentimiento&consentimiento_id=${id}`;
export const cargarLaboratorio = (id) => authFetch(`${API}?accion=laboratorio&hospitalizacion_id=${id}`, { cache: "no-store" }).then(leer);
export const cargarResultadosLab = (id, ordenId) => authFetch(`${API}?accion=laboratorio_resultados&hospitalizacion_id=${id}&orden_id=${ordenId}`, { cache: "no-store" }).then(leer);
export const pedirLaboratorio = (cuerpo) => authFetch("api_ordenes_laboratorio.php", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ action: "solicitar_hospitalizacion", ...cuerpo }) }).then(leer);
export const marcarMuestra = (ordenId) => authFetch("api_ordenes_laboratorio.php", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ action: "marcar_muestra", orden_id: ordenId }) }).then(leer);
export const catalogoExamenes = () => authFetch("api_examenes_laboratorio.php?modo=cotizador", { cache: "no-store" }).then(leer);
export const estadoOperaciones = (ids) => authFetch(`${API}?accion=estado_operaciones&ids=${ids.join(",")}`, { cache: "no-store" }).then(leer);
