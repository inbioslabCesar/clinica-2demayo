import { useEffect, useState } from "react";
import { cargarAccesos } from "../../api/hospitalizacionApi";

const ETIQUETA = { controles: "Hoja de control", evoluciones: "Evoluciones", medicamentos: "Medicamentos", notas_enfermeria: "Notas de enfermería", epicrisis: "Epicrisis", consentimientos: "Consentimientos", pdf_epicrisis: "PDF epicrisis", pdf_informe_alta: "PDF informe de alta", pdf_retiro_voluntario: "PDF retiro voluntario", pdf_consentimiento: "PDF consentimiento" };
const hm = (v) => { const m = String(v || "").match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/); return m ? `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}` : ""; };

/** Quién abrió los datos clínicos de una hospitalización y cuándo (solo administrador). */
export default function AccesosModal({ hospitalizacionId, paciente, onCerrar }) {
  const [lista, setLista] = useState(null);
  const [error, setError] = useState("");
  useEffect(() => { cargarAccesos(hospitalizacionId).then((d) => setLista(d.accesos)).catch((e) => setError(e.message)); }, [hospitalizacionId]);
  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <div className="flex max-h-[90vh] w-full max-w-2xl flex-col overflow-hidden rounded-2xl bg-white shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-start justify-between border-b border-slate-200 px-5 py-3">
          <div><h2 className="text-lg font-bold text-slate-900">Accesos a la historia · {paciente}</h2><p className="text-xs text-slate-500">Se registra una vez cada 10 minutos por persona y tipo de dato.</p></div>
          <button type="button" onClick={onCerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100">✕ Cerrar</button>
        </div>
        <div className="flex-1 overflow-y-auto px-5 py-4">
          {error && <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{error}</div>}
          {!lista && !error && <div className="text-sm text-slate-500">Cargando…</div>}
          {lista && lista.length === 0 && <div className="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">Sin accesos registrados.</div>}
          {lista && lista.length > 0 && (
            <table className="min-w-full text-xs">
              <thead className="bg-slate-100 text-left font-semibold uppercase text-slate-600"><tr><th className="px-2 py-2">Fecha y hora</th><th className="px-2 py-2">Persona</th><th className="px-2 py-2">Rol</th><th className="px-2 py-2">Qué abrió</th><th className="px-2 py-2">IP</th></tr></thead>
              <tbody className="divide-y divide-slate-100">{lista.map((a) => <tr key={a.id}><td className="px-2 py-1.5 whitespace-nowrap">{hm(a.fecha_hora)}</td><td className="px-2 py-1.5">{a.nombre || `#${a.usuario_id}`}</td><td className="px-2 py-1.5">{a.rol}</td><td className="px-2 py-1.5">{ETIQUETA[a.accion] || a.accion}</td><td className="px-2 py-1.5 text-slate-500">{a.ip || ""}</td></tr>)}</tbody>
            </table>
          )}
        </div>
      </div>
    </div>
  );
}
