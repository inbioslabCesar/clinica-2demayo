import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { cargarNotas, enviarAccion } from "../../api/hospitalizacionApi";

const AREA = "w-full rounded-lg border border-slate-300 px-3 py-2 text-sm";
const hm = (v) => { const m = String(v || "").match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}` : ""; };

/** Notas de enfermería: nota de ingreso (forma de ingreso y condición del paciente) y notas de evolución, con firma y colegiatura. */
export default function NotasEnfermeriaModal({ hospitalizacionId, paciente, onCerrar }) {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");
  const [f, setF] = useState({ tipo: "evolucion", texto: "", forma_ingreso: "" });
  const [tardio, setTardio] = useState(false);
  const [cuando, setCuando] = useState("");
  const [guardando, setGuardando] = useState(false);

  const cargar = useCallback(() => { cargarNotas(hospitalizacionId).then((d) => { setDatos(d); setError(""); if (!d.hay_nota_ingreso) setF((x) => ({ ...x, tipo: "ingreso" })); }).catch((e) => setError(e.message)); }, [hospitalizacionId]);
  useEffect(() => { cargar(); }, [cargar]);

  const guardar = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try {
      await enviarAccion({ accion: "registrar_nota", hospitalizacion_id: hospitalizacionId, ...f, registrado_en: tardio && cuando ? cuando.replace("T", " ") + ":00" : undefined });
      setF({ tipo: "evolucion", texto: "", forma_ingreso: "" }); setTardio(false); setCuando(""); cargar();
    } catch (err) { Swal.fire("No se pudo guardar", err.message, "error"); }
    setGuardando(false);
  };

  const anular = async (n) => {
    const r = await Swal.fire({ title: "Anular esta nota", input: "text", inputPlaceholder: "Motivo de la anulación", showCancelButton: true, confirmButtonText: "Anular", cancelButtonText: "Volver", inputValidator: (v) => (!v?.trim() ? "Indique el motivo" : undefined) });
    if (!r.isConfirmed) return;
    try { await enviarAccion({ accion: "anular_nota", nota_id: n.id, motivo: r.value }); cargar(); } catch (err) { Swal.fire("No se pudo", err.message, "error"); }
  };

  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <div className="flex max-h-[94vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-start justify-between border-b border-slate-200 px-5 py-3">
          <h2 className="text-lg font-bold text-slate-900">Notas de enfermería · {paciente}</h2>
          <button type="button" onClick={onCerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100">✕ Cerrar</button>
        </div>
        <div className="flex-1 space-y-3 overflow-y-auto px-5 py-4">
          {error && <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{error}</div>}
          {!datos && !error && <div className="text-sm text-slate-500">Cargando…</div>}
          {datos && !datos.hay_nota_ingreso && <div className="rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">Falta la nota de ingreso de este paciente.</div>}
          {datos?.puede_escribir && (
            <form onSubmit={guardar} className="space-y-2 rounded-2xl border border-indigo-200 bg-indigo-50/40 p-4">
              <div className="flex flex-wrap gap-2">
                {[["ingreso", "Nota de ingreso"], ["evolucion", "Evolución de enfermería"]].map(([v, et]) => <label key={v} className={`cursor-pointer rounded-lg border px-3 py-1.5 text-xs font-semibold ${f.tipo === v ? "border-indigo-600 bg-indigo-600 text-white" : "border-slate-300 bg-white text-slate-700"}`}><input type="radio" className="sr-only" checked={f.tipo === v} onChange={() => setF({ ...f, tipo: v })} />{et}</label>)}
              </div>
              {f.tipo === "ingreso" && <input className={AREA} placeholder="Forma de ingreso: caminando, silla de ruedas, camilla… *" value={f.forma_ingreso} onChange={(e) => setF({ ...f, forma_ingreso: e.target.value })} maxLength={40} />}
              <textarea className={AREA} rows={4} maxLength={4000} value={f.texto} onChange={(e) => setF({ ...f, texto: e.target.value })} placeholder={f.tipo === "ingreso" ? "Condición del paciente: funciones vitales, funciones biológicas, estado general" : "Signos y síntomas significativos, tratamiento aplicado"} />
              <div className="flex flex-wrap items-center gap-3 text-xs text-slate-600">
                <label className="flex items-center gap-2 font-semibold"><input type="checkbox" checked={tardio} onChange={(e) => setTardio(e.target.checked)} /> Registro tardío</label>
                {tardio && <input type="datetime-local" className="rounded-lg border border-slate-300 px-2 py-1" value={cuando} onChange={(e) => setCuando(e.target.value)} max={new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16)} />}
              </div>
              <button type="submit" disabled={guardando} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{guardando ? "Guardando…" : "Guardar nota"}</button>
            </form>
          )}
          {datos && datos.notas.length === 0 && <div className="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">Todavía no hay notas.</div>}
          {datos && datos.notas.map((n) => (
            <div key={n.id} className={`space-y-1 rounded-xl border p-3 ${n.anulado ? "border-slate-200 bg-slate-50 opacity-60" : "border-slate-200 bg-white"}`}>
              <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
                <span><b className="text-slate-800">{hm(n.registrado_en)}</b> · {n.tipo === "ingreso" ? "Nota de ingreso" : "Evolución de enfermería"} · {n.autor_nombre || "—"}{n.autor_colegiatura ? ` · ${n.autor_colegiatura}` : ""}{n.tardia && !n.anulado && <span className="ml-2 rounded-full bg-amber-100 px-2 py-0.5 font-semibold text-amber-800">tardío (digitado {hm(n.creado_en)})</span>}</span>
                {!n.anulado && datos.puede_escribir && <button type="button" onClick={() => anular(n)} className="font-semibold text-rose-700 underline">Anular</button>}
              </div>
              {n.anulado ? <div className="text-sm text-slate-600">Anulada: {n.anulado_motivo}</div> : (<>{n.forma_ingreso && <div className="text-xs font-semibold text-slate-600">Forma de ingreso: {n.forma_ingreso}</div>}<div className="whitespace-pre-wrap text-sm text-slate-800">{n.texto}</div></>)}
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}
