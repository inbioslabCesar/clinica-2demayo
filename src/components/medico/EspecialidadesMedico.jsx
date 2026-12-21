import { useId } from "react";
import { MAX_ESPECIALIDADES, agregarFila, cambiarFila, marcarPrincipal, quitarFila } from "../../utils/especialidadesMedico";

/**
 * Especialidades de un médico: una lista donde una es la principal y cada una lleva su R.N.E.
 * Se escribe o se elige del catálogo de la clínica (las nuevas se agregan solas al guardar).
 */
export default function EspecialidadesMedico({ items, onChange, catalogo = [] }) {
  const listaId = useId();
  return (
    <div>
      <label className="block text-sm font-semibold text-gray-700 mb-2">Especialidades *</label>
      <p className="text-xs text-gray-500 mb-2">
        Un solo registro por médico. Marca la principal (la que usa por defecto); cada especialidad puede tener su propio R.N.E.
      </p>
      <datalist id={listaId}>
        {catalogo.map((c) => <option key={c} value={c} />)}
      </datalist>
      <div className="space-y-2">
        {items.map((it, i) => (
          <div key={i} className="grid grid-cols-12 items-center gap-2 rounded-xl border border-gray-200 bg-gray-50 p-2">
            <input
              type="text"
              list={listaId}
              value={it.especialidad}
              onChange={(e) => onChange(cambiarFila(items, i, { especialidad: e.target.value }))}
              className="col-span-12 md:col-span-5 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/50"
              placeholder="Ej: Medicina General, Ginecología…"
              maxLength={100}
              aria-label={`Especialidad ${i + 1}`}
            />
            <input
              type="text"
              value={it.rne || ""}
              onChange={(e) => onChange(cambiarFila(items, i, { rne: e.target.value }))}
              className="col-span-6 md:col-span-3 rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-blue-500/50"
              placeholder="R.N.E. (si aplica)"
              maxLength={20}
              aria-label={`R.N.E. de la especialidad ${i + 1}`}
            />
            <label className="col-span-4 md:col-span-3 flex items-center gap-1 text-xs text-gray-700">
              <input type="radio" name="especialidad_principal" checked={Boolean(it.es_principal)} onChange={() => onChange(marcarPrincipal(items, i))} />
              Principal
            </label>
            <button
              type="button"
              onClick={() => onChange(quitarFila(items, i))}
              disabled={items.length <= 1}
              className="col-span-2 md:col-span-1 text-lg leading-none text-red-500 disabled:opacity-30"
              title="Quitar esta especialidad"
              aria-label={`Quitar la especialidad ${i + 1}`}
            >
              ×
            </button>
          </div>
        ))}
      </div>
      {items.length < MAX_ESPECIALIDADES && (
        <button type="button" onClick={() => onChange(agregarFila(items))} className="mt-2 text-sm font-semibold text-blue-700 hover:underline">
          + Agregar otra especialidad
        </button>
      )}
    </div>
  );
}
