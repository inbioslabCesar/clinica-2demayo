// Gráfica de signos vitales del paciente hospitalizado (curvas simples en SVG, sin dependencias).
const SERIES = [
  { clave: "pa", titulo: "Presión arterial (mmHg)", lineas: [["pa_sistolica", "#dc2626", "Sistólica"], ["pa_diastolica", "#2563eb", "Diastólica"]] },
  { clave: "fc", titulo: "Frecuencias (lpm / rpm)", lineas: [["fc", "#db2777", "Cardíaca"], ["fr", "#0d9488", "Respiratoria"]] },
  { clave: "t", titulo: "Temperatura (°C)", lineas: [["temperatura", "#ea580c", "Temp."]] },
  { clave: "sat", titulo: "Saturación O₂ (%)", lineas: [["sato2", "#7c3aed", "SatO₂"]] },
];
const W = 260;
const H = 90;

function Curva({ titulo, lineas, puntos }) {
  const vals = puntos.flatMap((p) => lineas.map(([k]) => p[k]).filter((v) => v !== null && v !== undefined));
  if (vals.length === 0) return <div className="rounded-xl border border-slate-200 p-2 text-xs text-slate-400"><div className="font-semibold text-slate-600">{titulo}</div>Sin datos</div>;
  const min = Math.min(...vals), max = Math.max(...vals);
  const span = max - min || 1;
  const x = (i) => (puntos.length === 1 ? W / 2 : 8 + (i * (W - 16)) / (puntos.length - 1));
  const y = (v) => H - 8 - ((v - min) * (H - 16)) / span;
  return (
    <div className="rounded-xl border border-slate-200 p-2">
      <div className="flex items-center justify-between text-xs"><span className="font-semibold text-slate-600">{titulo}</span><span className="text-slate-400">{min}–{max}</span></div>
      <svg viewBox={`0 0 ${W} ${H}`} className="h-24 w-full" role="img" aria-label={titulo}>
        {lineas.map(([k, color]) => {
          const pts = puntos.map((p, i) => (p[k] !== null && p[k] !== undefined ? [x(i), y(p[k])] : null)).filter(Boolean);
          return (
            <g key={k}>
              {pts.length > 1 && <polyline fill="none" stroke={color} strokeWidth="2" points={pts.map((q) => q.join(",")).join(" ")} />}
              {pts.map((q, i) => <circle key={i} cx={q[0]} cy={q[1]} r="2.5" fill={color} />)}
            </g>
          );
        })}
      </svg>
      <div className="flex gap-3 text-[10px] text-slate-500">{lineas.map(([k, color, et]) => <span key={k}><span style={{ color }}>●</span> {et}</span>)}</div>
    </div>
  );
}

/** `controles`: filas de la hoja (la más reciente primero). Se dibujan en orden cronológico y sin los anulados. */
export default function GraficaSignos({ controles }) {
  const puntos = controles.filter((c) => !c.anulado).slice(0, 30).reverse();
  if (puntos.length < 1) return null;
  return (
    <div className="grid gap-2 sm:grid-cols-2">
      {SERIES.map((s) => <Curva key={s.clave} titulo={s.titulo} lineas={s.lineas} puntos={puntos} />)}
    </div>
  );
}
