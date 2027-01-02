import { useEffect, useState } from "react";
import Swal from "sweetalert2";
import { resolveAppUrl } from "../../utils/apiClient";
import { cargarEpicrisis, enviarAccion, urlDocumento } from "../../api/hospitalizacionApi";
import DiagnosticosCIE10 from "./DiagnosticosCIE10";

const AREA = "w-full rounded-lg border border-slate-300 px-3 py-2 text-sm";
const abrir = (tipo, id) => window.open(resolveAppUrl(urlDocumento(tipo, id)), "_blank", "noopener");

/** Epicrisis (médico tratante) y documentos del egreso: epicrisis, informe de alta y, si corresponde, hoja de retiro voluntario. */
export default function EpicrisisModal({ hospitalizacionId, paciente, onCerrar, onCambio }) {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");
  const [dx, setDx] = useState([]);
  const [f, setF] = useState({ dx_texto: "", resumen: "", procedimientos: "", complicaciones: "", condicion_egreso: "", pronostico: "", recomendaciones: "", causa_muerte: "", necropsia: "" });
  const [guardando, setGuardando] = useState(false);

  const cargar = () => cargarEpicrisis(hospitalizacionId).then((d) => {
    setDatos(d);
    const e = d.epicrisis;
    const h = d.hospitalizacion;
    if (e) {
      setDx([{ codigo: e.dx_principal_codigo, nombre: e.dx_principal_nombre, tipo: e.dx_principal_tipo }, ...(e.dx_secundarios || [])]);
      setF({ dx_texto: "", resumen: e.resumen || "", procedimientos: e.procedimientos || "", complicaciones: e.complicaciones || "", condicion_egreso: e.condicion_egreso || "", pronostico: e.pronostico || "", recomendaciones: e.recomendaciones || "", causa_muerte: e.causa_muerte || "", necropsia: e.necropsia === null || e.necropsia === undefined ? "" : String(e.necropsia) });
    } else {
      setF((x) => ({ ...x, dx_texto: h.alta_diagnostico || h.diagnostico || "", condicion_egreso: h.condicion_egreso || "", recomendaciones: h.alta_indicaciones || "" }));
    }
    setError("");
  }).catch((e) => setError(e.message));
  useEffect(() => { cargar(); }, [hospitalizacionId]); // eslint-disable-line react-hooks/exhaustive-deps
  const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));

  const guardar = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try {
      const [principal, ...resto] = dx.length ? dx : [{ codigo: "", nombre: f.dx_texto.trim(), tipo: "definitivo" }];
      await enviarAccion({ accion: "guardar_epicrisis", hospitalizacion_id: hospitalizacionId, epicrisis: { dx_principal_codigo: principal.codigo || "", dx_principal_nombre: principal.nombre, dx_principal_tipo: principal.tipo, dx_secundarios: resto, ...f, necropsia: f.necropsia === "" ? null : f.necropsia === "1" } });
      Swal.fire({ toast: true, position: "top-end", icon: "success", title: "Epicrisis guardada", showConfirmButton: false, timer: 1600 });
      await cargar(); onCambio?.();
    } catch (err) { Swal.fire("No se pudo guardar", err.message, "error"); }
    setGuardando(false);
  };

  const h = datos?.hospitalizacion;
  const fallecido = h?.tipo_egreso === "fallecimiento";
  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <div className="flex max-h-[94vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-start justify-between border-b border-slate-200 px-5 py-3">
          <div><h2 className="text-lg font-bold text-slate-900">Epicrisis · {paciente}</h2>{datos?.epicrisis && <p className="text-xs text-slate-500">Versión {datos.epicrisis.version} · {datos.epicrisis.autor_nombre}{datos.epicrisis.autor_colegiatura ? ` · ${datos.epicrisis.autor_colegiatura}` : ""} (cada cambio crea una versión nueva)</p>}</div>
          <button type="button" onClick={onCerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100">✕ Cerrar</button>
        </div>
        <div className="flex-1 space-y-3 overflow-y-auto px-5 py-4">
          {error && <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{error}</div>}
          {!datos && !error && <div className="text-sm text-slate-500">Cargando…</div>}
          {datos && (
            <>
              <div className="flex flex-wrap gap-2">
                <button type="button" disabled={!datos.epicrisis} onClick={() => abrir("epicrisis", hospitalizacionId)} className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-40">📄 Epicrisis (PDF)</button>
                <button type="button" disabled={!datos.epicrisis} onClick={() => abrir("informe_alta", hospitalizacionId)} className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-40">📄 Informe de alta (PDF)</button>
                {h.tipo_egreso === "retiro_voluntario" && <button type="button" onClick={() => abrir("retiro_voluntario", hospitalizacionId)} className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-900 hover:bg-amber-100">📄 Hoja de retiro voluntario (PDF)</button>}
              </div>
              {datos.puede_indicar ? (
                <form onSubmit={guardar} className="space-y-3">
                  <div><div className="mb-1 text-xs font-semibold text-slate-600">Diagnóstico principal (primero) y secundarios — CIE-10 *</div><DiagnosticosCIE10 valor={dx} onChange={setDx} />
                    {dx.length === 0 && <input className={`${AREA} mt-2`} placeholder="Si no está en el CIE-10, escríbalo aquí (se recomienda usar el código)" value={f.dx_texto} onChange={set("dx_texto")} maxLength={255} />}</div>
                  <label className="block text-xs font-semibold text-slate-600">Resumen: enfermedad actual, examen físico, exámenes auxiliares, evolución y tratamiento *<textarea className={`${AREA} mt-1`} rows={4} value={f.resumen} onChange={set("resumen")} maxLength={6000} /></label>
                  <label className="block text-xs font-semibold text-slate-600">Procedimientos terapéuticos y/o diagnósticos<textarea className={`${AREA} mt-1`} rows={2} value={f.procedimientos} onChange={set("procedimientos")} maxLength={3000} /></label>
                  <label className="block text-xs font-semibold text-slate-600">Complicaciones<textarea className={`${AREA} mt-1`} rows={2} value={f.complicaciones} onChange={set("complicaciones")} maxLength={3000} /></label>
                  <div className="grid gap-2 sm:grid-cols-2">
                    <label className="block text-xs font-semibold text-slate-600">Condición de egreso *<input className={`${AREA} mt-1`} value={f.condicion_egreso} onChange={set("condicion_egreso")} maxLength={80} /></label>
                    <label className="block text-xs font-semibold text-slate-600">Pronóstico<input className={`${AREA} mt-1`} value={f.pronostico} onChange={set("pronostico")} maxLength={200} /></label>
                  </div>
                  <label className="block text-xs font-semibold text-slate-600">Recomendaciones (lenguaje claro, sin abreviaturas)<textarea className={`${AREA} mt-1`} rows={3} value={f.recomendaciones} onChange={set("recomendaciones")} maxLength={3000} /></label>
                  {fallecido && (
                    <div className="grid gap-2 rounded-xl bg-slate-50 p-3 sm:grid-cols-2">
                      <label className="block text-xs font-semibold text-slate-600">Causa de muerte<input className={`${AREA} mt-1`} value={f.causa_muerte} onChange={set("causa_muerte")} maxLength={255} /></label>
                      <label className="block text-xs font-semibold text-slate-600">¿Se realizará necropsia?<select className={`${AREA} mt-1`} value={f.necropsia} onChange={set("necropsia")}><option value="">—</option><option value="1">Sí</option><option value="0">No</option></select></label>
                    </div>
                  )}
                  <button type="submit" disabled={guardando} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{guardando ? "Guardando…" : datos.epicrisis ? "Guardar nueva versión" : "Guardar epicrisis"}</button>
                </form>
              ) : !datos.epicrisis && <div className="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">El médico tratante aún no elabora la epicrisis.</div>}
            </>
          )}
        </div>
      </div>
    </div>
  );
}
