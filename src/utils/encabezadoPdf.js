/**
 * Encabezado «estilo Dorcas» del PDF de imagenología (por plantilla). Espejo de modules/ImagenologiaEncabezadoModule.php.
 * Sin este bloque la plantilla usa el encabezado del sistema, como siempre.
 */

export function encabezadoVacio() {
  return { estilo: 'sistema', linea_superior: 'Ultrasonido avanzado', titulo: '', logo_izq_asset_id: 0, logo_der_asset_id: 0 };
}

/** Lee el bloque guardado en la plantilla; si no existe, estilo «sistema». */
export function encabezadoDesdeEstructura(raw) {
  if (!raw || typeof raw !== 'object' || String(raw.estilo || '').toLowerCase() !== 'dorcas') return encabezadoVacio();
  return {
    estilo: 'dorcas',
    linea_superior: String(raw.linea_superior ?? ''),
    titulo: String(raw.titulo ?? ''),
    logo_izq_asset_id: Math.max(0, Number(raw.logo_izq_asset_id) || 0),
    logo_der_asset_id: Math.max(0, Number(raw.logo_der_asset_id) || 0),
  };
}

/** Bloque a enviar al servidor, o undefined si la plantilla usa el encabezado del sistema. */
export function encabezadoParaEstructura(enc) {
  if (!enc || enc.estilo !== 'dorcas') return undefined;
  return {
    estilo: 'dorcas',
    linea_superior: String(enc.linea_superior || '').trim(),
    titulo: String(enc.titulo || '').trim(),
    logo_izq_asset_id: Math.max(0, Number(enc.logo_izq_asset_id) || 0),
    logo_der_asset_id: Math.max(0, Number(enc.logo_der_asset_id) || 0),
  };
}
