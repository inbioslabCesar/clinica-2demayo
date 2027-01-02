import { useEffect, useState } from "react";
import { buscarPaciente, enviarAccion } from "../../api/hospitalizacionApi";

const CAMPO = "w-full rounded-lg border border-slate-300 px-3 py-2 text-sm";

/** Ingreso de un paciente en una cama libre: busca al paciente, elige médico (opcional) y motivo. */
export default function IngresoModal({ cama, medicos, onCerrar, onHecho }) {
  const [q, setQ] = useState("");
  const [resultados, setResultados] = useState([]);
  const [paciente, setPaciente] = useState(null);
  const [medicoId, setMedicoId] = useState("");
  const [motivo, setMotivo] = useState("");
  const [guardando, setGuardando] = useState(false);
  const [error, setError] = useState("");

  useEffect(() => {
    if (paciente || q.trim().length < 2) { setResultados([]); return undefined; }
    const t = window.setTimeout(() => {
      buscarPaciente(q.trim()).then((d) => setResultados(d.pacientes || [])).catch(() => setResultados([]));
    }, 300);
    return () => window.clearTimeout(t);
  }, [q, paciente]);

  const ingresar = async () => {
    setGuardando(true);
    setError("");
    try {
      await enviarAccion({ accion: "ingresar", paciente_id: paciente.id, cama_id: cama.id, medico_id: Number(medicoId) || 0, motivo });
      onHecho();
    } catch (e) {
      setError(e.message);
      setGuardando(false);
    }
  };

  return (
    <div className="fixed inset-0 z-[60] flex items-center justify-center bg-slate-900/50 p-4" role="dialog" aria-modal="true" onClick={onCerrar}>
      <div className="w-full max-w-lg space-y-3 rounded-2xl bg-white p-5 shadow-2xl" onClick={(e) => e.stopPropagation()}>
        <h2 className="text-lg font-bold text-slate-900">Ingresar a la cama {cama.codigo}{cama.nombre ? ` · ${cama.nombre}` : ""}</h2>
        {paciente ? (
          <div className="flex items-center justify-between rounded-lg bg-emerald-50 px-3 py-2 text-sm">
            <span><b>{paciente.nombre} {paciente.apellido}</b> · DNI {paciente.dni || "-"}</span>
            <button type="button" className="text-xs font-semibold text-slate-600 underline" onClick={() => setPaciente(null)}>Cambiar</button>
          </div>
        ) : (
          <div>
            <input className={CAMPO} placeholder="Paciente: DNI, HC o nombre" value={q} onChange={(e) => setQ(e.target.value)} autoFocus />
            <div className="mt-1 space-y-1">
              {resultados.map((p) => (
                <button key={p.id} type="button" onClick={() => setPaciente(p)} className="block w-full rounded-lg border border-slate-200 px-3 py-2 text-left text-sm hover:bg-slate-50">
                  <b>{p.nombre} {p.apellido}</b> <span className="text-slate-500">· DNI {p.dni || "-"} · HC {p.historia_clinica || "-"}</span>
                </button>
              ))}
            </div>
          </div>
        )}
        <select className={CAMPO} value={medicoId} onChange={(e) => setMedicoId(e.target.value)}>
          <option value="">Médico responsable (opcional)</option>
          {medicos.map((m) => <option key={m.id} value={m.id}>{m.nombre}{m.especialidad ? ` · ${m.especialidad}` : ""}</option>)}
        </select>
        <input className={CAMPO} placeholder="Motivo o diagnóstico (opcional)" maxLength={255} value={motivo} onChange={(e) => setMotivo(e.target.value)} />
        {error && <div className="rounded-lg bg-red-50 px-3 py-2 text-sm text-red-700">{error}</div>}
        <div className="flex justify-end gap-2">
          <button type="button" onClick={onCerrar} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar</button>
          <button type="button" onClick={ingresar} disabled={!paciente || guardando} className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">{guardando ? "Ingresando…" : "Ingresar paciente"}</button>
        </div>
      </div>
    </div>
  );
}
