// Formato ligero de las recomendaciones (el dato sigue siendo TEXTO; se guarda igual que siempre):
//   **negrita**   __cursiva__   ++subrayado++
//   "# Título" (grande)   "## Subtítulo" (mediano) al inicio de la línea (después de la sangría; no se usa en ítems con viñeta).
// Los textos ya guardados no tienen estas marcas y se ven igual que antes. Las pantallas que no entienden el formato pueden usar
// quitarMarcas() para mostrar texto limpio.

export const MARCAS = { negrita: "**", cursiva: "__", subrayado: "++" };
const ORDEN_MARCAS = ["negrita", "cursiva", "subrayado"];

/** Parte un texto en tramos { texto, negrita, cursiva, subrayado } según las marcas. Una marca sin cerrar queda como texto. */
export function parsearInline(texto) {
  const fuente = String(texto ?? "");
  const tramos = [];
  const estado = { negrita: false, cursiva: false, subrayado: false };
  let buffer = "";
  const vaciar = () => {
    if (buffer !== "") tramos.push({ texto: buffer, ...estado });
    buffer = "";
  };
  // Una marca solo abre si hay una de cierre posterior en el mismo texto; si no, es texto literal.
  const tieneCierre = (marca, desde) => fuente.indexOf(marca, desde) !== -1;
  let i = 0;
  while (i < fuente.length) {
    let tomada = false;
    for (const nombre of ORDEN_MARCAS) {
      const marca = MARCAS[nombre];
      if (fuente.startsWith(marca, i)) {
        const abre = !estado[nombre];
        if (!abre || tieneCierre(marca, i + marca.length)) {
          vaciar();
          estado[nombre] = abre;
          i += marca.length;
          tomada = true;
          break;
        }
      }
    }
    if (!tomada) {
      buffer += fuente[i];
      i += 1;
    }
  }
  vaciar();
  return tramos;
}

/** Texto sin marcas de formato (para pantallas, PDF o búsquedas que no dibujan el formato). */
export function quitarMarcas(texto) {
  return String(texto ?? "")
    .split("\n")
    .map((linea) => {
      const sangria = linea.match(/^[ \t\u00A0]*/)[0];
      const cuerpo = linea.slice(sangria.length).replace(/^#{1,2}[ \t]+/, "");
      return sangria + parsearInline(cuerpo).map((t) => t.texto).join("");
    })
    .join("\n");
}

/** { nivel: "titulo" | "subtitulo" | null, texto } a partir del cuerpo de una línea (sin sangría). */
export function separarTamano(cuerpo) {
  const m = String(cuerpo ?? "").match(/^(#{1,2})[ \t]+(.*)$/);
  if (!m) return { nivel: null, texto: String(cuerpo ?? "") };
  return { nivel: m[1].length === 1 ? "titulo" : "subtitulo", texto: m[2] };
}

const limitar = (n, min, max) => Math.max(min, Math.min(max, n));

/** Pone o quita una marca alrededor de la selección [desde, hasta). Si ya está envuelta, la quita. Sin selección, inserta la marca doble. */
export function alternarMarca(valor, desde, hasta, marca) {
  const base = String(valor ?? "");
  const a = limitar(Number.isInteger(desde) ? desde : base.length, 0, base.length);
  const b = limitar(Number.isInteger(hasta) ? hasta : a, a, base.length);
  const m = marca.length;
  if (a === b) {
    return { texto: base.slice(0, a) + marca + marca + base.slice(b), inicio: a + m, fin: a + m };
  }
  const seleccion = base.slice(a, b);
  const rodeada = base.slice(a - m, a) === marca && base.slice(b, b + m) === marca;
  if (rodeada) {
    return { texto: base.slice(0, a - m) + seleccion + base.slice(b + m), inicio: a - m, fin: b - m };
  }
  if (seleccion.startsWith(marca) && seleccion.endsWith(marca) && seleccion.length >= m * 2) {
    const interior = seleccion.slice(m, seleccion.length - m);
    return { texto: base.slice(0, a) + interior + base.slice(b), inicio: a, fin: a + interior.length };
  }
  return { texto: base.slice(0, a) + marca + seleccion + marca + base.slice(b), inicio: a + m, fin: b + m };
}

/** Asigna el tamaño ("titulo", "subtitulo" o null = normal) a las líneas tocadas por la selección. */
export function aplicarTamanoALineas(valor, desde, hasta, nivel) {
  const base = String(valor ?? "");
  const a = limitar(Number.isInteger(desde) ? desde : 0, 0, base.length);
  const b = limitar(Number.isInteger(hasta) ? hasta : a, a, base.length);
  const inicioLinea = base.lastIndexOf("\n", a - 1) + 1;
  let finLinea = base.indexOf("\n", b);
  if (finLinea === -1) finLinea = base.length;
  const prefijo = nivel === "titulo" ? "# " : nivel === "subtitulo" ? "## " : "";
  const lineas = base.slice(inicioLinea, finLinea).split("\n").map((linea) => {
    if (linea.trim() === "") return linea;
    const sangria = linea.match(/^[ \t\u00A0]*/)[0];
    const cuerpo = linea.slice(sangria.length).replace(/^#{1,2}[ \t]+/, "");
    return sangria + prefijo + cuerpo;
  });
  const nuevo = lineas.join("\n");
  return { texto: base.slice(0, inicioLinea) + nuevo + base.slice(finLinea), inicio: inicioLinea, fin: inicioLinea + nuevo.length };
}
