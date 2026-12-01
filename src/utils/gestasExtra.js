/**
 * Gestas adicionales de la HC (G5, G6, G7 ...).
 *
 * La plantilla de ginecología define G1..G4 siempre visibles y G5..G12 como campos extra. Para no llenar el formulario de
 * cajas vacías, los extras se muestran solo cuando hacen falta:
 *   - ya tienen un valor (HC antigua o ya llenada),
 *   - o el "Total de gestas" indica que existen (si es 6, se ven G5 y G6),
 *   - o el médico pulsó "+ Agregar gesta".
 * En modo lectura solo se ven los que tienen valor.
 *
 * Se reconocen por el NOMBRE del campo (g5, g6 ...), no por propiedades nuevas en la plantilla: el editor de plantillas
 * solo conserva type/width/rows/options/break_after/label y borraría cualquier otra propiedad.
 */
export const PRIMERA_GESTA_EXTRA = 5;

/** Número de gesta de un campo extra ("g7" -> 7), o 0 si no es una gesta extra. */
export function ordinalGestaExtra(fieldKey) {
  const m = /^g(\d{1,2})$/i.exec(String(fieldKey || "").trim());
  const n = m ? Number(m[1]) : 0;
  return n >= PRIMERA_GESTA_EXTRA ? n : 0;
}

function tieneValor(v) {
  return String(v ?? "").trim() !== "";
}

/**
 * Hasta qué número de gesta extra se muestra.
 * @param {number[]} ordinales      números de gesta extra que existen en la plantilla (5..12)
 * @param {object}   hc             valores de la HC (clave del campo -> valor)
 * @param {object}   opciones
 * @param {number}   opciones.agregadoManual  mayor número agregado con el botón
 * @param {boolean}  opciones.soloLectura
 * @param {string}   opciones.claveTotal      clave del campo "Total de gestas"
 */
export function gestaExtraVisibleHasta(ordinales, hc, { agregadoManual = 0, soloLectura = false, claveTotal = "gestas_total" } = {}) {
  const lista = (Array.isArray(ordinales) ? ordinales : []).filter((n) => n >= PRIMERA_GESTA_EXTRA);
  if (lista.length === 0) return 0;

  let conValor = 0;
  for (const n of lista) {
    if (tieneValor(hc?.[`g${n}`])) conValor = Math.max(conValor, n);
  }
  if (soloLectura) return conValor;

  const total = Math.trunc(Number(String(hc?.[claveTotal] ?? "").replace(",", ".")));
  const porTotal = Number.isFinite(total) && total >= PRIMERA_GESTA_EXTRA ? Math.min(total, Math.max(...lista)) : 0;
  return Math.max(conValor, porTotal, Number(agregadoManual) || 0);
}

/** Siguiente gesta extra que se puede agregar (la menor que todavía no se muestra), o 0 si no quedan. */
export function siguienteGestaExtra(ordinales, visibleHasta) {
  const pendientes = (Array.isArray(ordinales) ? ordinales : []).filter((n) => n > visibleHasta).sort((a, b) => a - b);
  return pendientes.length ? pendientes[0] : 0;
}
