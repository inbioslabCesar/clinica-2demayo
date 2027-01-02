import { useEffect, useState } from "react";
import Swal from "sweetalert2";
import { authFetch } from "../../utils/apiClient";
import { actualizarHorarioClinica } from "../../hooks/useHorarioClinica";
import { DIAS, ETIQUETA_DIA, PRESETS, aplicarPreset, horarioPorDefecto, normalizarHorario } from "../../utils/horarioAtencion";

/** Horario de atención de la clínica por día. No bloquea nada: solo sirve para sugerir horas al cotizar y reservar. */
export default function ConfiguracionHorarioCard() {
  const [horario, setHorario] = useState(null);
  const [guardando, setGuardando] = useState(false);
  const [sucio, setSucio] = useState(false);

  useEffect(() => {
    authFetch("api_config_horario.php", { cache: "no-store" })
      .then((r) => r.json())
      .then((j) => setHorario(normalizarHorario(j?.horario)))
      .catch(() => setHorario(horarioPorDefecto()));
  }, []);

  if (horario === null) return null;

  const cambiarDia = (dia, cambios) => { setHorario((h) => ({ ...h, [dia]: { ...h[dia], ...cambios } })); setSucio(true); };
  const preset = (clave) => { setHorario((h) => aplicarPreset(h, clave)); setSucio(true); };

  const guardar = async () => {
    setGuardando(true);
    try {
      const res = await authFetch("api_config_horario.php", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ horario }) });
      const json = await res.json();
      if (!json?.success) throw new Error(json?.error || "No se pudo guardar");
      setHorario(normalizarHorario(json.horario));
      actualizarHorarioClinica(json.horario);
      setSucio(false);
      Swal.fire({ toast: true, position: "top-end", icon: "success", title: "Horario de atención guardado", showConfirmButton: false, timer: 2200 });
    } catch (err) {
      Swal.fire("Error", err?.message || "No se pudo guardar", "error");
    } finally {
      setGuardando(false);
    }
  };

  return (
    <div className="bg-white rounded-lg shadow-lg p-6 mb-6">
      <h2 className="text-xl font-semibold mb-1 text-gray-800">Horario de atención de la clínica</h2>
      <p className="mb-4 text-sm text-gray-500">
        Un rango por día. <b>No bloquea nada</b>: solo se usa para sugerir horas cuando el médico no tiene horario propio y como hora de
        referencia por orden de llegada. Se puede atender «Ahora» en cualquier momento, también fuera de este horario.
      </p>
      <div className="mb-4 flex flex-wrap gap-2">
        {Object.entries(PRESETS).map(([clave, p]) => (
          <button key={clave} type="button" onClick={() => preset(clave)} className="rounded-full border border-gray-300 bg-white px-3 py-1 text-xs font-semibold text-gray-700 hover:bg-gray-50">{p.etiqueta}</button>
        ))}
      </div>
      <div className="divide-y divide-gray-100 rounded-lg border border-gray-200">
        {DIAS.map((dia) => {
          const d = horario[dia];
          return (
            <div key={dia} className="flex flex-wrap items-center gap-3 px-4 py-2.5">
              <label className="flex w-36 cursor-pointer items-center gap-2 font-semibold text-gray-800">
                <input type="checkbox" className="h-4 w-4" checked={d.abierto} onChange={(e) => cambiarDia(dia, { abierto: e.target.checked })} />
                {ETIQUETA_DIA[dia]}
              </label>
              {d.abierto ? (
                <div className="flex items-center gap-2 text-sm text-gray-600">
                  <input type="time" value={d.inicio} onChange={(e) => cambiarDia(dia, { inicio: e.target.value })} className="rounded border border-gray-300 px-2 py-1" aria-label={`Inicio del ${ETIQUETA_DIA[dia]}`} />
                  <span>a</span>
                  <input type="time" value={d.fin} onChange={(e) => cambiarDia(dia, { fin: e.target.value })} className="rounded border border-gray-300 px-2 py-1" aria-label={`Fin del ${ETIQUETA_DIA[dia]}`} />
                </div>
              ) : (
                <span className="text-sm text-gray-400">La clínica descansa</span>
              )}
            </div>
          );
        })}
      </div>
      <div className="mt-4 flex items-center gap-3">
        <button type="button" onClick={guardar} disabled={!sucio || guardando} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700 disabled:opacity-50">{guardando ? "Guardando…" : "Guardar horario"}</button>
        {sucio && <span className="text-xs text-amber-700">Hay cambios sin guardar.</span>}
      </div>
    </div>
  );
}
