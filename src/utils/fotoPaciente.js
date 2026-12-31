// Foto del paciente: subida (solo con autorización) y borrado. La validación y reducción previa se comparten con las demás fotos.
import { prepararFoto, validarFoto } from "./imagenMedicamento.js";

export { prepararFoto, validarFoto };

export async function subirFotoPaciente(authFetch, pacienteId, archivo) {
  const reducido = await prepararFoto(archivo);
  const fd = new FormData();
  fd.append("paciente_id", String(pacienteId));
  fd.append("consentimiento", "1");
  fd.append("foto", reducido, reducido.name || "paciente.jpg");
  const res = await authFetch("api_paciente_foto.php", { method: "POST", body: fd });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.success) throw new Error(data.error || "No se pudo subir la foto");
}

export async function quitarFotoPaciente(authFetch, pacienteId) {
  const res = await authFetch(`api_paciente_foto.php?paciente_id=${encodeURIComponent(pacienteId)}`, { method: "DELETE" });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.success) throw new Error(data.error || "No se pudo quitar la foto");
}

/** Une los ids pendientes en una sola consulta (de a 300 como máximo, el límite del servidor). */
export function lotesDeIds(ids, tamano = 300) {
  const unicos = Array.from(new Set((ids || []).map(Number).filter((n) => Number.isFinite(n) && n > 0)));
  const lotes = [];
  for (let i = 0; i < unicos.length; i += tamano) lotes.push(unicos.slice(i, i + tamano));
  return lotes;
}
