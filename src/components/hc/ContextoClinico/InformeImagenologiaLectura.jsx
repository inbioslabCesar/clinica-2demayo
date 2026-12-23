import { useEffect, useState } from "react";
import { authFetch, resolveAppUrl } from "../../../utils/apiClient";
import { fechaCorta } from "./contextoClinicoUtils";

/** Ventana de solo lectura con el informe de imagenología emitido (de cualquier médico). Cada apertura queda registrada. */
export default function InformeImagenologiaLectura({ pacienteId, informeId, onCerrar }) {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");

  useEffect(() => {
    let activo = true;
    setDatos(null);
    setError("");
    authFetch(`api_contexto_clinico.php?accion=informe_imagen&paciente_id=${pacienteId}&informe_id=${informeId}`)
      .then((r) => r.json())
      .then((d) => {
        if (!activo) return;
        if (!d?.success) throw new Error(d?.error || "No se pudo cargar el informe");
        setDatos(d);
      })
      .catch((e) => activo && setError(e.message || "Error de red"));
    return () => { activo = false; };
  }, [pacienteId, informeId]);

  useEffect(() => {
    const alTecla = (e) => { if (e.key === "Escape") onCerrar(); };
    window.addEventListener("keydown", alTecla);
    return () => window.removeEventListener("keydown", alTecla);
  }, [onCerrar]);

  const urlPdf = resolveAppUrl(`api_contexto_clinico.php?accion=informe_pdf&paciente_id=${pacienteId}&informe_id=${informeId}`);

  return (
    <div className="fixed inset-0 z-[60] flex items-start justify-center overflow-y-auto bg-black/50 p-3 sm:p-6" role="dialog" aria-modal="true" aria-label="Informe de imagenología" onClick={(e) => { if (e.target === e.currentTarget) onCerrar(); }}>
      <div className="w-full max-w-3xl rounded-2xl bg-slate-50 shadow-2xl">
        <div className="sticky top-0 z-10 flex flex-wrap items-center justify-between gap-2 rounded-t-2xl border-b border-slate-200 bg-white px-4 py-3">
          <div>
            <h3 className="text-base font-bold text-slate-900">{datos?.titulo || "Informe de imagenología"}</h3>
            {datos && <p className="text-xs text-slate-600">{fechaCorta(datos.fecha)}{datos.realizo ? ` · ${datos.realizo}` : ""}</p>}
          </div>
          <div className="flex items-center gap-2">
            {datos?.tiene_pdf && (
              <a href={urlPdf} target="_blank" rel="noreferrer" className="rounded-lg border border-blue-300 bg-blue-50 px-3 py-1 text-xs font-semibold text-blue-800 hover:bg-blue-100">
                Abrir PDF emitido
              </a>
            )}
            <button type="button" onClick={onCerrar} className="rounded-lg border border-slate-300 bg-white px-3 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50">Cerrar</button>
          </div>
        </div>
        <div className="space-y-3 p-4">
          {!datos && !error && <p className="text-sm text-slate-500">Cargando…</p>}
          {error && <p className="text-sm text-red-600" role="alert">{error}</p>}
          {datos && datos.secciones.length === 0 && <p className="text-sm text-slate-500">El informe no tiene contenido escrito{datos.tiene_pdf ? "; abre el PDF emitido." : "."}</p>}
          {datos?.secciones.map((s, i) => (
            <section key={i} className="rounded-xl border border-slate-200 bg-white p-3">
              {s.titulo && <h4 className="mb-1 text-sm font-bold text-blue-800">{s.titulo}</h4>}
              <dl className="space-y-1.5">
                {s.campos.map((c, j) => (
                  <div key={j}>
                    {c.label && <dt className="text-[11px] font-semibold uppercase tracking-wide text-slate-500">{c.label}</dt>}
                    <dd className="whitespace-pre-line text-sm text-slate-800">{c.texto}</dd>
                  </div>
                ))}
              </dl>
            </section>
          ))}
        </div>
      </div>
    </div>
  );
}
