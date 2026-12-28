import React from 'react';

function nivelEspera(minutos, amarillo = 20, rojo = 40) {
  if (minutos === null || minutos === undefined || Number.isNaN(Number(minutos))) return 'sin_dato';
  const m = Number(minutos);
  if (m >= rojo) return 'rojo';
  if (m >= amarillo) return 'amarillo';
  return 'verde';
}

function horaLlegada(llegadaEn) {
  const m = String(llegadaEn || '').match(/(\d{2}):(\d{2})/);
  return m ? `${m[1]}:${m[2]}` : '';
}

const CLASES = {
  verde: 'border-emerald-300 bg-emerald-50 text-emerald-800',
  amarillo: 'border-amber-300 bg-amber-50 text-amber-800',
  rojo: 'border-red-300 bg-red-50 text-red-800',
  sin_dato: 'border-slate-200 bg-slate-50 text-slate-600',
};

/** "Llegó 09:42 · espera 18 min". No muestra nada si el paciente aun no llego. */
export default function LlegadaBadge({ llegadaEn, esperaMin, estimada = false, mostrarEspera = true, desdePedido = false, className = '' }) {
  const hora = horaLlegada(llegadaEn);
  if (!hora) return null;
  const nivel = nivelEspera(esperaMin);
  return (
    <span
      className={`inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium ${CLASES[nivel]} ${className}`}
      title={desdePedido ? 'Hora en que el paciente llegó a la clínica. La espera cuenta desde que se pidió este servicio.' : (estimada ? 'Hora estimada (tomada del cobro o triaje)' : 'Hora en que el paciente llegó a la clínica')}
    >
      🕒 Llegó {hora}{estimada ? ' (aprox.)' : ''}
      {mostrarEspera && esperaMin !== null && esperaMin !== undefined ? ` · espera ${Number(esperaMin)} min` : ''}
    </span>
  );
}
