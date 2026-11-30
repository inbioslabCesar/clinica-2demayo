// Protocolos de laboratorio: aplicar un protocolo a la selección de exámenes y armar el mensaje de resultado.

/** Agrega los exámenes disponibles del protocolo a la selección, sin duplicar ni quitar nada. */
export function aplicarProtocolo(seleccion, protocolo) {
  const actual = Array.isArray(seleccion) ? seleccion : [];
  const presentes = new Set(actual.map((id) => String(id)));
  const nuevos = [];
  let yaEstaban = 0;
  let noDisponibles = 0;
  (Array.isArray(protocolo?.items) ? protocolo.items : []).forEach((it) => {
    const id = Number.parseInt(it?.id, 10);
    if (!Number.isFinite(id) || id <= 0) return;
    if (it?.disponible === false) {
      noDisponibles += 1;
      return;
    }
    if (presentes.has(String(id))) {
      yaEstaban += 1;
      return;
    }
    presentes.add(String(id));
    nuevos.push(id);
  });
  return { seleccion: [...actual, ...nuevos], agregados: nuevos.length, yaEstaban, noDisponibles };
}

/** Ids de los exámenes disponibles de un protocolo, en su orden (para editarlo cargándolo en la selección). */
export function idsDisponibles(protocolo) {
  return (Array.isArray(protocolo?.items) ? protocolo.items : [])
    .filter((it) => it?.disponible !== false)
    .map((it) => Number.parseInt(it?.id, 10))
    .filter((id) => Number.isFinite(id) && id > 0);
}

function plural(n, singular, plural) {
  return `${n} ${n === 1 ? singular : plural}`;
}

export function mensajeAplicacion(nombre, resultado) {
  const { agregados, yaEstaban, noDisponibles } = resultado;
  const base = agregados > 0
    ? `«${nombre}»: se agregaron ${plural(agregados, "examen", "exámenes")}`
    : `«${nombre}»: no se agregó ningún examen nuevo`;
  const notas = [];
  if (yaEstaban > 0) notas.push(`${yaEstaban} ya estaba${yaEstaban === 1 ? "" : "n"} seleccionado${yaEstaban === 1 ? "" : "s"}`);
  if (noDisponibles > 0) notas.push(`${noDisponibles} ya no ${noDisponibles === 1 ? "está disponible" : "están disponibles"} en el catálogo`);
  return notas.length ? `${base} (${notas.join(", ")})` : base;
}
