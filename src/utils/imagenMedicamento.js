// Foto del medicamento: rutas de miniatura, validacion previa y reduccion en el navegador antes de subir.

export const FOTO_MEDICAMENTO = {
  MAX_BYTES: 8 * 1024 * 1024,
  MAX_LADO_PX: 1000,
  CALIDAD_JPEG: 0.85,
  TIPOS: ["image/jpeg", "image/png", "image/webp"],
};

/** ID_hash.webp -> ID_hash_t.webp (misma regla que modules/MedicamentoImagen.php). */
export function rutaMiniatura(ruta) {
  const r = String(ruta || "");
  return r ? r.replace(/(\.[a-z0-9]+)$/i, "_t$1") : "";
}

/** Devuelve un mensaje de error si el archivo no sirve como foto, o null si es valido. */
export function validarFoto(archivo) {
  if (!archivo) return "Selecciona una imagen.";
  if (!FOTO_MEDICAMENTO.TIPOS.includes(String(archivo.type || "").toLowerCase())) {
    return "Formato no permitido. Usa JPG, PNG o WebP.";
  }
  if (Number(archivo.size || 0) > FOTO_MEDICAMENTO.MAX_BYTES) {
    return "La imagen es demasiado grande (maximo 8 MB).";
  }
  return null;
}

export function escalaFoto(ancho, alto, maxLado = FOTO_MEDICAMENTO.MAX_LADO_PX) {
  const mayor = Math.max(Number(ancho) || 0, Number(alto) || 0);
  return mayor <= 0 ? 1 : Math.min(1, maxLado / mayor);
}

/** Reduce y convierte a JPEG (fondo blanco, orientacion corregida). Si algo falla devuelve el archivo original. */
export async function prepararFoto(archivo) {
  try {
    if (typeof createImageBitmap !== "function") return archivo;
    const bitmap = await createImageBitmap(archivo, { imageOrientation: "from-image" });
    const escala = escalaFoto(bitmap.width, bitmap.height);
    const canvas = document.createElement("canvas");
    canvas.width = Math.max(1, Math.round(bitmap.width * escala));
    canvas.height = Math.max(1, Math.round(bitmap.height * escala));
    const ctx = canvas.getContext("2d");
    ctx.fillStyle = "#fff";
    ctx.fillRect(0, 0, canvas.width, canvas.height);
    ctx.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
    bitmap.close?.();
    const blob = await new Promise((resolve) => canvas.toBlob(resolve, "image/jpeg", FOTO_MEDICAMENTO.CALIDAD_JPEG));
    canvas.width = 0;
    canvas.height = 0;
    if (!blob) return archivo;
    return new File([blob], "medicamento.jpg", { type: "image/jpeg", lastModified: Date.now() });
  } catch {
    return archivo;
  }
}

/** Sube (o reemplaza) la foto de un medicamento ya guardado. Devuelve la ruta nueva. */
export async function subirFotoMedicamento(authFetch, medicamentoId, archivo) {
  const fd = new FormData();
  fd.append("medicamento_id", String(medicamentoId));
  fd.append("imagen", archivo);
  const res = await authFetch("api_medicamentos_imagen.php", { method: "POST", body: fd });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.success) throw new Error(data.error || "No se pudo subir la foto");
  return data.imagen_url;
}

export async function quitarFotoMedicamento(authFetch, medicamentoId) {
  const res = await authFetch(`api_medicamentos_imagen.php?medicamento_id=${encodeURIComponent(medicamentoId)}`, { method: "DELETE" });
  const data = await res.json().catch(() => ({}));
  if (!res.ok || !data.success) throw new Error(data.error || "No se pudo quitar la foto");
}
