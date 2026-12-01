import Swal from "sweetalert2";
import { authFetch } from "./apiClient";

// Los diálogos deben quedar por encima de modales con z-index alto (p. ej. el modal del informe de imagenología).
function fire(config, texto, icono) {
  const base = typeof config === "string" ? { title: config, text: texto, icon: icono } : config;
  return Swal.fire({
    ...base,
    target: document.body,
    didOpen: (...args) => {
      const popup = Swal.getPopup();
      if (popup) popup.style.zIndex = "100000";
      const container = Swal.getContainer();
      if (container) container.style.zIndex = "100000";
      if (typeof base.didOpen === "function") base.didOpen(...args);
    },
  });
}

/** true si el usuario puede asignar/reasignar el médico de un servicio cotizado. */
export function puedeAsignarMedicoServicio(usuario) {
  if (!usuario) return false;
  if (usuario.rol === "administrador") return true;
  return usuario.rol === "recepcionista" && Array.isArray(usuario.permisos) && usuario.permisos.includes("asignar_medico_servicios");
}

const esc = (t) => String(t).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
const nombreMedico = (m) => `${m.nombre || ""} ${m.apellido || ""}`.replace(/\s+/g, " ").trim();

async function llamarApi(body) {
  const res = await authFetch("api_asignar_medico_servicio.php", {
    method: "POST",
    headers: { "Content-Type": "application/json" },
    body: JSON.stringify(body),
  });
  const data = await res.json().catch(() => ({}));
  return { status: res.status, data };
}

/**
 * Flujo completo: elegir médico, confirmar, reasignar (detalle + agenda + orden + informe + honorarios) y mostrar avisos.
 * Devuelve { medicoId, medico } si se asignó, o null si se canceló / falló.
 *
 * @param {object} p
 * @param {number} [p.ordenImagenId]
 * @param {number} [p.cotizacionDetalleId]
 * @param {number} [p.medicoActualId]
 * @param {string} [p.servicio]   texto del servicio, solo para el título
 */
export async function asignarMedicoServicioFlujo({ ordenImagenId = 0, cotizacionDetalleId = 0, medicoActualId = 0, servicio = "" }) {
  let medicos = [];
  try {
    const r = await authFetch("api_medicos.php?accion=catalogo_certificadores");
    const d = await r.json();
    medicos = d?.success && Array.isArray(d.medicos) ? d.medicos : [];
  } catch {
    medicos = [];
  }
  if (medicos.length === 0) {
    await fire("Sin médicos", "No se pudo cargar la lista de médicos.", "error");
    return null;
  }

  const opciones = {};
  medicos.forEach((m) => {
    opciones[String(m.id)] = nombreMedico(m) + (Number(m.tiene_firma) === 1 ? "" : " (sin firma)");
  });

  const elegido = await fire({
    title: "Asignar médico al servicio",
    text: servicio || undefined,
    input: "select",
    inputOptions: opciones,
    inputValue: medicoActualId > 0 ? String(medicoActualId) : undefined,
    inputPlaceholder: "Seleccionar médico…",
    inputValidator: (v) => (v ? undefined : "Selecciona un médico"),
    showCancelButton: true,
    confirmButtonText: "Asignar",
    cancelButtonText: "Cancelar",
    footer: "Se actualizan Atenciones, agenda, orden, informe y honorarios.",
  });
  if (!elegido.isConfirmed) return null;
  const medicoId = Number(elegido.value);

  let confirmarFirma = false;
  for (let intento = 0; intento < 2; intento += 1) {
    const { status, data } = await llamarApi({
      orden_imagen_id: ordenImagenId,
      cotizacion_detalle_id: cotizacionDetalleId,
      medico_id: medicoId,
      confirmar_firma: confirmarFirma,
    });

    if (status === 409 && data?.codigo === "confirmar_firma") {
      const ok = await fire({
        title: "Informe completado",
        text: data.error,
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Sí, cambiar médico",
        cancelButtonText: "Cancelar",
      });
      if (!ok.isConfirmed) return null;
      confirmarFirma = true;
      continue;
    }

    if (!data?.success) {
      await fire("No se pudo asignar", data?.error || "Error al asignar el médico", "error");
      return null;
    }

    const medico = medicos.find((m) => Number(m.id) === medicoId) || null;
    const avisos = Array.isArray(data.advertencias) ? data.advertencias : [];
    await fire({
      title: "Médico asignado",
      icon: avisos.length ? "warning" : "success",
      html: avisos.length
        ? `<div style="text-align:left;font-size:13px">${avisos.map((a) => `<p style="margin:4px 0">• ${esc(a)}</p>`).join("")}</div>`
        : (data.alcance === "paquete"
          ? `Se actualizaron ${Number(data.componentes_actualizados || 0)} componente(s) del paquete con el médico seleccionado.`
          : "El servicio quedó asignado al médico seleccionado."),
    });
    return { medicoId, medico };
  }
  return null;
}
