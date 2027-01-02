import { useCallback, useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import Swal from "sweetalert2";
import { BASE_URL } from "../../config/config";
import { authFetch } from "../../utils/apiClient";
import { postCotizacion } from "../../utils/cotizacionSubmit";
import { cargarCuenta, enviarAccion, lineasParaCotizar } from "../../api/hospitalizacionApi";

const soles = (n) => `S/ ${Number(n || 0).toFixed(2)}`;
const fechaCorta = (f) => { const m = String(f || "").match(/^(\d{4})-(\d{2})-(\d{2})/); return m ? `${m[3]}/${m[2]}/${m[1]}` : ""; };
const CAMPO = "rounded-lg border border-slate-300 px-3 py-2 text-sm";

/** Cuenta del paciente hospitalizado: un cargo de cama por cada día (automático), cargos adicionales y cotización de lo pendiente. */
export default function CuentaModal({ hospitalizacionId, puedeCobrar, onCerrar, onCambio }) {
  const navigate = useNavigate();
  const [cuenta, setCuenta] = useState(null);
  const [error, setError] = useState("");
  const [nuevo, setNuevo] = useState({ descripcion: "", cantidad: "1", precio: "" });
  const [ocupado, setOcupado] = useState(false);

  const cargar = useCallback(() => {
    cargarCuenta(hospitalizacionId).then((d) => { setCuenta(d); setError(""); }).catch((e) => setError(e.message));
  }, [hospitalizacionId]);
  useEffect(() => { cargar(); }, [cargar]);

  const agregar = async (e) => {
    e.preventDefault();
    setOcupado(true);
    try {
      await enviarAccion({ accion: "agregar_cargo", hospitalizacion_id: hospitalizacionId, descripcion: nuevo.descripcion, cantidad: Number(nuevo.cantidad) || 1, precio_unitario: Number(nuevo.precio) || 0 });
      setNuevo({ descripcion: "", cantidad: "1", precio: "" });
      cargar();
    } catch (err) { Swal.fire("No se pudo agregar", err.message, "error"); }
    setOcupado(false);
  };

  const quitar = async (c) => {
    try { await enviarAccion({ accion: "eliminar_cargo", cargo_id: c.id }); cargar(); }
    catch (err) { Swal.fire("No se pudo quitar", err.message, "error"); }
  };

  const cotizar = async () => {
    setOcupado(true);
    try {
      const l = await lineasParaCotizar(hospitalizacionId);
      if (!l.detalles.length || l.total <= 0) { Swal.fire("Nada que cobrar", l.detalles.length ? "El total pendiente es S/ 0.00. Revise el precio por día de la cama." : "No hay cargos pendientes.", "info"); setOcupado(false); return; }
      const ok = await Swal.fire({ title: "Cotizar la cuenta", html: `${l.detalles.map((d) => `${d.descripcion}: ${soles(d.subtotal)}`).join("<br/>")}<br/><b>Total ${soles(l.total)}</b>`, icon: "question", showCancelButton: true, confirmButtonText: "Cotizar y cobrar", cancelButtonText: "Cancelar" });
      if (!ok.isConfirmed) { setOcupado(false); return; }
      const data = await postCotizacion({
        authFetch, baseUrl: BASE_URL,
        payload: { client_request_id: l.client_request_id, paciente_id: cuenta.hospitalizacion.paciente_id, total: l.total, detalles: l.detalles, observaciones: `Cuenta de hospitalización (cama ${cuenta.hospitalizacion.cama})` },
      });
      if (!data?.success) throw new Error(data?.error || "No se pudo registrar la cotización");
      const cotId = Number(data.cotizacion_id || 0);
      await enviarAccion({ accion: "marcar_cotizado", hospitalizacion_id: hospitalizacionId, cargo_ids: l.cargo_ids, cotizacion_id: cotId });
      onCambio?.();
      navigate(`/cobrar-cotizacion/${cotId}`);
    } catch (err) { Swal.fire("No se pudo", err.message, "error"); setOcupado(false); }
  };

  const h = cuenta?.hospitalizacion;
  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <div className="flex max-h-[92vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-start justify-between border-b border-slate-200 px-5 py-3">
          <div>
            <h2 className="text-lg font-bold text-slate-900">Cuenta de {h?.paciente || "…"}</h2>
            {h && <p className="text-xs text-slate-500">Cama {h.cama} · {h.dias} día(s) · Ingreso {fechaCorta(h.ingreso_en)}{h.alta_en ? ` · Alta ${fechaCorta(h.alta_en)}` : " · hospitalizado"}</p>}
          </div>
          <button type="button" onClick={onCerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100">✕ Cerrar</button>
        </div>
        <div className="flex-1 space-y-4 overflow-y-auto px-5 py-4">
          {error && <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{error}</div>}
          {!cuenta && !error && <div className="text-sm text-slate-500">Cargando…</div>}
          {cuenta && (
            <>
              <div className="overflow-x-auto rounded-xl border border-slate-200">
                <table className="min-w-full text-sm">
                  <thead className="bg-slate-100 text-left text-xs font-semibold uppercase text-slate-600"><tr><th className="px-3 py-2">Fecha</th><th className="px-3 py-2">Concepto</th><th className="px-3 py-2 text-right">Cant.</th><th className="px-3 py-2 text-right">Precio</th><th className="px-3 py-2 text-right">Subtotal</th><th className="px-3 py-2">Estado</th><th /></tr></thead>
                  <tbody className="divide-y divide-slate-100">
                    {cuenta.cargos.map((c) => (
                      <tr key={c.id}>
                        <td className="px-3 py-1.5">{fechaCorta(c.fecha)}</td><td className="px-3 py-1.5">{c.descripcion}</td>
                        <td className="px-3 py-1.5 text-right">{c.cantidad}</td><td className="px-3 py-1.5 text-right">{soles(c.precio_unitario)}</td><td className="px-3 py-1.5 text-right font-semibold">{soles(c.subtotal)}</td>
                        <td className="px-3 py-1.5">{c.cotizacion_id ? <span className="text-xs text-emerald-700">Cotizado #{c.cotizacion_id}</span> : <span className="text-xs text-amber-700">Pendiente</span>}</td>
                        <td className="px-3 py-1.5 text-right">{puedeCobrar && c.tipo === "extra" && !c.cotizacion_id && <button type="button" onClick={() => quitar(c)} className="text-xs font-semibold text-rose-700 underline">Quitar</button>}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
              <form onSubmit={agregar} className="flex flex-wrap items-end gap-2 rounded-xl bg-slate-50 p-3">
                <label className="flex-1 text-xs font-semibold text-slate-600">Cargo adicional<input className={`${CAMPO} mt-1 w-full`} placeholder="Ej. Curación, oxígeno, visita…" value={nuevo.descripcion} onChange={(e) => setNuevo({ ...nuevo, descripcion: e.target.value })} maxLength={160} required /></label>
                <label className="w-20 text-xs font-semibold text-slate-600">Cant.<input className={`${CAMPO} mt-1 w-full`} type="number" min="1" value={nuevo.cantidad} onChange={(e) => setNuevo({ ...nuevo, cantidad: e.target.value })} /></label>
                <label className="w-28 text-xs font-semibold text-slate-600">Precio S/<input className={`${CAMPO} mt-1 w-full`} type="number" min="0" step="0.01" value={nuevo.precio} onChange={(e) => setNuevo({ ...nuevo, precio: e.target.value })} required /></label>
                <button type="submit" disabled={ocupado} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Agregar</button>
              </form>
              <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-3">
                <div className="text-sm text-slate-700">Pendiente de cotizar: <b className="text-lg text-indigo-900">{soles(cuenta.total_pendiente)}</b><span className="ml-3 text-xs text-slate-500">Ya cotizado: {soles(cuenta.total_cotizado)}</span></div>
                {puedeCobrar && <button type="button" onClick={cotizar} disabled={ocupado || cuenta.total_pendiente <= 0} className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">Cotizar y cobrar lo pendiente</button>}
              </div>
              {cuenta.otras_cotizaciones.length > 0 && (
                <div className="text-xs text-slate-500">
                  <div className="mb-1 font-semibold text-slate-600">Otros servicios cotizados a este paciente desde el ingreso (se cobran aparte):</div>
                  {cuenta.otras_cotizaciones.map((c) => <div key={c.id}>#{c.id} · {fechaCorta(c.fecha)} · {soles(c.total)} · {c.estado}</div>)}
                </div>
              )}
            </>
          )}
        </div>
      </div>
    </div>
  );
}
