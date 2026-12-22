// Pegar desde Word / páginas web conservando las negritas: el texto queda en plano y lo que estaba en negrita se marca con **…**
// (el PDF imprime esas marcas en negrita). Se usa en los campos de texto largo del informe de imagenología.

const ES_BLOQUE = /^(p|div|li|tr|h[1-6]|ul|ol|table|blockquote)$/;

function esNegrita(tag, estilo) {
  // Ojo: Word escribe <b style="mso-bidi-font-weight:normal"> para texto que SÍ es negrita; solo cuenta font-weight "a secas".
  const peso = /(?<![-\w])font-weight\s*:\s*([a-z0-9]+)/i.exec(estilo || "");
  if (peso) {
    const v = peso[1].toLowerCase();
    return v === "bold" || v === "bolder" || (Number(v) >= 600);
  }
  return tag === "b" || tag === "strong";
}

/** Convierte HTML copiado (Word, navegador) a texto plano con **negrita**. */
export function htmlAMarcado(html) {
  const origen = String(html || "").replace(/<!--[\s\S]*?-->/g, "").replace(/<(style|script|head)[\s\S]*?<\/\1>/gi, "");
  const tokens = origen.match(/<\/?[a-zA-Z][^>]*>|[^<]+/g) || [];
  const pila = []; // cada elemento abierto: { tag, negrita }
  let salida = "";
  let negritaActiva = false;
  let tramo = ""; // texto en negrita pendiente de cerrar

  const cerrarTramo = () => {
    if (tramo !== "") {
      const sinBordes = tramo.trim();
      if (sinBordes !== "") {
        const ini = tramo.match(/^\s*/)[0];
        const fin = tramo.match(/\s*$/)[0];
        salida += `${ini}**${sinBordes}**${fin}`;
      } else {
        salida += tramo;
      }
      tramo = "";
    }
  };
  const escribir = (texto) => {
    if (negritaActiva) tramo += texto;
    else salida += texto;
  };
  const recalcular = () => {
    const nueva = pila.some((e) => e.negrita);
    if (nueva !== negritaActiva) {
      if (!nueva) cerrarTramo();
      negritaActiva = nueva;
    }
  };

  for (const tk of tokens) {
    if (tk[0] !== "<") {
      escribir(tk.replace(/&nbsp;/gi, " ").replace(/&amp;/gi, "&").replace(/&lt;/gi, "<").replace(/&gt;/gi, ">").replace(/&quot;/gi, '"').replace(/&#39;/g, "'").replace(/\s+/g, (m) => (m.includes("\n") ? " " : m)));
      continue;
    }
    const cierre = tk[1] === "/";
    const tag = (tk.match(/^<\/?([a-zA-Z][a-zA-Z0-9]*)/) || [])[1]?.toLowerCase() || "";
    if (tag === "br") {
      cerrarTramo();
      salida += "\n";
      continue;
    }
    if (!cierre) {
      const estilo = (tk.match(/style\s*=\s*"([^"]*)"|style\s*=\s*'([^']*)'/i) || [])[1] || (tk.match(/style\s*=\s*'([^']*)'/i) || [])[1] || "";
      const autocierre = /\/>$/.test(tk);
      if (ES_BLOQUE.test(tag) && salida !== "" && !/\n$/.test(salida) && !(negritaActiva && tramo === "")) {
        if (negritaActiva) cerrarTramo();
        salida += "\n";
      }
      if (!autocierre) pila.push({ tag, negrita: esNegrita(tag, estilo) });
    } else {
      // cierra el último elemento abierto con ese nombre
      for (let i = pila.length - 1; i >= 0; i -= 1) {
        if (pila[i].tag === tag) {
          pila.splice(i, 1);
          break;
        }
      }
      if (ES_BLOQUE.test(tag)) {
        cerrarTramo();
        if (!/\n$/.test(salida)) salida += "\n";
      }
    }
    recalcular();
  }
  cerrarTramo();
  return salida
    .replace(/\*\*(\s*)\*\*/g, "$1")
    .replace(/\*\*([^*]+)\*\*\s*\*\*([^*]+)\*\*/g, "**$1 $2**")
    .replace(/[ \t]+\n/g, "\n")
    .replace(/\n{3,}/g, "\n\n")
    .trim();
}

/** ¿El HTML copiado trae negritas reales? (si no, se deja el pegado normal del navegador). */
export function htmlTieneNegritas(html) {
  return /<(b|strong)[\s>]|(?<![-\w])font-weight\s*:\s*(bold|[6-9]00)/i.test(String(html || ""));
}

/**
 * Manejador de onPaste para un textarea controlado: si lo copiado trae negritas, inserta el texto con **marcas**
 * en la posición del cursor; si no, no hace nada (pegado normal).
 */
export function pegarConNegritas(evento, valorActual, onChange) {
  const html = evento.clipboardData?.getData("text/html") || "";
  if (!htmlTieneNegritas(html)) return;
  const convertido = htmlAMarcado(html);
  if (convertido === "") return;
  evento.preventDefault();
  const el = evento.target;
  const actual = String(valorActual ?? "");
  const ini = typeof el?.selectionStart === "number" ? el.selectionStart : actual.length;
  const fin = typeof el?.selectionEnd === "number" ? el.selectionEnd : actual.length;
  onChange(actual.slice(0, ini) + convertido + actual.slice(fin));
}
