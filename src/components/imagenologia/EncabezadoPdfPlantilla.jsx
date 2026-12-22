import { useState } from 'react';
import { authFetch, resolveAppUrl } from '../../utils/apiClient';

const LBL = 'block text-xs font-semibold text-slate-500 mb-1';
const INP = 'w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-indigo-200';

function SubidaLogo({ etiqueta, ayuda, assetId, nombreBase, onSubido, onQuitar }) {
  const [subiendo, setSubiendo] = useState(false);
  const [error, setError] = useState('');
  const subir = async (archivo) => {
    if (!archivo) return;
    setSubiendo(true);
    setError('');
    try {
      const fd = new FormData();
      fd.append('imagen', archivo);
      fd.append('nombre', `${nombreBase}: ${archivo.name}`);
      const res = await authFetch('api_imagenologia_assets.php', { method: 'POST', body: fd });
      const data = await res.json();
      if (data.success) onSubido(data.asset.id);
      else setError(data.error || 'No se pudo subir la imagen');
    } catch {
      setError('Error de conexión al subir la imagen');
    } finally {
      setSubiendo(false);
    }
  };
  return (
    <div>
      <label className={LBL}>{etiqueta}</label>
      {assetId ? (
        <div className="mb-2 flex items-center gap-3">
          <img src={resolveAppUrl(`api_imagenologia_assets.php?id=${assetId}`)} alt={etiqueta} className="max-h-14 rounded border bg-white p-1" />
          <button type="button" onClick={onQuitar} className="text-xs text-red-600 hover:underline">Quitar</button>
        </div>
      ) : null}
      <input type="file" accept="image/jpeg,image/png,image/webp" disabled={subiendo} onChange={(e) => subir(e.target.files?.[0])} className="text-xs" />
      <p className="mt-0.5 text-[11px] text-slate-400">{ayuda}</p>
      {subiendo ? <p className="text-[11px] text-indigo-600">Subiendo…</p> : null}
      {error ? <p className="text-[11px] text-red-600">{error}</p> : null}
    </div>
  );
}

/** Editor del encabezado del PDF de esta plantilla («Sistema» = el de siempre; «Estilo Dorcas» = logos + banner). */
export default function EncabezadoPdfPlantilla({ valor, onChange }) {
  const enc = valor;
  const set = (patch) => onChange({ ...enc, ...patch });
  const esDorcas = enc.estilo === 'dorcas';
  return (
    <div className="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <p className="text-sm font-semibold text-slate-800">Encabezado del PDF</p>
          <p className="text-xs text-slate-500">«Sistema» usa el logo y los datos de la clínica, como siempre. «Estilo Dorcas» pone logos y un banner con el título del estudio.</p>
        </div>
        <select value={enc.estilo} onChange={(e) => set({ estilo: e.target.value })} className="px-2.5 py-1.5 border border-slate-300 rounded-lg text-sm bg-white">
          <option value="sistema">Sistema (actual)</option>
          <option value="dorcas">Estilo Dorcas (logos + banner)</option>
        </select>
      </div>

      {esDorcas ? (
        <div className="mt-4 grid grid-cols-12 gap-4">
          <div className="col-span-12 sm:col-span-6">
            <label className={LBL}>Línea superior (letra fina)</label>
            <input type="text" value={enc.linea_superior} onChange={(e) => set({ linea_superior: e.target.value })} className={INP} placeholder="Ultrasonido avanzado" />
          </div>
          <div className="col-span-12 sm:col-span-6">
            <label className={LBL}>Título del estudio (se imprime en MAYÚSCULAS)</label>
            <input type="text" value={enc.titulo} onChange={(e) => set({ titulo: e.target.value })} className={INP} placeholder="Morfología fetal" />
          </div>
          <div className="col-span-12 sm:col-span-6">
            <SubidaLogo
              etiqueta="Logo izquierdo (opcional)"
              ayuda="Si no subes uno, se usa el logo de la clínica de Configuración. Para Dorcas: el logo con su texto."
              assetId={enc.logo_izq_asset_id}
              nombreBase="Logo izquierdo"
              onSubido={(id) => set({ logo_izq_asset_id: id })}
              onQuitar={() => set({ logo_izq_asset_id: 0 })}
            />
          </div>
          <div className="col-span-12 sm:col-span-6">
            <SubidaLogo
              etiqueta="Logo derecho (opcional)"
              ayuda="Con logo derecho (p. ej. Medicina Fetal) el banner va debajo del logo izquierdo; sin él, el banner ocupa ese lado."
              assetId={enc.logo_der_asset_id}
              nombreBase="Logo derecho"
              onSubido={(id) => set({ logo_der_asset_id: id })}
              onQuitar={() => set({ logo_der_asset_id: 0 })}
            />
          </div>
        </div>
      ) : null}
    </div>
  );
}
