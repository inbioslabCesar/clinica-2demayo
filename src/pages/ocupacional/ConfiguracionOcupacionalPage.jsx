import { useEffect, useState } from "react";
import { guardarConfiguracionOcupacional, obtenerConfiguracionOcupacional } from "../../api/ocupacionalApi";

const MODOS = [
  { value: "libre", titulo: "Libre", texto: "No revisa los exámenes: el médico puede dar la aptitud en cualquier momento." },
  { value: "aviso", titulo: "Aviso (recomendado al empezar)", texto: "Si faltan exámenes obligatorios, el sistema los lista y pide un motivo escrito para continuar. Queda registrado." },
  { value: "estricta", titulo: "Estricta", texto: "Con exámenes obligatorios sin resolver no se puede dar la aptitud ni emitir el certificado." },
];

export default function ConfiguracionOcupacionalPage() {
  const [cfg, setCfg] = useState(null);
  const [reglaDesde, setReglaDesde] = useState("");
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState("");
  const [msg, setMsg] = useState("");

  useEffect(() => {
    obtenerConfiguracionOcupacional()
      .then((d) => {
        setCfg(d.configuracion);
        setReglaDesde(d.regla_desde || "");
      })
      .catch((e) => setError(e.message || "No se pudo cargar la configuración"));
  }, []);

  const guardar = async () => {
    setSaving(true);
    setError("");
    setMsg("");
    try {
      const d = await guardarConfiguracionOcupacional(cfg);
      setCfg(d.configuracion);
      setMsg("Configuración guardada");
    } catch (e) {
      setError(e.message || "No se pudo guardar");
    } finally {
      setSaving(false);
    }
  };

  if (!cfg) return <p className="p-4 text-sm text-slate-600">{error || "Cargando..."}</p>;

  return (
    <div className="max-w-3xl space-y-5">
      <div>
        <h1 className="text-2xl font-bold text-slate-900">Salud Ocupacional - Configuración</h1>
        <p className="mt-1 text-sm text-slate-600">Reglas del módulo. Los cambios se aplican de inmediato.</p>
      </div>
      {error ? <p className="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p> : null}
      {msg ? <p className="rounded border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{msg}</p> : null}

      <section className="rounded border border-slate-200 bg-white p-4">
        <h2 className="text-base font-semibold text-slate-900">Regla de aptitud</h2>
        <p className="mb-3 text-xs text-slate-500">
          Qué hace el sistema cuando se da la aptitud con exámenes obligatorios sin resolver. Rige para órdenes creadas desde {reglaDesde || "la activación"}; las anteriores quedan como histórico.
        </p>
        <div className="space-y-2">
          {MODOS.map((m) => (
            <label key={m.value} className="flex cursor-pointer items-start gap-2 rounded border border-slate-200 p-2 text-sm hover:bg-slate-50">
              <input type="radio" name="regla" className="mt-1" checked={cfg.regla_aptitud === m.value} onChange={() => setCfg((p) => ({ ...p, regla_aptitud: m.value }))} />
              <span><strong>{m.titulo}</strong><br /><span className="text-xs text-slate-600">{m.texto}</span></span>
            </label>
          ))}
        </div>
      </section>

      <section className="rounded border border-slate-200 bg-white p-4">
        <h2 className="text-base font-semibold text-slate-900">Portal de empresas (confidencialidad)</h2>
        <p className="mb-3 text-xs text-slate-500">Qué puede ver y descargar la empresa cliente. Por defecto se mantiene lo que ya existía.</p>
        <label className="mb-2 flex items-start gap-2 text-sm">
          <input type="checkbox" className="mt-1" checked={cfg.portal_mostrar_monto === "1"} onChange={(e) => setCfg((p) => ({ ...p, portal_mostrar_monto: e.target.checked ? "1" : "0" }))} />
          <span>Mostrar el monto de la orden al portal<br /><span className="text-xs text-slate-500">Desmarcado: el portal no recibe el importe.</span></span>
        </label>
        <label className="flex items-start gap-2 text-sm">
          <input type="checkbox" className="mt-1" checked={cfg.portal_descargar_interconsulta === "1"} onChange={(e) => setCfg((p) => ({ ...p, portal_descargar_interconsulta: e.target.checked ? "1" : "0" }))} />
          <span>Permitir descargar el documento clínico de interconsulta<br /><span className="text-xs text-slate-500">Desmarcado: la empresa solo ve el estado, no el documento (contiene datos clínicos).</span></span>
        </label>
      </section>

      <section className="rounded border border-slate-200 bg-white p-4">
        <h2 className="text-base font-semibold text-slate-900">Trabajadores</h2>
        <p className="mb-3 text-xs text-slate-500">Dónde se guarda la identidad de los trabajadores.</p>
        <label className="flex items-start gap-2 text-sm">
          <input type="checkbox" className="mt-1" checked={cfg.trabajadores_aislados === "1"} onChange={(e) => setCfg((p) => ({ ...p, trabajadores_aislados: e.target.checked ? "1" : "0" }))} />
          <span>Trabajadores aislados de los pacientes de la clínica<br /><span className="text-xs text-slate-500">Activado: los trabajadores nuevos se registran solo en Salud Ocupacional (nombres, apellidos, sexo y fecha de nacimiento) y no aparecen entre los pacientes de la clínica. Los trabajadores ya registrados siguen funcionando; para aislarlos también, ejecute el script de migración.</span></span>
        </label>
      </section>

      <button type="button" className="rounded bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50" onClick={guardar} disabled={saving}>
        {saving ? "Guardando..." : "Guardar configuración"}
      </button>
    </div>
  );
}
