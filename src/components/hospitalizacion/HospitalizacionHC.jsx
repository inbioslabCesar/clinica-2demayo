import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import useModulos from "../../hooks/useModulos";
import { enviarAccion, estadoPaciente } from "../../api/hospitalizacionApi";

const ESTADO = { indicada: "Hospitalización indicada · pendiente de cama", ingresado: "Hospitalizado", alta_medica: "Alta médica indicada · pendiente de ejecutar" };
const PRIORIDADES = [["emergencia", "Emergencia"], ["urgente", "Urgente"], ["programada", "Programada"]];
const CAMPO = "w-full rounded-lg border border-slate-300 px-3 py-2 text-sm";

/** Bloque de la HC: el médico decide si el paciente se hospitaliza (según gravedad o diagnóstico). Solo con el módulo activo. */
export default function HospitalizacionHC({ pacienteId, consultaId, medicoId, diagnosticoSugerido = "", readOnly = false }) {
  const { tiene } = useModulos();
  const activo = tiene("hospitalizacion");
  const [estado, setEstado] = useState(undefined);
  const [puedeIndicar, setPuedeIndicar] = useState(false);
  const [abierto, setAbierto] = useState(false);
  const [form, setForm] = useState({ diagnostico: "", prioridad: "programada", tipo_cama: "", motivo: "" });
  const [guardando, setGuardando] = useState(false);

  const cargar = useCallback(() => {
    if (!activo || !(Number(pacienteId) > 0)) return;
    estadoPaciente(pacienteId).then((d) => { setEstado(d.hospitalizacion || null); setPuedeIndicar(Boolean(d.puede_indicar)); }).catch(() => setEstado(null));
  }, [activo, pacienteId]);
  useEffect(() => { cargar(); }, [cargar]);

  if (!activo || estado === undefined) return null;

  const indicar = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try {
      await enviarAccion({ accion: "indicar", paciente_id: Number(pacienteId), consulta_id: Number(consultaId) || 0, medico_id: Number(medicoId) || 0, ...form, diagnostico: form.diagnostico || diagnosticoSugerido });
      setAbierto(false);
      cargar();
      Swal.fire({ toast: true, position: "top-end", icon: "success", title: "Hospitalización indicada; recepción o enfermería asignarán la cama", showConfirmButton: false, timer: 2600 });
    } catch (err) { Swal.fire("No se pudo indicar", err.message, "error"); }
    setGuardando(false);
  };

  return (
    <div className="bg-white/80 backdrop-blur-sm rounded-2xl shadow-lg p-6 border-2 border-indigo-200">
      <div className="mb-4 flex items-center gap-3 rounded-xl border border-indigo-200 bg-indigo-50 px-4 py-3">
        <h2 className="text-lg font-bold text-indigo-900">🏥 Hospitalización</h2>
      </div>
      {estado ? (
        <div className="rounded-xl bg-indigo-50 p-4 text-sm text-indigo-900">
          <b>{ESTADO[estado.estado] || estado.estado}</b>
          {estado.cama && <> · cama {estado.cama}</>}
          {estado.prioridad && estado.estado === "indicada" && <> · {estado.prioridad}</>}
          {estado.diagnostico && <div className="mt-1 text-xs text-indigo-700">Dx: {estado.diagnostico}</div>}
        </div>
      ) : readOnly || !puedeIndicar ? (
        <div className="text-sm text-slate-500">El paciente no está hospitalizado.</div>
      ) : !abierto ? (
        <div className="flex flex-wrap items-center gap-3">
          <span className="text-sm text-slate-600">¿Este paciente necesita hospitalización según su diagnóstico o gravedad?</span>
          <button type="button" onClick={() => { setForm((f) => ({ ...f, diagnostico: diagnosticoSugerido })); setAbierto(true); }} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Indicar hospitalización</button>
        </div>
      ) : (
        <form onSubmit={indicar} className="space-y-3">
          <input className={CAMPO} placeholder="Diagnóstico de ingreso *" value={form.diagnostico} onChange={(e) => setForm({ ...form, diagnostico: e.target.value })} maxLength={255} />
          <div className="flex flex-wrap gap-2">
            {PRIORIDADES.map(([v, et]) => (
              <label key={v} className={`cursor-pointer rounded-lg border px-3 py-2 text-sm font-semibold ${form.prioridad === v ? "border-indigo-600 bg-indigo-600 text-white" : "border-slate-300 bg-white text-slate-700"}`}>
                <input type="radio" className="sr-only" name="prioridad" checked={form.prioridad === v} onChange={() => setForm({ ...form, prioridad: v })} />{et}
              </label>
            ))}
          </div>
          <input className={CAMPO} placeholder="Tipo de cama sugerido (general, UCI, aislamiento…)" value={form.tipo_cama} onChange={(e) => setForm({ ...form, tipo_cama: e.target.value })} maxLength={40} />
          <input className={CAMPO} placeholder="Motivo / observaciones (opcional)" value={form.motivo} onChange={(e) => setForm({ ...form, motivo: e.target.value })} maxLength={255} />
          <div className="flex gap-2">
            <button type="submit" disabled={guardando || !(form.diagnostico || form.motivo)} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-40">{guardando ? "Indicando…" : "Confirmar indicación"}</button>
            <button type="button" onClick={() => setAbierto(false)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar</button>
          </div>
        </form>
      )}
    </div>
  );
}
