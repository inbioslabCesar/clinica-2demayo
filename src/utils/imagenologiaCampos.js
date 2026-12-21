/**
 * Campos de plantillas de imagenología (modelo v2, compatible con v1).
 *
 * Los tipos nuevos viven dentro de `sections[].campos[]` y su valor se guarda como TEXTO JSON
 * en `contenido_json[seccion][campo]`, así sanitización, snapshots e historial siguen tratando
 * todo como string.
 *
 *  select / radio / date / text / textarea / number / checkbox → string simple
 *  multiselect → '["A","B"]'
 *  sentence    → '{"slot":"valor"}'
 *  checklist   → '{"item":{"v":"Normal","c":"comentario"}}'
 *  table       → '{"fila":{"col":"valor"}}'
 *  group       → '[{"hijo":"valor"}, ...]'
 */

export const TIPOS_SIMPLES = ['text', 'textarea', 'number', 'date', 'select', 'radio', 'checkbox'];
export const TIPOS_COMPLEJOS = ['multiselect', 'sentence', 'checklist', 'table', 'group', 'image'];
export const TIPOS_CAMPO = [...TIPOS_SIMPLES, ...TIPOS_COMPLEJOS];
export const TIPOS_CON_OPCIONES = ['select', 'radio', 'multiselect'];
export const TIPOS_HIJO_GRUPO = ['text', 'textarea', 'number', 'date', 'select', 'radio', 'checkbox'];
/** Tipos que pinta CampoInformeImagenologia (el resto lo sigue pintando el modal como antes). */
export const TIPOS_CON_COMPONENTE = ['select', 'radio', 'date', 'multiselect', 'sentence', 'checklist', 'table', 'group', 'image'];
export const TIPOS_COLUMNA = ['text', 'number', 'select'];
export const TIPOS_SLOT = ['text', 'number', 'select', 'date'];

export function slugify(text) {
  return String(text || '')
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9]+/g, '_')
    .replace(/^_+|_+$/g, '')
    .replace(/_+/g, '_') || 'campo';
}

export function idUnico(base, usados) {
  const b = slugify(base);
  if (!usados.has(b)) { usados.add(b); return b; }
  let i = 2;
  while (usados.has(`${b}_${i}`)) i += 1;
  usados.add(`${b}_${i}`);
  return `${b}_${i}`;
}

export function esTipoComplejo(tipo) {
  return TIPOS_COMPLEJOS.includes(String(tipo || '').toLowerCase());
}

export function parseJson(valor, fallback) {
  if (valor == null || valor === '') return fallback;
  if (typeof valor === 'object') return valor;
  try {
    const v = JSON.parse(String(valor));
    return v == null ? fallback : v;
  } catch {
    return fallback;
  }
}

function esObjeto(v) { return v && typeof v === 'object' && !Array.isArray(v); }
function vacio(v) { return v == null || String(v).trim() === ''; }

// ── Opciones y DSL de texto (constructor) ────────────────────────────────────

export function textoAOpciones(texto) {
  const vistos = new Set();
  const out = [];
  String(texto || '').split(/\r?\n/).forEach((l) => {
    const t = l.trim();
    if (t && !vistos.has(t)) { vistos.add(t); out.push(t); }
  });
  return out;
}

export function opcionesATexto(opciones) {
  return (Array.isArray(opciones) ? opciones : []).join('\n');
}

/** "Etiqueta" por línea → [{id,label}] conservando el id previo si la etiqueta ya existía. */
export function textoAItems(texto, previos = []) {
  const porLabel = new Map((previos || []).map((p) => [p.label, p.id]));
  const usados = new Set();
  const out = [];
  textoAOpciones(texto).forEach((label) => {
    const prev = porLabel.get(label);
    let id;
    if (prev && !usados.has(prev)) { id = prev; usados.add(prev); } else { id = idUnico(label, usados); }
    out.push({ id, label });
  });
  return out;
}

export function itemsATexto(items) {
  return (Array.isArray(items) ? items : []).map((i) => i.label).join('\n');
}

/** "Etiqueta | tipo | op1; op2" por línea → [{id,label,type,options}] */
export function textoADefs(texto, tiposPermitidos, previos = []) {
  const porLabel = new Map((previos || []).map((p) => [p.label, p]));
  const usados = new Set();
  const out = [];
  String(texto || '').split(/\r?\n/).forEach((linea) => {
    if (!linea.trim()) return;
    const [labelRaw, tipoRaw, opsRaw] = linea.split('|').map((x) => x.trim());
    const label = labelRaw || '';
    if (!label) return;
    let type = String(tipoRaw || 'text').toLowerCase();
    if (!tiposPermitidos.includes(type)) type = 'text';
    const prev = porLabel.get(label);
    let id;
    if (prev && !usados.has(prev.id)) { id = prev.id; usados.add(id); } else { id = idUnico(label, usados); }
    const def = { id, label, type };
    if (type === 'select' || type === 'radio') {
      def.options = String(opsRaw || '').split(';').map((o) => o.trim()).filter(Boolean);
    }
    if (prev && prev.valor_base) def.valor_base = prev.valor_base;
    out.push(def);
  });
  return out;
}

export function defsATexto(defs) {
  return (Array.isArray(defs) ? defs : []).map((d) => {
    const partes = [d.label, d.type || 'text'];
    if ((d.type === 'select' || d.type === 'radio') && Array.isArray(d.options) && d.options.length) {
      partes.push(d.options.join('; '));
    }
    return partes.join(' | ');
  }).join('\n');
}

/** Extrae los ids {{slot}} de una plantilla de frase, en orden y sin repetir. */
export function slotsDeFrase(template) {
  const out = [];
  const re = /\{\{\s*([a-z0-9_]+)\s*\}\}/gi;
  let m;
  while ((m = re.exec(String(template || ''))) !== null) {
    const id = m[1].toLowerCase();
    if (!out.includes(id)) out.push(id);
  }
  return out;
}

/** Sincroniza la lista de slots con la plantilla de frase conservando la config previa. */
export function sincronizarSlots(template, slotsPrevios = []) {
  const prev = new Map((slotsPrevios || []).map((s) => [s.id, s]));
  return slotsDeFrase(template).map((id) => prev.get(id) || { id, label: id, type: 'text', valor_base: '' });
}

// ── Valores por defecto ──────────────────────────────────────────────────────

function valorBaseChecked(v) {
  return ['1', 'true', 'si', 's', 'x', 'checked', 'marcado'].includes(String(v ?? '').trim().toLowerCase());
}

export function valorInicialSimple(campo) {
  if (campo.type === 'checkbox') return valorBaseChecked(campo.valor_base) ? '1' : '';
  return campo.valor_base ? String(campo.valor_base) : '';
}

export function instanciaVaciaGrupo(campo) {
  const inst = {};
  (campo.campos || []).forEach((h) => { inst[h.id] = valorInicialSimple(h); });
  return inst;
}

export function valorInicialCampo(campo) {
  const tipo = String(campo?.type || 'textarea').toLowerCase();
  if (tipo === 'checkbox') return valorInicialSimple(campo);
  if (tipo === 'multiselect') {
    const base = String(campo.valor_base || '').split('|').map((x) => x.trim()).filter(Boolean);
    return base.length ? JSON.stringify(base) : '';
  }
  if (tipo === 'sentence') {
    const o = {};
    let alguno = false;
    (campo.slots || []).forEach((s) => {
      if (!vacio(s.valor_base)) { o[s.id] = String(s.valor_base); alguno = true; }
    });
    return alguno ? JSON.stringify(o) : '';
  }
  if (tipo === 'checklist') {
    const def = String(campo.default || '');
    const o = {};
    (campo.items || []).forEach((i) => { o[i.id] = { v: def, c: '' }; });
    return def && Object.keys(o).length ? JSON.stringify(o) : '';
  }
  if (tipo === 'table') {
    const o = {};
    let alguno = false;
    (campo.rows || []).forEach((r) => {
      o[r.id] = {};
      (campo.columns || []).forEach((c) => {
        if (!vacio(c.valor_base)) { o[r.id][c.id] = String(c.valor_base); alguno = true; }
      });
    });
    return alguno ? JSON.stringify(o) : '';
  }
  if (tipo === 'group') {
    const n = Math.max(
      Array.isArray(campo.titulos) ? campo.titulos.length : 0,
      Number(campo.min) || 0,
    );
    if (n <= 0) return '';
    return JSON.stringify(Array.from({ length: n }, () => instanciaVaciaGrupo(campo)));
  }
  return valorInicialSimple(campo);
}

// ── Texto legible ────────────────────────────────────────────────────────────

export function formatearFecha(iso) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso || ''));
  return m ? `${m[3]}/${m[2]}/${m[1]}` : String(iso || '');
}

export function renderFrase(template, valores, vacioTxt = '___') {
  const vals = esObjeto(valores) ? valores : {};
  return String(template || '').replace(/\{\{\s*([a-z0-9_]+)\s*\}\}/gi, (_, id) => {
    const v = vals[String(id).toLowerCase()];
    return vacio(v) ? vacioTxt : String(v).trim();
  });
}

function fmtSlot(slot, v) {
  if (slot?.type === 'date') return formatearFecha(v);
  return v;
}

/** Texto plano legible de un campo (visores, historial). '' si no hay contenido. */
export function textoLegibleCampo(campo, valor) {
  const tipo = String(campo?.type || 'textarea').toLowerCase();
  if (vacio(valor)) return '';
  if (tipo === 'checkbox') return valorBaseChecked(valor) ? 'Sí' : '';
  if (tipo === 'date') return formatearFecha(valor);
  if (tipo === 'multiselect') {
    const arr = parseJson(valor, []);
    return Array.isArray(arr) ? arr.join(', ') : '';
  }
  if (tipo === 'sentence') {
    const vals = parseJson(valor, {});
    if (!esObjeto(vals)) return '';
    const conDatos = (campo.slots || []).some((s) => !vacio(vals[s.id]));
    if (!conDatos) return '';
    const v2 = {};
    (campo.slots || []).forEach((s) => { v2[s.id] = fmtSlot(s, vals[s.id]); });
    return renderFrase(campo.template, v2);
  }
  if (tipo === 'checklist') {
    const vals = parseJson(valor, {});
    if (!esObjeto(vals)) return '';
    return (campo.items || []).map((i) => {
      const e = vals[i.id] || {};
      if (vacio(e.v) && vacio(e.c)) return '';
      return `${i.label}: ${[e.v, e.c].filter((x) => !vacio(x)).join(' – ')}`;
    }).filter(Boolean).join('\n');
  }
  if (tipo === 'table') {
    const vals = parseJson(valor, {});
    if (!esObjeto(vals)) return '';
    return (campo.rows || []).map((r) => {
      const fila = vals[r.id] || {};
      const celdas = (campo.columns || []).map((c) => (vacio(fila[c.id]) ? '' : `${c.label}: ${fila[c.id]}`)).filter(Boolean);
      return celdas.length ? `${r.label} → ${celdas.join('; ')}` : '';
    }).filter(Boolean).join('\n');
  }
  if (tipo === 'group') {
    const arr = parseJson(valor, []);
    if (!Array.isArray(arr)) return '';
    return arr.map((inst, idx) => {
      const titulo = (campo.titulos && campo.titulos[idx]) || `${campo.item_label || campo.label || 'Elemento'} ${idx + 1}`;
      const partes = (campo.campos || []).map((h) => {
        const t = textoLegibleCampo(h, inst?.[h.id]);
        return t ? `${h.label}: ${t}` : '';
      }).filter(Boolean);
      return partes.length ? `${titulo}: ${partes.join('; ')}` : '';
    }).filter(Boolean).join('\n');
  }
  if (tipo === 'image') {
    const v = parseJson(valor, {});
    const marcas = Array.isArray(v?.marcas) ? v.marcas : [];
    const txt = marcas.map((m) => `${m.t || ''}${m.n ? ` – ${m.n}` : ''}`).filter(Boolean).join('; ');
    return txt ? `Marcas: ${txt}` : '';
  }
  return String(valor);
}

// ── Cálculos automáticos ─────────────────────────────────────────────────────

export function calcularVolumenCc(a, b, c) {
  const x = parseFloat(a); const y = parseFloat(b); const z = parseFloat(c);
  if (![x, y, z].every((n) => Number.isFinite(n) && n > 0)) return '';
  return (x * y * z * 0.523 / 1000).toFixed(1);
}

function parseIso(iso) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso || ''));
  if (!m) return null;
  const t = Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
  return Number.isFinite(t) ? t : null;
}

export function calcularEdadGestacional(furIso, alIso) {
  const fur = parseIso(furIso);
  const al = parseIso(alIso);
  if (fur == null || al == null) return '';
  const dias = Math.round((al - fur) / 86400000);
  if (dias < 0 || dias > 300) return '';
  const sem = Math.floor(dias / 7);
  const d = dias % 7;
  return `${sem} semanas ${d} días`;
}

export function hoyIso(ahora = new Date()) {
  const p = (n) => String(n).padStart(2, '0');
  return `${ahora.getFullYear()}-${p(ahora.getMonth() + 1)}-${p(ahora.getDate())}`;
}

/**
 * Aplica cálculos automáticos. Solo escribe si el destino está vacío o conserva el último valor
 * calculado (nunca pisa lo que el médico escribió). `auto` guarda los últimos valores calculados.
 * Devuelve { contenido, auto, cambio }.
 */
export function aplicarCalculos(secciones, contenido, auto = {}, ahora = new Date()) {
  let cont = contenido || {};
  const nuevoAuto = { ...auto };
  let cambio = false;

  const escribir = (sid, cid, valor, clave) => {
    const actual = cont?.[sid]?.[cid];
    const previoAuto = nuevoAuto[clave];
    if (!vacio(actual) && actual !== previoAuto) return false; // lo escribió el médico
    const sig = valor;
    if ((actual ?? '') === sig) { nuevoAuto[clave] = sig; return false; }
    cont = { ...cont, [sid]: { ...(cont[sid] || {}), [cid]: sig } };
    nuevoAuto[clave] = sig;
    cambio = true;
    return true;
  };

  (secciones || []).forEach((sec) => {
    (sec.campos || []).forEach((campo) => {
      // Edad gestacional (campo simple con computed)
      if (campo.computed?.tipo === 'edad_gestacional') {
        const leer = (ref) => {
          if (ref === 'hoy') return hoyIso(ahora);
          const [s, c] = String(ref || '').split('.');
          return cont?.[s]?.[c];
        };
        const eg = calcularEdadGestacional(leer(campo.computed.fur), leer(campo.computed.al || 'hoy'));
        escribir(sec.id, campo.id, eg, `${sec.id}.${campo.id}`);
      }
      // Volumen dentro de frases
      if (campo.type === 'sentence') {
        const vals = parseJson(cont?.[sec.id]?.[campo.id], {});
        const base = esObjeto(vals) ? vals : {};
        let nuevo = { ...base };
        let toca = false;
        (campo.slots || []).forEach((s) => {
          if (s.computed?.tipo !== 'volumen' || !Array.isArray(s.computed.de)) return;
          const [a, b, c] = s.computed.de;
          const vol = calcularVolumenCc(base[a], base[b], base[c]);
          const clave = `${sec.id}.${campo.id}.${s.id}`;
          const actual = base[s.id];
          const previoAuto = nuevoAuto[clave];
          if (!vacio(actual) && actual !== previoAuto) return;
          if ((actual ?? '') === vol) { nuevoAuto[clave] = vol; return; }
          nuevo = { ...nuevo, [s.id]: vol };
          nuevoAuto[clave] = vol;
          toca = true;
        });
        if (toca) {
          const hayDatos = Object.values(nuevo).some((x) => !vacio(x));
          cont = { ...cont, [sec.id]: { ...(cont[sec.id] || {}), [campo.id]: hayDatos ? JSON.stringify(nuevo) : '' } };
          cambio = true;
        }
      }
    });
  });

  return { contenido: cont, auto: nuevoAuto, cambio };
}

// ── Normalización cliente (constructor ↔ estructura) ─────────────────────────

/** Limpia un campo para enviarlo al servidor, conservando la config de su tipo. */
export function campoParaEstructura(c, normalizarAncho = (w) => w) {
  const tipo = TIPOS_CAMPO.includes(String(c.type || '').toLowerCase()) ? String(c.type).toLowerCase() : 'textarea';
  const out = {
    id: c.id || slugify(c.label),
    label: c.label,
    type: tipo,
    width: normalizarAncho(c.width),
    break_after: Boolean(c.break_after ?? c.breakAfter ?? false),
    placeholder: c.placeholder,
    valor_base: c.valor_base,
    usar_valor_base_si_vacio: c.usar_valor_base_si_vacio !== false,
    required: c.required,
  };
  if (TIPOS_CON_OPCIONES.includes(tipo)) out.options = Array.isArray(c.options) ? c.options : [];
  if (tipo === 'sentence') {
    out.template = String(c.template || '');
    out.slots = sincronizarSlots(out.template, c.slots);
  }
  if (tipo === 'checklist') {
    out.options = Array.isArray(c.options) && c.options.length ? c.options : ['Normal', 'Anormal', 'No visible'];
    out.items = Array.isArray(c.items) ? c.items : [];
    out.default = out.options.includes(c.default) ? c.default : '';
    out.comentario = Boolean(c.comentario);
  }
  if (tipo === 'table') {
    out.row_header = String(c.row_header || '');
    out.columns = Array.isArray(c.columns) ? c.columns : [];
    out.rows = Array.isArray(c.rows) ? c.rows : [];
  }
  if (tipo === 'group') {
    out.campos = Array.isArray(c.campos) ? c.campos : [];
    out.min = Math.max(0, Number(c.min) || 0);
    out.max = Math.max(out.min, Number(c.max) || 0) || 12;
    out.titulos = Array.isArray(c.titulos) ? c.titulos : [];
    out.item_label = String(c.item_label || '');
  }
  if (tipo === 'image') {
    out.asset_id = Math.max(0, Number(c.asset_id) || 0);
    out.ancho_mm = Math.min(190, Math.max(30, Number(c.ancho_mm) || 90));
    out.alineacion = ['left', 'center', 'right'].includes(c.alineacion) ? c.alineacion : 'center';
    out.leyenda = String(c.leyenda || '');
    out.marcas_editables = Boolean(c.marcas_editables);
    out.imprimir_sin_marcas = c.imprimir_sin_marcas !== false;
  }
  if (c.computed && typeof c.computed === 'object' && c.computed.tipo) out.computed = c.computed;
  return out;
}
