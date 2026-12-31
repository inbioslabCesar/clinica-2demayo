// Foto del médico: iniciales, miniatura y subida (la validación y reducción previa se comparten con la foto del medicamento).
import { prepararFoto, rutaMiniatura, validarFoto } from "./imagenMedicamento.js";

export { prepararFoto, rutaMiniatura, validarFoto };

/** "Dr(a). Juan Pérez" -> "JP". Con un solo dato, una letra; sin datos, "?". */
export function inicialesMedico(nombre, apellido) {
  const limpio = (v) => String(v ?? "").replace(/^(dr\.?\(a\)\.?|dra?\.?|lic\.?|obst\.?|q\.?f\.?)\s+/i, "").trim();
  const a = limpio(nombre).charAt(0);
  const b = limpio(apellido).charAt(0);
  const texto = `${a}${b}`.toUpperCase();
  return texto || "?";
}

/** Sube (o reemplaza) la foto de un médico ya guardado. Devuelve la ruta nueva. */
export async function subirFotoMedico(authFetch, medicoId, archivo) {
  const reducido = await prepararFoto(archivo);
  const fd = new FormData();
  fd.append("medico_id", String(medicoId));
  fd.append("foto", reducido, reducido.name || "medico.jpg");
  const res = await authFetch("api_medico_foto.php", { method: "POST", body: fd });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.success) throw new Error(data.error || "No se pudo subir la foto");
  return data.foto;
}

export async function quitarFotoMedico(authFetch, medicoId) {
  const res = await authFetch(`api_medico_foto.php?medico_id=${encodeURIComponent(medicoId)}`, { method: "DELETE" });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.success) throw new Error(data.error || "No se pudo quitar la foto");
}
