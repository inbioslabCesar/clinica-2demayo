// Lógica pura del contexto clínico (sin React): configuración de tarjetas, unión de alertas y formato. Con pruebas en tests/js.

export const CARDS_DEFAULT = ["alertas", "signos", "laboratorio", "imagenologia", "procedimientos"];
export const ETIQUETA_CARD = {
  alertas: "Alertas",
  signos: "Signos vitales",
  laboratorio: "Laboratorio",
  imagenologia: "Imagenología",
  procedimientos: "Procedimientos",
};
const CLAVE_STORAGE = "hc_contexto_clinico_v1";

/** Configuración válida a partir de lo guardado: ignora tarjetas desconocidas y agrega las nuevas al final. */
export function normalizarConfig(raw) {
  const orden = [];
  const guardado = Array.isArray(raw?.orden) ? raw.orden : [];
  for (const c of guardado) if (typeof c === "string" && !orden.includes(c) && c in ETIQUETA_CARD) orden.push(c);
  for (const c of CARDS_DEFAULT) if (!orden.includes(c)) orden.push(c);
  const ocultas = (Array.isArray(raw?.ocultas) ? raw.ocultas : []).filter((c) => orden.includes(c));
  return { orden, ocultas: [...new Set(ocultas)] };
}

export function cargarConfig(storage = typeof localStorage !== "undefined" ? localStorage : null) {
  try {
    return normalizarConfig(JSON.parse(storage?.getItem(CLAVE_STORAGE) || "null"));
  } catch {
    return normalizarConfig(null);
  }
}

export function guardarConfig(config, storage = typeof localStorage !== "undefined" ? localStorage : null) {
  try {
    storage?.setItem(CLAVE_STORAGE, JSON.stringify(normalizarConfig(config)));
  } catch {
    /* sin almacenamiento: la preferencia vale solo para esta sesión */
  }
}

export function moverCard(config, card, delta) {
  const orden = [...config.orden];
  const i = orden.indexOf(card);
  const j = i + delta;
  if (i < 0 || j < 0 || j >= orden.length) return config;
  [orden[i], orden[j]] = [orden[j], orden[i]];
  return { ...config, orden };
}

export function alternarCard(config, card) {
  const ocultas = config.ocultas.includes(card) ? config.ocultas.filter((c) => c !== card) : [...config.ocultas, card];
  return { ...config, ocultas };
}

const PESO = { critica: 0, alta: 1, media: 2, info: 3 };

/** Alertas fijadas + signos + antecedentes + laboratorio, ordenadas por gravedad (las fijadas primero a igual gravedad). */
export function unirAlertas(datos) {
  if (!datos) return [];
  const lista = [];
  for (const a of datos.fijadas || []) lista.push({ id: a.id, titulo: a.texto, detalle: "", severidad: a.severidad, tipo: a.tipo, fijada: true, origen: "fijada", fecha: a.creado_en, creado_por: a.creado_por });
  // Lo ya fijado no se repite como sugerencia
  const fijadasTxt = (datos.fijadas || []).map((a) => String(a.texto || "").toLowerCase());
  const yaFijada = (a) => fijadasTxt.some((t) => t.includes(String(a.titulo || "").toLowerCase()) && (a.tipo !== "alergia" || t.includes(String(a.detalle || "").toLowerCase().slice(0, 12))));
  for (const a of datos.signos || []) lista.push({ ...a, fijada: false });
  for (const a of datos.antecedentes || []) if (!yaFijada(a)) lista.push({ ...a, fijada: false });
  for (const a of datos.laboratorio || []) lista.push({ ...a, fijada: false });
  return lista
    .map((a, i) => ({ a, i }))
    .sort((x, y) => (PESO[x.a.severidad] ?? 9) - (PESO[y.a.severidad] ?? 9) || (y.a.fijada ? 1 : 0) - (x.a.fijada ? 1 : 0) || x.i - y.i)
    .map(({ a }) => a);
}

export function clasesSeveridad(sev) {
  switch (sev) {
    case "critica": return { chip: "bg-red-600 border-red-700 text-white", caja: "bg-red-50 border-red-300 text-red-900" };
    case "alta": return { chip: "bg-red-100 border-red-300 text-red-800", caja: "bg-red-50 border-red-200 text-red-900" };
    case "media": return { chip: "bg-amber-100 border-amber-300 text-amber-900", caja: "bg-amber-50 border-amber-200 text-amber-900" };
    default: return { chip: "bg-slate-100 border-slate-300 text-slate-700", caja: "bg-slate-50 border-slate-200 text-slate-800" };
  }
}

/** "2026-12-01 14:20:00" -> "01/12/2026" (sin pasar por Date para no correr el día por zona horaria). */
export function fechaCorta(valor) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(valor || ""));
  return m ? `${m[3]}/${m[2]}/${m[1]}` : "";
}

/** Rol de un campo de la HC por su nombre (igual que el servidor): 'alergia', 'antecedente' o ''. */
export function rolAutomaticoCampo(clave) {
  const k = String(clave || "").toLowerCase();
  if (/alerg/.test(k)) return "alergia";
  if (/comorbilid|antecedente|patolog|enfermedad_?(previa|cronica)|cronic/.test(k) && !/alerg|quirurg|familiar|ginec|obst|menstru/.test(k)) return "antecedente";
  return "";
}

/** Rol efectivo: lo configurado por la clínica gana sobre el automático. 'ignorar' devuelve ''. */
export function rolCampoAlerta(clave, mapa) {
  const cfg = mapa && typeof mapa === "object" ? mapa[clave] : "";
  if (cfg === "ignorar") return "";
  if (cfg === "alergia" || cfg === "antecedente") return cfg;
  return rolAutomaticoCampo(clave);
}

/** Datos de la alerta que se fija desde el valor de un campo de la HC. null si no hay nada que fijar. */
export function alertaDesdeCampo(rol, valor) {
  const texto = String(valor ?? "").replace(/\s+/g, " ").trim();
  if (!texto || (rol !== "alergia" && rol !== "antecedente")) return null;
  if (rol === "alergia") return { texto: `Alergia: ${texto}`.slice(0, 255), tipo: "alergia", severidad: "alta" };
  return { texto: texto.slice(0, 255), tipo: "enfermedad_cronica", severidad: "media" };
}

// ---------------- Precarga de antecedentes en una consulta nueva ----------------

const SECCIONES_SIN_CAMPOS = new Set(["plan", "tratamiento", "receta"]);
const CAMPOS_ESPECIALES = new Set(["tratamiento", "receta", "diagnosticos", "template"]);

/** Claves de los campos de texto de la plantilla actual (las que el servidor evalúa para precargar). Máximo 60. */
export function clavesTextoDePlantilla(sections) {
  const claves = [];
  for (const [seccion, campos] of Object.entries(sections || {})) {
    if (SECCIONES_SIN_CAMPOS.has(seccion) || !campos || typeof campos !== "object" || Array.isArray(campos)) continue;
    for (const [clave, meta] of Object.entries(campos)) {
      if (CAMPOS_ESPECIALES.has(clave) || claves.includes(clave)) continue;
      const tipo = String(meta?.type || "textarea").toLowerCase();
      if (tipo === "text" || tipo === "textarea") claves.push(clave);
    }
  }
  return claves.slice(0, 60);
}

/** ¿Corresponde precargar? Solo en una consulta sin HC guardada, sin borrador del médico y fuera de modo lectura. */
export function debeAplicarPrecarga({ readOnly, hcGuardada, hayBorrador, yaIntentada }) {
  return !readOnly && !hcGuardada && !hayBorrador && !yaIntentada;
}

const vacio = (v) => String(v ?? "").trim() === "";

/**
 * Pone los antecedentes sugeridos solo en los campos que siguen vacíos (nunca pisa lo que el médico escribió).
 * @param {object} hc valores actuales de la HC
 * @param {Record<string,{texto:string,fecha:?string}>} campos respuesta del servidor
 * @returns {{hc:object, precargados:Record<string,{fecha:?string,valor:string}>}} hc es el mismo objeto si no hubo cambios
 */
export function aplicarPrecarga(hc, campos) {
  const actual = hc && typeof hc === "object" ? hc : {};
  const nuevo = { ...actual };
  const precargados = {};
  for (const [clave, info] of Object.entries(campos || {})) {
    const texto = String(info?.texto ?? "").trim();
    if (!texto || !vacio(actual[clave])) continue;
    nuevo[clave] = texto;
    precargados[clave] = { fecha: info?.fecha || null, valor: texto };
  }
  return { hc: Object.keys(precargados).length ? nuevo : actual, precargados };
}

/** Etiqueta "Precargado de ..." mientras el campo conserve exactamente el texto precargado; al modificarlo desaparece. */
export function etiquetaPrecarga(precargados, clave, valorActual) {
  const p = precargados?.[clave];
  if (!p || String(valorActual ?? "").trim() !== p.valor) return "";
  const f = fechaCorta(p.fecha);
  return f ? `Precargado de la consulta del ${f} · revisa y edita` : "Precargado de consultas anteriores · revisa y edita";
}

// ---------------- Laboratorio: agrupar por día y mostrar todos los parámetros ----------------

/** Agrupa las órdenes de la lista por día (la fecha de la orden), conservando el orden recibido (más reciente primero). */
export function agruparPorDia(items) {
  const grupos = [];
  const porDia = new Map();
  for (const it of Array.isArray(items) ? items : []) {
    const dia = String(it?.dia || it?.fecha || "").slice(0, 10);
    if (!dia) continue;
    if (!porDia.has(dia)) {
      const g = { dia, items: [] };
      porDia.set(dia, g);
      grupos.push(g);
    }
    porDia.get(dia).items.push(it);
  }
  return grupos.map((g) => ({
    ...g,
    destacados: [...new Set(g.items.flatMap((i) => i.destacados || []))],
    conResultado: g.items.some((i) => i.tiene_resultado),
    solicitantes: [...new Set(g.items.map((i) => i.solicito).filter(Boolean))],
  }));
}

const ESTADOS_PARAM = {
  normal: { texto: "Normal", clases: "bg-green-100 text-green-800" },
  alto: { texto: "Alto ↑", clases: "bg-red-100 text-red-800 font-semibold" },
  bajo: { texto: "Bajo ↓", clases: "bg-red-100 text-red-800 font-semibold" },
  sin_referencia: { texto: "Sin referencia", clases: "bg-slate-100 text-slate-600" },
  referencia_no_determinada: { texto: "Referencia no determinada", clases: "bg-amber-100 text-amber-800" },
  texto: { texto: "", clases: "" },
};

/** Texto y colores del estado de un parámetro. */
export function estadoParametro(estado) {
  return ESTADOS_PARAM[estado] || ESTADOS_PARAM.sin_referencia;
}

/** Referencia que se muestra: la aplicada; si no se pudo decidir, las posibles (según la edad); si no hay, "—". */
export function textoReferencia(fila) {
  if (fila?.referencia) return fila.referencia;
  if (fila?.estado === "referencia_no_determinada" && Array.isArray(fila.referencias) && fila.referencias.length) {
    return `Según edad: ${fila.referencias.join(" · ")}`;
  }
  return "—";
}

const nivelFila = (f) => (f?.tipo === "titulo" ? 1 : f?.tipo === "subtitulo" ? 2 : 3);

/** Con "solo fuera de rango" deja únicamente alto/bajo, con los títulos que les corresponden. Sin el filtro devuelve las filas tal cual. */
export function filasVisibles(filas, soloFuera) {
  const lista = Array.isArray(filas) ? filas : [];
  if (!soloFuera) return lista;
  const base = lista.filter((f) => nivelFila(f) < 3 || f.estado === "alto" || f.estado === "bajo");
  return base.filter((f, i) => {
    const n = nivelFila(f);
    if (n === 3) return true;
    for (let j = i + 1; j < base.length; j++) {
      if (nivelFila(base[j]) <= n) break;
      if (nivelFila(base[j]) === 3) return true;
    }
    return false;
  });
}

/** Resumen corto del día: "16 resultados · 2 fuera de rango · 1 sin referencia determinada · 1 examen pendiente". */
export function resumenDia(resumen) {
  if (!resumen) return "";
  const partes = [`${resumen.parametros || 0} resultados`];
  partes.push(resumen.fuera_de_rango > 0 ? `${resumen.fuera_de_rango} fuera de rango` : "ninguno fuera de rango");
  if (resumen.sin_referencia > 0) partes.push(`${resumen.sin_referencia} sin referencia determinada`);
  if (resumen.sin_validar > 0) partes.push(`${resumen.sin_validar} sin validar`);
  if (resumen.pendientes > 0) partes.push(`${resumen.pendientes} ${resumen.pendientes === 1 ? "examen pendiente" : "exámenes pendientes"}`);
  return partes.join(" · ");
}

// ---------------- Reintentos ante fallos pasajeros de conexión ----------------

/**
 * Ejecuta `fn` y, si falla (error de red o respuesta sin éxito del servidor), la repite con una espera creciente.
 * Los cortes pasajeros de la base de datos del hosting son frecuentes en horas pico; con un par de reintentos el médico
 * ni se entera. Lanza el último error si se agotan los intentos.
 * @param {() => Promise<any>} fn
 * @param {{intentos?: number, esperaMs?: number, dormir?: (ms:number)=>Promise<void>}} opciones
 */
export async function conReintentos(fn, { intentos = 3, esperaMs = 500, dormir = (ms) => new Promise((r) => setTimeout(r, ms)) } = {}) {
  let ultimo;
  for (let i = 1; i <= intentos; i++) {
    try {
      return await fn(i);
    } catch (e) {
      ultimo = e;
      if (i < intentos) await dormir(esperaMs * i);
    }
  }
  throw ultimo;
}
