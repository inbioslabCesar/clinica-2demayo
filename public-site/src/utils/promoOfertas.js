// Contador de promociones: cálculo del tiempo restante a partir de la hora del servidor y formato para mostrarlo.
// Cada oferta trae `fin_en` (ISO con zona horaria); las permanentes no lo traen y no tienen contador.

const DIA_SEG = 86400;

/** Diferencia entre el reloj del servidor y el del dispositivo, para no depender de que el reloj local esté bien puesto. */
export function offsetServidor(ahoraIso, relojLocalMs = Date.now()) {
  const t = Date.parse(ahoraIso);
  return Number.isFinite(t) ? t - relojLocalMs : 0;
}

export function finMs(oferta) {
  const t = Date.parse(oferta?.fin_en || "");
  return Number.isFinite(t) ? t : NaN;
}

export function restanteSegundos(fin, ahoraMs) {
  if (!Number.isFinite(fin)) return null;
  return Math.max(0, Math.floor((fin - ahoraMs) / 1000));
}

/** La oferta con fecha de fin que termina primero entre las que aún no terminaron; null si no hay ninguna. */
export function ofertaMasProxima(ofertas, ahoraMs) {
  let mejor = null;
  (Array.isArray(ofertas) ? ofertas : []).forEach((oferta) => {
    const fin = finMs(oferta);
    if (!Number.isFinite(fin) || fin <= ahoraMs) return;
    if (!mejor || fin < mejor.fin) mejor = { oferta, fin };
  });
  return mejor ? { oferta: mejor.oferta, restanteSeg: restanteSegundos(mejor.fin, ahoraMs) } : null;
}

/** Cuántas ofertas con fecha de fin siguen vigentes. */
export function contarConContador(ofertas, ahoraMs) {
  return (Array.isArray(ofertas) ? ofertas : []).filter((o) => finMs(o) > ahoraMs).length;
}

export function esUltimoDia(segundos) {
  return Number.isFinite(segundos) && segundos < DIA_SEG;
}

const dos = (n) => String(n).padStart(2, "0");

export function descomponer(segundos) {
  const s = Math.max(0, Math.floor(Number(segundos) || 0));
  return {
    dias: Math.floor(s / DIA_SEG),
    horas: Math.floor((s % DIA_SEG) / 3600),
    minutos: Math.floor((s % 3600) / 60),
    segundos: s % 60,
  };
}

/** Más de un día: "3 d 05 h 12 min". En el último día: "05 h 12 min 33 s". */
export function formatearRestante(segundos) {
  const { dias, horas, minutos, segundos: seg } = descomponer(segundos);
  if (dias >= 1) return `${dias} d ${dos(horas)} h ${dos(minutos)} min`;
  return `${dos(horas)} h ${dos(minutos)} min ${dos(seg)} s`;
}

/** Texto para lectores de pantalla y etiquetas: sin segundos, para que cambie solo cada minuto. */
export function formatearRestanteCorto(segundos) {
  const { dias, horas, minutos } = descomponer(segundos);
  if (dias >= 1) return `${dias} ${dias === 1 ? "día" : "días"} y ${horas} h`;
  if (horas >= 1) return `${horas} h ${minutos} min`;
  return `${Math.max(1, minutos)} min`;
}

/** Etiqueta de una tarjeta de oferta. */
export function etiquetaTarjeta(segundos) {
  if (!Number.isFinite(segundos)) return "";
  if (esUltimoDia(segundos)) return `Termina hoy · ${formatearRestante(segundos)}`;
  const { dias, horas } = descomponer(segundos);
  return `Termina en ${dias} ${dias === 1 ? "día" : "días"} ${dos(horas)} h`;
}

/** Fecha local "2026-11-30": la franja cerrada vuelve a aparecer al día siguiente. */
export function fechaLocalISO(fecha = new Date()) {
  return `${fecha.getFullYear()}-${dos(fecha.getMonth() + 1)}-${dos(fecha.getDate())}`;
}

/** Cada cuánto actualizar el reloj: cada segundo solo en el último día. */
export function intervaloActualizacionMs(segundos) {
  return esUltimoDia(segundos) ? 1000 : 30000;
}
