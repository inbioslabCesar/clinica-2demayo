import React, { useEffect, useMemo, useRef, useState } from "react";
import Swal from "sweetalert2";

import { authFetch } from "../../utils/apiClient";
import { getFechaLimaISO, resolverFechaConsulta } from "../../utils/cajaFecha";
import AperturaCajaForm from "./AperturaCajaForm";
import Modal from "../comunes/Modal";
import CajaActionButtons from "./CajaActionButtons";
import CajaResumenDiario from "./CajaResumenDiario";
import CajaRecepcionistasResumen from "./CajaRecepcionistasResumen";
import ModalCorregirApertura from "./ModalCorregirApertura";

function waitMs(ms) {
  return new Promise((resolve) => window.setTimeout(resolve, ms));
}

async function fetchJsonWithRetry(url, options = {}, { attempts = 3, baseDelayMs = 220 } = {}) {
  let lastError = null;
  for (let attempt = 1; attempt <= attempts; attempt += 1) {
    try {
      const response = await authFetch(url, options);
      const status = Number(response?.status || 0);
      const contentType = String(response?.headers?.get?.("content-type") || "").toLowerCase();
      const looksJson = contentType.includes("application/json") || contentType.includes("+json");
      const retryableStatus = status === 429 || status >= 500;

      const data = looksJson ? await response.json().catch(() => null) : null;
      if (response?.ok && data && typeof data === "object") {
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

export default function CajaAdminDashboard() {
  const [resumen, setResumen] = useState(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [cajaAbierta, setCajaAbierta] = useState(false);
  const [cajaActual, setCajaActual] = useState(null);
  const [usuario, setUsuario] = useState(null);
  const [showModal, setShowModal] = useState(false);
  const [showCorregirAperturaModal, setShowCorregirAperturaModal] = useState(false);
  const [fechaConsulta, setFechaConsulta] = useState(() => getFechaLimaISO(0));
  // true mientras se mira "hoy": la fecha avanza sola al cambiar el día (una pestaña abierta de ayer no debe seguir preguntando por ayer).
  const [sigueHoy, setSigueHoy] = useState(true);
  const resumenInFlightRef = useRef(false);
  const lastCajaActualFetchTsRef = useRef(0);
  // ...existing code...

  // Función para cargar resumen (reutilizable)
  const fetchResumen = async ({ silent = false, fecha = null } = {}) => {
    if (resumenInFlightRef.current) return;
    resumenInFlightRef.current = true;
    const fechaObjetivo = String(fecha || fechaConsulta || getFechaLimaISO(0));
    if (!silent) setLoading(true);
    try {
      const params = new URLSearchParams();
      if (fechaObjetivo) {
        params.set("fecha", fechaObjetivo);
      }
      const url = `api_resumen_diario.php${params.toString() ? `?${params.toString()}` : ""}`;
      const data = await fetchJsonWithRetry(url, { cache: "no-store" }, { attempts: 3, baseDelayMs: 240 });
      if (data.success) {
        setResumen(data);
        setError("");
        const abierta = data.caja_abierta === true || data.caja_abierta === 1;
        setCajaAbierta(abierta);

        if (abierta) {
          const nowTs = Date.now();
          const shouldRefreshCajaActual = !silent
            || !cajaActual
            || (nowTs - lastCajaActualFetchTsRef.current) >= 30000;

          if (!shouldRefreshCajaActual) {
            return;
          }

          try {
            const dataCaja = await fetchJsonWithRetry("api_caja_actual.php", { cache: "no-store" }, { attempts: 2, baseDelayMs: 180 });
            if (dataCaja?.success && dataCaja?.caja) {
              setCajaActual(dataCaja.caja);
              lastCajaActualFetchTsRef.current = nowTs;
            } else {
              if (!silent) {
                setCajaActual(null);
              }
            }
          } catch {
            if (!silent) {
              setCajaActual(null);
            }
          }
        } else {
          setCajaActual(null);
          lastCajaActualFetchTsRef.current = 0;
        }
      } else {
        if (!silent) {
          setError(data.error || "Error al cargar resumen");
        }
      }
    } catch {
      if (!silent) {
        setError("Error de conexión");
      }
    } finally {
      resumenInFlightRef.current = false;
      if (!silent) setLoading(false);
    }
  };

  useEffect(() => {
    const usuarioSession = JSON.parse(sessionStorage.getItem("usuario") || "{}");
    setUsuario(usuarioSession);
    fetchResumen({ fecha: fechaConsulta });

    const timerId = window.setInterval(() => {
      fetchResumen({ silent: true, fecha: fechaConsulta });
    }, 10000);

    return () => {
      window.clearInterval(timerId);
    };
  }, [fechaConsulta]);

  useEffect(() => {
    const alinearConHoy = () => {
      const nueva = resolverFechaConsulta({ fechaConsulta, sigueHoy, hoy: getFechaLimaISO(0) });
      if (nueva !== fechaConsulta) setFechaConsulta(nueva);
    };
    alinearConHoy();
    const timerId = window.setInterval(alinearConHoy, 30000);
    const alVolver = () => { if (document.visibilityState !== "hidden") alinearConHoy(); };
    window.addEventListener("focus", alVolver);
    document.addEventListener("visibilitychange", alVolver);
    return () => {
      window.clearInterval(timerId);
      window.removeEventListener("focus", alVolver);
      document.removeEventListener("visibilitychange", alVolver);
    };
  }, [fechaConsulta, sigueHoy]);

  const esFechaHoy = String(fechaConsulta || "") === getFechaLimaISO(0);

  const cajasRecepcionistas = useMemo(() => {
    if (!Array.isArray(resumen?.cajas_resumen)) return [];
    return resumen.cajas_resumen.filter((caja) => {
      const rol = (caja.usuario_rol || caja.rol || caja.user_rol || "").toString().toLowerCase();
      return rol.includes("recepcionista");
    });
  }, [resumen]);

  const obtenerTotalCobradoRealCaja = (caja) => {
    const estado = String(caja?.estado || "").toLowerCase();
    const controlRealDisponible = Number(caja?.control_real_disponible || 0) === 1
      && Number(caja?.cierre_pendiente_cuadre || 0) !== 1;

    if (estado === "cerrada" && controlRealDisponible) {
      const totalEfectivo = Number(caja?.total_efectivo || 0);
      const totalYape = Number(caja?.total_yape || 0);
      const totalPlin = Number(caja?.total_plin || 0);
      const totalTarjetas = Number(caja?.total_tarjetas || 0);
      const totalTransferencias = Number(caja?.total_transferencias || 0);
      return totalEfectivo + totalYape + totalPlin + totalTarjetas + totalTransferencias;
    }

    return Number(caja?.total_caja || 0);
  };

  const consolidadoRecepcion = useMemo(() => {
    const totalIngresos = cajasRecepcionistas.reduce((acc, caja) => acc + obtenerTotalCobradoRealCaja(caja), 0);
    const totalGanancia = cajasRecepcionistas.reduce((acc, caja) => acc + Number(caja?.ganancia_dia || 0), 0);
    const cajasAbiertas = cajasRecepcionistas.filter((caja) => String(caja?.estado || "").toLowerCase() === "abierta").length;
    const usuariosUnicos = new Set(cajasRecepcionistas.map((caja) => String(caja?.usuario_id || "")).filter(Boolean)).size;
    return {
      totalIngresos,
      totalGanancia,
      cajasAbiertas,
      usuariosUnicos,
    };
  }, [cajasRecepcionistas]);

  const controlRealRecepcion = useMemo(() => {
    const cajasPendientesRegularizacion = cajasRecepcionistas.filter((caja) => {
      const estado = String(caja?.estado || "").toLowerCase();
      return estado === "cerrada" && Number(caja?.cierre_pendiente_cuadre || 0) === 1;
    });

    const cajasCerradas = cajasRecepcionistas.filter((caja) => {
      const estado = String(caja?.estado || "").toLowerCase();
      return estado === "cerrada" && Number(caja?.control_real_disponible || 0) === 1 && Number(caja?.cierre_pendiente_cuadre || 0) !== 1;
    });

    const cajasConCuadreEfectivo = cajasCerradas.filter((caja) => Math.abs(Number(caja?.diferencia || 0)) < 0.01).length;
    const cajasConVirtualRegistrado = cajasCerradas.filter((caja) => caja?.diferencia_virtual_cierre !== null && caja?.diferencia_virtual_cierre !== undefined).length;
    const cajasConCuadreVirtual = cajasCerradas.filter((caja) => {
      const dv = caja?.diferencia_virtual_cierre;
      return dv !== null && dv !== undefined && Math.abs(Number(dv || 0)) < 0.01;
    }).length;
    const diferenciaEfectivoTotal = cajasCerradas.reduce((acc, caja) => acc + Number(caja?.diferencia || 0), 0);
    const diferenciaVirtualTotal = cajasCerradas.reduce((acc, caja) => {
      const dv = caja?.diferencia_virtual_cierre;
      return acc + (dv === null || dv === undefined ? 0 : Number(dv || 0));
    }, 0);
    const efectivoEsperadoTotal = cajasCerradas.reduce((acc, caja) => acc + Number(caja?.efectivo_esperado_cierre || 0), 0);
    const efectivoContadoTotal = cajasCerradas.reduce((acc, caja) => acc + Number(caja?.monto_contado || 0), 0);
    const virtualCobradoTotal = cajasCerradas.reduce((acc, caja) => acc + Number(caja?.virtual_cobrado_cierre || 0), 0);
    const virtualContadoTotal = cajasCerradas.reduce((acc, caja) => {
      const vc = caja?.virtual_contado_cierre;
      return acc + (vc === null || vc === undefined ? 0 : Number(vc || 0));
    }, 0);

    return {
      cajasCerradas: cajasCerradas.length,
      cajasPendientesRegularizacion: cajasPendientesRegularizacion.length,
      cajasConCuadreEfectivo,
      cajasConVirtualRegistrado,
      cajasConCuadreVirtual,
      diferenciaEfectivoTotal,
      diferenciaVirtualTotal,
      efectivoEsperadoTotal,
      efectivoContadoTotal,
      virtualCobradoTotal,
      virtualContadoTotal,
    };
  }, [cajasRecepcionistas]);

  const esAdmin = String(usuario?.rol || "").toLowerCase() === "administrador";
  const estadoCajaTexto = cajaAbierta ? "Caja abierta" : "Caja cerrada";
  const estadoCajaClass = cajaAbierta
    ? "border-emerald-200 bg-emerald-50 text-emerald-700"
    : "border-slate-200 bg-slate-100 text-slate-700";
  const cajasSinCuadreEfectivo = Math.max(0, Number(controlRealRecepcion?.cajasCerradas || 0) - Number(controlRealRecepcion?.cajasConCuadreEfectivo || 0));
  const cajasPendienteCuadreTotal = cajasSinCuadreEfectivo + Number(controlRealRecepcion?.cajasPendientesRegularizacion || 0);

  const handleRegularizarTraspasos = async () => {
    try {
      const data = await authFetch("api_caja_traspasos.php?scope=admin_pendientes", { cache: "no-store" }).then((r) => r.json());
      if (!data?.success) {
        await Swal.fire("No se pudo cargar", data?.error || "Intenta nuevamente.", "error");
        return;
      }

      const pendientes = Array.isArray(data.pendientes) ? data.pendientes : [];
      if (pendientes.length === 0) {
        await Swal.fire("Sin pendientes", "No hay traspasos pendientes por regularizar.", "info");
        return;
      }

      const opciones = pendientes.reduce((acc, traspaso) => {
        const id = Number(traspaso.id || 0);
        if (!id) return acc;
        const recibe = String(traspaso.recibe_nombre || `Usuario #${traspaso.usuario_recibe_id || "?"}`);
        const entrega = String(traspaso.entrega_nombre || `Usuario #${traspaso.usuario_entrega_id || "?"}`);
        const monto = Number(traspaso.monto || 0).toFixed(2);
        const fecha = String(traspaso.fecha_entrega || "").slice(0, 16).replace("T", " ");
        const flagCajaAbierta = Number(traspaso.caja_abierta_destino_id || 0) > 0 ? " | Caja abierta" : "";
        acc[id] = `${recibe} recibe S/ ${monto} de ${entrega} (${fecha})${flagCajaAbierta}`;
        return acc;
      }, {});

      const seleccion = await Swal.fire({
        title: "Regularizar traspaso pendiente",
        text: "Selecciona el traspaso que quieres marcar como recibido.",
        input: "select",
        inputOptions: opciones,
        inputPlaceholder: "Selecciona traspaso",
        showCancelButton: true,
        confirmButtonText: "Regularizar",
        cancelButtonText: "Cancelar",
        inputValidator: (value) => (value ? undefined : "Selecciona un traspaso."),
      });
      if (!seleccion.isConfirmed) return;

      const confirmar = await Swal.fire({
        title: "Confirmar regularización",
        text: "Esta acción marcará el traspaso como recibido de forma manual.",
        icon: "warning",
        showCancelButton: true,
        confirmButtonText: "Sí, regularizar",
        cancelButtonText: "No",
      });
      if (!confirmar.isConfirmed) return;

      const payload = {
        action: "regularizar_pendiente_admin",
        traspaso_id: Number(seleccion.value || 0),
      };

      const resultado = await authFetch("api_caja_traspasos.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      }).then((r) => r.json());

      if (!resultado?.success) {
        await Swal.fire("No se pudo regularizar", resultado?.error || "Intenta nuevamente.", "error");
        return;
      }

      await Swal.fire("Regularizado", resultado?.message || "Traspaso regularizado correctamente.", "success");
      await fetchResumen({ silent: true });
      window.dispatchEvent(new CustomEvent("caja-apertura-realizada"));
    } catch {
      await Swal.fire("Error", "No se pudo completar la regularización.", "error");
    }
  };

  if (loading)
    return <div className="p-8 text-center">Cargando resumen...</div>;
  if (error) return <div className="p-8 text-center text-red-600">{error}</div>;
  if (!resumen) return null;

  return (
    <div className="mx-auto w-full max-w-7xl">
      <div className="grid grid-cols-1 gap-4 xl:grid-cols-[300px_minmax(0,1fr)]">
        <aside className="h-fit rounded-3xl border border-slate-200 bg-white/95 p-4 shadow-lg xl:sticky xl:top-4">
          <div className="mb-4 rounded-2xl border border-slate-200 bg-slate-50 p-3">
            <div className="text-[11px] font-semibold uppercase tracking-[0.16em] text-slate-500">Estado actual</div>
            <div className={`mt-2 inline-flex items-center rounded-full border px-2.5 py-1 text-xs font-semibold ${estadoCajaClass}`}>{estadoCajaTexto}</div>
            <div className="mt-2 text-xs text-slate-600">Responsable: {cajaActual?.usuario_nombre || usuario?.nombre || "Sin asignar"}</div>
          </div>

          <CajaActionButtons
            cajaAbierta={cajaAbierta}
            usuario={usuario}
            setShowModal={setShowModal}
            onCorregirApertura={() => setShowCorregirAperturaModal(true)}
            onRegularizarTraspasos={handleRegularizarTraspasos}
          />
        </aside>

        <main className="space-y-4">
          <div className="rounded-2xl border border-slate-200 bg-white/95 p-3 shadow-sm">
            <div className="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
              <div>
                <div className="text-[11px] font-semibold uppercase tracking-[0.16em] text-slate-500">Fecha del reporte</div>
                <div className="mt-1 text-sm text-slate-600">
                  {esFechaHoy ? "Mostrando datos del día actual" : `Mostrando histórico del ${fechaConsulta}`}
                </div>
              </div>
              <div className="flex items-end gap-2">
                <label className="flex flex-col text-xs font-semibold text-slate-600">
                  Fecha
                  <input
                    type="date"
                    value={fechaConsulta}
                    onChange={(e) => {
                      setFechaConsulta(e.target.value);
                      setSigueHoy(e.target.value === getFechaLimaISO(0));
                    }}
                    className="mt-1 rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm text-slate-900"
                  />
                </label>
                {!esFechaHoy && (
                  <button
                    type="button"
                    onClick={() => { setFechaConsulta(getFechaLimaISO(0)); setSigueHoy(true); }}
                    className="rounded-lg border border-cyan-300 bg-cyan-50 px-3 py-2 text-xs font-semibold text-cyan-700 hover:bg-cyan-100"
                  >
                    Ir a hoy
                  </button>
                )}
              </div>
            </div>
          </div>

          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <div className="rounded-2xl border border-cyan-200 bg-gradient-to-br from-cyan-50 to-blue-100 p-3 shadow-sm">
              <div className="text-[11px] font-semibold uppercase tracking-wide text-cyan-700">Cobrado real recep.</div>
              <div className="mt-1 text-2xl font-black text-cyan-900">S/ {Number(consolidadoRecepcion.totalIngresos || 0).toFixed(2)}</div>
            </div>
            <div className="rounded-2xl border border-emerald-200 bg-gradient-to-br from-emerald-50 to-teal-100 p-3 shadow-sm">
              <div className="text-[11px] font-semibold uppercase tracking-wide text-emerald-700">Ganancia recep.</div>
              <div className="mt-1 text-2xl font-black text-emerald-900">S/ {Number(consolidadoRecepcion.totalGanancia || 0).toFixed(2)}</div>
            </div>
            <div className="rounded-2xl border border-violet-200 bg-gradient-to-br from-violet-50 to-fuchsia-100 p-3 shadow-sm">
              <div className="text-[11px] font-semibold uppercase tracking-wide text-violet-700">Cajas cerradas</div>
              <div className="mt-1 text-2xl font-black text-violet-900">{Number(controlRealRecepcion.cajasCerradas || 0)}</div>
            </div>
            <div className="rounded-2xl border border-rose-200 bg-gradient-to-br from-rose-50 to-orange-100 p-3 shadow-sm">
              <div className="text-[11px] font-semibold uppercase tracking-wide text-rose-700">Pendiente de cuadre</div>
              <div className="mt-1 text-2xl font-black text-rose-900">{cajasPendienteCuadreTotal}</div>
            </div>
          </div>

          <div className="rounded-3xl border border-slate-200 bg-white/95 p-3 shadow-lg sm:p-4">
            <CajaResumenDiario
              resumen={resumen}
              adminRecepConsolidado={esAdmin ? consolidadoRecepcion : null}
              adminControlRealConsolidado={esAdmin ? controlRealRecepcion : null}
            />
          </div>

          {esAdmin && (
            <div className="rounded-3xl border border-slate-200 bg-white/95 p-3 shadow-lg sm:p-4">
              <CajaRecepcionistasResumen cajasRecep={cajasRecepcionistas} />
            </div>
          )}
        </main>
      </div>

      <Modal open={showModal} onClose={() => setShowModal(false)}>
        <div className="p-2 sm:p-4">
          <h3 className="text-lg font-bold text-blue-800 mb-4">Apertura de Caja</h3>
          <AperturaCajaForm
            usuario={usuario}
            onApertura={async () => {
              setShowModal(false);
              // Tras abrir (o saber que ya estaba abierta) se vuelve a "hoy", aunque la pantalla estuviera en otra fecha.
              const hoy = getFechaLimaISO(0);
              setSigueHoy(true);
              setFechaConsulta(hoy);
              await fetchResumen({ fecha: hoy });
            }}
          />
        </div>
      </Modal>
      <ModalCorregirApertura
        open={showCorregirAperturaModal}
        cajaActual={cajaActual}
        usuario={usuario}
        onClose={() => setShowCorregirAperturaModal(false)}
        onUpdated={fetchResumen}
      />
    </div>
  );
}