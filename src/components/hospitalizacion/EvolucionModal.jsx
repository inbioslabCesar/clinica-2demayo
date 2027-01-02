import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { cargarEvoluciones, enviarAccion } from "../../api/hospitalizacionApi";

const VACIA = { subjetivo: "", objetivo: "", verificacion: "", examenes: "", plan: "", indicaciones: "" };
const AREA = "w-full rounded-lg border border-slate-300 px-3 py-2 text-sm";
const hora = (v) => { const m = String(v || "").match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}` : ""; };

/** Evolución médica diaria (mínimo una vez al día): subjetivo, objetivo, verificación de tratamiento y dieta, exámenes, terapéutica/plan e indicaciones. */
export default function EvolucionModal({ hospitalizacionId, paciente, onCerrar, onCambio }) {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");
  const [f, setF] = useState(VACIA);
  const [abierto, setAbierto] = useState(false);
  const [guardando, setGuardando] = useState(false);

  const cargar = useCallback(() => { cargarEvoluciones(hospitalizacionId).then((d) => { setDatos(d); setError(""); }).catch((e) => setError(e.message)); }, [hospitalizacionId]);
  useEffect(() => { cargar(); }, [cargar]);
  const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));

  const guardar = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try {
      await enviarAccion({ accion: "registrar_evolucion", hospitalizacion_id: hospitalizacionId, evolucion: f });
      setF(VACIA); setAbierto(false); cargar(); onCambio?.();
      Swal.fire({ toast: true, position: "top-end", icon: "success", title: "Evolución registrada", showConfirmButton: false, timer: 1600 });
    } catch (err) { Swal.fire("No se pudo registrar", err.message, "error"); }
    setGuardando(false);
  };

  const anular = async (ev) => {
    const r = await Swal.fire({ title: "Anular esta evolución", input: "text", inputPlaceholder: "Motivo de la anulación", showCancelButton: true, confirmButtonText: "Anular", cancelButtonText: "Volver", inputValidator: (v) => (!v?.trim() ? "Indique el motivo" : undefined) });
    if (!r.isConfirmed) return;
    try { await enviarAccion({ accion: "anular_evolucion", evolucion_id: ev.id, motivo: r.value }); cargar(); onCambio?.(); } catch (err) { Swal.fire("No se pudo", err.message, "error"); }
  };

  const bloque = (titulo, texto) => (texto ? <div><div className="text-[11px] font-bold uppercase text-slate-500">{titulo}</div><div className="whitespace-pre-wrap text-sm text-slate-800">{texto}</div></div> : null);

  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <div className="flex max-h-[94vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-start justify-between border-b border-slate-200 px-5 py-3">
          <div>
            <h2 className="text-lg font-bold text-slate-900">Evolución médica · {paciente}</h2>
            {datos && <p className={`text-xs font-semibold ${datos.hay_evolucion_hoy ? "text-emerald-700" : "text-red-700"}`}>{datos.hay_evolucion_hoy ? "Hoy ya tiene evolución" : "⚠ Falta la evolución de hoy (mínimo una por día)"}</p>}
          </div>
          <button type="button" onClick={onCerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100">✕ Cerrar</button>
        </div>
        <div className="flex-1 space-y-4 overflow-y-auto px-5 py-4">
          {error && <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{error}</div>}
          {!datos && !error && <div className="text-sm text-slate-500">Cargando…</div>}
          {datos && datos.indicaciones_vigentes && (
            <div className="rounded-xl border border-indigo-200 bg-indigo-50 p-3 text-sm text-indigo-900"><b>Indicaciones vigentes</b> ({hora(datos.indicaciones_vigentes.desde)}, {datos.indicaciones_vigentes.autor}):<div className="mt-1 whitespace-pre-wrap">{datos.indicaciones_vigentes.texto}</div></div>
          )}
          {datos && datos.puede_indicar && !abierto && <button type="button" onClick={() => setAbierto(true)} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">+ Registrar evolución</button>}
          {datos && datos.puede_indicar && abierto && (
            <form onSubmit={guardar} className="space-y-2 rounded-2xl border border-indigo-200 bg-indigo-50/40 p-4">
              <label className="block text-xs font-semibold text-slate-600">Apreciación subjetiva *<textarea className={`${AREA} mt-1`} rows={2} value={f.subjetivo} onChange={set("subjetivo")} maxLength={4000} placeholder="Lo que refiere el paciente" /></label>
              <label className="block text-xs font-semibold text-slate-600">Apreciación objetiva *<textarea className={`${AREA} mt-1`} rows={2} value={f.objetivo} onChange={set("objetivo")} maxLength={4000} placeholder="Examen clínico, signos, hallazgos" /></label>
              <label className="block text-xs font-semibold text-slate-600">Verificación del tratamiento y la dieta *<textarea className={`${AREA} mt-1`} rows={2} value={f.verificacion} onChange={set("verificacion")} maxLength={4000} placeholder="¿Cumple el tratamiento y tolera la dieta?" /></label>
              <label className="block text-xs font-semibold text-slate-600">Interpretación de exámenes y comentario<textarea className={`${AREA} mt-1`} rows={2} value={f.examenes} onChange={set("examenes")} maxLength={4000} placeholder="Si hubo resultados nuevos" /></label>
              <label className="block text-xs font-semibold text-slate-600">Terapéutica y plan de trabajo *<textarea className={`${AREA} mt-1`} rows={2} value={f.plan} onChange={set("plan")} maxLength={4000} /></label>
              <label className="block text-xs font-semibold text-slate-600">Indicaciones médicas del día (las ve enfermería)<textarea className={`${AREA} mt-1`} rows={3} value={f.indicaciones} onChange={set("indicaciones")} maxLength={4000} placeholder="Dieta, cuidados de enfermería y medicamentos (presentación, dosis, frecuencia y vía)" /></label>
              <div className="flex gap-2">
                <button type="submit" disabled={guardando} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{guardando ? "Guardando…" : "Guardar evolución"}</button>
                <button type="button" onClick={() => setAbierto(false)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar</button>
              </div>
            </form>
          )}
          {datos && datos.evoluciones.length === 0 && <div className="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">Todavía no hay evoluciones.</div>}
          {datos && datos.evoluciones.map((ev) => (
            <div key={ev.id} className={`space-y-2 rounded-xl border p-3 ${ev.anulado ? "border-slate-200 bg-slate-50 opacity-60" : "border-slate-200 bg-white"}`}>
              <div className="flex flex-wrap items-center justify-between gap-2 text-xs text-slate-500">
                <span><b className="text-slate-800">{hora(ev.registrado_en)}</b> · {ev.autor_nombre || "—"}{ev.autor_colegiatura ? ` · ${ev.autor_colegiatura}` : ""}{ev.autor_especialidad ? ` · ${ev.autor_especialidad}` : ""}{ev.tardia && !ev.anulado && <span className="ml-2 rounded-full bg-amber-100 px-2 py-0.5 font-semibold text-amber-800">registro tardío (digitado {hora(ev.creado_en)})</span>}</span>
                {!ev.anulado && datos.puede_indicar && <button type="button" onClick={() => anular(ev)} className="font-semibold text-rose-700 underline">Anular</button>}
              </div>
              {ev.anulado ? <div className="text-sm text-slate-600">Anulada: {ev.anulado_motivo}</div> : (
                <>
                  {bloque("Subjetivo", ev.subjetivo)}{bloque("Objetivo", ev.objetivo)}{bloque("Verificación de tratamiento y dieta", ev.verificacion)}{bloque("Exámenes", ev.examenes)}{bloque("Terapéutica y plan", ev.plan)}{bloque("Indicaciones", ev.indicaciones)}
                </>
              )}
            </div>
          ))}
        </div>
      </div>
    </div>
  );
}
