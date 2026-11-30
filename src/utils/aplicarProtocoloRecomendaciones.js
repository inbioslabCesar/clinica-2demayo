// Aplicar un protocolo de recomendaciones "tal cual": se copia exactamente lo guardado (marcadores, sangría, líneas en blanco y orden),
// solo se unifican los saltos de línea y se recortan los espacios/líneas vacías de los extremos.

export function unificarSaltos(texto) {
  return String(texto ?? "").replace(/\r\n?/g, "\n");
}

/** Texto del protocolo sin ninguna transformación de contenido. */
export function textoProtocoloTalCual(contenido) {
  return unificarSaltos(contenido).replace(/^(?:[ \t\u00A0]*\n)+/, "").replace(/\s+$/u, "");
}

/** Agrega el protocolo al final del texto actual, separado por una línea en blanco. */
export function anexarTalCual(actual, contenido) {
  const nuevo = textoProtocoloTalCual(contenido);
  const previo = unificarSaltos(actual).replace(/\s+$/u, "");
  if (!nuevo) return previo;
  return previo.trim() === "" ? nuevo : `${previo}\n\n${nuevo}`;
}
