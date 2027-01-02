import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { cargarMedicamentos, enviarAccion } from "../../api/hospitalizacionApi";

const VIAS = ["oral", "endovenosa", "intramuscular", "subcutánea", "tópica", "inhalatoria", "sublingual", "rectal", "otra"];
const FRECUENCIAS = [[0, "Dosis única"], [1, "Cada 1 h"], [2, "Cada 2 h"], [3, "Cada 3 h"], [4, "Cada 4 h"], [6, "Cada 6 h"], [8, "Cada 8 h"], [12, "Cada 12 h"], [24, "Cada 24 h"]];
const VACIO = { medicamento: "", presentacion: "", dosis: "", via: "oral", frecuencia_h: 8, indicaciones: "", inicio_en: "" };
const CAMPO = "w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm";
const hm = (v) => { const m = String(v || "").match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? `${m[3]}/${m[2]} ${m[4]}:${m[5]}` : ""; };
const CLASE = { pendiente: "border-sky-200 bg-sky-50 text-sky-900", atrasada: "border-red-300 bg-red-50 text-red-900", administrada: "border-emerald-200 bg-emerald-50 text-emerald-900", omitida: "border-amber-200 bg-amber-50 text-amber-900" };

/** Hoja de control de medicamentos: el médico indica (dosis, vía, frecuencia); enfermería registra cada dosis como administrada u omitida. */
export default function MedicamentosModal({ hospitalizacionId, paciente, onCerrar, onCambio }) {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");
  const [f, setF] = useState(VACIO);
  const [abierto, setAbierto] = useState(false);
  const [guardando, setGuardando] = useState(false);

  const cargar = useCallback(() => { cargarMedicamentos(hospitalizacionId).then((d) => { setDatos(d); setError(""); }).catch((e) => setError(e.message)); }, [hospitalizacionId]);
  useEffect(() => { cargar(); }, [cargar]);
  const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));

  const indicar = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try {
      await enviarAccion({ accion: "indicar_medicamento", hospitalizacion_id: hospitalizacionId, medicamento: { ...f, frecuencia_h: Number(f.frecuencia_h), inicio_en: f.inicio_en ? f.inicio_en.replace("T", " ") + ":00" : "" } });
      setF(VACIO); setAbierto(false); cargar(); onCambio?.();
    } catch (err) { Swal.fire("No se pudo indicar", err.message, "error"); }
    setGuardando(false);
  };

  const suspender = async (m) => {
    const r = await Swal.fire({ title: `Suspender ${m.medicamento}`, input: "text", inputPlaceholder: "Motivo de la suspensión", showCancelButton: true, confirmButtonText: "Suspender", cancelButtonText: "Volver", inputValidator: (v) => (!v?.trim() ? "Indique el motivo" : undefined) });
    if (!r.isConfirmed) return;
    try { await enviarAccion({ accion: "suspender_medicamento", medicamento_id: m.id, motivo: r.value }); cargar(); onCambio?.(); } catch (err) { Swal.fire("No se pudo", err.message, "error"); }
  };

  const registrar = async (m, d, estado) => {
    let observacion = "";
    if (estado === "omitida") {
      const r = await Swal.fire({ title: "¿Por qué se omitió la dosis?", input: "text", inputPlaceholder: "Motivo (obligatorio)", showCancelButton: true, confirmButtonText: "Registrar omisión", cancelButtonText: "Volver", inputValidator: (v) => (!v?.trim() ? "Indique el motivo" : undefined) });
      if (!r.isConfirmed) return;
      observacion = r.value;
    }
    try { await enviarAccion({ accion: "registrar_administracion", medicamento_id: m.id, programada_en: d.programada_en, estado, observacion }); cargar(); onCambio?.(); } catch (err) { Swal.fire("No se pudo registrar", err.message, "error"); }
  };

  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <div className="flex max-h-[94vh] w-full max-w-4xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-start justify-between border-b border-slate-200 px-5 py-3">
          <div><h2 className="text-lg font-bold text-slate-900">Hoja de medicamentos · {paciente}</h2>{datos && <p className={`text-xs font-semibold ${datos.atrasadas > 0 ? "text-red-700" : "text-slate-500"}`}>{datos.atrasadas > 0 ? `⏰ ${datos.atrasadas} dosis atrasada(s)` : "Sin dosis atrasadas"}</p>}</div>
          <button type="button" onClick={onCerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100">✕ Cerrar</button>
        </div>
        <div className="flex-1 space-y-4 overflow-y-auto px-5 py-4">
          {error && <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{error}</div>}
          {!datos && !error && <div className="text-sm text-slate-500">Cargando…</div>}
          {datos?.puede_indicar && !abierto && <button type="button" onClick={() => setAbierto(true)} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">+ Indicar medicamento</button>}
          {datos?.puede_indicar && abierto && (
            <form onSubmit={indicar} className="space-y-2 rounded-2xl border border-indigo-200 bg-indigo-50/40 p-4">
              <div className="grid gap-2 sm:grid-cols-3">
                <label className="text-xs font-semibold text-slate-600 sm:col-span-2">Medicamento (denominación común) *<input className={CAMPO} value={f.medicamento} onChange={set("medicamento")} maxLength={160} required /></label>
                <label className="text-xs font-semibold text-slate-600">Presentación<input className={CAMPO} value={f.presentacion} onChange={set("presentacion")} maxLength={80} placeholder="Tableta 500 mg, ampolla 1 g…" /></label>
                <label className="text-xs font-semibold text-slate-600">Dosis *<input className={CAMPO} value={f.dosis} onChange={set("dosis")} maxLength={80} required /></label>
                <label className="text-xs font-semibold text-slate-600">Vía *<select className={CAMPO} value={f.via} onChange={set("via")}>{VIAS.map((v) => <option key={v}>{v}</option>)}</select></label>
                <label className="text-xs font-semibold text-slate-600">Frecuencia *<select className={CAMPO} value={f.frecuencia_h} onChange={set("frecuencia_h")}>{FRECUENCIAS.map(([v, et]) => <option key={v} value={v}>{et}</option>)}</select></label>
                <label className="text-xs font-semibold text-slate-600">Inicio (vacío = ahora)<input type="datetime-local" className={CAMPO} value={f.inicio_en} onChange={set("inicio_en")} /></label>
                <label className="text-xs font-semibold text-slate-600 sm:col-span-2">Indicaciones especiales<input className={CAMPO} value={f.indicaciones} onChange={set("indicaciones")} maxLength={200} placeholder="Diluir en 100 ml, con alimentos…" /></label>
              </div>
              <div className="flex gap-2">
                <button type="submit" disabled={guardando} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{guardando ? "Guardando…" : "Indicar"}</button>
                <button type="button" onClick={() => setAbierto(false)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar</button>
              </div>
            </form>
          )}
          {datos && datos.medicamentos.length === 0 && <div className="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">No hay medicamentos indicados.</div>}
          {datos && datos.medicamentos.map((m) => (
            <div key={m.id} className={`space-y-2 rounded-xl border p-3 ${m.suspendido ? "border-slate-200 bg-slate-50 opacity-70" : "border-slate-200 bg-white"}`}>
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                  <div className="font-semibold text-slate-900">{m.medicamento} <span className="font-normal text-slate-600">· {m.dosis} · vía {m.via} · {m.frecuencia_h === 0 ? "dosis única" : `cada ${m.frecuencia_h} h`}</span></div>
                  <div className="text-xs text-slate-500">{m.presentacion ? `${m.presentacion} · ` : ""}Inicio {hm(m.inicio_en)}{m.fin_en ? ` · fin ${hm(m.fin_en)}` : ""} · Indicó {m.indicado_por_nombre || "—"}{m.indicado_por_colegiatura ? ` (${m.indicado_por_colegiatura})` : ""}{m.indicaciones ? ` · ${m.indicaciones}` : ""}</div>
                  {m.suspendido && <div className="text-xs font-semibold text-slate-600">Suspendido {hm(m.suspendido_en)}: {m.suspendido_motivo}</div>}
                </div>
                {!m.suspendido && datos.puede_indicar && <button type="button" onClick={() => suspender(m)} className="text-xs font-semibold text-rose-700 underline">Suspender</button>}
              </div>
              {m.dosis.length > 0 && (
                <div className="flex flex-wrap gap-2">
                  {m.dosis.map((d) => (
                    <div key={d.programada_en} className={`rounded-lg border px-2 py-1 text-xs ${CLASE[d.estado]}`} title={d.por ? `Firmó: ${d.por}` : ""}>
                      <div className="font-semibold">{hm(d.programada_en)} · {d.estado}</div>
                      {d.administrada_en && <div>{hm(d.administrada_en)}{d.observacion ? ` · ${d.observacion}` : ""}</div>}
                      {d.por && <div className="text-[10px] opacity-80">{d.por}</div>}
                      {datos.puede_administrar && !m.suspendido && (d.estado === "pendiente" || d.estado === "atrasada") && (
                        <div className="mt-1 flex gap-1">
                          <button type="button" onClick={() => registrar(m, d, "administrada")} className="rounded bg-emerald-600 px-2 py-0.5 font-semibold text-white">Administrada</button>
                          <button type="button" onClick={() => registrar(m, d, "omitida")} className="rounded border border-amber-400 bg-white px-2 py-0.5 font-semibold text-amber-800">Omitida</button>
                        </div>
                      )}
                    </div>
                  ))}
                </div>
              )}
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}
