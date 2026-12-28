// Pegado desde Word: el texto plano del portapapeles no trae sangrías, pero el HTML sí (margin-left / text-indent de cada párrafo).
// Se convierte en texto plano con la geometría codificada en tabulaciones, en unidades de 18 pt (el paso de sangría de Word):
//   [tabs = posición del marcador] MARCADOR [tabs = distancia hasta el texto] texto
// La hoja impresa (recomendacionesImpresion.js) lee esa misma convención. No toca nada si el HTML no es de Word.

export const UNIDAD_PT = 18;
export const NIVEL_MAXIMO = 6;
const HUECO_MAXIMO = 4;

const PUNTOS_POR_UNIDAD = { pt: 1, in: 72, cm: 28.3465, mm: 2.83465, px: 0.75 };

const ENTIDADES = {
  nbsp: "\u00A0", amp: "&", lt: "<", gt: ">", quot: '"', apos: "'",
  aacute: "á", eacute: "é", iacute: "í", oacute: "ó", uacute: "ú", ntilde: "ñ", uuml: "ü",
  Aacute: "Á", Eacute: "É", Iacute: "Í", Oacute: "Ó", Uacute: "Ú", Ntilde: "Ñ", Uuml: "Ü",
  iexcl: "¡", iquest: "¿", ordm: "º", ordf: "ª", deg: "°", ndash: "–", mdash: "—", bull: "•",
};

function decodificar(texto) {
  return String(texto)
    .replace(/&#x([0-9a-f]+);/gi, (_, h) => String.fromCodePoint(parseInt(h, 16)))
    .replace(/&#(\d+);/g, (_, d) => String.fromCodePoint(Number(d)))
    .replace(/&([a-zA-Z]+);/g, (todo, nombre) => (nombre in ENTIDADES ? ENTIDADES[nombre] : todo));
}

function aPuntos(valor) {
  const m = String(valor || "").trim().match(/^(-?\d*\.?\d+)\s*(pt|in|cm|mm|px)?$/i);
  if (!m) return 0;
  return parseFloat(m[1]) * PUNTOS_POR_UNIDAD[(m[2] || "pt").toLowerCase()];
}

function propiedad(estilo, nombre) {
  const m = String(estilo || "").match(new RegExp(`(?:^|;)\\s*${nombre}\\s*:\\s*([^;]+)`, "i"));
  return m ? m[1].trim() : "";
}

export function esHtmlDeWord(html) {
  return /urn:schemas-microsoft-com:office:word|class=["']?Mso|mso-/i.test(String(html || ""));
}

/** Las viñetas de Word llegan como caracteres de fuentes Symbol/Wingdings/Courier; se llevan a Unicode. */
function mapearMarcador(marcador, htmlMarcador) {
  const m = marcador.trim();
  if (/Symbol/i.test(htmlMarcador) && (m === "·" || m === "\uF0B7")) return "•";
  if (/Wingdings/i.test(htmlMarcador)) {
    if (m === "§" || m === "\uF0A7") return "▪";
    if (m === "Ø" || m === "\uF0D8") return "➢";
    if (m === "ü" || m === "\uF0FC") return "✓";
  }
  if (/Courier/i.test(htmlMarcador) && m === "o") return "◦";
  return m;
}


const ETIQUETAS_VACIAS = new Set(["br", "img", "hr", "meta", "link", "input", "wbr"]);

function formatoDeTag(nombre, estilo, padre) {
  const f = { ...padre };
  if (nombre === "b" || nombre === "strong") f.b = true;
  if (nombre === "i" || nombre === "em") f.i = true;
  if (nombre === "u" || nombre === "ins") f.u = true;
  const peso = propiedad(estilo, "font-weight");
  if (peso) f.b = /^(bold|bolder|[6-9]00)$/i.test(peso);
  const cursiva = propiedad(estilo, "font-style");
  if (cursiva) f.i = /italic|oblique/i.test(cursiva);
  const deco = propiedad(estilo, "text-decoration") || propiedad(estilo, "text-decoration-line");
  if (deco) f.u = /underline/i.test(deco);
  const tam = propiedad(estilo, "font-size");
  if (tam) {
    const pt = aPuntos(tam);
    if (pt > 0) f.size = pt;
  }
  return f;
}

/**
 * Recorre el HTML de un párrafo y devuelve tramos con su formato (negrita, cursiva, subrayado, tamaño en pt).
 * El texto se normaliza igual que antes (espacios colapsados, <br> = salto de línea "\uE000").
 */
function tramosDelParrafo(interior, estiloParrafo) {
  const limpio = interior
    .replace(/<!--[\s\S]*?-->/g, "")
    .replace(/<o:p>[\s\S]*?<\/o:p>/gi, "");
  const raiz = formatoDeTag("p", estiloParrafo, { b: false, i: false, u: false, size: 0 });
  const pila = [raiz];
  const tramos = [];
  const re = /<\/?([a-zA-Z][a-zA-Z0-9:]*)\b([^>]*)>|([^<]+)/g;
  let m;
  while ((m = re.exec(limpio)) !== null) {
    if (m[3] !== undefined) {
      const f = pila[pila.length - 1];
      const texto = decodificar(m[3]).replace(/[ \t\r\n\u00A0]+/g, " ");
      if (texto !== "") tramos.push({ texto, b: f.b, i: f.i, u: f.u, size: f.size });
      continue;
    }
    const nombre = m[1].toLowerCase();
    const cierre = m[0].startsWith("</");
    if (cierre) {
      for (let k = pila.length - 1; k >= 1; k -= 1) {
        if (pila[k].tag === nombre) { pila.length = k; break; }
      }
      continue;
    }
    if (nombre === "br") { tramos.push({ texto: "\uE000", b: false, i: false, u: false, size: 0 }); continue; }
    if (ETIQUETAS_VACIAS.has(nombre) || /\/\s*$/.test(m[2])) continue;
    const mEst = m[2].match(/style\s*=\s*(?:'([^']*)'|"([^"]*)")/i);
    const est = mEst ? (mEst[1] ?? mEst[2] ?? "") : "";
    pila.push({ ...formatoDeTag(nombre, est, pila[pila.length - 1]), tag: nombre });
  }
  return tramos;
}

/** Tramos -> texto con marcas **negrita**, __cursiva__, ++subrayado++ (los espacios de borde quedan fuera de las marcas). */
function serializarTramos(tramos) {
  let salida = "";
  let actual = null;
  const cerrar = () => {
    if (!actual) return;
    const { texto, b, i, u } = actual;
    const lead = texto.match(/^\s*/)[0];
    const trail = texto.slice(lead.length).match(/\s*$/)[0];
    const nucleo = texto.slice(lead.length, texto.length - trail.length);
    let t = nucleo;
    if (nucleo !== "" && nucleo !== "\uE000") {
      if (u) t = `++${t}++`;
      if (i) t = `__${t}__`;
      if (b) t = `**${t}**`;
    }
    salida += lead + t + trail;
    actual = null;
  };
  tramos.forEach((t) => {
    if (actual && actual.b === t.b && actual.i === t.i && actual.u === t.u) actual.texto += t.texto;
    else { cerrar(); actual = { texto: t.texto, b: t.b, i: t.i, u: t.u }; }
  });
  cerrar();
  return salida
    .replace(/ ?\uE000 ?/g, "\n")
    .replace(/[ \t]+\n/g, "\n")
    .trim();
}

/** Tamaño dominante del párrafo (por cantidad de caracteres) en pt, o 0 si no se indicó. */
function tamanoDominante(tramos) {
  const pesos = new Map();
  tramos.forEach((t) => {
    const n = t.texto.replace(/[\s\uE000]/g, "").length;
    if (n > 0 && t.size > 0) pesos.set(t.size, (pesos.get(t.size) || 0) + n);
  });
  let mejor = 0; let max = 0;
  pesos.forEach((n, size) => { if (n > max) { max = n; mejor = size; } });
  return mejor;
}

const limitar = (n, min, max) => Math.max(min, Math.min(max, n));

/**
 * Convierte el HTML de Word en texto con la sangría codificada. Devuelve null si no es HTML de Word
 * (o trae tablas / no se pudo interpretar), para dejar que el navegador pegue el texto plano normal.
 */
export function convertirHtmlWordATexto(html) {
  const fuente = String(html || "");
  if (!esHtmlDeWord(fuente) || /<table\b/i.test(fuente)) return null;

  const inicio = fuente.search(/<!--StartFragment-->/i);
  const fin = fuente.search(/<!--EndFragment-->/i);
  const cuerpo = inicio >= 0 ? fuente.slice(inicio, fin > inicio ? fin : undefined) : fuente;

  const parrafos = [];
  const regex = /<(p|h[1-6])\b([^>]*)>([\s\S]*?)<\/\1\s*>/gi;
  let m;
  while ((m = regex.exec(cuerpo)) !== null) {
    const mEstilo = m[2].match(/style\s*=\s*(?:'([^']*)'|"([^"]*)")/i);
    const estilo = mEstilo ? (mEstilo[1] ?? mEstilo[2] ?? "") : "";
    let interior = m[3];
    const margenIzq = aPuntos(propiedad(estilo, "margin-left"));
    const sangriaPrimera = aPuntos(propiedad(estilo, "text-indent"));

    let marcador = "";
    const soporte = interior.match(/<!\[if !supportLists\]>([\s\S]*?)<!\[endif\]>/i);
    if (soporte) {
      const celda = soporte[1].match(/mso-list:\s*Ignore[^>]*>([^<]*)/i);
      if (celda) marcador = mapearMarcador(decodificar(celda[1]), soporte[1]);
      interior = interior.replace(soporte[0], "");
    }

    const tramos = tramosDelParrafo(interior, estilo);
    const texto = serializarTramos(tramos);
    const tamano = tamanoDominante(tramos);
    const etiquetaH = (m[1] || "").toLowerCase();
    const esItem = marcador !== "";
    const colgante = esItem ? (sangriaPrimera < 0 ? -sangriaPrimera : UNIDAD_PT) : 0;
    const posicion = esItem ? margenIzq - colgante : margenIzq;
    parrafos.push({ marcador, texto, posicion, colgante, tamano, etiquetaH });
  }
  if (parrafos.length === 0) return null;

  const conContenido = parrafos.filter((p) => p.marcador || p.texto);
  if (conContenido.length === 0) return null;
  const base = Math.min(...conContenido.map((p) => p.posicion));

  // Tamaño de texto normal = el más frecuente del fragmento; los párrafos notablemente más grandes pasan a subtítulo o título.
  const pesosTamano = new Map();
  conContenido.forEach((p) => { if (p.tamano > 0) pesosTamano.set(p.tamano, (pesosTamano.get(p.tamano) || 0) + p.texto.length); });
  let tamanoBase = 0; let pesoMax = 0;
  pesosTamano.forEach((n, size) => { if (n > pesoMax) { pesoMax = n; tamanoBase = size; } });
  const nivelTamano = (p) => {
    if (p.marcador || !p.texto) return "";
    const h = p.etiquetaH;
    if (tamanoBase > 0 && p.tamano > 0) {
      if (p.tamano >= tamanoBase * 1.4) return "# ";
      if (p.tamano >= tamanoBase * 1.12) return "## ";
      return "";
    }
    if (h === "h1") return "# ";
    if (h === "h2" || h === "h3") return "## ";
    return "";
  };

  const lineas = parrafos.map((p) => {
    if (!p.marcador && !p.texto) return "";
    const nivel = limitar(Math.round((p.posicion - base) / UNIDAD_PT), 0, NIVEL_MAXIMO);
    if (!p.marcador) return "\t".repeat(nivel) + nivelTamano(p) + p.texto;
    const hueco = limitar(Math.round(p.colgante / UNIDAD_PT), 1, HUECO_MAXIMO);
    const [primera, ...resto] = p.texto.split("\n");
    const continuacion = resto.map((l) => "\t".repeat(limitar(nivel + hueco, 0, NIVEL_MAXIMO)) + l);
    return ["\t".repeat(nivel) + p.marcador + "\t".repeat(hueco) + primera, ...continuacion].join("\n");
  });

  const resultado = lineas.join("\n").replace(/\s+$/u, "");
  return resultado.trim() === "" ? null : resultado;
}

/** Inserta `insertar` en el texto reemplazando la selección [desde, hasta). Devuelve el texto nuevo y la posición final del cursor. */
export function insertarEnSeleccion(valor, desde, hasta, insertar) {
  const base = String(valor ?? "");
  const a = limitar(Number.isInteger(desde) ? desde : base.length, 0, base.length);
  const b = limitar(Number.isInteger(hasta) ? hasta : a, a, base.length);
  return { texto: base.slice(0, a) + insertar + base.slice(b), cursor: a + insertar.length };
}
