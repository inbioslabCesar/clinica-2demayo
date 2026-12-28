import { useState, useEffect } from "react";
import { flushSync } from "react-dom";
import { authFetch } from "../../utils/apiClient";

import ExamenesSelector from "./ExamenesSelector";
import ProtocolosLaboratorio from "./ProtocolosLaboratorio";
import ImpresionAnalisisLaboratorio from "../print/ImpresionAnalisisLaboratorio";
import { usePrintLaboratorio } from "../../hooks/usePrint";
import { cargarContextoImpresionConsulta } from "../../utils/contextoImpresionConsulta";

function toSafeText(value, fallback = "") {
  if (value === null || value === undefined) return fallback;
  if (Array.isArray(value)) {
    return value.map((item) => toSafeText(item, "")).filter(Boolean).join(", ");
  }
  if (typeof value === "object") {
    return fallback;
  }
  return String(value).trim() || fallback;
}

function toSafeMoney(value) {
  const amount = Number.parseFloat(value);
  return Number.isFinite(amount) ? amount : 0;
}

function normalizeExam(exam, index) {
  const rawId = exam?.id ?? `tmp-${index}`;
  const safeId = String(rawId);
  return {
    ...exam,
    safeId,
    nombreVisible: toSafeText(exam?.nombre, "Examen sin nombre"),
    metodologiaVisible: toSafeText(exam?.metodologia),
    condicionVisible: toSafeText(exam?.condicion_paciente),
    tiempoVisible: toSafeText(exam?.tiempo_resultado),
    precioPublico: toSafeMoney(exam?.precio_publico),
  };
}

export default function SolicitudLaboratorio({ consultaId, mostrarPrecios = true }) {
  // Calcular total cotización (precio público)
  // Preparado para usar precio convenio en el futuro
  // const totalConvenio = seleccionados.reduce((acc, ex) => acc + (parseFloat(ex.precio_convenio) || 0), 0);
  const [examenes, setExamenes] = useState([]);
  const [examenesDisponibles, setExamenesDisponibles] = useState([]);
  const [cargandoCatalogo, setCargandoCatalogo] = useState(false);
  const [guardando, setGuardando] = useState(false);
  const [msg, setMsg] = useState("");
  const [cargaAnticipada, setCargaAnticipada] = useState(false);
  const [cotizResult, setCotizResult] = useState(null); // {numero_comprobante, total}
  const [cargandoPreseleccion, setCargandoPreseleccion] = useState(false);
  const [tieneOrdenPendiente, setTieneOrdenPendiente] = useState(false);
  const [validandoPermiso, setValidandoPermiso] = useState(false);
  const [puedeEscribirOrden, setPuedeEscribirOrden] = useState(true);
  const [mensajePermiso, setMensajePermiso] = useState("");
  const [editandoProtocolo, setEditandoProtocolo] = useState(false);
  // Impresión de la solicitud desde esta misma pantalla (sin volver al final de la HC)
  const { componentRef: printLabRef, handlePrint: handlePrintLab } = usePrintLaboratorio();
  const [datosImpresion, setDatosImpresion] = useState(null);
  const [imprimiendo, setImprimiendo] = useState(false);
  const [guardadosKey, setGuardadosKey] = useState(null); // exámenes ya solicitados (ids ordenados) para saber si hay cambios sin solicitar
  const claveExamenes = (lista) => Array.from(new Set((lista || []).map((it) => String(typeof it === 'object' && it !== null ? it.id : it)))).sort().join(',');
  // Obtener todos los exámenes disponibles para mostrar nombres seleccionados
  useEffect(() => {
    setCargandoCatalogo(true);
    authFetch("api_examenes_laboratorio.php")
      .then(res => res.json())
      .then(data => setExamenesDisponibles(data.examenes || []))
      .finally(() => setCargandoCatalogo(false));
  }, []);

  useEffect(() => {
    let activo = true;

    async function validarPermisoConsulta() {
      const cid = Number.parseInt(consultaId, 10);
      if (!Number.isFinite(cid) || cid <= 0) {
        if (activo) {
          setPuedeEscribirOrden(false);
          setMensajePermiso("Consulta inválida para registrar solicitud.");
        }
        return;
      }

      setValidandoPermiso(true);
      try {
        const res = await authFetch(`api_ordenes_laboratorio.php?vista=permiso_consulta&consulta_id=${cid}`);
        const data = await res.json().catch(() => ({}));
        if (!activo) return;

        if (!res.ok || !data?.success) {
          setPuedeEscribirOrden(false);
          setMensajePermiso(data?.error || 'No se pudo validar permisos para esta consulta.');
          return;
        }

        const canWrite = data?.can_write !== false;
        setPuedeEscribirOrden(canWrite);
        setMensajePermiso(canWrite ? "" : (data?.error || 'No autorizado para crear órdenes en esta consulta.'));
      } catch {
        if (!activo) return;
        setPuedeEscribirOrden(false);
        setMensajePermiso('No se pudo validar permisos para esta consulta.');
      } finally {
        if (activo) setValidandoPermiso(false);
      }
    }

    async function hidratarDesdeOrdenPendiente() {
      const cid = Number.parseInt(consultaId, 10);
      if (!Number.isFinite(cid) || cid <= 0) return;

      setCargandoPreseleccion(true);
      try {
        const res = await authFetch(`api_ordenes_laboratorio.php?consulta_id=${cid}&vista=hc_fast`);
        const data = await res.json();
        const ordenes = Array.isArray(data?.ordenes) ? data.ordenes : [];
        const pendientes = ordenes.filter((ord) => String(ord?.estado || 'pendiente').toLowerCase() === 'pendiente');
        const pendienteEditable = pendientes.find((ord) => {
          const cotizacionId = Number.parseInt(ord?.cotizacion_id, 10) || 0;
          const totalPagado = Number.parseFloat(ord?.cotizacion_total_pagado) || 0;
          return !(cotizacionId > 0 && totalPagado > 0);
        }) || pendientes[0] || null;
        if (activo) setTieneOrdenPendiente(Boolean(pendienteEditable));

        // Precargar solo la orden pendiente activa para evitar arrastrar exámenes ya cobrados de ciclos anteriores.
        const examIds = Array.from(new Set(
          (Array.isArray(pendienteEditable?.examenes) ? pendienteEditable.examenes : [])
            .map((it) => {
              if (typeof it === 'object' && it !== null) return it.id;
              return it;
            })
            .map((id) => Number.parseInt(id, 10))
            .filter((id) => Number.isFinite(id) && id > 0)
        ));

        if (activo && examIds.length > 0) {
          setExamenes((prev) => (Array.isArray(prev) && prev.length > 0 ? prev : examIds));
        }
        if (activo) setGuardadosKey(claveExamenes(examIds));
      } catch {
        // Silencioso: si falla hidratación, el flujo manual sigue funcionando igual.
        if (activo) setTieneOrdenPendiente(false);
      } finally {
        if (activo) setCargandoPreseleccion(false);
      }
    }

    validarPermisoConsulta();
    hidratarDesdeOrdenPendiente();
    return () => {
      activo = false;
    };
  }, [consultaId]);

  // Declarar seleccionados después de los estados
  const selectedIds = new Set((examenes || []).map((id) => String(id)));
  const seleccionados = examenesDisponibles
    .filter((ex) => selectedIds.has(String(ex?.id ?? "")))
    .map((ex, index) => normalizeExam(ex, index));
  const puedeEnviar = guardando || validandoPermiso || editandoProtocolo || !puedeEscribirOrden || (examenes.length === 0 && !tieneOrdenPendiente)
    ? false
    : true;
  const totalPublico = seleccionados.reduce((acc, ex) => acc + ex.precioPublico, 0);
  // Preparado para usar precio convenio en el futuro
  // const totalConvenio = seleccionados.reduce((acc, ex) => acc + (parseFloat(ex.precio_convenio) || 0), 0);

  const handleSubmit = async (e) => {
    e?.preventDefault?.();
    let exito = false;
    setGuardando(true);
    setMsg("");
    setCotizResult(null);
    try {
      const response = await authFetch("api_ordenes_laboratorio.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ consulta_id: consultaId, examenes, carga_anticipada: cargaAnticipada }),
      });
      const d = await response.json().catch(() => ({}));
      if (!response.ok) {
        throw new Error(d.error ?? "Error al enviar la orden");
      }

      if (d.success) {
        const modo = String(d.modo || '').toLowerCase();
        const fueConsolidada = modo === 'consolidada' || modo === 'actualizada';
          const fueAdicional = modo === 'creada_adicional';
        const noRemovidos = Array.isArray(d.examenes_no_removidos_por_resultado)
          ? d.examenes_no_removidos_por_resultado
          : [];
        const examenesFinales = Array.isArray(d.examenes_finales)
          ? d.examenes_finales
          : examenes;
        if (d.numero_comprobante) {
          setCotizResult({ numero_comprobante: d.numero_comprobante, total: d.total ?? 0 });
          if (fueAdicional) {
            setMsg(`✅ Exámenes adicionales registrados · Cotización ${d.numero_comprobante} generada`);
          } else {
            setMsg(fueConsolidada
              ? `✅ Solicitud actualizada · Cotización ${d.numero_comprobante} consolidada`
              : `✅ Orden enviada · Cotización ${d.numero_comprobante} generada`);
          }
        } else {
          if (modo === 'cancelada_por_vacio') {
            setMsg('✅ Solicitud vaciada y cancelada correctamente');
          } else if (modo === 'sin_cambios') {
            setMsg('✅ No hubo cambios: no se agregaron exámenes nuevos');
          } else {
            setMsg(fueConsolidada ? "✅ Solicitud actualizada correctamente" : "✅ Orden enviada correctamente");
          }
        }

        if (noRemovidos.length > 0) {
          const lista = noRemovidos.join(', ');
          setMsg(`✅ Solicitud actualizada. Algunos exámenes no se quitaron porque ya tienen resultados: ${lista}.`);
        }

        setExamenes(examenesFinales);
        setGuardadosKey(claveExamenes(examenesFinales));
        exito = true;
        setTieneOrdenPendiente(modo !== 'cancelada_por_vacio');
        setCargaAnticipada(false);
        setTimeout(() => { setMsg(""); setCotizResult(null); }, 6000);
      } else {
        throw new Error(d.error ?? "Error al enviar la orden");
      }
    } catch (err) {
      setMsg(`Error: ${err.message ?? "Intente nuevamente."}`);
      setTimeout(() => setMsg(""), 5000);
    } finally {
      setGuardando(false);
    }
    return exito;
  };

  const imprimirSolicitud = async () => {
    if (imprimiendo || guardando) return;
    setImprimiendo(true);
    try {
      // Si hay exámenes marcados que aún no se solicitaron, primero se solicitan (no se imprime algo que no existe).
      if (examenes.length > 0 && claveExamenes(examenes) !== guardadosKey) {
        const seguir = window.confirm('Hay exámenes seleccionados que aún no se han solicitado.\n¿Solicitarlos ahora e imprimir?');
        if (!seguir) return;
        const ok = await handleSubmit(null);
        if (!ok) return;
      }
      const cid = Number.parseInt(consultaId, 10);
      const [contexto, resOrdenes] = await Promise.all([
        cargarContextoImpresionConsulta(cid),
        authFetch(`api_ordenes_laboratorio.php?consulta_id=${cid}&vista=hc_fast&_t=${Date.now()}`, { cache: 'no-store' }).then((r) => r.json()),
      ]);
      const ordenes = (Array.isArray(resOrdenes?.ordenes) ? resOrdenes.ordenes : [])
        .filter((o) => !['cancelada', 'cancelado'].includes(String(o?.estado || '').toLowerCase()));
      if (ordenes.length === 0) {
        setMsg('No hay solicitudes de laboratorio para imprimir.');
        setTimeout(() => setMsg(''), 4000);
        return;
      }
      flushSync(() => setDatosImpresion({ ...contexto, ordenes }));
      handlePrintLab();
    } catch (err) {
      setMsg(`Error: ${err?.message || 'No se pudo preparar la impresión.'}`);
      setTimeout(() => setMsg(''), 5000);
    } finally {
      setImprimiendo(false);
    }
  };

  return (
    <div className="bg-gradient-to-br from-emerald-50 via-teal-50 to-cyan-50 border border-emerald-200 rounded-xl p-4 sm:p-6 shadow-lg">
      {/* Encabezado con icono */}
      <div className="flex flex-col sm:flex-row sm:items-center gap-3 mb-6">
        <div className="w-12 h-12 bg-gradient-to-br from-emerald-500 to-teal-600 rounded-xl flex items-center justify-center shadow-md shrink-0">
          <svg className="w-7 h-7 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
          </svg>
        </div>
        <div className="min-w-0">
          <h3 className="text-lg sm:text-xl font-bold text-emerald-800">🔬 Solicitud de Análisis de Laboratorio</h3>
          <p className="text-sm text-emerald-600">Seleccione los exámenes requeridos para el diagnóstico</p>
        </div>
      </div>

      <form onSubmit={handleSubmit} className="space-y-6">
        <ProtocolosLaboratorio
          consultaId={consultaId}
          seleccion={examenes}
          setSeleccion={setExamenes}
          onEditandoChange={setEditandoProtocolo}
        />
        {/* Selector de exámenes con estilo mejorado */}
        <div className="bg-white rounded-lg border border-emerald-100 p-4 shadow-sm">
          <div className="flex items-center gap-2 mb-3">
            <svg className="w-5 h-5 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5H7a2 2 0 00-2 2v10a2 2 0 002 2h8a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01" />
            </svg>
            <label className="font-semibold text-emerald-800">Exámenes Disponibles:</label>
          </div>
          {cargandoPreseleccion && (
            <p className="text-xs text-emerald-700 mb-2">Cargando exámenes ya solicitados...</p>
          )}
          {validandoPermiso && (
            <p className="text-xs text-amber-700 mb-2">Validando permisos de la consulta...</p>
          )}
          {!puedeEscribirOrden && mensajePermiso && (
            <p className="text-xs text-red-700 mb-2">{mensajePermiso}</p>
          )}
          <ExamenesSelector
            selected={examenes}
            setSelected={setExamenes}
            examenesCatalogo={examenesDisponibles}
            cargandoCatalogo={cargandoCatalogo}
          />
        </div>

        {/* Panel de exámenes seleccionados */}
        {examenes.length > 0 && (
          <div className="bg-gradient-to-r from-blue-50 to-indigo-50 border border-blue-200 rounded-lg p-4 shadow-sm">
            <div className="flex items-center gap-2 mb-3">
              <svg className="w-5 h-5 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" />
              </svg>
              <span className="font-semibold text-blue-800">📋 Exámenes Seleccionados ({examenes.length})</span>
            </div>
            <div className="max-h-96 overflow-y-auto grid grid-cols-1 md:grid-cols-2 gap-3">
              {seleccionados.map(ex => (
                <div key={ex.safeId} className="bg-white rounded-lg p-3 border border-blue-100 shadow-sm">
                  <div className="flex items-start gap-3">
                    <div className="w-8 h-8 bg-blue-100 rounded-full flex items-center justify-center flex-shrink-0">
                      <svg className="w-4 h-4 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z" />
                      </svg>
                    </div>
                    <div className="flex-1">
                      <h4 className="font-medium text-blue-900">{ex.nombreVisible}</h4>
                      {mostrarPrecios && (
                        <div className="text-sm text-green-700 font-semibold mt-1">Precio público: S/ {ex.precioPublico.toFixed(2)}</div>
                      )}
                      {/* Futuro: <div className="text-xs text-blue-700">Precio convenio: S/ {parseFloat(ex.precio_convenio).toFixed(2)}</div> */}
                      {(ex.condicionVisible || ex.tiempoVisible) && (
                        <div className="mt-1 space-y-1">
                          {ex.condicionVisible && (
                            <div className="flex items-center gap-1">
                              <svg className="w-3 h-3 text-amber-500" fill="currentColor" viewBox="0 0 20 20">
                                <path fillRule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clipRule="evenodd" />
                              </svg>
                              <span className="text-xs text-amber-700 font-medium">{ex.condicionVisible}</span>
                            </div>
                          )}
                          {ex.tiempoVisible && (
                            <div className="flex items-center gap-1">
                              <svg className="w-3 h-3 text-gray-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                              </svg>
                              <span className="text-xs text-gray-600">⏱️ {ex.tiempoVisible}</span>
                            </div>
                          )}
                        </div>
                      )}
                    </div>
                  </div>
                </div>
              ))}
            </div>
            {/* Total cotización */}
            {mostrarPrecios && (
              <div className="mt-4 p-4 bg-green-50 border border-green-200 rounded-lg text-green-800 font-bold text-lg flex justify-end">
                Total cotización: S/ {totalPublico.toFixed(2)}
                {/* Futuro: Total convenio: S/ {totalConvenio.toFixed(2)} */}
              </div>
            )}
          </div>
        )}

        {/* Carga anticipada */}
        <label className="flex items-center gap-3 p-3 bg-amber-50 border border-amber-200 rounded-xl cursor-pointer hover:bg-amber-100 transition">
          <input
            type="checkbox"
            checked={cargaAnticipada}
            onChange={(e) => setCargaAnticipada(e.target.checked)}
            className="w-4 h-4 accent-amber-500"
          />
          <div>
            <p className="font-semibold text-amber-800 text-sm">⚡ Urgente — Carga anticipada</p>
            <p className="text-xs text-amber-600">Permite subir resultados sin esperar el pago de la cotización.</p>
          </div>
        </label>

        {/* Botón de envío y mensajes */}
        <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
          <button 
            type="submit" 
            className={`
              px-6 py-3 rounded-lg font-semibold text-white shadow-lg transition-all duration-200
              flex items-center gap-2 min-w-[140px] justify-center w-full sm:w-auto
              ${!puedeEnviar
                ? 'bg-gray-400 cursor-not-allowed' 
                : 'bg-gradient-to-r from-emerald-600 to-teal-700 hover:from-emerald-700 hover:to-teal-800 hover:shadow-xl transform hover:-translate-y-0.5'
              }
            `}
            disabled={!puedeEnviar}
          >
            {guardando ? (
              <>
                <svg className="animate-spin w-5 h-5" fill="none" viewBox="0 0 24 24">
                  <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"/>
                  <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"/>
                </svg>
                <span>Enviando...</span>
              </>
            ) : (
              <>
                <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                  <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8" />
                </svg>
                <span>{examenes.length === 0 && tieneOrdenPendiente ? 'Guardar cambios' : 'Solicitar Exámenes'}</span>
              </>
            )}
          </button>

          <button
            type="button"
            onClick={imprimirSolicitud}
            disabled={imprimiendo || guardando || (examenes.length === 0 && !tieneOrdenPendiente)}
            className="inline-flex items-center justify-center gap-2 rounded-xl border border-emerald-300 bg-white px-5 py-3 text-sm font-semibold text-emerald-800 shadow-sm hover:bg-emerald-50 disabled:cursor-not-allowed disabled:opacity-50"
            title="Imprimir la solicitud de laboratorio de esta consulta"
          >
            {imprimiendo ? 'Preparando...' : '🖨️ Imprimir'}
          </button>

          {/* Contador de exámenes seleccionados */}
          <div className="text-sm text-emerald-700 font-medium text-center sm:text-right">
            {examenes.length === 0 ? (
              <span className="text-gray-500">Ningún examen seleccionado</span>
            ) : (
              <span>✅ {examenes.length} examen{examenes.length !== 1 ? 'es' : ''} seleccionado{examenes.length !== 1 ? 's' : ''}</span>
            )}
          </div>
        </div>

        {/* Mensaje de confirmación o error */}
        {msg && (
          <div className={`
            rounded-lg p-4 border shadow-sm flex items-start gap-3
            ${msg.startsWith('✅') 
              ? 'bg-green-50 border-green-200 text-green-800' 
              : 'bg-red-50 border-red-200 text-red-800'
            }
          `}>
            <span className="font-semibold flex-1">{msg}</span>
          </div>
        )}
        {cotizResult && (
          <div className="rounded-lg p-3 bg-blue-50 border border-blue-200 text-blue-800 text-sm">
            <p className="font-bold">Cotización: {cotizResult.numero_comprobante}</p>
            <p>Total: S/ {toSafeMoney(cotizResult.total).toFixed(2)} — pendiente de pago en recepción</p>
          </div>
        )}
      </form>

      {/* Hoja de impresión (oculta) de la solicitud de laboratorio */}
      <div style={{ position: 'absolute', top: '-9999px', left: '-9999px' }}>
        <div ref={printLabRef}>
          {datosImpresion && (
            <ImpresionAnalisisLaboratorio
              paciente={datosImpresion.paciente}
              ordenesLaboratorio={datosImpresion.ordenes}
              medicoInfo={datosImpresion.medicoInfo}
              firmaMedico={datosImpresion.firmaMedico}
              configuracionClinica={datosImpresion.configuracionClinica}
            />
          )}
        </div>
      </div>
    </div>
  );
}
