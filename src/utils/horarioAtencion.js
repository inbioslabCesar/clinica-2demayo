// Horario de atención de la clínica por día de la semana (un rango por día). NUNCA bloquea: solo sugiere horas
// (inicio del día, rango del selector, hora de referencia por orden de llegada). Espejo de modules/ConfiguracionHorario.php.

export const DIAS = ["lunes", "martes", "miercoles", "jueves", "viernes", "sabado", "domingo"];
export const ETIQUETA_DIA = { lunes: "Lunes", martes: "Martes", miercoles: "Miércoles", jueves: "Jueves", viernes: "Viernes", sabado: "Sábado", domingo: "Domingo" };
export const INICIO_DEFECTO = "07:00";
export const FIN_DEFECTO = "20:00";

export function horarioPorDefecto() {
  const h = {};
  DIAS.forEach((dia, i) => { h[dia] = { abierto: i < 5, inicio: INICIO_DEFECTO, fin: FIN_DEFECTO }; });
  return h;
}

function horaValida(v) {
  const m = String(v ?? "").trim().match(/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/);
  return m ? `${String(Number(m[1])).padStart(2, "0")}:${m[2]}` : null;
}

/** Normaliza sin lanzar errores: un día con datos inválidos vuelve a su valor por defecto. */
export function normalizarHorario(entrada) {
  const base = horarioPorDefecto();
  const e = entrada && typeof entrada === "object" ? entrada : {};
  for (const dia of DIAS) {
    const d = e[dia];
    if (!d || typeof d !== "object") continue;
    const inicio = horaValida(d.inicio);
    const fin = horaValida(d.fin);
    if (inicio && fin && inicio < fin) { base[dia].inicio = inicio; base[dia].fin = fin; }
    if ("abierto" in d) base[dia].abierto = d.abierto === true || d.abierto === 1 || d.abierto === "1" || d.abierto === "true";
  }
  return base;
}

/** Día de la semana de una fecha YYYY-MM-DD (sin depender de la zona horaria del equipo). */
export function diaDeLaSemana(ymd) {
  const m = String(ymd || "").match(/^(\d{4})-(\d{2})-(\d{2})/);
  if (!m) return "lunes";
  const d = new Date(Date.UTC(Number(m[1]), Number(m[2]) - 1, Number(m[3])));
  return DIAS[(d.getUTCDay() + 6) % 7]; // getUTCDay: 0 = domingo
}

/** Horario de una fecha: { abierto, inicio, fin }. */
export function horarioDelDia(horario, ymd) {
  return normalizarHorario(horario)[diaDeLaSemana(ymd)];
}

/** Atajos para rellenar la semana: qué días quedan abiertos (con el inicio y el fin dados). */
export const PRESETS = {
  lunes_viernes: { etiqueta: "Lunes a viernes", dias: ["lunes", "martes", "miercoles", "jueves", "viernes"] },
  domingo_viernes: { etiqueta: "Domingo a viernes", dias: ["domingo", "lunes", "martes", "miercoles", "jueves", "viernes"] },
  lunes_sabado: { etiqueta: "Lunes a sábado", dias: ["lunes", "martes", "miercoles", "jueves", "viernes", "sabado"] },
  todos: { etiqueta: "Todos los días", dias: [...DIAS] },
};

export function aplicarPreset(horario, clave, inicio = INICIO_DEFECTO, fin = FIN_DEFECTO) {
  const preset = PRESETS[clave];
  const base = normalizarHorario(horario);
  if (!preset) return base;
  for (const dia of DIAS) {
    const abierto = preset.dias.includes(dia);
    base[dia] = { abierto, inicio: abierto ? inicio : base[dia].inicio, fin: abierto ? fin : base[dia].fin };
  }
  return base;
}

const aMin = (hm) => { const [h, m] = String(hm).split(":").map(Number); return h * 60 + m; };
const deMin = (n) => `${String(Math.floor(n / 60)).padStart(2, "0")}:${String(n % 60).padStart(2, "0")}`;

/** Hasta `max` horas de referencia repartidas a lo largo del horario del día (cada 60 min desde la apertura). Siempre al menos una. */
export function horasReferencia(dia, max = 6) {
  const d = dia && dia.inicio && dia.fin && dia.inicio < dia.fin ? dia : { inicio: INICIO_DEFECTO, fin: FIN_DEFECTO };
  const desde = aMin(d.inicio);
  const hasta = aMin(d.fin) - 60;
  const todas = [];
  for (let t = desde; t <= hasta; t += 60) todas.push(t);
  if (todas.length === 0) return [d.inicio];
  if (todas.length <= max) return todas.map(deMin);
  const idx = new Set();
  for (let i = 0; i < max; i++) idx.add(Math.round((i * (todas.length - 1)) / (max - 1)));
  return [...idx].map((i) => deMin(todas[i]));
}

/** Rango por defecto de un bloque de médico: desde la apertura del día, `horas` de duración (sin pasar del cierre). */
export function rangoBloqueDefecto(dia, horas = 4) {
  const d = dia && dia.inicio && dia.fin && dia.inicio < dia.fin ? dia : { inicio: INICIO_DEFECTO, fin: FIN_DEFECTO };
  const fin = Math.min(aMin(d.inicio) + horas * 60, aMin(d.fin));
  return { inicio: d.inicio, fin: deMin(fin) };
}
