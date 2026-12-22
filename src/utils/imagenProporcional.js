/**
 * Dibuja una imagen dentro de una caja SIN deformarla (mantiene su proporción y la centra).
 * Sirve para firmas y logos: addImage con ancho y alto fijos las estira cuando la imagen tiene otra proporción.
 */
export function ajustarImagenEnCaja(doc, dataUrl, formato, x, y, ancho, alto, { alignX = "center", alignY = "center" } = {}) {
  if (!dataUrl) return;
  const props = doc.getImageProperties(dataUrl);
  if (!props?.width || !props?.height) {
    doc.addImage(dataUrl, formato, x, y, ancho, alto);
    return;
  }
  const escala = Math.min(ancho / props.width, alto / props.height);
  const w = props.width * escala;
  const h = props.height * escala;
  const dx = alignX === "left" ? 0 : alignX === "right" ? ancho - w : (ancho - w) / 2;
  const dy = alignY === "top" ? 0 : alignY === "bottom" ? alto - h : (alto - h) / 2;
  doc.addImage(dataUrl, formato, x + dx, y + dy, w, h);
}

/** Tamaño final (en las unidades de la caja) que ocuparía la imagen, para pruebas y cálculos. */
export function tamanoEnCaja(anchoImg, altoImg, ancho, alto) {
  const escala = Math.min(ancho / anchoImg, alto / altoImg);
  return { w: anchoImg * escala, h: altoImg * escala };
}
