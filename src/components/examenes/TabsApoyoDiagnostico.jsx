import React, { useState, useEffect, useCallback } from "react";
import { useNavigate } from "react-router-dom";
import ResultadosLaboratorio from "./ResultadosLaboratorio";
import SolicitudProcedimientos from "./SolicitudProcedimientos";
import OperacionesPacienteHC from "./OperacionesPacienteHC";
import VisorInformeImagenologiaHC from "../imagenologia/VisorInformeImagenologiaHC";
import CardInformeImagenologia from "../imagenologia/CardInformeImagenologia";
import { authFetch, resolveAppUrl } from "../../utils/apiClient";
import { formatearTamano, optimizarEnSecuencia } from "../../utils/optimizarImagen";
import { eliminarArchivoOrdenImagen, textosConfirmarEliminacion } from "../../utils/archivosImagen";
import { resolveOrdenImagenArchivoUrl } from "../../utils/ordenesImagenUrl";
import Swal from "sweetalert2";

// ── Consulta compartida de órdenes de imagen ──────────────────────────────────
// El panel padre y los 3 sub-paneles (RX/Eco/TC) consultaban el mismo endpoint cada 15 s
// (4 peticiones idénticas). Se comparte la petición en vuelo y se evita refrescar mientras se sube.
const ORDENES_IMAGEN_DEDUPE_MS = 3000;
const ordenesImagenInflight = new Map();
let subidasImagenActivas = 0;

function fetchOrdenesImagenConsulta(consultaId, { force = false } = {}) {
  const key = String(consultaId);
  const cached = ordenesImagenInflight.get(key);
  if (!force && cached && Date.now() - cached.ts < ORDENES_IMAGEN_DEDUPE_MS) {
    return cached.promise;
  }
  const promise = authFetch(`api_ordenes_imagen.php?consulta_id=${encodeURIComponent(consultaId)}`)
    .then((r) => r.json())
    .then((data) => {
      if (force && typeof window !== "undefined") {
        window.dispatchEvent(new CustomEvent("ordenes-imagen-actualizadas"));
      }
      return data;
    })
    .catch((err) => {
      ordenesImagenInflight.delete(key);
      throw err;
    });
  ordenesImagenInflight.set(key, { promise, ts: Date.now() });
  return promise;
}

// XHR para poder mostrar progreso real de subida.
function subirConProgreso(path, formData, onProgress) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open("POST", resolveAppUrl(path));
    xhr.withCredentials = true;
    xhr.timeout = 10 * 60 * 1000;
    xhr.upload.onprogress = (e) => {
      if (e.lengthComputable) onProgress?.(Math.round((e.loaded / e.total) * 100));
    };
    xhr.onload = () => {
      try {
        resolve(JSON.parse(xhr.responseText));
      } catch {
        reject(new Error(`Respuesta inválida del servidor (HTTP ${xhr.status})`));
      }
    };
    xhr.onerror = () => reject(new Error("Error de red"));
    xhr.ontimeout = () => reject(new Error("Tiempo de espera agotado"));
    xhr.send(formData);
  });
}

// ── Tipos de imágenes diagnósticas ────────────────────────────────────────────
const TIPOS_IMAGEN = [
  { key: "rx",         label: "Rayos X",    emoji: "📸", color: "sky" },
  { key: "ecografia",  label: "Ecografía",  emoji: "🫀", color: "violet" },
  { key: "tomografia", label: "Tomografía", emoji: "🔬", color: "amber" },
];

const ESTADO_BADGE = {
  pendiente:  "bg-yellow-100 text-yellow-800",
  completado: "bg-green-100 text-green-800",
  cancelado:  "bg-red-100 text-red-600",
};

function ModalSubidaRapidaImagenHC({ orden, onClose, onUploaded }) {
  const [archivos, setArchivos] = useState([]);
  const [subiendo, setSubiendo] = useState(false);
  const [progreso, setProgreso] = useState(0);
  // "" | "optimizando" | "subiendo" | "guardando": cada etapa tiene su propio mensaje y barra.
  const [fase, setFase] = useState("");
  const [avance, setAvance] = useState({ hecho: 0, total: 0 });
  const [pesoSubida, setPesoSubida] = useState(0);

  const agregarArchivos = (fileList) => {
    const lista = Array.from(fileList || []);
    setArchivos((prev) => [...prev, ...lista]);
  };

  const quitar = (idx) => setArchivos((prev) => prev.filter((_, i) => i !== idx));

  const handleSubir = async () => {
    if (!orden?.id || archivos.length === 0 || subiendo) return;
    setSubiendo(true);
    setProgreso(0);
    setAvance({ hecho: 0, total: archivos.length });
    subidasImagenActivas += 1;
    try {
      setFase("optimizando");
      const optimizados = await optimizarEnSecuencia(archivos, (hecho, total) => setAvance({ hecho, total }));

      const fd = new FormData();
      fd.append("orden_id", String(orden.id));
      optimizados.forEach((f) => fd.append("archivos[]", f, f.name));

      setPesoSubida(optimizados.reduce((acc, f) => acc + Number(f.size || 0), 0));
      setProgreso(0);
      setFase("subiendo");
      const data = await subirConProgreso("api_ordenes_imagen.php", fd, (p) => {
        setProgreso(p);
        // Con el 100 % enviado el servidor aún valida y guarda: se avisa para que no parezca congelado.
        if (p >= 100) setFase("guardando");
      });
      if (data.success && Number(data.subidos || 0) > 0) {
        onUploaded?.();
        onClose?.();
      } else if (data.success) {
        alert("El servidor no aceptó ningún archivo (formato no permitido o tamaño excedido).");
      } else {
        alert(data.error || "No se pudieron subir los archivos");
      }
    } catch (err) {
      alert(err?.message || "Error de conexión al subir archivos");
    } finally {
      subidasImagenActivas = Math.max(0, subidasImagenActivas - 1);
      setSubiendo(false);
      setFase("");
    }
  };

  const textoFase = fase === "optimizando"
    ? `Optimizando imágenes (${avance.hecho} de ${avance.total})...`
    : fase === "subiendo"
      ? `Subiendo ${archivos.length} archivo(s) · ${formatearTamano(pesoSubida)} · ${progreso}%`
      : fase === "guardando"
        ? "Guardando en el servidor..."
        : "";
  const porcentajeBarra = fase === "optimizando"
    ? (avance.total > 0 ? Math.round((avance.hecho / avance.total) * 100) : 0)
    : fase === "subiendo"
      ? progreso
      : fase === "guardando"
        ? 100
        : 0;

  return (
    <div className="fixed inset-0 bg-black/50 z-50 flex items-center justify-center p-4">
      <div className="w-full max-w-lg rounded-xl bg-white shadow-xl border border-gray-200">
        <div className="px-4 py-3 border-b bg-blue-50 rounded-t-xl">
          <p className="font-semibold text-blue-900 text-sm">Subir imágenes diagnósticas</p>
          <p className="text-xs text-blue-700">Orden #{orden?.id}</p>
        </div>

        <div className="p-4 space-y-3">
          <input
            type="file"
            multiple
            accept="application/pdf,image/*,.dcm"
            onChange={(e) => agregarArchivos(e.target.files)}
            className="block w-full text-xs"
          />

          {archivos.length > 0 && (
            <div className="max-h-40 overflow-auto border rounded p-2 bg-gray-50 space-y-1">
              {archivos.map((f, idx) => (
                <div key={`${f.name}-${idx}`} className="flex items-center justify-between gap-2 text-xs">
                  <span className="truncate">{f.name}</span>
                  <span className="shrink-0 text-gray-500">{formatearTamano(f.size)}</span>
                  <button type="button" onClick={() => quitar(idx)} className="text-red-500 hover:text-red-700 disabled:opacity-40" disabled={subiendo}>Quitar</button>
                </div>
              ))}
            </div>
          )}

          <div className="flex items-center justify-end gap-2 pt-2">
            {subiendo && (
              <div className="flex-1 mr-2" role="status" aria-live="polite">
                <div className="text-[11px] text-gray-600 mb-1">{textoFase}</div>
                <div className="h-1.5 w-full rounded bg-gray-200 overflow-hidden">
                  <div
                    className={`h-full bg-blue-600 transition-all ${fase === "guardando" ? "animate-pulse" : ""}`}
                    style={{ width: `${porcentajeBarra}%` }}
                  />
                </div>
              </div>
            )}
            <button type="button" onClick={onClose} className="px-3 py-1.5 text-xs border rounded hover:bg-gray-50" disabled={subiendo}>Cancelar</button>
            <button
              type="button"
              onClick={handleSubir}
              disabled={subiendo || archivos.length === 0}
              className="px-3 py-1.5 text-xs bg-blue-600 text-white rounded hover:bg-blue-700 disabled:opacity-50"
            >
              {subiendo ? "Procesando..." : "Subir"}
            </button>
          </div>
        </div>
      </div>
    </div>
  );
}

// ── Sub-panel para un tipo de imagen ─────────────────────────────────────────
function PanelImagen({ tipo, label, emoji, color, consultaId, navigateWithDraft, pacienteId, medicoNombre, readOnly = false, onImprimir = null }) {
  const [ordenes, setOrdenes]             = useState([]);
  const [loadingOrdenes, setLoadingOrdenes] = useState(false);
  const [ordenSubir, setOrdenSubir] = useState(null);
  const [eliminandoId, setEliminandoId] = useState(0);

  const cargarOrdenes = useCallback((force = false) => {
    if (!consultaId) return;
    setLoadingOrdenes(true);
    fetchOrdenesImagenConsulta(consultaId, { force: force === true })
      .then((d) => {
        if (d.success) {
          setOrdenes(
            (d.ordenes || []).filter((o) => {
              const estado = String(o?.estado || '').toLowerCase();
              return o.tipo === tipo && estado !== 'cancelado';
            })
          );
        }
      })
      .catch(() => {})
      .finally(() => setLoadingOrdenes(false));
  }, [consultaId, tipo]);

  useEffect(() => { cargarOrdenes(); }, [cargarOrdenes]);

  useEffect(() => {
    const refreshIfVisible = () => {
      if (typeof document !== 'undefined' && document.visibilityState !== 'visible') {
        return;
      }
      if (subidasImagenActivas > 0) return;
      cargarOrdenes();
    };

    const timerId = window.setInterval(refreshIfVisible, 15000);
    document.addEventListener('visibilitychange', refreshIfVisible);

    return () => {
      window.clearInterval(timerId);
      document.removeEventListener('visibilitychange', refreshIfVisible);
    };
  }, [cargarOrdenes]);

  const totalAdjuntos = React.useMemo(() => {
    if (!Array.isArray(ordenes) || ordenes.length === 0) return 0;
    return ordenes.reduce((acc, ord) => {
      const count = Array.isArray(ord?.archivos) ? ord.archivos.length : 0;
      return acc + count;
    }, 0);
  }, [ordenes]);

  const handleCancelar = async (ordenId) => {
    const res = await authFetch("api_ordenes_imagen.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ action: "cancelar", orden_id: ordenId }),
    });
    const data = await res.json().catch(() => ({}));
    if (!data?.success) {
      alert(data?.error || "No se pudo cancelar la solicitud");
      return;
    }
    cargarOrdenes(true);
  };

  const handleEliminarArchivo = async (archivo) => {
    if (eliminandoId) return;
    const { isConfirmed } = await Swal.fire({
      icon: "warning",
      showCancelButton: true,
      confirmButtonColor: "#dc2626",
      ...textosConfirmarEliminacion(archivo?.nombre_original),
    });
    if (!isConfirmed) return;
    setEliminandoId(Number(archivo?.id || 0));
    const resultado = await eliminarArchivoOrdenImagen(authFetch, archivo?.id);
    setEliminandoId(0);
    if (!resultado.success) {
      Swal.fire({ icon: "error", title: "No se pudo eliminar", text: resultado.error });
      return;
    }
    cargarOrdenes(true);
  };

  const esPagada = (cot) => {
    const estado = String(cot?.estado || "").toLowerCase();
    return ["completado", "pagado", "control", "contrato"].includes(estado);
  };

  const cotizBadge = (ord) => {
    const cot = ord.cotizacion;
    if (!cot) return null;
    if (esPagada(cot)) return <span className="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-green-100 text-green-800">💰 Pagado</span>;
    return <span className="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-orange-100 text-orange-700">⏳ Pendiente pago · {cot.numero_comprobante}</span>;
  };

  const puedeVer = (ord) => {
    const estado = String(ord?.estado || '').toLowerCase();
    const tieneArchivos = Array.isArray(ord?.archivos) && ord.archivos.length > 0;
    if (estado === 'cancelado') return false;
    if (!tieneArchivos) return false;
    return (
      ord.estado === "completado" ||
      parseInt(ord.carga_anticipada) === 1 ||
      esPagada(ord.cotizacion)
    );
  };

  return (
    <div>
      {/* Botón navegar a SolicitudImagenPage */}
      {!readOnly && (
        <button
          type="button"
          onClick={() => navigateWithDraft(`/solicitud-imagen/${consultaId}/${tipo}`)}
          className={`mb-4 bg-${color}-600 text-white px-4 py-2 rounded hover:bg-${color}-700 transition text-sm font-semibold`}
        >
          {emoji} Solicitar {label}
        </button>
      )}

      {typeof onImprimir === "function" && ordenes.some((o) => String(o?.estado || "").toLowerCase() !== "cancelado") && (
        <button
          type="button"
          onClick={() => onImprimir(ordenes)}
          className="mb-3 ml-2 rounded border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50"
          title={`Imprimir todas las solicitudes de ${label}`}
        >
          🖨️ Imprimir todas
        </button>
      )}

      {/* Lista de órdenes */}
      {loadingOrdenes && <p className="text-xs text-gray-400">Cargando...</p>}
      {!loadingOrdenes && ordenes.length === 0 && (
        <p className="text-sm text-gray-500">No hay solicitudes de {label} para esta consulta.</p>
      )}
      {!loadingOrdenes && ordenes.length > 0 && (
        <div className="mb-3 rounded-lg border border-blue-200 bg-blue-50 px-3 py-2">
          <p className="text-xs sm:text-sm text-blue-800 font-medium">
            {totalAdjuntos > 0
              ? `Se detectaron ${totalAdjuntos} archivo(s) subido(s) (${label}: PDF, imágenes o DICOM).`
              : `Aún no hay archivos subidos en ${label}.`}
          </p>
        </div>
      )}
      {ordenes.map((ord) => {
        const medicoResponsable = [ord?.medico_responsable_nombre, ord?.medico_responsable_apellido]
          .map((v) => String(v || '').trim())
          .filter(Boolean)
          .join(' ');

        return (
        <div key={ord.id} className="mb-3 border border-gray-200 rounded-xl p-3 bg-white shadow-sm">
          <div className="flex items-center justify-between flex-wrap gap-2">
            <div className="flex items-center gap-2 flex-wrap">
              <span className="text-lg">{emoji}</span>
              <span className="font-semibold text-gray-700 text-sm">{label}</span>
              {ord.servicios_nombres?.length > 0 && (
                <span className="text-xs text-gray-500 font-normal">— {ord.servicios_nombres.join(" · ")}</span>
              )}
              <span className={`text-[11px] font-semibold px-2 py-0.5 rounded-full capitalize ${ESTADO_BADGE[ord.estado] || "bg-gray-100 text-gray-600"}`}>
                {ord.estado}
              </span>
              {parseInt(ord.carga_anticipada) === 1 && (
                <span className="text-[11px] font-semibold px-2 py-0.5 rounded-full bg-amber-100 text-amber-700">⚡ Urgente</span>
              )}
              {cotizBadge(ord)}
            </div>
            <div className="flex gap-1.5">
              {typeof onImprimir === "function" && String(ord.estado || "").toLowerCase() !== "cancelado" && (
                <button
                  type="button"
                  onClick={() => onImprimir([ord])}
                  className="rounded-lg border border-slate-300 bg-white px-2.5 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50"
                  title="Imprimir solo esta solicitud"
                >
                  🖨️ Imprimir
                </button>
              )}
              {puedeVer(ord) && (
                <button
                  type="button"
                  onClick={() => navigateWithDraft(`/visor-imagen/${ord.id}`)}
                  className="bg-emerald-600 hover:bg-emerald-700 text-white text-xs px-3 py-1 rounded-lg font-semibold transition flex items-center gap-1"
                >
                  🖼️ Ver Imágenes
                </button>
              )}
              {!readOnly && Boolean(ord?.can_upload_archivos) && (
                <button
                  type="button"
                  onClick={() => setOrdenSubir(ord)}
                  className="bg-blue-600 hover:bg-blue-700 text-white text-xs px-3 py-1 rounded-lg font-semibold transition flex items-center gap-1"
                >
                  ⬆️ Subir archivos
                </button>
              )}
              {!readOnly && ord.estado === "pendiente" && !esPagada(ord.cotizacion) && !(Array.isArray(ord?.archivos) && ord.archivos.length > 0) && (
                <button
                  type="button"
                  onClick={() => handleCancelar(ord.id)}
                  className="text-xs text-red-400 hover:text-red-600 transition px-2 py-1 rounded border border-red-200 hover:border-red-400"
                >
                  Cancelar
                </button>
              )}
            </div>
          </div>
          {ord.indicaciones && (
            <p className="text-xs text-gray-600 mt-1.5 pl-7">{ord.indicaciones}</p>
          )}
          <p className="text-[11px] text-indigo-700 mt-1 pl-7 font-medium">
            Médico responsable: {medicoResponsable || 'No asignado'}
          </p>
          <p className="text-[10px] text-gray-400 mt-1 pl-7">
            Solicitado: {new Date(ord.fecha).toLocaleDateString("es-PE", { day: "2-digit", month: "short", year: "numeric" })}
            {ord.archivos?.length > 0 && ` · ${ord.archivos.length} archivo(s) adjunto(s)`}
          </p>

          {puedeVer(ord) && Array.isArray(ord.archivos) && ord.archivos.length > 0 && (
            <ul className="mt-2 pl-7 space-y-1" aria-label="Archivos subidos">
              {ord.archivos.map((a) => (
                <li key={a.id} className="flex items-center gap-2 text-xs text-gray-700">
                  <span aria-hidden="true">{a.es_dicom ? "🩻" : a.es_imagen ? "🖼️" : "📄"}</span>
                  <a
                    href={resolveOrdenImagenArchivoUrl(a.url)}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="min-w-0 truncate text-blue-700 hover:underline"
                    title={a.nombre_original}
                  >
                    {a.nombre_original}
                  </a>
                  <span className="shrink-0 text-gray-400">{formatearTamano(a.tamano)}</span>
                  {!readOnly && Boolean(ord?.can_upload_archivos) && (
                    <button
                      type="button"
                      onClick={() => handleEliminarArchivo(a)}
                      disabled={eliminandoId === Number(a.id)}
                      aria-label={`Eliminar ${a.nombre_original}`}
                      title="Eliminar este archivo"
                      className="ml-auto shrink-0 rounded border border-red-200 px-2 py-0.5 text-[11px] font-semibold text-red-500 transition hover:border-red-400 hover:bg-red-50 hover:text-red-700 disabled:opacity-50"
                    >
                      {eliminandoId === Number(a.id) ? "Eliminando..." : "🗑 Eliminar"}
                    </button>
                  )}
                </li>
              ))}
            </ul>
          )}

          <div className="mt-2">
            <CardInformeImagenologia
              ordenImagenId={Number(ord.id || 0)}
              tipoExamen={String(tipo || ord.tipo || "")}
              pacienteNombre={String(pacienteId || "")}
              medicoNombre={medicoNombre}
              canEdit={Boolean(ord?.can_edit_informe)}
              onInformeActualizado={() => cargarOrdenes(true)}
            />
          </div>

          <div className="mt-2">
            <VisorInformeImagenologiaHC
              ordenImagenId={Number(ord.id || 0)}
              servicioNombre={ord.servicios_nombres?.[0] || label}
              pacienteNombre={""}
            />
          </div>
        </div>
      );
      })}

      {ordenSubir && (
        <ModalSubidaRapidaImagenHC
          orden={ordenSubir}
          onClose={() => setOrdenSubir(null)}
          onUploaded={() => cargarOrdenes(true)}
        />
      )}
    </div>
  );
}

const STORAGE_KEY = "apoyo_diagnostico_tab";
const EXAMENES_CACHE_KEY = "hc_lab_examenes_cache_v1";
const EXAMENES_CACHE_TTL_MS = 10 * 60 * 1000;

export default function TabsApoyoDiagnostico({ consultaId, pacienteId, medicoId = 0, resultadosLab, documentosExternosLabCount = 0, ordenesLab = [], onBeforeNavigate, readOnly = false, onImprimirProcedimientos = null, onImprimirImagen = null }) {
  const [tab, setTab] = useState(() => sessionStorage.getItem(STORAGE_KEY) || "laboratorio");
  const [adjuntosImagenPorTipo, setAdjuntosImagenPorTipo] = useState({ rx: 0, ecografia: 0, tomografia: 0 });
  const navigate = useNavigate();
  const [anticipadaQuitadas, setAnticipadaQuitadas] = useState(() => new Set());

  const quitarCargaAnticipada = async (ordenId) => {
    const confirm = await Swal.fire({
      icon: "question",
      title: "Quitar condición de urgente",
      text: `La orden #${ordenId} volverá a requerir el pago de la cotización antes de procesarse en laboratorio.`,
      showCancelButton: true,
      confirmButtonText: "Quitar urgente",
      cancelButtonText: "Cancelar",
    });
    if (!confirm.isConfirmed) return;
    try {
      const res = await authFetch("api_ordenes_laboratorio.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "desactivar_carga_anticipada", orden_id: ordenId }),
      });
      const data = await res.json();
      if (!data?.success) throw new Error(data?.error || "No se pudo quitar la condición de urgente");
      setAnticipadaQuitadas((prev) => new Set(prev).add(Number(ordenId)));
    } catch (error) {
      Swal.fire("Error", error?.message || "No se pudo quitar la condición de urgente", "error");
    }
  };

  const cambiarTab = (t) => {
    sessionStorage.setItem(STORAGE_KEY, t);
    setTab(t);
  };
  const [examenes, setExamenes] = useState([]);
  const medicoNombre = React.useMemo(() => {
    try {
      const rawUsuario = sessionStorage.getItem("usuario");
      const rawMedico = sessionStorage.getItem("medico");
      const payload = rawUsuario ? JSON.parse(rawUsuario) : (rawMedico ? JSON.parse(rawMedico) : null);
      return [payload?.nombre, payload?.apellido].filter(Boolean).join(" ") || "";
    } catch {
      return "";
    }
  }, []);

  const flushDraftIfNeeded = useCallback(() => {
    try {
      if (typeof onBeforeNavigate === "function") onBeforeNavigate();
    } catch {
      // No bloquear navegacion por errores de guardado local.
    }
  }, [onBeforeNavigate]);

  const navigateWithDraft = useCallback((path) => {
    if (readOnly) return;
    flushDraftIfNeeded();
    navigate(path);
  }, [flushDraftIfNeeded, navigate, readOnly]);

  const abrirTabProcedimientos = () => {
    cambiarTab("procedimientos");
  };

  const normalizarTipoImagen = useCallback((tipoRaw, descripcionRaw = "") => {
    const tipo = String(tipoRaw || "").trim().toLowerCase();
    if (["rx", "rayosx", "rayos_x", "rayos x"].includes(tipo)) return "rx";
    if (tipo === "ecografia") return "ecografia";
    if (tipo === "tomografia") return "tomografia";

    const desc = String(descripcionRaw || "").toLowerCase();
    if (desc.includes("ecograf")) return "ecografia";
    if (desc.includes("tomograf") || /(^|\s)tac(\s|$)/i.test(desc)) return "tomografia";
    if (desc.includes("rayos x") || /(^|\s)rx(\s|$)/i.test(desc)) return "rx";
    return "";
  }, []);

  const cargarAdjuntosImagenPorTipo = useCallback((force = false) => {
    if (!consultaId) return;
    fetchOrdenesImagenConsulta(consultaId, { force: force === true })
      .then((data) => {
        const rows = Array.isArray(data?.ordenes) ? data.ordenes : [];
        const next = { rx: 0, ecografia: 0, tomografia: 0 };

        rows.forEach((o) => {
          const estado = String(o?.estado || "").trim().toLowerCase();
          if (estado === "cancelado") return;
          const tipo = normalizarTipoImagen(o?.tipo, o?.indicaciones || "");
          if (!tipo || !Object.prototype.hasOwnProperty.call(next, tipo)) return;
          const archivosCount = Array.isArray(o?.archivos) ? o.archivos.length : 0;
          next[tipo] += archivosCount;
        });

        setAdjuntosImagenPorTipo(next);
      })
      .catch(() => {
        // No bloquear UI si falla el refresco de adjuntos.
      });
  }, [consultaId, normalizarTipoImagen]);

  useEffect(() => {
    cargarAdjuntosImagenPorTipo();

    const refreshIfVisible = () => {
      if (typeof document !== "undefined" && document.visibilityState !== "visible") {
        return;
      }
      if (subidasImagenActivas > 0) return;
      cargarAdjuntosImagenPorTipo();
    };

    const onOrdenesActualizadas = () => cargarAdjuntosImagenPorTipo();

    const timerId = window.setInterval(refreshIfVisible, 15000);
    document.addEventListener("visibilitychange", refreshIfVisible);
    window.addEventListener("ordenes-imagen-actualizadas", onOrdenesActualizadas);

    return () => {
      window.clearInterval(timerId);
      document.removeEventListener("visibilitychange", refreshIfVisible);
      window.removeEventListener("ordenes-imagen-actualizadas", onOrdenesActualizadas);
    };
  }, [cargarAdjuntosImagenPorTipo]);

  // Cargar lista de exámenes para mapear IDs a nombres
  useEffect(() => {
    try {
      const cachedRaw = sessionStorage.getItem(EXAMENES_CACHE_KEY);
      if (cachedRaw) {
        const cached = JSON.parse(cachedRaw);
        const ts = Number(cached?.ts || 0);
        const rows = Array.isArray(cached?.data) ? cached.data : [];
        if (rows.length > 0 && Date.now() - ts < EXAMENES_CACHE_TTL_MS) {
          setExamenes(rows);
          return;
        }
      }
    } catch {
      // Cache invalido: continuar con fetch normal.
    }

    // Obtener catálogo de exámenes con credenciales (cookies de sesión)
    authFetch("api_examenes_laboratorio.php")
      .then((response) => response.json())
      .then((data) => {
        const rows = Array.isArray(data?.examenes) ? data.examenes : [];
        setExamenes(rows);
        try {
          sessionStorage.setItem(
            EXAMENES_CACHE_KEY,
            JSON.stringify({ ts: Date.now(), data: rows })
          );
        } catch {
          // Ignorar errores de storage.
        }
      })
      .catch((error) => console.error('Error al obtener exámenes:', error));
  }, []);

  // Mapa de id a nombre (dentro de la función, usando useMemo para eficiencia)
  const idToNombre = React.useMemo(() => {
    const map = {};
    for (const ex of examenes) {
      map[ex.id] = ex.nombre;
    }
    return map;
  }, [examenes]);

  const ordenesLabOrdenadas = React.useMemo(() => {
    if (!Array.isArray(ordenesLab) || ordenesLab.length === 0) return [];

    const resultadoFechaPorOrden = new Map();
    if (Array.isArray(resultadosLab)) {
      resultadosLab.forEach((r) => {
        const oid = Number(r?.orden_id || 0);
        if (!oid) return;
        const ts = r?.fecha ? new Date(r.fecha).getTime() : NaN;
        if (Number.isNaN(ts)) return;
        const previo = resultadoFechaPorOrden.get(oid);
        if (previo === undefined || ts > previo) {
          resultadoFechaPorOrden.set(oid, ts);
        }
      });
    }

    const getTs = (orden) => {
      const oid = Number(orden?.id || 0);
      const tsResultado = oid ? resultadoFechaPorOrden.get(oid) : undefined;
      if (tsResultado !== undefined) return tsResultado;
      const tsOrden = orden?.fecha ? new Date(orden.fecha).getTime() : NaN;
      return Number.isNaN(tsOrden) ? 0 : tsOrden;
    };

    return [...ordenesLab].sort((a, b) => {
      const diffTs = getTs(a) - getTs(b);
      if (diffTs !== 0) return diffTs;
      // Desempate estable para distinguir claramente la secuencia cuando comparten timestamp.
      return Number(a?.id || 0) - Number(b?.id || 0);
    });
  }, [ordenesLab, resultadosLab]);

  const hayResultadosRegistrados = React.useMemo(() => {
    if (!Array.isArray(resultadosLab) || resultadosLab.length === 0) return false;
    return resultadosLab.some((r) => {
      const val = r?.resultados;
      if (!val) return false;
      if (typeof val === 'string') return val.trim() !== '';
      if (typeof val === 'object') return Object.keys(val).length > 0;
      return true;
    });
  }, [resultadosLab]);

  const hayOrdenesCompletadas = React.useMemo(() => {
    if (!Array.isArray(ordenesLabOrdenadas) || ordenesLabOrdenadas.length === 0) return false;
    return ordenesLabOrdenadas.some((orden) => {
      const estadoVisual = String(orden?.estado_visual || orden?.estado || '').toLowerCase();
      return estadoVisual === 'completado' || Number(orden?.analisis_completos || 0) > 0;
    });
  }, [ordenesLabOrdenadas]);

  const puedeVerResultados = React.useMemo(() => {
    const totalDocs = Number(documentosExternosLabCount || 0);
    const hayDocumentosExternos = Number.isFinite(totalDocs) && totalDocs > 0;
    return hayResultadosRegistrados || hayOrdenesCompletadas || hayDocumentosExternos;
  }, [documentosExternosLabCount, hayResultadosRegistrados, hayOrdenesCompletadas]);

  const totalDocumentosExternos = React.useMemo(() => {
    const total = Number(documentosExternosLabCount || 0);
    return Number.isFinite(total) && total > 0 ? total : 0;
  }, [documentosExternosLabCount]);

  const resultadosConDatoPorOrden = React.useMemo(() => {
    const map = new Map();
    if (!Array.isArray(resultadosLab)) return map;
    resultadosLab.forEach((r) => {
      const oid = Number(r?.orden_id || 0);
      if (!oid) return;
      const val = r?.resultados;
      const conDato = !!val && (
        (typeof val === 'string' && val.trim() !== '') ||
        (typeof val === 'object' && Object.keys(val).length > 0)
      );
      if (conDato) map.set(oid, true);
    });
    return map;
  }, [resultadosLab]);

  const sinOrdenIdEnResultados = React.useMemo(() => {
    if (!Array.isArray(resultadosLab) || resultadosLab.length === 0) return true;
    return resultadosLab.every((r) => Number(r?.orden_id || 0) <= 0);
  }, [resultadosLab]);

  const formatFechaOrden = (value) => {
    if (!value) return "";
    const dt = new Date(value);
    if (Number.isNaN(dt.getTime())) return "";
    return dt.toLocaleString("es-PE", {
      day: "2-digit",
      month: "2-digit",
      year: "numeric",
      hour: "2-digit",
      minute: "2-digit",
      second: "2-digit",
    });
  };

  return (
    <div className="mb-4">
      <div className="flex flex-wrap gap-1 sm:gap-2 mb-2">
        <button type="button" onClick={() => cambiarTab("laboratorio")}
          className={`px-2 sm:px-3 py-1 rounded-t text-xs sm:text-sm ${tab === "laboratorio" ? "bg-blue-600 text-white" : "bg-gray-200"}`}>
          🧪 <span className="hidden sm:inline">Laboratorio</span><span className="sm:hidden">Lab</span>
        </button>
        <button type="button" onClick={() => cambiarTab("rx")}
          className={`px-2 sm:px-3 py-1 rounded-t text-xs sm:text-sm ${tab === "rx" ? "bg-blue-600 text-white" : "bg-gray-200"}`}>
          📸 <span className="hidden sm:inline">RX</span>
          {adjuntosImagenPorTipo.rx > 0 && (
            <span className="ml-1 inline-flex items-center rounded-full bg-white/90 text-blue-700 px-1.5 py-0.5 text-[10px] font-bold">
              {adjuntosImagenPorTipo.rx}
            </span>
          )}
        </button>
        <button type="button" onClick={() => cambiarTab("ecografia")}
          className={`px-2 sm:px-3 py-1 rounded-t text-xs sm:text-sm ${tab === "ecografia" ? "bg-blue-600 text-white" : "bg-gray-200"}`}>
          🫀 <span className="hidden sm:inline">Ecografía</span><span className="sm:hidden">Eco</span>
          {adjuntosImagenPorTipo.ecografia > 0 && (
            <span className="ml-1 inline-flex items-center rounded-full bg-white/90 text-blue-700 px-1.5 py-0.5 text-[10px] font-bold">
              {adjuntosImagenPorTipo.ecografia}
            </span>
          )}
        </button>
        <button type="button" onClick={() => cambiarTab("tomografia")}
          className={`px-2 sm:px-3 py-1 rounded-t text-xs sm:text-sm ${tab === "tomografia" ? "bg-blue-600 text-white" : "bg-gray-200"}`}>
          🔬 <span className="hidden sm:inline">Tomografía</span><span className="sm:hidden">TAC</span>
          {adjuntosImagenPorTipo.tomografia > 0 && (
            <span className="ml-1 inline-flex items-center rounded-full bg-white/90 text-blue-700 px-1.5 py-0.5 text-[10px] font-bold">
              {adjuntosImagenPorTipo.tomografia}
            </span>
          )}
        </button>
        <button type="button" onClick={abrirTabProcedimientos}
          className={`px-2 sm:px-3 py-1 rounded-t text-xs sm:text-sm ${tab === "procedimientos" ? "bg-blue-600 text-white" : "bg-gray-200"}`}>
          🛠️ <span className="hidden sm:inline">Procedimientos</span><span className="sm:hidden">Proc</span>
        </button>
        <button type="button" onClick={() => cambiarTab("operaciones")}
          className={`px-2 sm:px-3 py-1 rounded-t text-xs sm:text-sm ${tab === "operaciones" ? "bg-rose-600 text-white" : "bg-gray-200"}`}>
          🏥 <span className="hidden sm:inline">Operaciones</span><span className="sm:hidden">Op</span>
        </button>
      </div>
      <div className="border rounded-b bg-white p-3 overflow-hidden">
        {tab === "laboratorio" && (
          <>
            {!readOnly && (
              <button
                type="button"
                className="mb-4 bg-blue-600 text-white px-4 py-2 rounded hover:bg-blue-700 transition"
                onClick={() => navigateWithDraft(`/solicitud-laboratorio/${consultaId}`)}
              >
                Solicitar análisis de laboratorio
              </button>
            )}
            {/* Si no hay exámenes solicitados */}
            {(!ordenesLab || ordenesLab.length === 0) && (
              <div className="mb-3 p-2 bg-gray-50 border border-gray-200 rounded text-gray-600">
                No hay exámenes solicitados para esta consulta.
              </div>
            )}
            {/* Mostrar exámenes solicitados aunque no haya resultados */}
            {ordenesLabOrdenadas.length > 0 && (
              <div className="mb-3 p-2 bg-yellow-50 border border-yellow-300 rounded">
                <div className="font-semibold text-yellow-800 mb-1">Exámenes solicitados:</div>
                {ordenesLabOrdenadas.map((orden, idx) => (
                  <ul key={orden.id || idx} className="list-disc ml-5 text-sm">
                    <li className="text-xs text-slate-600 list-none ml-[-14px] mb-1">
                      {ordenesLabOrdenadas.length > 1 && idx === 0 && (
                        <span className="inline-flex items-center rounded-full border border-emerald-200 bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700 mr-1">
                          Primera solicitud
                        </span>
                      )}
                      {ordenesLabOrdenadas.length > 1 && idx === (ordenesLabOrdenadas.length - 1) && (
                        <span className="inline-flex items-center rounded-full border border-indigo-200 bg-indigo-50 px-2 py-0.5 text-[10px] font-semibold text-indigo-700 mr-1">
                          Última solicitud
                        </span>
                      )}
                      {Number(orden?.carga_anticipada || 0) === 1 && !anticipadaQuitadas.has(Number(orden?.id || 0)) && (
                        <>
                          <span
                            className="inline-flex items-center rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[10px] font-semibold text-amber-800 mr-1"
                            title="Se marcó carga anticipada: laboratorio puede procesar sin esperar el pago de la cotización"
                          >
                            ⚡ Urgente · carga anticipada
                          </span>
                          {!readOnly && Number(orden?.id || 0) > 0 && String(orden?.estado_visual || orden?.estado || '').toLowerCase() !== 'completado' && (
                            <button
                              type="button"
                              onClick={() => quitarCargaAnticipada(Number(orden.id))}
                              className="inline-flex items-center rounded-full border border-slate-300 bg-white px-2 py-0.5 text-[10px] font-semibold text-slate-700 hover:bg-slate-100 mr-1"
                              title="Quitar la condición de urgente si se marcó por error"
                            >
                              Quitar urgente
                            </button>
                          )}
                        </>
                      )}
                      {`Solicitud ${idx + 1}`}
                      {orden?.id ? ` · Orden #${orden.id}` : ''}
                      {' · '}
                      {String(orden?.origen_solicitud || '') === 'cotizacion' ? 'Origen: asociado por cotización' : 'Origen: solicitud en consulta'}
                      {orden?.cotizacion_numero ? ` · ${orden.cotizacion_numero}` : ''}
                      {orden?.registrado_por ? ` · Registrado por: ${orden.registrado_por}` : ''}
                      {formatFechaOrden(orden?.fecha) ? ` · ${formatFechaOrden(orden?.fecha)}` : ''}
                    </li>
                    {Array.isArray(orden.examenes) && orden.examenes.length > 0 ? (
                      orden.examenes.map((ex, i) => {
                        if (typeof ex === 'string' || typeof ex === 'number') {
                          return <li key={i}>{idToNombre[ex] || ex}</li>;
                        }
                        return <li key={i}>{ex.nombre || idToNombre[ex.id] || JSON.stringify(ex)}</li>;
                      })
                    ) : (
                      <li className="text-gray-500">Sin detalles de exámenes</li>
                    )}
                    <li className="text-xs text-gray-500">Estado: {(() => {
                      const estadoVisual = String(orden.estado_visual || orden.estado || 'pendiente').toLowerCase();
                      if (estadoVisual === 'completado') return 'completado';
                      if (Number(orden.analisis_completos || 0) > 0) return 'completado';
                      if (resultadosConDatoPorOrden.get(Number(orden.id || 0))) return 'completado';
                      // Legacy: resultados ligados por consulta_id sin orden_id.
                      if (hayResultadosRegistrados && sinOrdenIdEnResultados && ordenesLabOrdenadas.length === 1) {
                        return 'completado';
                      }
                      return estadoVisual || 'pendiente';
                    })()}</li>
                  </ul>
                ))}
                {/* Si hay exámenes pero aún no hay resultados */}
                {!hayResultadosRegistrados && !hayOrdenesCompletadas && (
                  <div className="mt-2 text-sm text-gray-500">Aún no hay resultados disponibles.</div>
                )}
              </div>
            )}
            {/* Botón para ver resultados si existen */}
            {puedeVerResultados && (
                <div className="mb-6 p-3 sm:p-4 bg-gradient-to-r from-green-50 to-emerald-50 border border-green-200 rounded-xl">
                  <div className="flex flex-col sm:flex-row items-start sm:items-center gap-3 mb-3">
                    <div className="w-8 h-8 sm:w-10 sm:h-10 bg-green-100 rounded-full flex items-center justify-center flex-shrink-0">
                      <svg className="w-4 h-4 sm:w-5 sm:h-5 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
                      </svg>
                    </div>
                    <div className="min-w-0 flex-1">
                      <h3 className="text-base sm:text-lg font-semibold text-green-800">Resultados Disponibles</h3>
                      <p className="text-xs sm:text-sm text-green-600">Los resultados de laboratorio ya están listos</p>
                      {totalDocumentosExternos > 0 && (
                        <div className="mt-2 inline-flex items-center gap-2 rounded-full border border-blue-200 bg-blue-50 px-2.5 py-1">
                          <span className="text-[10px] sm:text-xs font-semibold text-blue-700">
                            PDF/documentos externos subidos: {totalDocumentosExternos}
                          </span>
                        </div>
                      )}
                    </div>
                  </div>
                  <button
                    type="button"
                    className="w-full sm:w-auto inline-flex items-center justify-center gap-2 px-4 sm:px-6 py-2 sm:py-3 bg-gradient-to-r from-green-600 to-emerald-600 hover:from-green-700 hover:to-emerald-700 text-white rounded-xl font-semibold transition-all duration-200 hover:scale-105 shadow-lg hover:shadow-xl text-sm sm:text-base"
                    onClick={() => navigateWithDraft(`/resultados-laboratorio/${consultaId}`)}
                  >
                    <svg className="w-4 h-4 sm:w-5 sm:h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                    <span className="hidden sm:inline">📋 Ver Resultados de Laboratorio</span>
                    <span className="sm:hidden">📋 Ver Resultados</span>
                    <svg className="w-3 h-3 sm:w-4 sm:h-4 ml-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
                    </svg>
                  </button>
                </div>
              )}
            {/* Los resultados de laboratorio ya no se muestran aquí, solo en la página dedicada */}
          </>
        )}
        {tab === "rx" && (
          <PanelImagen tipo="rx" label="Rayos X" emoji="📸" color="sky" consultaId={consultaId} navigateWithDraft={navigateWithDraft} pacienteId={pacienteId} medicoNombre={medicoNombre} readOnly={readOnly} onImprimir={onImprimirImagen} />
        )}
        {tab === "ecografia" && (
          <PanelImagen tipo="ecografia" label="Ecografía" emoji="🫀" color="violet" consultaId={consultaId} navigateWithDraft={navigateWithDraft} pacienteId={pacienteId} medicoNombre={medicoNombre} readOnly={readOnly} onImprimir={onImprimirImagen} />
        )}
        {tab === "tomografia" && (
          <PanelImagen tipo="tomografia" label="Tomografía" emoji="🔬" color="amber" consultaId={consultaId} navigateWithDraft={navigateWithDraft} pacienteId={pacienteId} medicoNombre={medicoNombre} readOnly={readOnly} onImprimir={onImprimirImagen} />
        )}
        {tab === "procedimientos" && (
          <SolicitudProcedimientos consultaId={consultaId} readOnly={readOnly} onImprimir={onImprimirProcedimientos} />
        )}
        {tab === "operaciones" && <OperacionesPacienteHC pacienteId={pacienteId} medicoId={medicoId} />}
      </div>
    </div>
  );
}
