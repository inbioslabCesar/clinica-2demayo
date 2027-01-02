import { useCallback, useEffect, useMemo, useState } from "react";
import Swal from "sweetalert2";
import { cargarLaboratorio, cargarResultadosLab, catalogoExamenes, marcarMuestra, pedirLaboratorio } from "../../api/hospitalizacionApi";

const hm = (v) => { const m = String(v || "").match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? `${m[3]}/${m[2]} ${m[4]}:${m[5]}` : ""; };
const soles = (n) => `S/ ${Number(n || 0).toFixed(2)}`;
const CAMPO = "w-full rounded-lg border border-slate-300 px-3 py-2 text-sm";

/** Laboratorio del paciente hospitalizado: pedidos del médico (salen en el panel del laboratorista con la cama), toma de muestra y resultados. */
export default function LaboratorioModal({ hospitalizacionId, paciente, onCerrar, onCambio }) {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");
  const [abierto, setAbierto] = useState(false);
  const [catalogo, setCatalogo] = useState([]);
  const [busqueda, setBusqueda] = useState("");
  const [elegidos, setElegidos] = useState([]);
  const [prioridad, setPrioridad] = useState("rutina");
  const [dx, setDx] = useState("");
  const [guardando, setGuardando] = useState(false);
  const [verRes, setVerRes] = useState(null);

  const cargar = useCallback(() => { cargarLaboratorio(hospitalizacionId).then((d) => { setDatos(d); setError(""); }).catch((e) => setError(e.message)); }, [hospitalizacionId]);
  useEffect(() => { cargar(); }, [cargar]);

  const abrirPedido = () => {
    setAbierto(true);
    setDx(datos?.diagnostico || "");
    if (catalogo.length === 0) catalogoExamenes().then((d) => setCatalogo(d.examenes || [])).catch((e) => Swal.fire("No se pudo cargar el catálogo", e.message, "error"));
  };

  const filtrados = useMemo(() => {
    const q = busqueda.trim().toLowerCase();
    return catalogo.filter((e) => !q || `${e.nombre} ${e.categoria || ""}`.toLowerCase().includes(q)).slice(0, 40);
  }, [catalogo, busqueda]);
  const total = elegidos.reduce((a, id) => a + Number(catalogo.find((e) => e.id === id)?.precio_publico || 0), 0);
  const alternar = (id) => setElegidos((l) => (l.includes(id) ? l.filter((x) => x !== id) : [...l, id]));

  const pedir = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try {
      await pedirLaboratorio({ hospitalizacion_id: hospitalizacionId, examenes: elegidos, prioridad, diagnostico_presuntivo: dx });
      setElegidos([]); setAbierto(false); setBusqueda(""); cargar(); onCambio?.();
      Swal.fire({ toast: true, position: "top-end", icon: "success", title: "Pedido enviado al laboratorio (sale con el número de cama)", showConfirmButton: false, timer: 2400 });
    } catch (err) { Swal.fire("No se pudo enviar el pedido", err.message, "error"); }
    setGuardando(false);
  };

  const muestra = async (o) => {
    try { await marcarMuestra(o.id); cargar(); onCambio?.(); } catch (err) { Swal.fire("No se pudo registrar", err.message, "error"); }
  };

  const resultados = async (o) => {
    try { const d = await cargarResultadosLab(hospitalizacionId, o.id); setVerRes({ orden: o, resultados: d.resultados }); } catch (err) { Swal.fire("No se pudo cargar", err.message, "error"); }
  };

  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <div className="flex max-h-[94vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-start justify-between border-b border-slate-200 px-5 py-3">
          <div><h2 className="text-lg font-bold text-slate-900">Laboratorio · {paciente}</h2>{datos?.cama && <p className="text-xs text-slate-500">Los pedidos salen en el panel del laboratorista con la cama {datos.cama}. Se procesan sin esperar el pago y se cobran con su cuenta.</p>}</div>
          <button type="button" onClick={onCerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100">✕ Cerrar</button>
        </div>
        <div className="flex-1 space-y-3 overflow-y-auto px-5 py-4">
          {error && <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{error}</div>}
          {!datos && !error && <div className="text-sm text-slate-500">Cargando…</div>}
          {datos?.puede_pedir && !abierto && <button type="button" onClick={abrirPedido} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">+ Pedir exámenes</button>}
          {datos?.puede_pedir && abierto && (
            <form onSubmit={pedir} className="space-y-2 rounded-2xl border border-indigo-200 bg-indigo-50/40 p-4">
              <input className={CAMPO} placeholder="Buscar examen…" value={busqueda} onChange={(e) => setBusqueda(e.target.value)} autoFocus />
              <div className="max-h-48 space-y-1 overflow-y-auto">
                {filtrados.map((e) => (
                  <label key={e.id} className={`flex cursor-pointer items-center justify-between gap-2 rounded-lg border px-3 py-1.5 text-sm ${elegidos.includes(e.id) ? "border-indigo-500 bg-indigo-100" : "border-slate-200 bg-white"}`}>
                    <span><input type="checkbox" className="mr-2" checked={elegidos.includes(e.id)} onChange={() => alternar(e.id)} />{e.nombre}{e.categoria ? <span className="ml-2 text-xs text-slate-500">{e.categoria}</span> : null}</span>
                    <span className="text-xs font-semibold text-slate-600">{soles(e.precio_publico)}</span>
                  </label>
                ))}
                {catalogo.length > 0 && filtrados.length === 0 && <div className="text-sm text-slate-500">Sin resultados.</div>}
              </div>
              <div className="flex flex-wrap items-center gap-2">
                {[["rutina", "Rutina"], ["urgente", "Urgente"]].map(([v, et]) => <label key={v} className={`cursor-pointer rounded-lg border px-3 py-1.5 text-sm font-semibold ${prioridad === v ? (v === "urgente" ? "border-red-600 bg-red-600 text-white" : "border-indigo-600 bg-indigo-600 text-white") : "border-slate-300 bg-white text-slate-700"}`}><input type="radio" className="sr-only" checked={prioridad === v} onChange={() => setPrioridad(v)} />{et}</label>)}
                <span className="ml-auto text-sm font-semibold text-slate-700">{elegidos.length} examen(es) · {soles(total)}</span>
              </div>
              <input className={CAMPO} placeholder="Diagnóstico presuntivo *" value={dx} onChange={(e) => setDx(e.target.value)} maxLength={255} />
              <div className="flex gap-2">
                <button type="submit" disabled={guardando || elegidos.length === 0 || !dx.trim()} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">{guardando ? "Enviando…" : "Enviar al laboratorio"}</button>
                <button type="button" onClick={() => setAbierto(false)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar</button>
              </div>
            </form>
          )}
          {datos && datos.ordenes.length === 0 && <div className="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">No hay pedidos de laboratorio.</div>}
          {datos && datos.ordenes.map((o) => (
            <div key={o.id} className="space-y-2 rounded-xl border border-slate-200 bg-white p-3">
              <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="text-xs text-slate-500"><b className="text-slate-800">Pedido #{o.id}</b> · {hm(o.fecha)} · {o.solicitante || "—"}</div>
                <div className="flex flex-wrap gap-1 text-xs font-semibold">
                  {o.prioridad === "urgente" && <span className="rounded-full bg-red-600 px-2 py-0.5 text-white">URGENTE</span>}
                  <span className={`rounded-full px-2 py-0.5 ${o.estado === "completado" ? "bg-emerald-100 text-emerald-800" : o.estado === "cancelada" ? "bg-slate-100 text-slate-500" : "bg-amber-100 text-amber-900"}`}>{o.estado === "completado" ? "Resultados listos" : o.estado === "cancelada" ? "Cancelado" : "En laboratorio"}</span>
                </div>
              </div>
              <div className="text-sm text-slate-800">{o.examenes.join(" · ")}</div>
              <div className="text-xs text-slate-500">Dx presuntivo: {o.diagnostico_presuntivo}{o.cotizacion ? ` · Cotización ${o.cotizacion.numero} (${o.cotizacion.estado}${o.cotizacion.saldo > 0 ? `, saldo ${soles(o.cotizacion.saldo)}` : ""})` : ""}</div>
              <div className="flex flex-wrap items-center gap-2">
                {o.muestra_tomada_en ? <span className="rounded-full border border-cyan-300 bg-cyan-50 px-2 py-0.5 text-xs font-medium text-cyan-800">🧪 Muestra {hm(o.muestra_tomada_en)}</span>
                  : (o.estado !== "cancelada" && o.estado !== "completado" && datos.puede_tomar_muestra && <button type="button" onClick={() => muestra(o)} className="rounded-lg bg-cyan-600 px-3 py-1 text-xs font-semibold text-white hover:bg-cyan-700">Muestra tomada</button>)}
                {o.tiene_resultados && <button type="button" onClick={() => resultados(o)} className="rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-1 text-xs font-semibold text-emerald-800 hover:bg-emerald-100">Ver resultados</button>}
              </div>
            </div>
          ))}
        </div>
        {verRes && (
          <div className="absolute inset-0 z-10 flex items-center justify-center bg-slate-900/40 p-4" onClick={() => setVerRes(null)}>
            <div className="max-h-[80vh] w-full max-w-xl overflow-y-auto rounded-2xl bg-white p-5 shadow-2xl" onClick={(e) => e.stopPropagation()}>
              <div className="mb-2 flex items-center justify-between"><h3 className="text-base font-bold text-slate-900">Resultados · Pedido #{verRes.orden.id}</h3><button type="button" onClick={() => setVerRes(null)} className="text-sm font-semibold text-slate-500">✕</button></div>
              {verRes.resultados.map((ex, i) => (
                <div key={i} className="mb-3">
                  <div className="text-sm font-bold text-slate-800">{ex.examen}</div>
                  {ex.parametros.length === 0 ? <div className="text-xs text-slate-500">Sin valores registrados todavía.</div> : (
                    <table className="w-full text-sm"><tbody>{ex.parametros.map((p, j) => <tr key={j} className="border-b border-slate-100"><td className="py-1 pr-2 text-slate-600">{p.nombre}</td><td className="py-1 font-semibold text-slate-900">{p.valor} {p.unidad}</td></tr>)}</tbody></table>
                  )}
                </div>
              ))}
            </div>
          </div>
        )}
      </div>
    </div>
  );
}
