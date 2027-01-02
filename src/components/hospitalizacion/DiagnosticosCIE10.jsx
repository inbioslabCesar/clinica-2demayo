import { useEffect, useState } from "react";
import { authFetch } from "../../utils/apiClient";

const TIPOS = [["definitivo", "Definitivo (D)"], ["presuntivo", "Presuntivo (P)"], ["repetitivo", "Repetitivo (R)"]];

/** Lista de diagnósticos CIE-10 con su tipo (presuntivo, definitivo o repetitivo). El primero es el principal. */
export default function DiagnosticosCIE10({ valor, onChange }) {
  const [q, setQ] = useState("");
  const [sugerencias, setSugerencias] = useState([]);

  useEffect(() => {
    const t = q.trim();
    if (t.length < (/^[a-z]\d/i.test(t) ? 2 : 3)) { setSugerencias([]); return undefined; }
    const espera = window.setTimeout(() => {
      authFetch(`api_cie10.php?buscar=${encodeURIComponent(t)}&limite=10`).then((r) => r.json()).then((d) => setSugerencias(d.success && Array.isArray(d.data) ? d.data : [])).catch(() => setSugerencias([]));
    }, 350);
    return () => window.clearTimeout(espera);
  }, [q]);

  const agregar = (s) => { if (!valor.some((d) => d.codigo === s.codigo)) onChange([...valor, { codigo: s.codigo, nombre: s.nombre, tipo: "definitivo" }]); setQ(""); setSugerencias([]); };
  const cambiar = (i, cambios) => onChange(valor.map((d, j) => (j === i ? { ...d, ...cambios } : d)));
  const quitar = (i) => onChange(valor.filter((_, j) => j !== i));

  return (
    <div className="space-y-2">
      {valor.map((d, i) => (
        <div key={`${d.codigo}-${i}`} className="flex flex-wrap items-center gap-2 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm">
          <span className="rounded bg-slate-100 px-2 py-0.5 font-mono text-xs">{d.codigo || "s/c"}</span>
          <span className="min-w-0 flex-1">{d.nombre}{i === 0 && <span className="ml-2 text-xs font-semibold text-indigo-700">principal</span>}</span>
          <select className="rounded border border-slate-300 px-1 py-1 text-xs" value={d.tipo} onChange={(e) => cambiar(i, { tipo: e.target.value })}>{TIPOS.map(([v, et]) => <option key={v} value={v}>{et}</option>)}</select>
          <button type="button" onClick={() => quitar(i)} className="text-xs font-semibold text-rose-700 underline">Quitar</button>
        </div>
      ))}
      <input className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" placeholder="Buscar diagnóstico por nombre o código CIE-10…" value={q} onChange={(e) => setQ(e.target.value)} />
      {sugerencias.length > 0 && (
        <div className="max-h-44 space-y-1 overflow-y-auto">
          {sugerencias.map((s) => <button key={s.codigo} type="button" onClick={() => agregar(s)} className="block w-full rounded-lg border border-slate-200 px-3 py-1.5 text-left text-sm hover:bg-slate-50"><span className="mr-2 rounded bg-slate-100 px-2 py-0.5 font-mono text-xs">{s.codigo}</span>{s.nombre}</button>)}
        </div>
      )}
    </div>
  );
}
