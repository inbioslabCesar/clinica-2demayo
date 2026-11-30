// Datos de un diagnóstico para los documentos impresos (receta, hoja de recomendaciones).

function esDescripcionCatalogoCie10(valor) {
  return /^OMS ICD-10/i.test(String(valor || "").trim());
}

export function obtenerCodigoDiagnostico(diagnostico) {
  return String(diagnostico?.codigo || diagnostico?.cie10 || diagnostico?.cie10_codigo || "").trim();
}

export function obtenerNombreDiagnostico(diagnostico) {
  const nombre = String(diagnostico?.nombre || diagnostico?.diagnostico || diagnostico?.cie10_nombre || "").trim();
  if (nombre) return nombre;

  const descripcion = String(diagnostico?.descripcion || diagnostico?.cie10_descripcion || "").trim();
  if (!descripcion || esDescripcionCatalogoCie10(descripcion)) return "Sin diagnóstico";
  return descripcion;
}
