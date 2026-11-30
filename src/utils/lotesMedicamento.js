// Lotes de medicamentos: niveles de alerta por vencimiento y utilidades de cantidades (unidades <-> cajas).

export const DIAS_ROJO = 30;
export const DIAS_NARANJA = 90;

/** Nivel de un lote según los días para vencer: vencido, rojo (hasta 30 d), naranja (hasta 90 d), ok o sin_fecha. */
export function nivelVencimiento(dias) {
  if (dias === null || dias === undefined || Number.isNaN(Number(dias))) return "sin_fecha";
  const d = Number(dias);
  if (d < 0) return "vencido";
  if (d <= DIAS_ROJO) return "rojo";
  if (d <= DIAS_NARANJA) return "naranja";
  return "ok";
}

export function etiquetaVencimiento(dias) {
  const nivel = nivelVencimiento(dias);
  if (nivel === "sin_fecha") return "Sin fecha";
  const d = Number(dias);
  if (nivel === "vencido") return d === -1 ? "Venció ayer" : `Vencido hace ${Math.abs(d)} d`;
  if (d === 0) return "Vence hoy";
  return d === 1 ? "Vence mañana" : `Vence en ${d} d`;
}

export const ESTILO_NIVEL = {
  vencido: { clases: "bg-red-100 text-red-800 border-red-300", icono: "❌" },
  rojo: { clases: "bg-red-100 text-red-800 border-red-300", icono: "🚨" },
  naranja: { clases: "bg-orange-100 text-orange-800 border-orange-300", icono: "⚠️" },
  ok: { clases: "bg-green-100 text-green-800 border-green-300", icono: "✅" },
  sin_fecha: { clases: "bg-gray-100 text-gray-600 border-gray-300", icono: "•" },
};

/** 75 unidades con 30 por caja -> "2 cajas + 15 und". */
export function unidadesATexto(unidades, porCaja) {
  const total = Math.max(0, Math.trunc(Number(unidades) || 0));
  const caja = Math.max(1, Math.trunc(Number(porCaja) || 1));
  const cajas = Math.floor(total / caja);
  const sueltas = total % caja;
  if (caja === 1 || cajas === 0) return `${total} und`;
  if (sueltas === 0) return `${cajas} ${cajas === 1 ? "caja" : "cajas"} (${total} und)`;
  return `${cajas} ${cajas === 1 ? "caja" : "cajas"} + ${sueltas} und`;
}

export function unidadesDesde(cajas, sueltas, porCaja) {
  const c = Math.max(0, Math.trunc(Number(cajas) || 0));
  const s = Math.max(0, Math.trunc(Number(sueltas) || 0));
  const caja = Math.max(1, Math.trunc(Number(porCaja) || 1));
  return c * caja + s;
}

/** Fecha "2026-12-30" -> "30/12/2026"; vacío o inválida -> "—". */
export function formatearFecha(fecha) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(fecha || ""));
  if (!m || m[1] === "0000") return "—";
  return `${m[3]}/${m[2]}/${m[1]}`;
}

/** Texto corto para el resumen de alertas (cabecera y panel). */
export function resumenAlertas(alertas) {
  const venc = Number(alertas?.vencidos?.lotes || 0);
  const p30 = Number(alertas?.por_vencer_30 || 0);
  const p90 = Number(alertas?.por_vencer_90 || 0);
  const partes = [];
  if (venc > 0) partes.push(`${venc} lote${venc === 1 ? "" : "s"} vencido${venc === 1 ? "" : "s"}`);
  if (p30 > 0) partes.push(`${p30} por vencer en 30 días`);
  const solo90 = Math.max(0, p90 - p30);
  if (solo90 > 0) partes.push(`${solo90} por vencer en 90 días`);
  return partes.join(" · ");
}
