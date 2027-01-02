/** "🛏 Hospitalizado · Cama X". No muestra nada si el paciente no está hospitalizado (hospitalizado_cama ausente). */
export default function HospitalizadoBadge({ cama, className = "" }) {
  if (cama === undefined || cama === null) return null;
  return (
    <span className={`inline-flex items-center gap-1 rounded-full border border-rose-300 bg-rose-50 px-2 py-0.5 text-[11px] font-semibold text-rose-800 ${className}`} title="Paciente hospitalizado actualmente">
      🛏 Hospitalizado{String(cama).trim() ? ` · Cama ${cama}` : ""}
    </span>
  );
}
