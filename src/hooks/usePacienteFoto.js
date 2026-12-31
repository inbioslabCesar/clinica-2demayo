import { useEffect, useState } from "react";
import { authFetch } from "../utils/apiClient";
import { lotesDeIds } from "../utils/fotoPaciente";

// Miniatura del paciente (si tiene foto y la autorizó). Las fotos son privadas: se piden con la sesión, de a muchas
// en una sola consulta ("con_foto") y se guardan en memoria (URL de blob) para no repetirlas.
const estado = new Map(); // id -> { url: string|null, version }
const pendientes = new Set();
const oyentes = new Set();
let temporizador = null;
let version = 0;

function avisar() { oyentes.forEach((fn) => fn()); }

async function procesarPendientes() {
  temporizador = null;
  const ids = Array.from(pendientes);
  pendientes.clear();
  for (const lote of lotesDeIds(ids)) {
    let conFoto = [];
    try {
      const r = await authFetch(`api_paciente_foto.php?accion=con_foto&ids=${lote.join(",")}`, { __skipAuthEvent: true });
      const d = await r.json();
      conFoto = Array.isArray(d?.con_foto) ? d.con_foto.map(Number) : [];
    } catch { /* sin foto */ }
    const con = new Set(conFoto);
    for (const id of lote) {
      if (!con.has(id)) { estado.set(id, { url: null, version }); continue; }
      try {
        const r = await authFetch(`api_paciente_foto.php?paciente_id=${id}&mini=1`, { __skipAuthEvent: true });
        if (!r.ok) throw new Error("sin foto");
        estado.set(id, { url: URL.createObjectURL(await r.blob()), version });
      } catch {
        estado.set(id, { url: null, version });
      }
    }
    avisar();
  }
}

/** Fuerza a volver a pedir la foto de un paciente (después de subirla o quitarla). */
export function invalidarFotoPaciente(id) {
  const previo = estado.get(Number(id));
  if (previo?.url) URL.revokeObjectURL(previo.url);
  estado.delete(Number(id));
  version += 1;
  avisar();
}

export default function usePacienteFoto(pacienteId) {
  const id = Number(pacienteId || 0);
  const [, forzar] = useState(0);
  useEffect(() => {
    const fn = () => forzar((n) => n + 1);
    oyentes.add(fn);
    return () => { oyentes.delete(fn); };
  }, []);
  useEffect(() => {
    if (id > 0 && !estado.has(id)) {
      pendientes.add(id);
      if (!temporizador) temporizador = window.setTimeout(procesarPendientes, 25);
    }
  });
  return id > 0 ? estado.get(id)?.url || null : null;
}
