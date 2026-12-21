import { parseJson, instanciaVaciaGrupo } from '../../utils/imagenologiaCampos';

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
    return <input type="date" value={v} onChange={(e) => onChange(e.target.value)} className={cls} />;
  }
  if (tipo === 'number') {
    return <input type="number" step="any" value={v} onChange={(e) => onChange(e.target.value)} className={cls} placeholder={campo.placeholder || ''} />;
  }
  if (tipo === 'textarea') {
    return <textarea value={v} onChange={(e) => onChange(e.target.value)} className={cls} rows={3} placeholder={campo.placeholder || ''} />;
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

function Frase({ campo, valor, onChange }) {
  const vals = esObjeto(parseJson(valor, {})) ? parseJson(valor, {}) : {};
  const slots = new Map((campo.slots || []).map((s) => [s.id, s]));
  const poner = (id, v) => {
    const sig = { ...vals, [id]: v };
    const hay = Object.values(sig).some((x) => String(x ?? '').trim() !== '');
    onChange(hay ? JSON.stringify(sig) : '');
  };
  const partes = String(campo.template || '').split(/(\{\{\s*[a-z0-9_]+\s*\}\})/i);
  return (
    <div className="flex flex-wrap items-center gap-x-1.5 gap-y-1.5 text-sm leading-8 bg-purple-50/40 border border-purple-100 rounded px-3 py-2">
      {partes.map((p, i) => {
        const m = /^\{\{\s*([a-z0-9_]+)\s*\}\}$/i.exec(p);
        if (!m) return p ? <span key={i}>{p}</span> : null;
        const slot = slots.get(m[1].toLowerCase());
        if (!slot) return null;
        const tipo = slot.type || 'text';
        const ancho = tipo === 'number' ? 'w-20' : tipo === 'date' ? 'w-36' : tipo === 'select' ? 'w-40' : 'w-48';
        return (
          <span key={i} className={`inline-block ${ancho}`} title={slot.label}>
            <ControlSimple campo={slot} valor={vals[slot.id]} onChange={(v) => poner(slot.id, v)} compacto />
          </span>
        );
      })}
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
    (campo.items || []).forEach((i) => { sig[i.id] = { v: opcion, c: vals[i.id]?.c || '' }; });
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
            const e = vals[i.id] || {};
            return (
              <tr key={i.id}>
                <td className="border px-2 py-1">{i.label}</td>
                {opts.map((o) => (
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
            <th className="border px-2 py-1 text-left font-medium">{campo.row_header || ''}</th>
            {(campo.columns || []).map((c) => <th key={c.id} className="border px-2 py-1 text-left font-medium">{c.label}</th>)}
          </tr>
        </thead>
        <tbody>
          {(campo.rows || []).map((r) => (
            <tr key={r.id}>
              <td className="border px-2 py-1 whitespace-nowrap">{r.label}</td>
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

export default function CampoInformeImagenologia({ campo, valor, onChange }) {
  switch (String(campo?.type || '').toLowerCase()) {
    case 'multiselect': return <MultiSelect campo={campo} valor={valor} onChange={onChange} />;
    case 'sentence': return <Frase campo={campo} valor={valor} onChange={onChange} />;
    case 'checklist': return <Checklist campo={campo} valor={valor} onChange={onChange} />;
    case 'table': return <Tabla campo={campo} valor={valor} onChange={onChange} />;
    case 'group': return <Grupo campo={campo} valor={valor} onChange={onChange} />;
    default: return <ControlSimple campo={campo} valor={valor} onChange={onChange} />;
  }
}
