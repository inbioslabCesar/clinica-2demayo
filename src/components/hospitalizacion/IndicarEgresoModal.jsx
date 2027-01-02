import { useState } from "react";
import Swal from "sweetalert2";
import { enviarAccion } from "../../api/hospitalizacionApi";

const TIPOS = [["alta", "Alta"], ["traslado", "Traslado a otra IPRESS"], ["retiro_voluntario", "Retiro voluntario"], ["fallecimiento", "Fallecimiento"]];
const CONDICIONES = ["Mejorado", "Estable, sin cambios", "Grave", "Fallecido"];
const CAMPO = "w-full rounded-lg border border-slate-300 px-3 py-2 text-sm";

/** El médico indica el egreso (alta, traslado, retiro voluntario o fallecimiento) con diagnóstico, condición e indicaciones. */
export default function IndicarEgresoModal({ hospitalizacion, paciente, onCerrar, onHecho }) {
  const [f, setF] = useState({ tipo_egreso: "alta", diagnostico_egreso: "", condicion_egreso: "Mejorado", indicaciones: "", destino: "" });
  const [guardando, setGuardando] = useState(false);
  const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));
  const cambiarTipo = (e) => { const t = e.target.value; setF((x) => ({ ...x, tipo_egreso: t, condicion_egreso: t === "fallecimiento" ? "Fallecido" : x.condicion_egreso === "Fallecido" ? "Mejorado" : x.condicion_egreso })); };

  const guardar = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try { await enviarAccion({ accion: "indicar_alta", hospitalizacion_id: hospitalizacion, ...f }); onHecho(); }
    catch (err) { Swal.fire("No se pudo", err.message, "error"); setGuardando(false); }
  };

  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <form onSubmit={guardar} className="w-full max-w-lg space-y-3 rounded-2xl bg-white p-5 shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <h2 className="text-lg font-bold text-slate-900">Egreso de {paciente}</h2>
        <select className={CAMPO} value={f.tipo_egreso} onChange={cambiarTipo}>{TIPOS.map(([v, et]) => <option key={v} value={v}>{et}</option>)}</select>
        <input className={CAMPO} placeholder="Diagnóstico de egreso *" value={f.diagnostico_egreso} onChange={set("diagnostico_egreso")} maxLength={255} required />
        <select className={CAMPO} value={f.condicion_egreso} onChange={set("condicion_egreso")}>{CONDICIONES.map((c) => <option key={c}>{c}</option>)}</select>
        {f.tipo_egreso === "traslado" && <input className={CAMPO} placeholder="IPRESS de destino *" value={f.destino} onChange={set("destino")} maxLength={160} required />}
        <textarea className={CAMPO} rows={3} placeholder="Indicaciones de alta (opcional)" value={f.indicaciones} onChange={set("indicaciones")} maxLength={500} />
        {f.tipo_egreso === "retiro_voluntario" && <div className="rounded-lg bg-amber-50 p-2 text-xs text-amber-900">Se generará la hoja de retiro voluntario para firma del paciente o su representante.</div>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onCerrar} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar</button>
          <button type="submit" disabled={guardando} className="rounded-lg bg-rose-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{guardando ? "Guardando…" : "Indicar el egreso"}</button>
        </div>
      </form>
    </div>
  );
}
