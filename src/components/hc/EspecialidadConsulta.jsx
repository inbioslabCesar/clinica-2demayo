import { useEffect, useState } from "react";
import { authFetch } from "../../utils/apiClient";
import { avisoEspecialidad, debeMostrarSelector, esCambio } from "../../utils/especialidadConsulta";

/**
 * "Atiendes esta consulta como": solo aparece si el médico tiene más de una especialidad.
 * La especialidad elegida rige la plantilla de una HC nueva, los protocolos y las sugerencias de la consulta.
 */
export default function EspecialidadConsulta({ consultaId, readOnly = false, antesDeCambiar = null }) {
  const [datos, setDatos] = useState(null);
  const [guardando, setGuardando] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!consultaId) return undefined;
    let activo = true;
    authFetch(`api_consulta_especialidad.php?consulta_id=${Number(consultaId)}`)
      .then((r) => r.json())
      .then((d) => { if (activo && d?.success) setDatos(d); })
      .catch(() => {});
    return () => { activo = false; };
  }, [consultaId]);

  if (!debeMostrarSelector(datos, readOnly)) return null;

  const cambiar = async (nueva) => {
    if (!esCambio(datos.especialidad, nueva)) return;
    setGuardando(true);
    setError("");
    try {
      // Antes de recargar se guarda el borrador para no perder lo que el médico ya escribió.
      if (typeof antesDeCambiar === "function") antesDeCambiar();
      const res = await authFetch("api_consulta_especialidad.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ consulta_id: Number(consultaId), especialidad: nueva }),
      });
      const d = await res.json();
      if (!d?.success) throw new Error(d?.error || "No se pudo cambiar la especialidad");
      window.location.reload();
    } catch (e) {
      setError(e.message || "Error de red");
      setGuardando(false);
    }
  };

  return (
    <div className="mb-4 rounded-xl border border-indigo-200 bg-indigo-50/70 px-4 py-3">
      <div className="flex flex-wrap items-center gap-3">
        <label htmlFor="especialidad-consulta" className="text-sm font-semibold text-indigo-900">Atiendes esta consulta como:</label>
        <select
          id="especialidad-consulta"
          value={datos.especialidad}
          disabled={guardando}
          onChange={(e) => cambiar(e.target.value)}
          className="rounded-lg border border-indigo-300 bg-white px-3 py-1.5 text-sm"
        >
          {datos.opciones.map((o) => (
            <option key={o.especialidad} value={o.especialidad}>{o.especialidad}{o.es_principal ? " (principal)" : ""}</option>
          ))}
        </select>
        {guardando && <span className="text-xs text-indigo-700">Cambiando…</span>}
      </div>
      <p className="mt-1 text-[11px] text-indigo-800/80">{avisoEspecialidad(datos)}</p>
      {error && <p className="mt-1 text-xs text-red-600">{error}</p>}
    </div>
  );
}
