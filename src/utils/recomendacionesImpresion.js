// Impresión de las recomendaciones del paciente: se imprime EXACTAMENTE lo guardado. El sistema no agrega viñetas ni numeración propias;
// solo se reconocen los marcadores que el texto ya trae (los del selector de protocolos o los pegados desde Word) para dibujarlos con sangría francesa.

import { separarTamano } from "./formatoRecomendaciones.js";

// Viñetas de Word que llegan como caracteres de la fuente Symbol/Wingdings (zona privada de Unicode) y se verían como un cuadro en el papel.
const GLIFOS_WORD = /[\uF0B7\uF0A7\uF0A8\uF076\uF0D8]/g;

// Viñeta (• · ▪ ■ ◦ ● ○ ◆ ➢ ➤ – — * -), numeración (1. 1) 1.-), letra (a. a)) o romano (I. II) iv.), siempre seguidas de espacio o tabulación:
// "1.5 litros" o "Dr. Pérez" no son marcadores.
const MARCADOR = /^(?:([•·▪▫■□◦●○◆◇➢➤–—*-])|(\d{1,3}[.)]-?)|([A-Za-z][.)])|([IVX]{2,4}[.)]|[ivx]{2,4}[.)]))([ \t\u00A0]+|$)/;

// Misma convención que el pegado desde Word (utils/pegadoWord.js): tabulaciones al inicio = posición del marcador y tabulaciones
// entre el marcador y el texto = distancia hasta el texto (sangría francesa), ambas en pasos iguales.
export const NIVEL_MAXIMO = 6;
export const HUECO_MAXIMO = 4;

/** Saltos de línea unificados y viñetas de la zona privada de Word convertidas a "•" (solo para mostrar; el dato guardado no se toca). */
export function normalizarGlifosWord(texto) {
  return String(texto ?? "").replace(/\r\n?/g, "\n").replace(GLIFOS_WORD, "•");
}

function nivelDeSangria(sangria) {
  const tabulaciones = (sangria.match(/\t/g) || []).length;
  const espacios = sangria.replace(/\t/g, "").length;
  return Math.min(NIVEL_MAXIMO, tabulaciones + Math.floor(espacios / 4));
}

/** Pasos entre el marcador y el texto: una tabulación = 1; con solo espacios o un espacio, 1. */
function huecoDeSeparador(separador) {
  const tabulaciones = (String(separador || "").match(/\t/g) || []).length;
  return Math.max(1, Math.min(HUECO_MAXIMO, tabulaciones));
}

/**
 * Líneas del texto listas para dibujar, respetando los saltos y la sangría guardados.
 * @returns {Array<{tipo:"vacia"}|{tipo:"texto",nivel:number,texto:string}|{tipo:"item",nivel:number,marcador:string,hueco:number,texto:string}>}
 */
export function parsearRecomendaciones(texto) {
  const lineas = normalizarGlifosWord(texto).split("\n").map((l) => l.replace(/\s+$/u, ""));
  while (lineas.length && lineas[0].trim() === "") lineas.shift();
  while (lineas.length && lineas[lineas.length - 1].trim() === "") lineas.pop();

  return lineas.map((linea) => {
    if (linea.trim() === "") return { tipo: "vacia" };
    const sangria = linea.match(/^[ \t\u00A0]*/)[0];
    const nivel = nivelDeSangria(sangria);
    const cuerpo = linea.slice(sangria.length);
    const m = cuerpo.match(MARCADOR);
    if (m) return { tipo: "item", nivel, marcador: m[1] || m[2] || m[3] || m[4], hueco: huecoDeSeparador(m[5]), texto: cuerpo.slice(m[0].length) };
    // "# Título" / "## Subtítulo": tamaño de la línea (el formato **negrita**, __cursiva__ y ++subrayado++ lo dibuja quien imprime)
    const { nivel: tamano, texto: sinTamano } = separarTamano(cuerpo);
    return tamano ? { tipo: "texto", nivel, tamano, texto: sinTamano } : { tipo: "texto", nivel, texto: cuerpo };
  });
}
