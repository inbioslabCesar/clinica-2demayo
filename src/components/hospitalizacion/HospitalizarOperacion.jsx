import { useState } from "react";
import Swal from "sweetalert2";
import { enviarAccion } from "../../api/hospitalizacionApi";

const ESTADO = { indicada: "Hospitalización indicada (espera cama)", ingresado: "Hospitalizado", alta_medica: "Alta médica indicada", alta: "Egresó" };
const PRIORIDADES = [["programada", "Programada"], ["urgente", "Urgente"], ["emergencia", "Emergencia"]];
const CAMPO = "w-full rounded-lg border border-slate-300 px-3 py-2 text-sm";

/** En una operación cotizada: etiqueta con el estado de su hospitalización, o el botón para indicarla (el médico de la operación). */
export default function HospitalizarOperacion({ detalleId, nombre, estado, puedeIndicar, onHecho }) {
  const [abierto, setAbierto] = useState(false);
  const [f, setF] = useState({ prioridad: "programada", tipo_cama: "", motivo: "" });
  const [guardando, setGuardando] = useState(false);

  if (estado) {
    return <span className="inline-flex rounded-full bg-indigo-100 px-2 py-0.5 text-[11px] font-semibold text-indigo-800">🏥 {ESTADO[estado.estado] || estado.estado}{estado.cama ? ` · cama ${estado.cama}` : ""}</span>;
  }
  if (!puedeIndicar) return null;

  const indicar = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try {
      await enviarAccion({ accion: "indicar_desde_operacion", detalle_id: detalleId, ...f });
      setAbierto(false);
      Swal.fire({ toast: true, position: "top-end", icon: "success", title: "Hospitalización indicada; recepción o enfermería asignarán la cama", showConfirmButton: false, timer: 2600 });
      onHecho?.();
    } catch (err) { Swal.fire("No se pudo indicar", err.message, "error"); }
    setGuardando(false);
  };

  return (
    <>
      <button type="button" onClick={() => setAbierto(true)} className="rounded-md border border-indigo-300 bg-indigo-50 px-2 py-1 text-xs font-semibold text-indigo-800 hover:bg-indigo-100">🏥 Hospitalizar</button>
      {abierto && (
        <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={() => setAbierto(false)}>
          <form onSubmit={indicar} className="w-full max-w-md space-y-3 rounded-2xl bg-white p-5 text-left shadow-2xl" onClick={(e) => e.stopPropagation()}>
            <h2 className="text-lg font-bold text-slate-900">Hospitalizar para la operación</h2>
            <div className="rounded-lg bg-slate-50 px-3 py-2 text-sm text-slate-700">{nombre}</div>
            <div className="flex flex-wrap gap-2">
              {PRIORIDADES.map(([v, et]) => <label key={v} className={`cursor-pointer rounded-lg border px-3 py-1.5 text-sm font-semibold ${f.prioridad === v ? "border-indigo-600 bg-indigo-600 text-white" : "border-slate-300 bg-white text-slate-700"}`}><input type="radio" className="sr-only" checked={f.prioridad === v} onChange={() => setF({ ...f, prioridad: v })} />{et}</label>)}
            </div>
            <input className={CAMPO} placeholder="Tipo de cama sugerido (general, UCI…)" value={f.tipo_cama} onChange={(e) => setF({ ...f, tipo_cama: e.target.value })} maxLength={40} />
            <input className={CAMPO} placeholder="Observaciones (opcional)" value={f.motivo} onChange={(e) => setF({ ...f, motivo: e.target.value })} maxLength={255} />
            <div className="flex justify-end gap-2">
              <button type="button" onClick={() => setAbierto(false)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar</button>
              <button type="submit" disabled={guardando} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{guardando ? "Indicando…" : "Indicar hospitalización"}</button>
            </div>
          </form>
        </div>
      )}
    </>
  );
}
