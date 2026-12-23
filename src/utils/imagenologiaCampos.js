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
export const TIPOS_COMPLEJOS = ['multiselect', 'sentence', 'checklist', 'table', 'group', 'image', 'ficha', 'nota'];
export const TIPOS_CAMPO = [...TIPOS_SIMPLES, ...TIPOS_COMPLEJOS];
export const TIPOS_CON_OPCIONES = ['select', 'radio', 'multiselect'];
export const TIPOS_HIJO_GRUPO = ['text', 'textarea', 'number', 'date', 'select', 'radio', 'checkbox'];
/** Tipos que pinta CampoInformeImagenologia (el resto lo sigue pintando el modal como antes). */
export const TIPOS_CON_COMPONENTE = ['select', 'radio', 'date', 'multiselect', 'sentence', 'checklist', 'table', 'group', 'image', 'ficha', 'nota'];
export const TIPOS_COLUMNA = ['text', 'number', 'select'];
export const TIPOS_SLOT = ['text', 'number', 'select', 'date', 'textarea'];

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
  if (campo.type === 'date' && String(campo.valor_base || '').trim().toLowerCase() === 'hoy') return hoyIso();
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
    const o = {};
    let alguno = false;
    (campo.items || []).forEach((i) => {
      if (i.grupo) return;
      const d = i.opciones ? (i.default || '') : (i.default || campo.default || '');
      o[i.id] = { v: d, c: '' };
      if (d) alguno = true;
    });
    return alguno ? JSON.stringify(o) : '';
  }
  if (tipo === 'table') {
    const o = {};
    let alguno = false;
    (campo.rows || []).forEach((r) => {
      o[r.id] = {};
      (campo.columns || []).forEach((c) => {
        const base = !vacio(r.defaults?.[c.id]) ? r.defaults[c.id] : c.valor_base;
        if (!vacio(base)) { o[r.id][c.id] = String(base); alguno = true; }
      });
    });
    return alguno ? JSON.stringify(o) : '';
  }
  if (tipo === 'ficha') {
    const o = {};
    let alguno = false;
    (campo.filas || []).forEach((f) => {
      const fila = {};
      (f.slots || []).forEach((sl) => { if (!vacio(sl.valor_base)) { fila[sl.id] = String(sl.valor_base); alguno = true; } });
      if (Object.keys(fila).length) o[f.id] = fila;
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

/** Valor que se guarda (y se imprime) cuando el paciente no recuerda la fecha (p. ej. la FUR). */
export const NO_RECUERDA = 'No recuerda';

export function formatearFecha(iso) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso || ''));
  return m ? `${m[3]}/${m[2]}/${m[1]}` : String(iso || '');
}

export function renderFrase(template, valores, vacioTxt = '___', slots = []) {
  const vals = esObjeto(valores) ? valores : {};
  const tipos = new Map((slots || []).map((s) => [s.id, s.type]));
  return String(template || '').replace(/\{\{\s*([a-z0-9_]+)\s*\}\}/gi, (_, id) => {
    const k = String(id).toLowerCase();
    const v = vals[k];
    if (!vacio(v)) return String(v).trim();
    return ['select', 'date'].includes(tipos.get(k)) ? '' : vacioTxt;
  }).replace(/ {2,}/g, ' ').trim();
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
    return renderFrase(campo.template, v2, '___', campo.slots);
  }
  if (tipo === 'nota') return '';
  if (tipo === 'ficha') {
    const vals = parseJson(valor, {});
    if (!esObjeto(vals)) return '';
    return (campo.filas || []).map((f) => {
      const fila = esObjeto(vals[f.id]) ? vals[f.id] : {};
      if (!(f.slots || []).some((sl) => !vacio(fila[sl.id])) && !(campo.cols_extra || []).some((_, i) => !vacio(fila[`_c${i + 1}`]))) return '';
      const v2 = {};
      (f.slots || []).forEach((sl) => { v2[sl.id] = fmtSlot(sl, fila[sl.id]); });
      const extras = (campo.cols_extra || []).map((e, i) => (vacio(fila[`_c${i + 1}`]) ? '' : `${e}: ${fila[`_c${i + 1}`]}`)).filter(Boolean);
      return `${String(f.label).trim()} ${renderFrase(f.template, v2, '___', f.slots)}${extras.length ? ` (${extras.join('; ')})` : ''}`;
    }).filter(Boolean).join('\n');
  }
  if (tipo === 'checklist') {
    const vals = parseJson(valor, {});
    if (!esObjeto(vals)) return '';
    return (campo.items || []).map((i) => {
      if (i.grupo) return '';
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

/** Fecha probable de parto = FUR + 280 días (40 semanas), en formato ISO; '' si la FUR no es una fecha válida (p. ej. «No recuerda»). */
export function calcularFechaProbableParto(furIso) {
  const fur = parseIso(furIso);
  if (fur == null) return '';
  const d = new Date(fur + 280 * 86400000);
  const p = (n) => String(n).padStart(2, '0');
  return `${d.getUTCFullYear()}-${p(d.getUTCMonth() + 1)}-${p(d.getUTCDate())}`;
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
      const leer = (ref) => {
        if (ref === 'hoy') return hoyIso(ahora);
        const [s, c] = String(ref || '').split('.');
        return cont?.[s]?.[c];
      };
      // Fecha probable de parto: FUR + 280 días (no pisa lo que el médico escribió)
      if (campo.computed?.tipo === 'fecha_probable_parto') {
        escribir(sec.id, campo.id, calcularFechaProbableParto(leer(campo.computed.fur)), `${sec.id}.${campo.id}`);
      }
      // Edad gestacional (campo simple con computed)
      if (campo.computed?.tipo === 'edad_gestacional') {
        const eg = calcularEdadGestacional(leer(campo.computed.fur), leer(campo.computed.al || 'hoy'));
        escribir(sec.id, campo.id, eg, `${sec.id}.${campo.id}`);
      }
      // Volumen dentro de frases y de filas de ficha
      const aplicarVolumen = (slots, base, prefijo) => {
        let nuevo = { ...base };
        let toca = false;
        (slots || []).forEach((sl) => {
          if (sl.computed?.tipo !== 'volumen' || !Array.isArray(sl.computed.de)) return;
          const [a, b, c] = sl.computed.de;
          const vol = calcularVolumenCc(base[a], base[b], base[c]);
          const clave = `${prefijo}.${sl.id}`;
          const actual = base[sl.id];
          const previoAuto = nuevoAuto[clave];
          if (!vacio(actual) && actual !== previoAuto) return;
          if ((actual ?? '') === vol) { nuevoAuto[clave] = vol; return; }
          nuevo = { ...nuevo, [sl.id]: vol };
          nuevoAuto[clave] = vol;
          toca = true;
        });
        return toca ? nuevo : null;
      };
      const hayDatos = (o) => Object.values(o).some((x) => !vacio(x));
      if (campo.type === 'sentence') {
        const vals = parseJson(cont?.[sec.id]?.[campo.id], {});
        const nuevo = aplicarVolumen(campo.slots, esObjeto(vals) ? vals : {}, `${sec.id}.${campo.id}`);
        if (nuevo) {
          cont = { ...cont, [sec.id]: { ...(cont[sec.id] || {}), [campo.id]: hayDatos(nuevo) ? JSON.stringify(nuevo) : '' } };
          cambio = true;
        }
      }
      if (campo.type === 'ficha') {
        const vals = parseJson(cont?.[sec.id]?.[campo.id], {});
        let todo = esObjeto(vals) ? vals : {};
        let toca = false;
        (campo.filas || []).forEach((f) => {
          const fila = esObjeto(todo[f.id]) ? todo[f.id] : {};
          const nuevo = aplicarVolumen(f.slots, fila, `${sec.id}.${campo.id}.${f.id}`);
          if (nuevo) { todo = { ...todo, [f.id]: nuevo }; toca = true; }
        });
        if (toca) {
          const alguno = Object.values(todo).some((fila) => hayDatos(fila || {}));
          cont = { ...cont, [sec.id]: { ...(cont[sec.id] || {}), [campo.id]: alguno ? JSON.stringify(todo) : '' } };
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
  if (tipo === 'date' && c.permite_no_recuerda) out.permite_no_recuerda = true;
  if (tipo === 'sentence') {
    out.template = String(c.template || '');
    out.slots = sincronizarSlots(out.template, c.slots);
  }
  if (tipo === 'checklist') {
    out.options = Array.isArray(c.options) && c.options.length ? c.options : ['Normal', 'Anormal', 'No visible'];
    out.items = (Array.isArray(c.items) ? c.items : []).map((i) => {
      const it = { id: i.id, label: i.label };
      if (i.grupo) it.grupo = true;
      else if (Array.isArray(i.opciones) && i.opciones.map((x) => String(x).trim()).filter(Boolean).length) {
        it.opciones = i.opciones.map((x) => String(x).trim()).filter(Boolean).slice(0, 8);
        if (i.default && it.opciones.includes(i.default)) it.default = i.default;
      } else if (i.default && out.options.includes(i.default)) it.default = i.default;
      return it;
    });
    out.default = out.options.includes(c.default) ? c.default : '';
    out.comentario = Boolean(c.comentario);
  }
  if (tipo === 'nota') {
    out.texto = String(c.texto || '');
    out.tamano = c.tamano === 'pequeno' ? 'pequeno' : 'normal';
  }
  if (tipo === 'ficha') {
    out.col_estructura = String(c.col_estructura ?? 'ESTRUCTURA');
    out.col_descripcion = String(c.col_descripcion || 'DESCRIPCIÓN');
    out.cols_extra = (Array.isArray(c.cols_extra) ? c.cols_extra : []).map((x) => String(x).trim()).filter(Boolean).slice(0, 3);
    if (Number(c.pares) === 2 && out.cols_extra.length === 0) out.pares = 2;
    out.filas = (Array.isArray(c.filas) ? c.filas : []).map((f) => ({
      id: f.id, label: f.label, nivel: f.nivel >= 1 ? 1 : 0, template: String(f.template || ''),
      slots: sincronizarSlots(String(f.template || ''), f.slots),
    }));
  }
  if (tipo === 'table') {
    out.row_header = String(c.row_header || '');
    out.sin_rotulo = Boolean(c.sin_rotulo);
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

// ── Constructor: texto de filas de ficha y de tabla ──────────────────────────

/** `{{id|tipo|valor|op1;op2|volumen:a,b,c}}` → hueco. El texto guardado queda con `{{id}}`. */
export function parseTokenHueco(spec) {
  const [idRaw, tipoRaw, base, opsRaw, calc] = String(spec).split('|').map((x) => x.trim());
  const id = slugify(idRaw || 'valor');
  const type = TIPOS_SLOT.includes(String(tipoRaw || '').toLowerCase()) ? String(tipoRaw).toLowerCase() : 'text';
  const slot = { id, label: id, type };
  if (base) slot.valor_base = base.replace(/\\n/g, '\n');
  if (type === 'select') slot.options = String(opsRaw || '').split(';').map((o) => o.trim()).filter(Boolean);
  const m = /^volumen:([a-z0-9_]+),([a-z0-9_]+),([a-z0-9_]+)$/i.exec(calc || '');
  if (m) slot.computed = { tipo: 'volumen', de: [m[1], m[2], m[3]].map((x) => x.toLowerCase()) };
  return slot;
}

export function textoAFilasFicha(texto, previos = []) {
  const porLabel = new Map((previos || []).map((p) => [p.label, p.id]));
  const usados = new Set();
  const filas = [];
  String(texto || '').split(/\r?\n/).forEach((linea) => {
    if (!linea.trim()) return;
    let resto = linea;
    let nivel = 0;
    const g = /^\s*-\s?/.exec(resto);
    if (g) { nivel = 1; resto = resto.slice(g[0].length); }
    const corte = resto.indexOf('::');
    const label = (corte >= 0 ? resto.slice(0, corte) : resto).trim();
    const desc = corte >= 0 ? resto.slice(corte + 2).trim() : '';
    if (!label) return;
    const slots = [];
    const template = desc.replace(/\{\{([^}]*)\}\}/g, (_, spec) => {
      const sl = parseTokenHueco(spec);
      if (slots.some((x) => x.id === sl.id)) { sl.id = `${sl.id}_${slots.length + 1}`; }
      slots.push(sl);
      return `{{${sl.id}}}`;
    });
    const prev = porLabel.get(label);
    let id;
    if (prev && !usados.has(prev)) { id = prev; usados.add(prev); } else { id = idUnico(label, usados); }
    filas.push({ id, label, nivel, template, slots });
  });
  return filas;
}

export function filasFichaATexto(filas) {
  return (Array.isArray(filas) ? filas : []).map((f) => {
    const slots = new Map((f.slots || []).map((s) => [s.id, s]));
    const desc = String(f.template || '').replace(/\{\{\s*([a-z0-9_]+)\s*\}\}/gi, (_, id) => {
      const s = slots.get(String(id).toLowerCase());
      if (!s) return `{{${id}}}`;
      const partes = [s.id, s.type || 'text', String(s.valor_base || '').replace(/\n/g, '\\n'), s.type === 'select' ? (s.options || []).join(';') : '',
        s.computed?.tipo === 'volumen' ? `volumen:${s.computed.de.join(',')}` : ''];
      while (partes.length > 1 && partes[partes.length - 1] === '') partes.pop();
      return `{{${partes.join('|')}}}`;
    });
    return `${f.nivel >= 1 ? '- ' : ''}${f.label}${desc ? ` :: ${desc}` : ''}`;
  }).join('\n');
}

/** Filas de tabla: "Etiqueta" o "Etiqueta | columna=valor; columna=valor" (valores prellenados de esa fila). */
export function textoAFilasTabla(texto, columnas = [], previos = []) {
  const porLabel = new Map((previos || []).map((p) => [p.label, p.id]));
  const colPorLabel = new Map((columnas || []).map((c) => [c.label.toLowerCase(), c.id]));
  const usados = new Set();
  const filas = [];
  String(texto || '').split(/\r?\n/).forEach((linea) => {
    if (!linea.trim()) return;
    const [labelRaw, defsRaw] = linea.split('|');
    const label = (labelRaw || '').trim();
    if (!label) return;
    const prev = porLabel.get(label);
    let id;
    if (prev && !usados.has(prev)) { id = prev; usados.add(prev); } else { id = idUnico(label, usados); }
    const fila = { id, label };
    const defaults = {};
    String(defsRaw || '').split(';').forEach((par) => {
      const i = par.indexOf('=');
      if (i < 0) return;
      const col = par.slice(0, i).trim();
      const v = par.slice(i + 1).trim();
      const cid = colPorLabel.get(col.toLowerCase()) || slugify(col);
      if (v) defaults[cid] = v;
    });
    if (Object.keys(defaults).length) fila.defaults = defaults;
    filas.push(fila);
  });
  return filas;
}

export function filasTablaATexto(filas, columnas = []) {
  const colLabel = new Map((columnas || []).map((c) => [c.id, c.label]));
  return (Array.isArray(filas) ? filas : []).map((f) => {
    const d = Object.entries(f.defaults || {}).map(([cid, v]) => `${colLabel.get(cid) || cid}=${v}`).join('; ');
    return d ? `${f.label} | ${d}` : f.label;
  }).join('\n');
}

/** Ítems de checklist: «# Grupo» = fila de encabezado; «Etiqueta | Opción» = ítem con opción marcada por defecto. */
export function textoAItemsChecklist(texto, previos = [], opciones = []) {
  const porLabel = new Map((previos || []).map((p) => [p.label, p.id]));
  const usados = new Set();
  const items = [];
  String(texto || '').split(/\r?\n/).forEach((linea) => {
    if (!linea.trim()) return;
    const esGrupo = /^\s*#\s*/.test(linea);
    const limpio = linea.replace(/^\s*#\s*/, '');
    const [labelRaw, defRaw] = limpio.split('|');
    // «Etiqueta = A / B / C | A»: fila con sus propias opciones (se elige de una lista).
    const [labelSolo, opcionesRaw] = String(labelRaw || '').split('=');
    const opcionesFila = opcionesRaw ? opcionesRaw.split('/').map((x) => x.trim()).filter(Boolean).slice(0, 8) : [];
    const label = (labelSolo || '').trim();
    if (!label) return;
    const prev = porLabel.get(label);
    let id;
    if (prev && !usados.has(prev)) { id = prev; usados.add(prev); } else { id = idUnico(label, usados); }
    const it = { id, label };
    if (esGrupo) it.grupo = true;
    else if (opcionesFila.length) {
      it.opciones = opcionesFila;
      if (defRaw && opcionesFila.includes(defRaw.trim())) it.default = defRaw.trim();
    } else if (defRaw && opciones.includes(defRaw.trim())) it.default = defRaw.trim();
    items.push(it);
  });
  return items;
}

export function itemsChecklistATexto(items) {
  return (Array.isArray(items) ? items : []).map((i) => {
    if (i.grupo) return `# ${i.label}`;
    const base = Array.isArray(i.opciones) && i.opciones.length ? `${i.label} = ${i.opciones.join(' / ')}` : i.label;
    return i.default ? `${base} | ${i.default}` : base;
  }).join('\n');
}

/**
 * Completa con su texto base los campos que NO existen en el contenido guardado (informe o borrador
 * hecho con una versión anterior de la plantilla). No toca lo ya escrito ni los campos que el médico
 * dejó vacíos a propósito (esos sí existen en el contenido, con valor ''). Devuelve el mismo objeto si no hay nada que añadir.
 */
export function completarCamposNuevos(contenido, secciones) {
  const base = contenido && typeof contenido === 'object' ? contenido : {};
  let resultado = base;
  (secciones || []).forEach((sec) => {
    if (!sec?.id) return;
    const actual = base[sec.id] && typeof base[sec.id] === 'object' ? base[sec.id] : {};
    let nueva = null;
    (sec.campos || []).forEach((campo) => {
      if (!campo?.id || Object.prototype.hasOwnProperty.call(actual, campo.id)) return;
      nueva = nueva || { ...actual };
      nueva[campo.id] = valorInicialCampo(campo);
    });
    if (nueva) resultado = { ...resultado, [sec.id]: nueva };
  });
  return resultado;
}

// ── Elegir la plantilla que corresponde al servicio de la orden ─────────────

const PALABRAS_VACIAS = new Set(['de', 'del', 'la', 'el', 'los', 'las', 'con', 'por', 'para', 'y', 'en', 'a', 'al', 'un', 'una', 'ecografia', 'eco', 'estudio', 'examen']);

function palabrasClave(texto) {
  return String(texto || '')
    .toLowerCase()
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .replace(/[^a-z0-9\s]/g, ' ')
    .split(/\s+/)
    .filter((w) => w.length > 2 && !PALABRAS_VACIAS.has(w));
}

/**
 * Plantilla cuyo nombre se parece al texto del servicio (p. ej. «ECOGRAFIA GINECO INTEGRAL» →
 * «Chequeo ginecológico integral»). Una palabra coincide si una empieza por la otra (gineco ~ ginecologico).
 * Gana la que más coincide; un empate no elige ninguna.
 * Devuelve null si ninguna alcanza, para no elegir una plantilla al azar.
 */
export function plantillaPorSimilitud(plantillas, texto) {
  const hint = palabrasClave(texto);
  if (!hint.length) return null;
  const candidatas = [];
  (plantillas || []).forEach((p) => {
    const palabras = palabrasClave(p?.nombre);
    if (palabras.length < 2) return;
    const coinciden = palabras.filter((w) => hint.some((h) => h === w || (Math.min(h.length, w.length) >= 5 && (h.startsWith(w) || w.startsWith(h))))).length;
    const ratio = coinciden / palabras.length;
    // Dos o más palabras en común; o, si el servicio es corto (≤ 2 palabras clave), la mitad del nombre.
    const vale = (coinciden >= 2 && ratio >= 0.6) || (coinciden >= 1 && hint.length <= 2 && ratio >= 0.5);
    if (vale) candidatas.push({ p, ratio, coinciden });
  });
  if (!candidatas.length) return null;
  candidatas.sort((a, b) => b.ratio - a.ratio || b.coinciden - a.coinciden);
  // Un empate no es una coincidencia: antes que elegir al azar, no se elige.
  if (candidatas.length > 1 && candidatas[0].ratio === candidatas[1].ratio && candidatas[0].coinciden === candidatas[1].coinciden) return null;
  return candidatas[0].p;
}
