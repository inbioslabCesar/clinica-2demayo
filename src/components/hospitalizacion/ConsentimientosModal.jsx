import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { resolveAppUrl } from "../../utils/apiClient";
import { cargarConsentimientos, enviarAccion, urlConsentimiento } from "../../api/hospitalizacionApi";

const VACIO = { procedimiento: "", descripcion: "", riesgos: "", efectos_adversos: "", pronostico: "", recomendaciones: "", representante_nombre: "", representante_dni: "", representante_parentesco: "" };
const AREA = "w-full rounded-lg border border-slate-300 px-3 py-2 text-sm";
const ETIQUETA = { emitido: ["Pendiente de firma", "bg-amber-100 text-amber-900"], firmado: ["Firmado", "bg-emerald-100 text-emerald-800"], negado: ["Negado por el paciente", "bg-rose-100 text-rose-800"], revocado: ["Revocado", "bg-slate-200 text-slate-700"], anulado: ["Anulado", "bg-slate-100 text-slate-500"] };
const FIRMAS = { manuscrita: "Firma manuscrita", huella: "Huella digital", firma_digital: "Firma digital" };
const hm = (v) => { const m = String(v || "").match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}` : ""; };

/** Consentimiento informado: el médico lo emite, se imprime y se firma a mano; aquí se registra la firma, la negativa o la revocatoria. */
export default function ConsentimientosModal({ hospitalizacionId, paciente, procedimientoSugerido = "", onCerrar, onCambio }) {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");
  const [f, setF] = useState(VACIO);
  const [abierto, setAbierto] = useState(false);
  const [guardando, setGuardando] = useState(false);

  const cargar = useCallback(() => { cargarConsentimientos(hospitalizacionId).then((d) => { setDatos(d); setError(""); }).catch((e) => setError(e.message)); }, [hospitalizacionId]);
  useEffect(() => { cargar(); }, [cargar]);
  const set = (k) => (e) => setF((x) => ({ ...x, [k]: e.target.value }));

  const emitir = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try {
      const r = await enviarAccion({ accion: "emitir_consentimiento", hospitalizacion_id: hospitalizacionId, consentimiento: f });
      setF(VACIO); setAbierto(false); cargar(); onCambio?.();
      window.open(resolveAppUrl(urlConsentimiento(r.id)), "_blank", "noopener");
    } catch (err) { Swal.fire("No se pudo emitir", err.message, "error"); }
    setGuardando(false);
  };

  const decidir = async (c, decision) => {
    let firma_tipo = "";
    let motivo = "";
    if (decision === "firmado") {
      const r = await Swal.fire({ title: "¿Cómo se firmó el documento impreso?", input: "select", inputOptions: FIRMAS, inputPlaceholder: "Tipo de firma", showCancelButton: true, confirmButtonText: "Registrar", cancelButtonText: "Volver", inputValidator: (v) => (!v ? "Elija el tipo de firma" : undefined) });
      if (!r.isConfirmed) return;
      firma_tipo = r.value;
    } else {
      const r = await Swal.fire({ title: decision === "negado" ? "Negativa del paciente" : "Revocatoria del consentimiento", input: "text", inputPlaceholder: "Constancia / motivo (obligatorio)", showCancelButton: true, confirmButtonText: "Registrar", cancelButtonText: "Volver", inputValidator: (v) => (!v?.trim() ? "Indique el motivo" : undefined) });
      if (!r.isConfirmed) return;
      motivo = r.value;
    }
    try { await enviarAccion({ accion: "registrar_decision_consentimiento", consentimiento_id: c.id, decision, firma_tipo, motivo }); cargar(); onCambio?.(); } catch (err) { Swal.fire("No se pudo registrar", err.message, "error"); }
  };

  const anular = async (c) => {
    const r = await Swal.fire({ title: "Anular el documento emitido", input: "text", inputPlaceholder: "Motivo de la anulación", showCancelButton: true, confirmButtonText: "Anular", cancelButtonText: "Volver", inputValidator: (v) => (!v?.trim() ? "Indique el motivo" : undefined) });
    if (!r.isConfirmed) return;
    try { await enviarAccion({ accion: "anular_consentimiento", consentimiento_id: c.id, motivo: r.value }); cargar(); onCambio?.(); } catch (err) { Swal.fire("No se pudo", err.message, "error"); }
  };

  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <div className="flex max-h-[94vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-start justify-between border-b border-slate-200 px-5 py-3">
          <div><h2 className="text-lg font-bold text-slate-900">Consentimiento informado · {paciente}</h2><p className="text-xs text-slate-500">Se imprime y se firma a mano (o huella). La firma electrónica simple del paciente no vale para este documento.</p></div>
          <button type="button" onClick={onCerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100">✕ Cerrar</button>
        </div>
        <div className="flex-1 space-y-3 overflow-y-auto px-5 py-4">
          {error && <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{error}</div>}
          {!datos && !error && <div className="text-sm text-slate-500">Cargando…</div>}
          {datos?.puede_indicar && !abierto && <button type="button" onClick={() => { setF((x) => ({ ...x, procedimiento: x.procedimiento || procedimientoSugerido })); setAbierto(true); }} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">+ Emitir consentimiento</button>}
          {datos?.puede_indicar && abierto && (
            <form onSubmit={emitir} className="space-y-2 rounded-2xl border border-indigo-200 bg-indigo-50/40 p-4">
              <input className={AREA} placeholder="Intervención, procedimiento o modalidad de atención *" value={f.procedimiento} onChange={set("procedimiento")} maxLength={200} required />
              <textarea className={AREA} rows={3} placeholder="Descripción en términos sencillos *" value={f.descripcion} onChange={set("descripcion")} maxLength={4000} required />
              <textarea className={AREA} rows={3} placeholder="Riesgos reales y potenciales *" value={f.riesgos} onChange={set("riesgos")} maxLength={4000} required />
              <textarea className={AREA} rows={2} placeholder="Efectos adversos (antibióticos, analgesia y AINES, anestesia, corticoides y todo fármaco previsto)" value={f.efectos_adversos} onChange={set("efectos_adversos")} maxLength={4000} />
              <div className="grid gap-2 sm:grid-cols-2"><input className={AREA} placeholder="Pronóstico" value={f.pronostico} onChange={set("pronostico")} maxLength={2000} /><input className={AREA} placeholder="Recomendaciones posteriores" value={f.recomendaciones} onChange={set("recomendaciones")} maxLength={2000} /></div>
              <div className="text-xs font-semibold text-slate-500">Si firma un representante legal (menor de edad o paciente que no puede decidir):</div>
              <div className="grid gap-2 sm:grid-cols-3"><input className={AREA} placeholder="Nombre del representante" value={f.representante_nombre} onChange={set("representante_nombre")} maxLength={160} /><input className={AREA} placeholder="DNI" value={f.representante_dni} onChange={set("representante_dni")} maxLength={20} /><input className={AREA} placeholder="Parentesco" value={f.representante_parentesco} onChange={set("representante_parentesco")} maxLength={60} /></div>
              <div className="flex gap-2"><button type="submit" disabled={guardando} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{guardando ? "Emitiendo…" : "Emitir e imprimir (PDF)"}</button><button type="button" onClick={() => setAbierto(false)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar</button></div>
            </form>
          )}
          {datos && datos.consentimientos.length === 0 && <div className="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">No hay consentimientos emitidos.</div>}
          {datos && datos.consentimientos.map((c) => {
            const [et, clase] = ETIQUETA[c.estado] || [c.estado, "bg-slate-100"];
            return (
              <div key={c.id} className="space-y-2 rounded-xl border border-slate-200 bg-white p-3">
                <div className="flex flex-wrap items-start justify-between gap-2">
                  <div><div className="font-semibold text-slate-900">{c.procedimiento}</div><div className="text-xs text-slate-500">Emitido {hm(c.emitido_en)} · {c.emitido_por_nombre}{c.emitido_por_colegiatura ? ` · ${c.emitido_por_colegiatura}` : ""}</div></div>
                  <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${clase}`}>{et}</span>
                </div>
                {c.decision_registrada_por && <div className="text-xs text-slate-600">{c.estado === "firmado" ? `Firmado (${FIRMAS[c.firma_tipo] || c.firma_tipo}) ` : ""}{hm(c.firmado_en)} · registró {c.decision_registrada_por}{c.decision_motivo ? ` · ${c.decision_motivo}` : ""}</div>}
                <div className="flex flex-wrap gap-2">
                  {c.estado !== "anulado" && <button type="button" onClick={() => window.open(resolveAppUrl(urlConsentimiento(c.id)), "_blank", "noopener")} className="rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50">📄 Imprimir</button>}
                  {c.estado === "emitido" && <><button type="button" onClick={() => decidir(c, "firmado")} className="rounded-lg bg-emerald-600 px-3 py-1 text-xs font-semibold text-white">Registrar firma</button><button type="button" onClick={() => decidir(c, "negado")} className="rounded-lg border border-rose-300 bg-white px-3 py-1 text-xs font-semibold text-rose-700">Negó</button>{datos.puede_indicar && <button type="button" onClick={() => anular(c)} className="text-xs font-semibold text-slate-600 underline">Anular</button>}</>}
                  {c.estado === "firmado" && <button type="button" onClick={() => decidir(c, "revocado")} className="rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-700">Registrar revocatoria</button>}
                </div>
              </div>
            );
          })}
        </div>
      </div>
    </div>
  );
}
