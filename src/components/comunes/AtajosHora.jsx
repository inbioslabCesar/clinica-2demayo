import { getLimaDate, getLimaTime } from "../../utils/dateTime";
import { atajosDeHora } from "../../utils/horaRapida";
import { getCachedOrdenLlegada } from "../../config/config";

/** Botones de hora con un clic (Ahora, +15 min, +30 min, +1 h) y, si se pasan, las horas libres del médico. */
export default function AtajosHora({ fecha, hora, onElegir, horasLibres = [], horasOcupadas = [], className = "" }) {
  const esHoy = String(fecha || "").slice(0, 10) === getLimaDate();
  // Por orden de llegada no hay choques de hora: "Ahora" es siempre la hora actual.
  const atajos = atajosDeHora(esHoy, String(getLimaTime() || "").slice(0, 5), getCachedOrdenLlegada() ? [] : horasOcupadas);
  const actual = String(hora || "").slice(0, 5);
  const libres = Array.from(new Set((horasLibres || []).map((h) => String(h || "").slice(0, 5)).filter(Boolean)));
  if (atajos.length === 0 && libres.length === 0) return null;

  const boton = (activo) => `rounded-full border px-2.5 py-1 text-xs font-semibold transition-colors ${
    activo ? "border-emerald-600 bg-emerald-600 text-white" : "border-slate-300 bg-white text-slate-700 hover:border-emerald-400 hover:bg-emerald-50"
  }`;

  return (
    <div className={`flex flex-wrap items-center gap-1.5 ${className}`}>
      {atajos.map((a) => (
        <button type="button" key={a.etiqueta} onClick={() => onElegir(a.hora)} className={boton(actual === a.hora)} title={`Poner ${a.hora}`}>
          {a.etiqueta}
        </button>
      ))}
      {libres.length > 0 && atajos.length > 0 && <span className="mx-1 h-4 border-l border-slate-300" />}
      {libres.map((h) => (
        <button type="button" key={h} onClick={() => onElegir(h)} className={boton(actual === h)} title="Hora libre del médico">
          {h}
        </button>
      ))}
    </div>
  );
}
