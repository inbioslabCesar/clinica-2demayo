import { useEffect, useState } from "react";
import { authFetch } from "../utils/apiClient";
import { horarioPorDefecto, normalizarHorario } from "../utils/horarioAtencion";

// Horario de atención de la clínica (api_config_horario.php), en caché de módulo. Mientras carga o si falla: valores por defecto.
let cache = null;
let pendiente = null;
const oyentes = new Set();

function cargar() {
  if (!pendiente) {
    pendiente = authFetch("api_config_horario.php", { cache: "no-store" })
      .then((r) => r.json())
      .then((j) => { cache = normalizarHorario(j?.horario); })
      .catch(() => { cache = cache || horarioPorDefecto(); })
      .finally(() => { pendiente = null; oyentes.forEach((f) => f(cache)); });
  }
  return pendiente;
}

/** Llamar al guardar el horario en Configuración para que el resto de pantallas lo vea sin recargar. */
export function actualizarHorarioClinica(horario) {
  cache = normalizarHorario(horario);
  oyentes.forEach((f) => f(cache));
}

export default function useHorarioClinica() {
  const [horario, setHorario] = useState(cache || horarioPorDefecto());
  useEffect(() => {
    oyentes.add(setHorario);
    if (cache) setHorario(cache); else cargar();
    return () => { oyentes.delete(setHorario); };
  }, []);
  return horario;
}
