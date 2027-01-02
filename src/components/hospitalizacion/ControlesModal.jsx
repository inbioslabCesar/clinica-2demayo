import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { cargarControles, enviarAccion } from "../../api/hospitalizacionApi";
import GraficaSignos from "./GraficaSignos";

const FRECUENCIAS = [1, 2, 3, 4, 6, 8, 12, 24];
const VACIO = { peso: "", pa_sistolica: "", pa_diastolica: "", fc: "", fr: "", temperatura: "", sato2: "", o2_litros: "", o2_dispositivo: "", dolor: "", glucemia: "", ingreso_oral_ml: "", ingreso_ev_ml: "", diuresis_ml: "", diuresis_obs: "", drenaje_ml: "", vomito_ml: "", deposiciones: "", deposiciones_obs: "", dieta: "", dieta_tolera: "", observaciones: "" };
const CAMPO = "w-full rounded-lg border border-slate-300 px-2 py-1.5 text-sm";

function hora(v) { const m = String(v || "").match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? `${m[3]}/${m[2]} ${m[4]}:${m[5]}` : ""; }
const Campo = ({ et, children, className = "" }) => <label className={`text-xs font-semibold text-slate-600 ${className}`}>{et}<div className="mt-1">{children}</div></label>;

/** Hoja de control del paciente hospitalizado: signos vitales, oxigenación, balance de líquidos, deposiciones y dieta, con avisos por valores fuera de rango. */
export default function ControlesModal({ hospitalizacionId, paciente, onCerrar, onCambio }) {
  const [hoja, setHoja] = useState(null);
  const [error, setError] = useState("");
  const [f, setF] = useState(VACIO);
  const [abierto, setAbierto] = useState(false);
  const [guardando, setGuardando] = useState(false);
  const [tardio, setTardio] = useState(false);
  const [cuando, setCuando] = useState("");

  const cargar = useCallback(() => { cargarControles(hospitalizacionId).then((d) => { setHoja(d); setError(""); }).catch((e) => setError(e.message)); }, [hospitalizacionId]);
  useEffect(() => { cargar(); }, [cargar]);
  const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));
  const num = (k, props = {}) => <input className={CAMPO} type="number" inputMode="decimal" value={f[k]} onChange={set(k)} {...props} />;

  const registrar = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try {
      await enviarAccion({ accion: "registrar_control", hospitalizacion_id: hospitalizacionId, registrado_en: tardio && cuando ? cuando.replace("T", " ") + ":00" : undefined, control: { ...f, dieta_tolera: f.dieta_tolera === "" ? null : f.dieta_tolera === "si" } });
      setF(VACIO); setTardio(false); setCuando(""); setAbierto(false); cargar(); onCambio?.();
      Swal.fire({ toast: true, position: "top-end", icon: "success", title: "Control registrado", showConfirmButton: false, timer: 1500 });
    } catch (err) { Swal.fire("No se pudo registrar", err.message, "error"); }
    setGuardando(false);
  };

  const anular = async (c) => {
    const r = await Swal.fire({ title: "Anular este control", input: "text", inputPlaceholder: "Motivo de la anulación", showCancelButton: true, confirmButtonText: "Anular", cancelButtonText: "Volver", inputValidator: (v) => (!v?.trim() ? "Indique el motivo" : undefined) });
    if (!r.isConfirmed) return;
    try { await enviarAccion({ accion: "anular_control", control_id: c.id, motivo: r.value }); cargar(); onCambio?.(); } catch (err) { Swal.fire("No se pudo", err.message, "error"); }
  };

  const indicar = async () => {
    const opciones = Object.fromEntries(FRECUENCIAS.map((h) => [h, `Cada ${h} hora${h > 1 ? "s" : ""}`]));
    const r = await Swal.fire({
      title: "Indicaciones de control",
      html: '<input id="dieta" class="swal2-input" placeholder="Dieta indicada (ej. blanda hiposódica)" maxlength="80">',
      input: "select", inputOptions: opciones, inputValue: hoja.frecuencia_controles_h,
      showCancelButton: true, confirmButtonText: "Guardar", cancelButtonText: "Cancelar",
      didOpen: () => { document.getElementById("dieta").value = hoja.dieta_indicada || ""; },
      preConfirm: () => ({ frecuencia: Swal.getInput().value, dieta: document.getElementById("dieta").value }),
    });
    if (!r.isConfirmed) return;
    try { await enviarAccion({ accion: "indicar_controles", hospitalizacion_id: hospitalizacionId, frecuencia_h: Number(r.value.frecuencia), dieta: r.value.dieta }); cargar(); onCambio?.(); } catch (err) { Swal.fire("No se pudo", err.message, "error"); }
  };

  const bal = hoja?.balance_24h;
  const ec = hoja?.estado_control;
  const enCurso = hoja && ["ingresado", "alta_medica"].includes(hoja.estado);
  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <div className="flex max-h-[94vh] w-full max-w-5xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-start justify-between border-b border-slate-200 px-5 py-3">
          <div>
            <h2 className="text-lg font-bold text-slate-900">Hoja de control · {paciente}</h2>
            {hoja && <p className="text-xs text-slate-500">Control {`cada ${hoja.frecuencia_controles_h} h`}{hoja.dieta_indicada ? ` · Dieta: ${hoja.dieta_indicada}` : ""}{ec?.proximo ? ` · Próximo: ${hora(ec.proximo)}` : ""}</p>}
          </div>
          <button type="button" onClick={onCerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100">✕ Cerrar</button>
        </div>
        <div className="flex-1 space-y-4 overflow-y-auto px-5 py-4">
          {error && <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{error}</div>}
          {!hoja && !error && <div className="text-sm text-slate-500">Cargando…</div>}
          {hoja && (
            <>
              {ec?.atrasado && enCurso && <div className="rounded-lg bg-red-100 px-3 py-2 text-sm font-semibold text-red-800">⏰ Control atrasado (tocaba a las {hora(ec.proximo)})</div>}
              <div className="flex flex-wrap items-center gap-2 text-xs">
                <span className="rounded-full bg-sky-100 px-3 py-1 font-semibold text-sky-800">Ingresos 24 h: {bal.ingresos_ml} ml</span>
                <span className="rounded-full bg-amber-100 px-3 py-1 font-semibold text-amber-800">Egresos 24 h: {bal.egresos_ml} ml (diuresis {bal.diuresis_ml})</span>
                <span className={`rounded-full px-3 py-1 font-semibold ${bal.balance_ml < 0 ? "bg-rose-100 text-rose-800" : "bg-emerald-100 text-emerald-800"}`}>Balance: {bal.balance_ml > 0 ? "+" : ""}{bal.balance_ml} ml</span>
                <span className="rounded-full bg-slate-100 px-3 py-1 font-semibold text-slate-700">Deposiciones 24 h: {bal.deposiciones}</span>
                {hoja.puede_indicar && enCurso && <button type="button" onClick={indicar} className="ml-auto rounded-lg border border-indigo-300 bg-indigo-50 px-3 py-1.5 font-semibold text-indigo-800 hover:bg-indigo-100">Frecuencia y dieta</button>}
              </div>
              {hoja.indicaciones_vigentes && <div className="rounded-xl border border-indigo-200 bg-indigo-50 p-3 text-sm text-indigo-900"><b>Indicaciones médicas vigentes</b> ({hora(hoja.indicaciones_vigentes.desde)}, {hoja.indicaciones_vigentes.autor}):<div className="mt-1 whitespace-pre-wrap">{hoja.indicaciones_vigentes.texto}</div></div>}
              <GraficaSignos controles={hoja.controles} />
              {hoja.balance_turnos?.length > 0 && (
                <div className="overflow-x-auto rounded-xl border border-slate-200">
                  <table className="min-w-full text-xs">
                    <thead className="bg-slate-100 text-left font-semibold uppercase text-slate-600"><tr><th className="px-2 py-2">Día (07:00 a 07:00)</th><th className="px-2 py-2">Mañana I/E</th><th className="px-2 py-2">Tarde I/E</th><th className="px-2 py-2">Noche I/E</th><th className="px-2 py-2">Total día</th></tr></thead>
                    <tbody className="divide-y divide-slate-100">
                      {hoja.balance_turnos.map((d) => (
                        <tr key={d.fecha}>
                          <td className="px-2 py-1.5 font-semibold">{d.fecha.slice(8, 10)}/{d.fecha.slice(5, 7)}</td>
                          {["M", "T", "N"].map((t) => <td key={t} className="px-2 py-1.5">{d.turnos[t].ingresos}/{d.turnos[t].egresos} <span className={d.turnos[t].balance < 0 ? "text-rose-700" : "text-emerald-700"}>({d.turnos[t].balance > 0 ? "+" : ""}{d.turnos[t].balance})</span></td>)}
                          <td className="px-2 py-1.5 font-semibold">{d.total.ingresos}/{d.total.egresos} <span className={d.total.balance < 0 ? "text-rose-700" : "text-emerald-700"}>({d.total.balance > 0 ? "+" : ""}{d.total.balance} ml)</span></td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              )}
              {enCurso && !abierto && <button type="button" onClick={() => setAbierto(true)} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">+ Registrar control</button>}
              {enCurso && abierto && (
                <form onSubmit={registrar} className="space-y-3 rounded-2xl border border-indigo-200 bg-indigo-50/40 p-4">
                  <div className="text-xs font-bold uppercase text-slate-500">Signos vitales y oxigenación</div>
                  <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-6">
                    <Campo et="Peso kg">{num("peso", { min: 0.5, max: 400, step: "0.1" })}</Campo>
                    <Campo et="P. sistólica">{num("pa_sistolica", { min: 40, max: 300 })}</Campo>
                    <Campo et="P. diastólica">{num("pa_diastolica", { min: 20, max: 200 })}</Campo>
                    <Campo et="Frec. cardíaca">{num("fc", { min: 20, max: 250 })}</Campo>
                    <Campo et="Frec. resp.">{num("fr", { min: 4, max: 80 })}</Campo>
                    <Campo et="Temp. °C">{num("temperatura", { min: 30, max: 45, step: "0.1" })}</Campo>
                    <Campo et="SatO₂ %">{num("sato2", { min: 30, max: 100 })}</Campo>
                    <Campo et="O₂ L/min">{num("o2_litros", { min: 0, max: 60, step: "0.5" })}</Campo>
                    <Campo et="Dispositivo O₂"><input className={CAMPO} value={f.o2_dispositivo} onChange={set("o2_dispositivo")} maxLength={30} placeholder="cánula, máscara…" /></Campo>
                    <Campo et="Dolor 0–10">{num("dolor", { min: 0, max: 10 })}</Campo>
                    <Campo et="Glucemia">{num("glucemia", { min: 10, max: 900 })}</Campo>
                  </div>
                  <div className="text-xs font-bold uppercase text-slate-500">Balance de líquidos y eliminaciones</div>
                  <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-6">
                    <Campo et="Ingreso oral ml">{num("ingreso_oral_ml", { min: 0 })}</Campo>
                    <Campo et="Ingreso EV ml">{num("ingreso_ev_ml", { min: 0 })}</Campo>
                    <Campo et="Diuresis ml">{num("diuresis_ml", { min: 0 })}</Campo>
                    <Campo et="Aspecto diuresis"><input className={CAMPO} value={f.diuresis_obs} onChange={set("diuresis_obs")} maxLength={80} placeholder="clara, hematúrica…" /></Campo>
                    <Campo et="Drenaje ml">{num("drenaje_ml", { min: 0 })}</Campo>
                    <Campo et="Vómito ml">{num("vomito_ml", { min: 0 })}</Campo>
                    <Campo et="Deposiciones (n°)">{num("deposiciones", { min: 0, max: 30 })}</Campo>
                    <Campo et="Aspecto deposición"><input className={CAMPO} value={f.deposiciones_obs} onChange={set("deposiciones_obs")} maxLength={80} placeholder="normal, líquida…" /></Campo>
                  </div>
                  <div className="text-xs font-bold uppercase text-slate-500">Dieta y observaciones</div>
                  <div className="grid gap-2 sm:grid-cols-4">
                    <Campo et="Dieta recibida" className="sm:col-span-2"><input className={CAMPO} value={f.dieta} onChange={set("dieta")} maxLength={80} placeholder={hoja.dieta_indicada || "tipo de dieta"} /></Campo>
                    <Campo et="¿La tolera?"><select className={CAMPO} value={f.dieta_tolera} onChange={set("dieta_tolera")}><option value="">—</option><option value="si">Sí</option><option value="no">No</option></select></Campo>
                  </div>
                  <textarea className={CAMPO} rows={2} maxLength={500} placeholder="Observaciones de enfermería" value={f.observaciones} onChange={set("observaciones")} />
                  <div className="flex flex-wrap items-center gap-3 text-xs text-slate-600">
                    <label className="flex items-center gap-2 font-semibold"><input type="checkbox" checked={tardio} onChange={(e) => setTardio(e.target.checked)} /> Registro tardío (el control se tomó antes)</label>
                    {tardio && <input type="datetime-local" className={CAMPO} style={{ width: "auto" }} value={cuando} max={new Date(Date.now() - new Date().getTimezoneOffset() * 60000).toISOString().slice(0, 16)} onChange={(e) => setCuando(e.target.value)} />}
                    <span className="text-slate-500">El sistema guarda siempre la hora real de digitación y quién firma.</span>
                  </div>
                  <div className="flex gap-2">
                    <button type="submit" disabled={guardando} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{guardando ? "Guardando…" : "Guardar control"}</button>
                    <button type="button" onClick={() => setAbierto(false)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar</button>
                  </div>
                </form>
              )}
              <div className="overflow-x-auto rounded-xl border border-slate-200">
                <table className="min-w-full text-xs">
                  <thead className="bg-slate-100 text-left font-semibold uppercase text-slate-600"><tr><th className="px-2 py-2">Fecha/hora</th><th className="px-2 py-2">Peso</th><th className="px-2 py-2">PA</th><th className="px-2 py-2">FC</th><th className="px-2 py-2">FR</th><th className="px-2 py-2">T°</th><th className="px-2 py-2">SatO₂ (O₂)</th><th className="px-2 py-2">Ingreso</th><th className="px-2 py-2">Diuresis</th><th className="px-2 py-2">Otros egr.</th><th className="px-2 py-2">Dep.</th><th className="px-2 py-2">Dieta / notas</th><th /></tr></thead>
                  <tbody className="divide-y divide-slate-100">
                    {hoja.controles.length === 0 && <tr><td colSpan={13} className="px-3 py-4 text-center text-slate-500">Todavía no hay controles registrados.</td></tr>}
                    {hoja.controles.map((c) => {
                      const critico = c.alertas.some((a) => a.nivel === "critico");
                      return (
                        <tr key={c.id} className={c.anulado ? "bg-slate-50 text-slate-400 line-through" : critico ? "bg-red-50" : c.alertas.length ? "bg-amber-50" : ""} title={c.anulado ? `Anulado: ${c.anulado_motivo}` : c.alertas.map((a) => a.texto).join(" · ")}>
                          <td className="px-2 py-1.5 whitespace-nowrap">{hora(c.registrado_en)}{c.tardio && <div className="text-[10px] font-semibold text-amber-700">tardío (digitado {hora(c.creado_en)})</div>}{c.registrado_por_nombre && <div className="text-[10px] text-slate-500">{c.registrado_por_nombre}{c.registrado_por_colegiatura ? ` · ${c.registrado_por_colegiatura}` : ""}</div>}</td>
                          <td className="px-2 py-1.5">{c.peso ?? ""}</td>
                          <td className="px-2 py-1.5">{c.pa_sistolica ? `${c.pa_sistolica}/${c.pa_diastolica}` : ""}</td><td className="px-2 py-1.5">{c.fc ?? ""}</td><td className="px-2 py-1.5">{c.fr ?? ""}</td><td className="px-2 py-1.5">{c.temperatura ?? ""}</td>
                          <td className="px-2 py-1.5">{c.sato2 ? `${c.sato2}%` : ""}{c.o2_litros ? ` (${c.o2_litros} L${c.o2_dispositivo ? ` ${c.o2_dispositivo}` : ""})` : ""}</td>
                          <td className="px-2 py-1.5">{(Number(c.ingreso_oral_ml || 0) + Number(c.ingreso_ev_ml || 0)) || ""}</td>
                          <td className="px-2 py-1.5">{c.diuresis_ml ?? ""}{c.diuresis_obs ? ` ${c.diuresis_obs}` : ""}</td>
                          <td className="px-2 py-1.5">{(Number(c.drenaje_ml || 0) + Number(c.vomito_ml || 0)) || ""}</td>
                          <td className="px-2 py-1.5">{c.deposiciones ?? ""}</td>
                          <td className="px-2 py-1.5">{[c.dieta && `${c.dieta}${c.dieta_tolera === null || c.dieta_tolera === undefined ? "" : Number(c.dieta_tolera) ? " ✓" : " ✗"}`, c.observaciones].filter(Boolean).join(" · ")}{c.alertas.length > 0 && <div className="font-semibold not-italic text-red-700 no-underline">{c.alertas.map((a) => a.texto).join(" · ")}</div>}</td>
                          <td className="px-2 py-1.5 text-right">{!c.anulado && <button type="button" onClick={() => anular(c)} className="text-rose-700 underline">Anular</button>}</td>
                        </tr>
                      );
                    })}
                  </tbody>
                </table>
              </div>
            </>
          )}
        </div>
      </div>
    </div>
  );
}
