// Preferencias del usuario guardadas en el servidor (api_preferencias_usuario.php); el navegador queda como respaldo.

/** Decide qué modo usar al abrir la Mesa: manda el del servidor; si el servidor no tiene, se usa el del navegador y se sube. */
export function resolverModoMesa({ servidor, local }) {
  const valido = (v) => (v === "lista" || v === "asistente" ? v : "");
  const s = valido(servidor);
  const l = valido(local);
  if (s) return { modo: s, subir: false };
  if (l) return { modo: l, subir: true };
  return { modo: "asistente", subir: false };
}

export async function leerPreferencias(authFetch) {
  try {
    const r = await authFetch("api_preferencias_usuario.php", { __skipAuthEvent: true });
    const d = await r.json();
    return d?.success && d.preferencias && typeof d.preferencias === "object" ? d.preferencias : {};
  } catch {
    return {};
  }
}

export async function guardarPreferencia(authFetch, clave, valor) {
  try {
    const r = await authFetch("api_preferencias_usuario.php", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ clave, valor }),
      __skipAuthEvent: true,
    });
    const d = await r.json();
    return Boolean(d?.success);
  } catch {
    return false;
  }
}
