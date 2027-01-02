import { useState } from "react";
import { MAX_BOTONES_HORA, agruparPorHora } from "../../utils/horasServicios";

const BTN = "rounded-2xl border border-slate-300 bg-white py-3.5 text-lg font-semibold text-slate-800 hover:border-slate-400 hover:bg-slate-50 disabled:opacity-50";

/** Hasta 12 botones a la vez: si hay más horas libres, primero se elige la hora (07h, 08h…) y luego el minuto. */
export default function SelectorHoraCompacto({ horas, onElegir, deshabilitada = false }) {
  const grupos = agruparPorHora(horas);
  const [horaSel, setHoraSel] = useState("");
  if (grupos.length === 0) return null;
  const lista = Array.from(new Set((horas || []).map((h) => String(h).slice(0, 5))));
  if (lista.length <= MAX_BOTONES_HORA) {
    return (
      <div className="grid grid-cols-3 gap-2 sm:grid-cols-4">
        {lista.sort().map((h) => <button key={h} type="button" disabled={deshabilitada} onClick={() => onElegir(h)} className={BTN}>{h}</button>)}
      </div>
    );
  }
  const grupo = grupos.find((g) => g.hora === horaSel);
  return (
    <div className="space-y-2">
      <div className="text-xs font-semibold uppercase tracking-wide text-slate-500">Elige la hora</div>
      <div className="flex flex-wrap gap-2">
        {grupos.map((g) => (
          <button
            key={g.hora}
            type="button"
            onClick={() => setHoraSel(g.hora === horaSel ? "" : g.hora)}
            className={`rounded-xl border px-4 py-2 text-base font-semibold ${g.hora === horaSel ? "border-transparent text-white" : "border-slate-300 bg-white text-slate-800 hover:bg-slate-50"}`}
            style={g.hora === horaSel ? { backgroundColor: "var(--color-primary)" } : undefined}
          >
            {g.hora}:00 <span className="text-xs font-normal opacity-70">({g.minutos.length})</span>
          </button>
        ))}
      </div>
      {grupo && (
        <>
          <div className="text-xs font-semibold uppercase tracking-wide text-slate-500">Minutos de las {grupo.hora}:00</div>
          <div className="grid grid-cols-3 gap-2 sm:grid-cols-4">
            {grupo.minutos.map((h) => <button key={h} type="button" disabled={deshabilitada} onClick={() => onElegir(h)} className={BTN}>{h}</button>)}
          </div>
        </>
      )}
    </div>
  );
}
