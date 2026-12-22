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
        <label className="mt-2 flex items-start gap-2 text-sm">
          <input type="checkbox" className="mt-1" checked={cfg.portal_certificado_retiro_conclusiones === "1"} onChange={(e) => setCfg((p) => ({ ...p, portal_certificado_retiro_conclusiones: e.target.checked ? "1" : "0" }))} />
          <span>Mostrar diagnósticos y recomendaciones en el certificado de retiro del portal<br /><span className="text-xs text-slate-500">Desmarcado (recomendado): la empresa recibe el certificado de retiro sin datos clínicos; el trabajador recibe el completo.</span></span>
        </label>
      </section>

      <section className="rounded border border-slate-200 bg-white p-4">
        <h2 className="text-base font-semibold text-slate-900">Vigencia y avisos</h2>
        <p className="mb-3 text-xs text-slate-500">Una evaluación vence a los N meses de su fecha. El sistema lista a quienes están por vencer o vencidos para avisar por WhatsApp.</p>
        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
          <label className="text-sm">Vigencia de la evaluación (meses)
            <input type="number" min="1" max="60" className="mt-1 w-full rounded border border-slate-300 px-2 py-1.5" value={cfg.vigencia_meses ?? "12"} onChange={(e) => setCfg((p) => ({ ...p, vigencia_meses: e.target.value }))} />
          </label>
          <label className="text-sm">Avisar cuando falten (días)
            <input type="number" min="1" max="180" className="mt-1 w-full rounded border border-slate-300 px-2 py-1.5" value={cfg.aviso_dias_antes ?? "30"} onChange={(e) => setCfg((p) => ({ ...p, aviso_dias_antes: e.target.value }))} />
          </label>
        </div>
        <label className="mt-3 block text-sm">Mensaje de WhatsApp (opcional, máx. 250 caracteres)
          <textarea rows={3} maxLength={250} className="mt-1 w-full rounded border border-slate-300 px-2 py-1.5 text-xs" placeholder="Estimado(a) {contacto}: la evaluación ocupacional de {trabajador} ({tipo}) {estado_texto} el {fecha}. Para programar su reevaluación comuníquese con {clinica}." value={cfg.aviso_plantilla ?? ""} onChange={(e) => setCfg((p) => ({ ...p, aviso_plantilla: e.target.value }))} />
          <span className="text-[11px] text-slate-500">Variables: {"{contacto} {trabajador} {empresa} {tipo} {estado_texto} {fecha} {dias} {clinica}"}. Vacío = mensaje por defecto.</span>
        </label>
      </section>

      <section className="rounded border border-slate-200 bg-white p-4">
        <h2 className="text-base font-semibold text-slate-900">Documentos legales de apoyo</h2>
        <p className="mb-3 text-xs text-slate-500">Declaración jurada y consentimiento, autorización de firma y huella, y exoneración de RX. Usan el nombre de la clínica y esta ciudad. Los textos legales deben ser validados por el médico o la administración.</p>
        <label className="mb-4 block text-sm">Ciudad que se imprime junto a la fecha
          <input className="mt-1 w-full max-w-xs rounded border border-slate-300 px-2 py-1.5" maxLength={60} placeholder="Ej.: Pucallpa" value={cfg.documentos_ciudad ?? ""} onChange={(e) => setCfg((p) => ({ ...p, documentos_ciudad: e.target.value }))} />
        </label>
        <label className="mb-4 flex items-start gap-2 text-sm">
          <input type="checkbox" className="mt-1" checked={cfg.documentos_vih_hcg === "1"} onChange={(e) => setCfg((p) => ({ ...p, documentos_vih_hcg: e.target.checked ? "1" : "0" }))} />
          <span>Ofrecer los consentimientos de VIH y hCG beta<br /><span className="text-xs text-slate-500">Actívelo solo si la clínica realiza esas pruebas.</span></span>
        </label>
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
