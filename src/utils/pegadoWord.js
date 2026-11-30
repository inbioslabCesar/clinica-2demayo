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

function textoDelParrafo(interior) {
  const sinMarcas = interior
    .replace(/<!--[\s\S]*?-->/g, "")
    .replace(/<o:p>[\s\S]*?<\/o:p>/gi, "")
    .replace(/<br\s*\/?>/gi, "\uE000")
    .replace(/<[^>]+>/g, "");
  return decodificar(sinMarcas)
    .replace(/[ \t\r\n\u00A0]+/g, " ")
    .replace(/ ?\uE000 ?/g, "\n")
    .trim();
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

    const texto = textoDelParrafo(interior);
    const esItem = marcador !== "";
    const colgante = esItem ? (sangriaPrimera < 0 ? -sangriaPrimera : UNIDAD_PT) : 0;
    const posicion = esItem ? margenIzq - colgante : margenIzq;
    parrafos.push({ marcador, texto, posicion, colgante });
  }
  if (parrafos.length === 0) return null;

  const conContenido = parrafos.filter((p) => p.marcador || p.texto);
  if (conContenido.length === 0) return null;
  const base = Math.min(...conContenido.map((p) => p.posicion));

  const lineas = parrafos.map((p) => {
    if (!p.marcador && !p.texto) return "";
    const nivel = limitar(Math.round((p.posicion - base) / UNIDAD_PT), 0, NIVEL_MAXIMO);
    if (!p.marcador) return "\t".repeat(nivel) + p.texto;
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
