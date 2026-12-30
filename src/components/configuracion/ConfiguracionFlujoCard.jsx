import { useEffect, useState } from "react";
import Swal from "sweetalert2";
import { authFetch } from "../../utils/apiClient";
import { invalidateConfigSingleton, setOrdenLlegadaCache } from "../../config/config";

/** Modo "Por orden de llegada": para clínicas que atienden rápido y no trabajan con turnos de horario. */
export default function ConfiguracionFlujoCard() {
  const [activo, setActivo] = useState(null);
  const [guardando, setGuardando] = useState(false);

  useEffect(() => {
    authFetch("api_config_flujo.php", { cache: "no-store" })
      .then((r) => r.json())
      .then((j) => setActivo(Boolean(j?.orden_llegada)))
      .catch(() => setActivo(false));
  }, []);

  if (activo === null) return null;

  const guardar = async (nuevo) => {
    setGuardando(true);
    try {
      const res = await authFetch("api_config_flujo.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ orden_llegada: nuevo }),
      });
      const json = await res.json();
      if (!json?.success) throw new Error(json?.error || "No se pudo guardar");
      setActivo(Boolean(json.orden_llegada));
      setOrdenLlegadaCache(Boolean(json.orden_llegada));
      invalidateConfigSingleton();
      Swal.fire({ toast: true, position: "top-end", icon: "success", title: json.orden_llegada ? "Atención por orden de llegada activada" : "Atención por orden de llegada desactivada", showConfirmButton: false, timer: 2400 });
    } catch (err) {
      Swal.fire("Error", err?.message || "No se pudo guardar", "error");
    } finally {
      setGuardando(false);
    }
  };

  return (
    <div className="bg-white rounded-lg shadow-lg p-6 mb-6">
      <h2 className="text-xl font-semibold mb-1 text-gray-800">Atención por orden de llegada</h2>
      <p className="mb-4 text-sm text-gray-500">
        Para clínicas que atienden rápido y no trabajan con turnos de horario. Está apagado por defecto.
      </p>
      <label className="flex cursor-pointer items-start gap-3 rounded-lg border border-gray-200 p-4 hover:bg-gray-50">
        <input type="checkbox" className="mt-1 h-5 w-5" checked={activo} disabled={guardando} onChange={(e) => guardar(e.target.checked)} />
        <span>
          <span className="font-semibold text-gray-800">Atender por orden de llegada (sin turnos de horario)</span>
          <span className="mt-1 block text-xs text-gray-600">
            Al cotizar no se validan cupos, horario del médico ni horas ocupadas: se pueden registrar varios pacientes en el mismo minuto.
            En «Mis Consultas» el orden es: primero quienes ya llegaron o son espontáneos (por su hora de llegada o de registro) y después
            las citas reservadas que aún no llegan (por la hora reservada). El número de turno sigue ese mismo orden.
          </span>
        </span>
      </label>
    </div>
  );
}
