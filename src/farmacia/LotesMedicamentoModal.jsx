import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { authFetch } from "../utils/apiClient";
import {
  ESTILO_NIVEL,
  etiquetaVencimiento,
  formatearFecha,
  nivelVencimiento,
  unidadesATexto,
  unidadesDesde,
} from "../utils/lotesMedicamento";

const API = "api_medicamentos_lotes.php";
const FORM_INGRESO = { lote_codigo: "", fecha_vencimiento: "", cajas: "", sueltas: "" };
const TITULO_ACCION = { editar: "Corregir lote", ajustar: "Ajustar cantidad", cuarentena: "Enviar a cuarentena", reactivar: "Reactivar lote", baja: "Dar de baja" };

function EtiquetaEstado({ lote }) {
  if (lote.estado === "baja") return <span className="rounded-full bg-gray-200 px-2 py-0.5 text-xs font-semibold text-gray-700">De baja</span>;
  if (lote.estado === "cuarentena") return <span className="rounded-full bg-yellow-100 px-2 py-0.5 text-xs font-semibold text-yellow-800">Cuarentena</span>;
  if (lote.vencido) return <span className="rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800">Vencido</span>;
  if (lote.cantidad_actual <= 0) return <span className="rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-600">Agotado</span>;
  return <span className="rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800">Vendible</span>;
}

/**
 * Lotes de un medicamento: stock por lote con su vencimiento, ingreso de lotes nuevos y acciones
 * (corregir, ajustar cantidad, cuarentena, baja). El stock vendible excluye lotes vencidos, en cuarentena y de baja.
 */
export default function LotesMedicamentoModal({ medicamento, onClose, onCambio }) {
  const porCaja = Math.max(1, Number(medicamento?.unidades_por_caja) || 1);
  const [lotes, setLotes] = useState([]);
  const [cargando, setCargando] = useState(true);
  const [error, setError] = useState("");
  const [ingreso, setIngreso] = useState(FORM_INGRESO);
  const [accion, setAccion] = useState(null);
  const [guardando, setGuardando] = useState(false);
  const [verBajas, setVerBajas] = useState(false);

  const cargar = useCallback(async () => {
    setCargando(true);
    setError("");
    try {
      const res = await authFetch(`${API}?medicamento_id=${medicamento.id}`, { cache: "no-store" });
      const data = await res.json();
      if (!data?.success) throw new Error(data?.error || "No se pudieron cargar los lotes");
      setLotes(Array.isArray(data.lotes) ? data.lotes : []);
    } catch (e) {
      setError(e.message || "No se pudieron cargar los lotes");
    } finally {
      setCargando(false);
    }
  }, [medicamento.id]);

  useEffect(() => {
    cargar();
  }, [cargar]);

  const enviar = async (cuerpo, mensajeOk) => {
    setGuardando(true);
    try {
      const res = await authFetch(API, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(cuerpo),
      });
      const data = await res.json();
      if (!data?.success) {
        await Swal.fire("No se pudo guardar", data?.error || "Error al guardar", "error");
        return false;
      }
      if (mensajeOk) await Swal.fire({ icon: "success", title: mensajeOk, timer: 1400, showConfirmButton: false });
      await cargar();
      if (onCambio) onCambio();
      return true;
    } catch {
      await Swal.fire("Error", "Error de red o servidor", "error");
      return false;
    } finally {
      setGuardando(false);
    }
  };

  const unidadesIngreso = unidadesDesde(ingreso.cajas, ingreso.sueltas, porCaja);

  const registrarIngreso = async (e) => {
    e.preventDefault();
    if (!ingreso.lote_codigo.trim()) return Swal.fire("Falta el lote", "Escribe el código de lote que figura en el empaque.", "warning");
    if (!ingreso.fecha_vencimiento) return Swal.fire("Falta el vencimiento", "Indica la fecha de vencimiento del lote.", "warning");
    if (unidadesIngreso <= 0) return Swal.fire("Falta la cantidad", "Indica cuántas cajas o unidades ingresan.", "warning");
    const ok = await enviar(
      { accion: "ingreso", medicamento_id: medicamento.id, lote_codigo: ingreso.lote_codigo.trim(), fecha_vencimiento: ingreso.fecha_vencimiento, cantidad: unidadesIngreso },
      "Lote registrado"
    );
    if (ok) setIngreso(FORM_INGRESO);
    return undefined;
  };

  const confirmarAccion = async (e) => {
    e.preventDefault();
    if (!accion) return;
    const { tipo, lote } = accion;
    let cuerpo;
    if (tipo === "editar") {
      cuerpo = { accion: "editar", lote_id: lote.id, lote_codigo: accion.lote_codigo, fecha_vencimiento: accion.fecha_vencimiento };
    } else if (tipo === "ajustar") {
      cuerpo = { accion: "ajustar", lote_id: lote.id, cantidad: unidadesDesde(accion.cajas, accion.sueltas, porCaja), motivo: accion.motivo };
    } else if (tipo === "baja") {
      const conf = await Swal.fire({
        icon: "warning",
        title: "¿Dar de baja el lote?",
        text: `Se retiran ${lote.cantidad_actual} unidad(es) del lote ${lote.lote_codigo}. Esta acción no se puede deshacer.`,
        showCancelButton: true,
        confirmButtonText: "Sí, dar de baja",
        cancelButtonText: "Cancelar",
        confirmButtonColor: "#d33",
      });
      if (!conf.isConfirmed) return;
      cuerpo = { accion: "estado", lote_id: lote.id, estado: "baja", motivo: accion.motivo };
    } else {
      cuerpo = { accion: "estado", lote_id: lote.id, estado: tipo === "reactivar" ? "activo" : "cuarentena", motivo: accion.motivo || "" };
    }
    const ok = await enviar(cuerpo, "Listo");
    if (ok) setAccion(null);
  };

  const abrirAccion = (tipo, lote) => {
    setAccion({
      tipo,
      lote,
      lote_codigo: lote.lote_codigo,
      fecha_vencimiento: lote.fecha_vencimiento || "",
      motivo: "",
      cajas: Math.floor(lote.cantidad_actual / porCaja),
      sueltas: lote.cantidad_actual % porCaja,
    });
  };

  const visibles = lotes.filter((l) => verBajas || l.estado !== "baja");
  const hayBajas = lotes.some((l) => l.estado === "baja");
  const stockVendible = lotes.filter((l) => l.vendible).reduce((s, l) => s + l.cantidad_actual, 0);
  const stockVencido = lotes.filter((l) => l.estado === "activo" && l.vencido).reduce((s, l) => s + l.cantidad_actual, 0);
  const stockCuarentena = lotes.filter((l) => l.estado === "cuarentena").reduce((s, l) => s + l.cantidad_actual, 0);

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-3" role="dialog" aria-modal="true">
      <div className="relative max-h-[94vh] w-full max-w-5xl overflow-y-auto rounded-2xl bg-white p-5 shadow-2xl sm:p-8">
        <button type="button" onClick={onClose} className="absolute right-3 top-3 text-xl text-gray-500 hover:text-black" aria-label="Cerrar">✕</button>
        <h2 className="text-center text-xl font-bold">Lotes del medicamento</h2>
        <p className="mb-4 text-center text-lg font-semibold text-purple-700">{medicamento.nombre} ({medicamento.codigo})</p>

        <div className="mb-4 grid grid-cols-1 gap-2 text-sm sm:grid-cols-3">
          <div className="rounded-lg border border-green-200 bg-green-50 p-2 text-center">
            <div className="text-xs text-green-700">Stock vendible (lotes vigentes)</div>
            <div className="font-bold text-green-900">{unidadesATexto(stockVendible, porCaja)}</div>
          </div>
          <div className={`rounded-lg border p-2 text-center ${stockVencido > 0 ? "border-red-300 bg-red-50" : "border-gray-200 bg-gray-50"}`}>
            <div className={`text-xs ${stockVencido > 0 ? "text-red-700" : "text-gray-500"}`}>Vencido (dar de baja)</div>
            <div className={`font-bold ${stockVencido > 0 ? "text-red-900" : "text-gray-700"}`}>{unidadesATexto(stockVencido, porCaja)}</div>
          </div>
          <div className={`rounded-lg border p-2 text-center ${stockCuarentena > 0 ? "border-yellow-300 bg-yellow-50" : "border-gray-200 bg-gray-50"}`}>
            <div className={`text-xs ${stockCuarentena > 0 ? "text-yellow-800" : "text-gray-500"}`}>En cuarentena</div>
            <div className={`font-bold ${stockCuarentena > 0 ? "text-yellow-900" : "text-gray-700"}`}>{unidadesATexto(stockCuarentena, porCaja)}</div>
          </div>
        </div>
        <p className="mb-4 text-xs text-gray-500">
          Al vender, el sistema descuenta primero del lote que vence antes (FEFO). Los lotes vencidos, en cuarentena o de baja no se venden.
        </p>

        {cargando && <p className="py-4 text-center text-gray-500">Cargando lotes...</p>}
        {error && <p className="py-4 text-center text-red-600">{error}</p>}

        {!cargando && !error && (
          <div className="overflow-x-auto rounded-lg border border-gray-200">
            <table className="min-w-full text-sm">
              <thead className="bg-purple-100 text-left text-xs uppercase tracking-wide">
                <tr>
                  <th className="px-3 py-2">Lote</th>
                  <th className="px-3 py-2">Vencimiento</th>
                  <th className="px-3 py-2 text-right">Cantidad</th>
                  <th className="px-3 py-2">Estado</th>
                  <th className="px-3 py-2 text-center">Acciones</th>
                </tr>
              </thead>
              <tbody>
                {visibles.length === 0 && (
                  <tr><td colSpan={5} className="px-3 py-6 text-center text-gray-400">Este medicamento aún no tiene lotes. Registra el primer ingreso abajo.</td></tr>
                )}
                {visibles.map((l) => {
                  const nivel = nivelVencimiento(l.dias_para_vencer);
                  const estilo = ESTILO_NIVEL[nivel];
                  return (
                    <tr key={l.id} className={`border-t ${l.estado === "baja" ? "bg-gray-50 text-gray-400" : ""}`}>
                      <td className="px-3 py-2 font-mono font-semibold">
                        {l.lote_codigo}
                        {l.lote_codigo === "SIN LOTE" && <div className="font-sans text-[10px] font-normal text-amber-700">Regularizar el código real</div>}
                      </td>
                      <td className="px-3 py-2">
                        <div>{formatearFecha(l.fecha_vencimiento)}</div>
                        {l.estado !== "baja" && l.cantidad_actual > 0 && (
                          <span className={`mt-0.5 inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[10px] font-semibold ${estilo.clases}`}>
                            <span>{estilo.icono}</span>{etiquetaVencimiento(l.dias_para_vencer)}
                          </span>
                        )}
                      </td>
                      <td className="px-3 py-2 text-right">
                        <div className="font-semibold">{l.cantidad_actual} und</div>
                        <div className="text-xs text-gray-500">{unidadesATexto(l.cantidad_actual, porCaja)}</div>
                      </td>
                      <td className="px-3 py-2">
                        <EtiquetaEstado lote={l} />
                        {l.motivo_estado && <div className="mt-0.5 text-[10px] text-gray-500">{l.motivo_estado}</div>}
                      </td>
                      <td className="px-3 py-2">
                        {l.estado !== "baja" && (
                          <div className="flex flex-wrap justify-center gap-1">
                            <button type="button" className="rounded border px-2 py-1 text-xs hover:bg-gray-100" onClick={() => abrirAccion("editar", l)}>Corregir</button>
                            <button type="button" className="rounded border px-2 py-1 text-xs hover:bg-gray-100" onClick={() => abrirAccion("ajustar", l)}>Ajustar cantidad</button>
                            {l.estado === "cuarentena" ? (
                              <button type="button" className="rounded border border-green-300 px-2 py-1 text-xs text-green-700 hover:bg-green-50" onClick={() => abrirAccion("reactivar", l)}>Reactivar</button>
                            ) : (
                              <button type="button" className="rounded border border-yellow-300 px-2 py-1 text-xs text-yellow-700 hover:bg-yellow-50" onClick={() => abrirAccion("cuarentena", l)}>Cuarentena</button>
                            )}
                            <button type="button" className="rounded border border-red-300 px-2 py-1 text-xs text-red-700 hover:bg-red-50" onClick={() => abrirAccion("baja", l)}>Dar de baja</button>
                          </div>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
        {hayBajas && (
          <label className="mt-2 flex items-center gap-2 text-xs text-gray-600">
            <input type="checkbox" checked={verBajas} onChange={(e) => setVerBajas(e.target.checked)} /> Mostrar lotes dados de baja
          </label>
        )}

        {accion && (
          <form onSubmit={confirmarAccion} className="mt-4 rounded-lg border border-amber-300 bg-amber-50 p-3">
            <p className="mb-2 text-sm font-semibold text-amber-900">{TITULO_ACCION[accion.tipo]} · {accion.lote.lote_codigo}</p>
            <div className="flex flex-wrap items-end gap-3">
              {accion.tipo === "editar" && (
                <>
                  <label className="text-sm">Código de lote
                    <input className="mt-1 block w-44 rounded border px-2 py-1" value={accion.lote_codigo} maxLength={80} onChange={(e) => setAccion((a) => ({ ...a, lote_codigo: e.target.value }))} required />
                  </label>
                  <label className="text-sm">Vencimiento
                    <input type="date" className="mt-1 block rounded border px-2 py-1" value={accion.fecha_vencimiento} onChange={(e) => setAccion((a) => ({ ...a, fecha_vencimiento: e.target.value }))} />
                  </label>
                </>
              )}
              {accion.tipo === "ajustar" && (
                <>
                  <label className="text-sm">Cajas
                    <input type="number" min={0} className="mt-1 block w-24 rounded border px-2 py-1" value={accion.cajas} onChange={(e) => setAccion((a) => ({ ...a, cajas: e.target.value }))} />
                  </label>
                  <label className="text-sm">Unidades sueltas
                    <input type="number" min={0} className="mt-1 block w-28 rounded border px-2 py-1" value={accion.sueltas} onChange={(e) => setAccion((a) => ({ ...a, sueltas: e.target.value }))} />
                  </label>
                  <span className="text-sm text-gray-700">= {unidadesDesde(accion.cajas, accion.sueltas, porCaja)} und (antes {accion.lote.cantidad_actual})</span>
                </>
              )}
              {["ajustar", "cuarentena", "baja"].includes(accion.tipo) && (
                <label className="min-w-[14rem] flex-1 text-sm">Motivo *
                  <input className="mt-1 block w-full rounded border px-2 py-1" value={accion.motivo} maxLength={255} onChange={(e) => setAccion((a) => ({ ...a, motivo: e.target.value }))} placeholder={accion.tipo === "ajustar" ? "Conteo físico, error de registro..." : "Vencido, merma, devolución al proveedor..."} required />
                </label>
              )}
              {accion.tipo === "reactivar" && <span className="text-sm text-gray-700">El lote vuelve a estar disponible para la venta.</span>}
              <div className="flex gap-2">
                <button type="submit" disabled={guardando} className="rounded bg-blue-600 px-4 py-1.5 text-sm text-white disabled:opacity-50">Confirmar</button>
                <button type="button" className="rounded border px-4 py-1.5 text-sm hover:bg-gray-100" onClick={() => setAccion(null)}>Cancelar</button>
              </div>
            </div>
          </form>
        )}

        <form onSubmit={registrarIngreso} className="mt-5 rounded-lg border border-blue-200 bg-blue-50 p-3">
          <p className="mb-2 text-sm font-semibold text-blue-900">Registrar ingreso de lote</p>
          <div className="flex flex-wrap items-end gap-3">
            <label className="text-sm">Código de lote *
              <input className="mt-1 block w-44 rounded border px-2 py-1" value={ingreso.lote_codigo} maxLength={80} onChange={(e) => setIngreso((f) => ({ ...f, lote_codigo: e.target.value }))} placeholder="Como figura en el empaque" />
            </label>
            <label className="text-sm">Vencimiento *
              <input type="date" className="mt-1 block rounded border px-2 py-1" value={ingreso.fecha_vencimiento} onChange={(e) => setIngreso((f) => ({ ...f, fecha_vencimiento: e.target.value }))} />
            </label>
            <label className="text-sm">Cajas
              <input type="number" min={0} className="mt-1 block w-24 rounded border px-2 py-1" value={ingreso.cajas} onChange={(e) => setIngreso((f) => ({ ...f, cajas: e.target.value }))} />
            </label>
            <label className="text-sm">Unidades sueltas
              <input type="number" min={0} className="mt-1 block w-28 rounded border px-2 py-1" value={ingreso.sueltas} onChange={(e) => setIngreso((f) => ({ ...f, sueltas: e.target.value }))} />
            </label>
            <span className="text-sm text-gray-700">= {unidadesIngreso} und</span>
            <button type="submit" disabled={guardando} className="rounded bg-emerald-600 px-4 py-1.5 text-sm font-semibold text-white disabled:opacity-50">Registrar lote</button>
          </div>
          <p className="mt-2 text-xs text-gray-600">Si ya existe un lote con el mismo código y vencimiento, las unidades se suman a ese lote.</p>
        </form>
      </div>
    </div>
  );
}
