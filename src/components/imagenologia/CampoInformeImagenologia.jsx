import { useRef } from 'react';
import { pegarConNegritas } from '../../utils/textoRico';
import { parseJson, instanciaVaciaGrupo, NO_RECUERDA } from '../../utils/imagenologiaCampos';
import { resolveAppUrl } from '../../utils/apiClient';

const INPUT = 'w-full px-3 py-2 border rounded focus:ring-2 focus:ring-purple-500 outline-none';
const INPUT_SM = 'px-2 py-1 border rounded text-sm focus:ring-2 focus:ring-purple-500 outline-none';

const esObjeto = (v) => v && typeof v === 'object' && !Array.isArray(v);
const checkedLike = (v) => ['1', 'true', 'si', 's', 'x', 'checked', 'marcado'].includes(String(v ?? '').trim().toLowerCase());

/** Control de un valor simple (también para los hijos de grupos, columnas de tabla y huecos de frase). */
export function ControlSimple({ campo, valor, onChange, compacto = false }) {
  const tipo = String(campo?.type || 'text').toLowerCase();
  const cls = compacto ? INPUT_SM : INPUT;
  const v = valor ?? '';

  if (tipo === 'select') {
    return (
      <select value={v} onChange={(e) => onChange(e.target.value)} className={cls}>
        <option value="">—</option>
        {(campo.options || []).map((o) => <option key={o} value={o}>{o}</option>)}
        {v && !(campo.options || []).includes(v) ? <option value={v}>{v}</option> : null}
      </select>
    );
  }
  if (tipo === 'radio') {
    return (
      <div className="flex flex-wrap gap-x-4 gap-y-1 py-1.5">
        {(campo.options || []).map((o) => (
          <label key={o} className="inline-flex items-center gap-1.5 text-sm cursor-pointer">
            <input
              type="radio"
              checked={v === o}
              onChange={() => onChange(o)}
              onClick={() => { if (v === o) onChange(''); }}
              className="w-4 h-4 text-purple-600"
            />
            {o}
          </label>
        ))}
      </div>
    );
  }
  if (tipo === 'date') {
    if (campo.permite_no_recuerda) {
      const noRecuerda = String(v || '').trim() === NO_RECUERDA;
      return (
        <span className="inline-flex flex-wrap items-center gap-2">
          <input type="date" value={noRecuerda ? '' : v} disabled={noRecuerda} onChange={(e) => onChange(e.target.value)} className={cls} />
          <label className="inline-flex items-center gap-1 text-xs text-slate-700 cursor-pointer">
            <input type="checkbox" checked={noRecuerda} onChange={(e) => onChange(e.target.checked ? NO_RECUERDA : '')} />
            No recuerda
          </label>
        </span>
      );
    }
    return <input type="date" value={v} onChange={(e) => onChange(e.target.value)} className={cls} />;
  }
  if (tipo === 'number') {
    return <input type="number" step="any" value={v} onChange={(e) => onChange(e.target.value)} className={cls} placeholder={campo.placeholder || ''} />;
  }
  if (tipo === 'textarea') {
    return <textarea value={v} onChange={(e) => onChange(e.target.value)} onPaste={(e) => pegarConNegritas(e, v, onChange)} className={cls} rows={3} placeholder={campo.placeholder || ''} title="Pegar desde Word conserva las negritas (se ven como **texto**). También puede escribir **texto** para ponerlo en negrita en el PDF." />;
  }
  if (tipo === 'checkbox') {
    return (
      <label className="inline-flex items-center gap-2 py-1.5">
        <input type="checkbox" checked={checkedLike(v)} onChange={(e) => onChange(e.target.checked ? '1' : '')} className="w-4 h-4 rounded text-purple-600" />
        <span className="text-sm text-gray-700">Sí</span>
      </label>
    );
  }
  return <input type="text" value={v} onChange={(e) => onChange(e.target.value)} className={cls} placeholder={campo.placeholder || ''} />;
}

function MultiSelect({ campo, valor, onChange }) {
  const sel = parseJson(valor, []);
  const actual = Array.isArray(sel) ? sel : [];
  const alternar = (o) => {
    const sig = actual.includes(o) ? actual.filter((x) => x !== o) : [...(campo.options || []).filter((x) => actual.includes(x) || x === o)];
    onChange(sig.length ? JSON.stringify(sig) : '');
  };
  return (
    <div className="flex flex-wrap gap-x-4 gap-y-1 py-1.5">
      {(campo.options || []).map((o) => (
        <label key={o} className="inline-flex items-center gap-1.5 text-sm cursor-pointer">
          <input type="checkbox" checked={actual.includes(o)} onChange={() => alternar(o)} className="w-4 h-4 rounded text-purple-600" />
          {o}
        </label>
      ))}
    </div>
  );
}

/** Frase con huecos editables; la usan el campo «Frase» y cada fila de la «Ficha». */
function FraseEditable({ template, slots, vals, onPoner, claseExtra = '' }) {
  const porId = new Map((slots || []).map((s) => [s.id, s]));
  const partes = String(template || '').split(/(\{\{\s*[a-z0-9_]+\s*\}\})/i);
  return (
    <div className={`flex flex-wrap items-center gap-x-1.5 gap-y-1.5 text-sm leading-8 ${claseExtra}`}>
      {partes.map((p, i) => {
        const m = /^\{\{\s*([a-z0-9_]+)\s*\}\}$/i.exec(p);
        if (!m) return p ? <span key={i}>{p}</span> : null;
        const slot = porId.get(m[1].toLowerCase());
        if (!slot) return null;
        const tipo = slot.type || 'text';
        const largoTexto = String(slot.valor_base || '').length;
        const ancho = tipo === 'textarea' ? 'w-full' : tipo === 'number' ? 'w-20' : tipo === 'date' ? 'w-36' : tipo === 'select' ? 'w-44' : largoTexto > 30 ? 'w-72' : 'w-48';
        return (
          <span key={i} className={`inline-block ${ancho}`} title={slot.label}>
            <ControlSimple campo={slot} valor={vals[slot.id]} onChange={(v) => onPoner(slot.id, v)} compacto />
          </span>
        );
      })}
    </div>
  );
}

function Frase({ campo, valor, onChange }) {
  const raw = parseJson(valor, {});
  const vals = esObjeto(raw) ? raw : {};
  const poner = (id, v) => {
    const sig = { ...vals, [id]: v };
    onChange(Object.values(sig).some((x) => String(x ?? '').trim() !== '') ? JSON.stringify(sig) : '');
  };
  return <FraseEditable template={campo.template} slots={campo.slots} vals={vals} onPoner={poner} claseExtra="bg-purple-50/40 border border-purple-100 rounded px-3 py-2" />;
}

/** Tabla «ESTRUCTURA | DESCRIPCIÓN» del formato Dorcas: cada fila es un rótulo y una frase con huecos. */
function Ficha({ campo, valor, onChange }) {
  const raw = parseJson(valor, {});
  const vals = esObjeto(raw) ? raw : {};
  const poner = (filaId, slotId, v) => {
    const sig = { ...vals, [filaId]: { ...(vals[filaId] || {}), [slotId]: v } };
    onChange(Object.values(sig).some((f) => Object.values(f || {}).some((x) => String(x ?? '').trim() !== '')) ? JSON.stringify(sig) : '');
  };
  if (Number(campo.pares) === 2 && !(campo.cols_extra || []).length) {
    const filas = campo.filas || [];
    const pares = [];
    for (let i = 0; i < filas.length; i += 2) pares.push([filas[i], filas[i + 1] || null]);
    const celdas = (f) => (f ? [
      <td key={`l-${f.id}`} className="border border-slate-300 px-2 py-1 bg-[#eef3f9] align-middle text-slate-800">{f.label}</td>,
      <td key={`v-${f.id}`} className="border border-slate-300 px-2 py-0.5">
        {f.template ? <FraseEditable template={f.template} slots={f.slots} vals={vals[f.id] || {}} onPoner={(slotId, v) => poner(f.id, slotId, v)} /> : null}
      </td>,
    ] : [<td key="l0" className="border border-slate-300" />, <td key="v0" className="border border-slate-300" />]);
    return (
      <div className="overflow-x-auto">
        <table className="w-full text-sm border-collapse">
          <thead>
            <tr className="bg-[#002060] text-white">
              {[0, 1].flatMap((k) => [
                <th key={`a${k}`} className="border border-[#002060] px-2 py-1 text-center font-medium w-[30%]">{campo.col_estructura ?? 'CARACTERÍSTICA'}</th>,
                <th key={`b${k}`} className="border border-[#002060] px-2 py-1 text-center font-medium w-[20%]">{campo.col_descripcion || 'RESULTADO'}</th>,
              ])}
            </tr>
          </thead>
          <tbody>
            {pares.map(([a, b], i) => <tr key={i}>{[...celdas(a), ...celdas(b)]}</tr>)}
          </tbody>
        </table>
      </div>
    );
  }
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm border-collapse">
        <thead>
          <tr className="bg-[#0b2a63] text-white">
            <th className="border border-[#0b2a63] px-2 py-1 text-center font-medium w-1/3">{campo.col_estructura ?? 'ESTRUCTURA'}</th>
            <th className="border border-[#0b2a63] px-2 py-1 text-center font-medium">{campo.col_descripcion || 'DESCRIPCIÓN'}</th>
            {(campo.cols_extra || []).map((e) => <th key={e} className="border border-[#0b2a63] px-2 py-1 text-center font-medium w-32">{e}</th>)}
          </tr>
        </thead>
        <tbody>
          {(campo.filas || []).map((f) => (
            <tr key={f.id}>
              <td className={`border px-2 py-1 bg-slate-50 align-top ${f.nivel >= 1 ? 'pl-6 text-gray-700' : 'text-blue-900 font-medium'}`}>{f.label}</td>
              <td className="border px-2 py-0.5">
                {f.template ? (
                  <FraseEditable template={f.template} slots={f.slots} vals={vals[f.id] || {}} onPoner={(slotId, v) => poner(f.id, slotId, v)} />
                ) : null}
              </td>
              {(campo.cols_extra || []).map((e, i) => (
                <td key={e} className="border px-1 py-0.5">
                  {f.template ? (
                    <input type="text" value={vals[f.id]?.[`_c${i + 1}`] || ''} onChange={(ev) => poner(f.id, `_c${i + 1}`, ev.target.value)} className={`${INPUT_SM} w-full`} />
                  ) : null}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function Checklist({ campo, valor, onChange }) {
  const raw = parseJson(valor, {});
  const vals = esObjeto(raw) ? raw : {};
  const opts = campo.options || [];
  const set = (itemId, patch) => {
    const sig = { ...vals, [itemId]: { v: '', c: '', ...(vals[itemId] || {}), ...patch } };
    const hay = Object.values(sig).some((e) => String(e?.v ?? '').trim() !== '' || String(e?.c ?? '').trim() !== '');
    onChange(hay ? JSON.stringify(sig) : '');
  };
  const marcarTodo = (opcion) => {
    const sig = {};
    (campo.items || []).forEach((i) => { if (!i.grupo) sig[i.id] = { v: opcion, c: vals[i.id]?.c || '' }; });
    onChange(JSON.stringify(sig));
  };
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm border-collapse">
        <thead>
          <tr className="bg-gray-100">
            <th className="border px-2 py-1 text-left font-medium">&nbsp;</th>
            {opts.map((o) => <th key={o} className="border px-2 py-1 text-center font-medium w-24">{o}</th>)}
            {campo.comentario ? <th className="border px-2 py-1 text-left font-medium">Comentario</th> : null}
          </tr>
        </thead>
        <tbody>
          {(campo.items || []).map((i) => {
            if (i.grupo) {
              return (
                <tr key={i.id}>
                  <td colSpan={1 + opts.length + (campo.comentario ? 1 : 0)} className="border px-2 py-1 bg-slate-50 text-blue-900 font-medium">{i.label}</td>
                </tr>
              );
            }
            const e = vals[i.id] || {};
            return (
              <tr key={i.id}>
                <td className="border px-2 py-1">{i.label}</td>
                {Array.isArray(i.opciones) && i.opciones.length ? (
                  <td colSpan={opts.length} className="border px-2 py-0.5 text-center">
                    <select value={e.v || ''} onChange={(ev) => set(i.id, { v: ev.target.value })} className={`${INPUT_SM} w-full text-center`}>
                      <option value="">—</option>
                      {i.opciones.map((o) => <option key={o} value={o}>{o}</option>)}
                    </select>
                  </td>
                ) : opts.map((o) => (
                  <td key={o} className="border px-2 py-1 text-center">
                    <input
                      type="radio"
                      name={`chk_${campo.id}_${i.id}`}
                      checked={e.v === o}
                      onChange={() => set(i.id, { v: o })}
                      onClick={() => { if (e.v === o) set(i.id, { v: '' }); }}
                      className="w-4 h-4 text-purple-600"
                    />
                  </td>
                ))}
                {campo.comentario ? (
                  <td className="border px-1 py-1">
                    <input type="text" value={e.c || ''} onChange={(ev) => set(i.id, { c: ev.target.value })} className={`${INPUT_SM} w-full`} />
                  </td>
                ) : null}
              </tr>
            );
          })}
        </tbody>
      </table>
      {opts.length > 0 ? (
        <div className="flex flex-wrap gap-2 mt-1.5">
          <button type="button" onClick={() => marcarTodo(opts[0])} className="text-xs px-2 py-1 border rounded hover:bg-gray-50">
            Marcar todo: {opts[0]}
          </button>
          <button type="button" onClick={() => onChange('')} className="text-xs px-2 py-1 border rounded hover:bg-gray-50 text-gray-500">
            Limpiar
          </button>
        </div>
      ) : null}
    </div>
  );
}

function Tabla({ campo, valor, onChange }) {
  const raw = parseJson(valor, {});
  const vals = esObjeto(raw) ? raw : {};
  const set = (rowId, colId, v) => {
    const sig = { ...vals, [rowId]: { ...(vals[rowId] || {}), [colId]: v } };
    const hay = Object.values(sig).some((f) => Object.values(f || {}).some((x) => String(x ?? '').trim() !== ''));
    onChange(hay ? JSON.stringify(sig) : '');
  };
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-sm border-collapse">
        <thead>
          <tr className="bg-gray-100">
            {campo.sin_rotulo ? null : <th className="border px-2 py-1 text-left font-medium">{campo.row_header || ''}</th>}
            {(campo.columns || []).map((c) => <th key={c.id} className="border px-2 py-1 text-left font-medium">{c.label}</th>)}
          </tr>
        </thead>
        <tbody>
          {(campo.rows || []).map((r) => (
            <tr key={r.id}>
              {campo.sin_rotulo ? null : <td className="border px-2 py-1 whitespace-nowrap">{r.label}</td>}
              {(campo.columns || []).map((c) => (
                <td key={c.id} className="border px-1 py-1">
                  <ControlSimple campo={c} valor={vals[r.id]?.[c.id]} onChange={(v) => set(r.id, c.id, v)} compacto />
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}

function Grupo({ campo, valor, onChange }) {
  const raw = parseJson(valor, []);
  const lista = Array.isArray(raw) ? raw : [];
  const fijos = Array.isArray(campo.titulos) ? campo.titulos.length : 0;
  const max = Number(campo.max) || 12;
  const min = Number(campo.min) || 0;
  const nombre = campo.item_label || campo.label || 'Elemento';
  const guardar = (arr) => onChange(arr.length ? JSON.stringify(arr) : '');
  const setHijo = (idx, hijoId, v) => guardar(lista.map((inst, i) => (i === idx ? { ...inst, [hijoId]: v } : inst)));
  return (
    <div className="space-y-2">
      {lista.map((inst, idx) => (
        <div key={idx} className="border rounded p-3 bg-gray-50">
          <div className="flex items-center justify-between mb-2">
            <strong className="text-sm text-purple-800">{(campo.titulos && campo.titulos[idx]) || `${nombre} ${idx + 1}`}</strong>
            {idx >= fijos && lista.length > min ? (
              <button type="button" onClick={() => guardar(lista.filter((_, i) => i !== idx))} className="text-xs text-red-600 hover:underline">Quitar</button>
            ) : null}
          </div>
          <div className="grid grid-cols-12 gap-2">
            {(campo.campos || []).map((h) => (
              <div key={h.id} className={h.type === 'textarea' || h.width === 'full' || !h.width ? 'col-span-12 sm:col-span-6' : 'col-span-12 sm:col-span-4'}>
                <label className="block text-xs font-medium mb-0.5">{h.label}</label>
                <ControlSimple campo={h} valor={inst?.[h.id]} onChange={(v) => setHijo(idx, h.id, v)} compacto />
              </div>
            ))}
          </div>
        </div>
      ))}
      {lista.length < max ? (
        <button
          type="button"
          onClick={() => guardar([...lista, instanciaVaciaGrupo(campo)])}
          className="w-full py-1.5 text-sm text-purple-700 border border-dashed border-purple-300 rounded hover:bg-purple-50"
        >
          + Agregar {nombre.toLowerCase()}
        </button>
      ) : null}
    </div>
  );
}

function Imagen({ campo, valor, onChange }) {
  const ref = useRef(null);
  const raw = parseJson(valor, {});
  const marcas = Array.isArray(raw?.marcas) ? raw.marcas : [];
  const editable = Boolean(campo.marcas_editables);
  const guardar = (lista) => onChange(lista.length ? JSON.stringify({ marcas: lista }) : '');
  if (!campo.asset_id) return <p className="text-xs text-amber-600">Esta imagen aún no tiene archivo en la plantilla.</p>;

  const colocar = (e) => {
    if (!editable || !ref.current) return;
    const r = ref.current.getBoundingClientRect();
    const x = (e.clientX - r.left) / r.width;
    const y = (e.clientY - r.top) / r.height;
    if (x < 0 || x > 1 || y < 0 || y > 1 || marcas.length >= 30) return;
    guardar([...marcas, { x: Math.round(x * 1000) / 1000, y: Math.round(y * 1000) / 1000, t: String(marcas.length + 1), n: '' }]);
  };
  const cambiar = (i, patch) => guardar(marcas.map((m, k) => (k === i ? { ...m, ...patch } : m)));

  return (
    <div>
      <div className="relative inline-block max-w-full border rounded overflow-hidden" style={{ cursor: editable ? 'crosshair' : 'default' }}>
        <img
          ref={ref}
          src={resolveAppUrl(`api_imagenologia_assets.php?id=${campo.asset_id}`)}
          alt={campo.leyenda || campo.label || 'Imagen'}
          onClick={colocar}
          draggable={false}
          className="block max-w-full select-none"
          style={{ maxHeight: 420 }}
        />
        {marcas.map((m, i) => (
          <span
            key={i}
            className="absolute flex items-center justify-center rounded-full bg-red-600 text-white text-[11px] font-bold border-2 border-white shadow pointer-events-none"
            style={{ left: `${m.x * 100}%`, top: `${m.y * 100}%`, width: 22, height: 22, transform: 'translate(-50%, -50%)' }}
          >
            {m.t}
          </span>
        ))}
      </div>
      {campo.leyenda ? <p className="text-xs text-gray-500 mt-1">{campo.leyenda}</p> : null}
      {editable ? (
        <div className="mt-2 space-y-1.5">
          <p className="text-xs text-gray-500">Haz clic sobre la imagen para colocar una marca numerada y describe cada una.</p>
          {marcas.map((m, i) => (
            <div key={i} className="flex items-center gap-2">
              <input type="text" value={m.t} maxLength={4} onChange={(e) => cambiar(i, { t: e.target.value })} className={`${INPUT_SM} w-14 text-center`} />
              <input type="text" value={m.n || ''} onChange={(e) => cambiar(i, { n: e.target.value })} placeholder="Descripción de la marca (aparece en el PDF)" className={`${INPUT_SM} flex-1`} />
              <button type="button" onClick={() => guardar(marcas.filter((_, k) => k !== i))} className="text-xs text-red-600 hover:underline">Quitar</button>
            </div>
          ))}
        </div>
      ) : null}
    </div>
  );
}

export default function CampoInformeImagenologia({ campo, valor, onChange }) {
  switch (String(campo?.type || '').toLowerCase()) {
    case 'multiselect': return <MultiSelect campo={campo} valor={valor} onChange={onChange} />;
    case 'sentence': return <Frase campo={campo} valor={valor} onChange={onChange} />;
    case 'checklist': return <Checklist campo={campo} valor={valor} onChange={onChange} />;
    case 'table': return <Tabla campo={campo} valor={valor} onChange={onChange} />;
    case 'nota': return <p className="text-xs text-gray-500 whitespace-pre-line bg-gray-50 border rounded px-3 py-2">{campo.texto}</p>;
    case 'ficha': return <Ficha campo={campo} valor={valor} onChange={onChange} />;
    case 'group': return <Grupo campo={campo} valor={valor} onChange={onChange} />;
    case 'image': return <Imagen campo={campo} valor={valor} onChange={onChange} />;
    default: return <ControlSimple campo={campo} valor={valor} onChange={onChange} />;
  }
}
