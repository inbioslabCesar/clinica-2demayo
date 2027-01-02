import { useCallback, useEffect, useState } from "react";
import { egresosRecientes, misHospitalizados } from "../../api/hospitalizacionApi";
import EvolucionModal from "./EvolucionModal";
import ControlesModal from "./ControlesModal";
import IndicarEgresoModal from "./IndicarEgresoModal";
import EpicrisisModal from "./EpicrisisModal";
import MedicamentosModal from "./MedicamentosModal";
import ConsentimientosModal from "./ConsentimientosModal";
import LaboratorioModal from "./LaboratorioModal";

/** Panel del médico: sus pacientes hospitalizados, con la evolución del día, la hoja de control y la orden de alta. */
export default function MisHospitalizados() {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");
  const [evol, setEvol] = useState(null);
  const [ctrl, setCtrl] = useState(null);
  const [egreso, setEgreso] = useState(null);
  const [epi, setEpi] = useState(null);
  const [meds, setMeds] = useState(null);
  const [cons, setCons] = useState(null);
  const [lab, setLab] = useState(null);
  const [egresos, setEgresos] = useState([]);

  const cargar = useCallback(() => {
    misHospitalizados().then((d) => { setDatos(d); setError(""); }).catch((e) => setError(e.message));
    egresosRecientes().then((d) => setEgresos(d.egresos || [])).catch(() => setEgresos([]));
  }, []);
  useEffect(() => { cargar(); }, [cargar]);

  if (error) return <div className="rounded-xl bg-amber-50 p-4 text-sm text-amber-800">{error}</div>;
  if (!datos) return <div className="py-8 text-center text-sm text-slate-500">Cargando…</div>;
  const lista = datos.hospitalizados;
  const pendientes = lista.filter((h) => h.sin_evolucion_hoy).length;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-3 text-sm">
        <span className="rounded-full bg-indigo-100 px-3 py-1 font-semibold text-indigo-800">{lista.length} hospitalizado(s)</span>
        {pendientes > 0 && <span className="rounded-full bg-red-100 px-3 py-1 font-semibold text-red-800">{pendientes} sin evolución hoy</span>}
        <button type="button" onClick={cargar} className="ml-auto rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-semibold text-slate-700 hover:bg-slate-50">Actualizar</button>
      </div>
      {lista.length === 0 && <div className="rounded-xl bg-slate-50 p-5 text-sm text-slate-600">No tienes pacientes hospitalizados.</div>}
      <div className="grid gap-3 md:grid-cols-2">
        {lista.map((h) => (
          <div key={h.id} className="space-y-2 rounded-2xl border border-slate-200 bg-white p-4">
            <div className="flex items-start justify-between gap-2">
              <div><div className="font-bold text-slate-900">{h.paciente}</div><div className="text-xs text-slate-500">DNI {h.dni || "-"} · Cama {h.cama} · {h.dias} día(s)</div></div>
              {h.estado === "alta_medica" && <span className="rounded-full bg-amber-100 px-2 py-0.5 text-xs font-semibold text-amber-900">Alta médica indicada</span>}
            </div>
            {(h.diagnostico || h.motivo) && <div className="text-xs text-slate-600">Dx: {h.diagnostico || h.motivo}</div>}
            <div className="flex flex-wrap gap-2 text-xs font-semibold">
              <span className={`rounded-full px-2 py-0.5 ${h.sin_evolucion_hoy ? "bg-red-100 text-red-800" : "bg-emerald-100 text-emerald-800"}`}>{h.sin_evolucion_hoy ? "Falta evolución de hoy" : "Evolución de hoy ✓"}</span>
              <span className={`rounded-full px-2 py-0.5 ${h.control.atrasado ? "bg-red-100 text-red-800" : "bg-sky-50 text-sky-800"}`}>{h.control.atrasado ? "⏰ Control atrasado" : "Control al día"}</span>
            </div>
            <div className="flex flex-wrap gap-2 pt-1">
              <button type="button" onClick={() => setEvol({ id: h.id, paciente: h.paciente })} className="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">Evolución</button>
              <button type="button" onClick={() => setLab({ id: h.id, paciente: h.paciente })} className="rounded-lg border border-cyan-300 bg-cyan-50 px-3 py-1.5 text-xs font-semibold text-cyan-800 hover:bg-cyan-100">Laboratorio</button>
              <button type="button" onClick={() => setCons({ id: h.id, paciente: h.paciente })} className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-900 hover:bg-amber-100">Consentimientos</button>
              <button type="button" onClick={() => setMeds({ id: h.id, paciente: h.paciente })} className="rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-100">Medicamentos</button>
              <button type="button" onClick={() => setCtrl({ id: h.id, paciente: h.paciente })} className="rounded-lg border border-sky-300 bg-sky-50 px-3 py-1.5 text-xs font-semibold text-sky-800 hover:bg-sky-100">Hoja de control</button>
              {datos.puede_indicar && h.estado === "ingresado" && <button type="button" onClick={() => setEgreso({ id: h.id, paciente: h.paciente })} className="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700">Indicar egreso</button>}
              {h.estado === "alta_medica" && <button type="button" onClick={() => setEpi({ id: h.id, paciente: h.paciente })} className="rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-amber-700">Epicrisis</button>}
            </div>
          </div>
        ))}
      </div>
      {egresos.length > 0 && (
        <div className="rounded-2xl border border-slate-200 bg-white p-4">
          <div className="mb-2 text-sm font-bold text-slate-800">Egresos recientes (documentos)</div>
          <div className="space-y-1">
            {egresos.map((x) => (
              <div key={x.id} className="flex flex-wrap items-center justify-between gap-2 text-sm text-slate-700">
                <span><b>{x.paciente}</b> · {x.tipo_etiqueta} · {String(x.alta_en || "").slice(0, 10)}{!x.tiene_epicrisis && <span className="ml-2 rounded-full bg-red-100 px-2 py-0.5 text-xs font-semibold text-red-800">falta epicrisis</span>}</span>
                <button type="button" onClick={() => setEpi({ id: x.id, paciente: x.paciente })} className="rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50">{x.tiene_epicrisis ? "Documentos" : "Elaborar epicrisis"}</button>
              </div>
            ))}
          </div>
        </div>
      )}
      {lab && <LaboratorioModal hospitalizacionId={lab.id} paciente={lab.paciente} onCerrar={() => setLab(null)} onCambio={cargar} />}
      {cons && <ConsentimientosModal hospitalizacionId={cons.id} paciente={cons.paciente} onCerrar={() => setCons(null)} />}
      {meds && <MedicamentosModal hospitalizacionId={meds.id} paciente={meds.paciente} onCerrar={() => setMeds(null)} onCambio={cargar} />}
      {egreso && <IndicarEgresoModal hospitalizacion={egreso.id} paciente={egreso.paciente} onCerrar={() => setEgreso(null)} onHecho={() => { setEgreso(null); cargar(); }} />}
      {epi && <EpicrisisModal hospitalizacionId={epi.id} paciente={epi.paciente} onCerrar={() => setEpi(null)} onCambio={cargar} />}
      {evol && <EvolucionModal hospitalizacionId={evol.id} paciente={evol.paciente} onCerrar={() => setEvol(null)} onCambio={cargar} />}
      {ctrl && <ControlesModal hospitalizacionId={ctrl.id} paciente={ctrl.paciente} onCerrar={() => setCtrl(null)} onCambio={cargar} />}
    </div>
  );
}
