import { useEffect, useState } from "react";
import { authFetch } from "../../../utils/apiClient";
import { estadoParametro, fechaCorta, filasVisibles, resumenDia, textoReferencia } from "./contextoClinicoUtils";

function FilaParametro({ f }) {
  const est = estadoParametro(f.estado);
  const anormal = f.estado === "alto" || f.estado === "bajo";
  return (
    <tr className={`border-t border-slate-100 ${anormal ? "bg-red-50/60" : ""}`}>
      <td className="py-1.5 pr-2 align-top text-slate-800">
        {f.nombre}
        {f.validado === false && <span className="ml-1 rounded bg-amber-100 px-1 text-[10px] font-semibold text-amber-800" title="Resultado cargado pero aún sin validar">preliminar</span>}
      </td>
      <td className={`py-1.5 pr-2 align-top font-semibold ${anormal ? "text-red-700" : "text-slate-900"}`}>{f.valor}</td>
      <td className="py-1.5 pr-2 align-top text-slate-600">{f.unidad || ""}</td>
      <td className="py-1.5 pr-2 align-top text-slate-600" title={f.referencias?.length ? f.referencias.join(" · ") : undefined}>{textoReferencia(f)}</td>
      <td className="py-1.5 align-top">
        {est.texto && <span className={`rounded px-1.5 py-0.5 text-[11px] ${est.clases}`}>{est.texto}</span>}
      </td>
    </tr>
  );
}

export function BloqueExamen({ examen, soloFuera }) {
  const filas = filasVisibles(examen.filas, soloFuera);
  const sinResultados = examen.estado === "sin_resultados";
  return (
    <section className="rounded-xl border border-slate-200 bg-white">
      <header className="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50 px-3 py-2">
        <h4 className="text-sm font-bold text-slate-800">{examen.nombre}</h4>
        <span className="text-[11px] text-slate-500">
          {sinResultados ? "Sin resultados registrados" : `${examen.total_con_resultado} de ${examen.total_definidos} con resultado`}
          {examen.estado === "parcial" && <span className="ml-1 rounded bg-amber-100 px-1 text-amber-800">parcial</span>}
          {examen.fuera_de_rango > 0 && <span className="ml-1 rounded bg-red-100 px-1 text-red-800">{examen.fuera_de_rango} fuera de rango</span>}
        </span>
      </header>
      {!sinResultados && (
        <div className="overflow-x-auto px-3 pb-2">
          {filas.length === 0 ? (
            <p className="py-2 text-xs text-slate-500">{soloFuera ? "Nada fuera de rango en este examen." : "Sin filas para mostrar."}</p>
          ) : (
            <table className="w-full text-xs">
              <thead>
                <tr className="text-left text-slate-500">
                  <th className="py-1 pr-2 font-medium">Parámetro</th><th className="py-1 pr-2 font-medium">Resultado</th><th className="py-1 pr-2 font-medium">Unidad</th><th className="py-1 pr-2 font-medium">Referencia</th><th className="py-1 font-medium">Estado</th>
                </tr>
              </thead>
              <tbody>
                {filas.map((f, i) => {
                  if (f.tipo === "titulo") return <tr key={i}><td colSpan={5} className="pt-3 pb-1 text-[11px] font-bold uppercase tracking-wide text-slate-700">{f.nombre}</td></tr>;
                  if (f.tipo === "subtitulo") return <tr key={i}><td colSpan={5} className="pt-2 pb-0.5 text-xs font-semibold text-slate-600">{f.nombre}</td></tr>;
                  if (f.tipo === "texto") {
                    return (
                      <tr key={i} className="border-t border-slate-100">
                        <td className="py-1.5 pr-2 align-top text-slate-800">{f.nombre}{f.validado === false && <span className="ml-1 rounded bg-amber-100 px-1 text-[10px] font-semibold text-amber-800">preliminar</span>}</td>
                        <td colSpan={4} className="py-1.5 whitespace-pre-wrap break-words text-slate-900">{f.valor}</td>
                      </tr>
                    );
                  }
                  return <FilaParametro key={i} f={f} />;
                })}
              </tbody>
            </table>
          )}
        </div>
      )}
    </section>
  );
}

/** Ventana con TODOS los parámetros de los exámenes de laboratorio del paciente en un día. */
export default function DetalleLaboratorioDia({ pacienteId, dia, onCerrar }) {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");
  const [soloFuera, setSoloFuera] = useState(false);

  useEffect(() => {
    let activo = true;
    setDatos(null);
    setError("");
    authFetch(`api_contexto_clinico.php?accion=laboratorio_dia&paciente_id=${pacienteId}&fecha=${dia}`)
      .then((r) => r.json())
      .then((d) => {
        if (!activo) return;
        if (!d?.success) throw new Error(d?.error || "No se pudo cargar el detalle");
        setDatos(d);
      })
      .catch((e) => activo && setError(e.message || "Error de red"));
    return () => { activo = false; };
  }, [pacienteId, dia]);

  useEffect(() => {
    const alTecla = (e) => { if (e.key === "Escape") onCerrar(); };
    window.addEventListener("keydown", alTecla);
    return () => window.removeEventListener("keydown", alTecla);
  }, [onCerrar]);

  return (
    <div className="fixed inset-0 z-[60] flex items-start justify-center overflow-y-auto bg-black/50 p-3 sm:p-6" role="dialog" aria-modal="true" aria-label={`Resultados de laboratorio del ${fechaCorta(dia)}`} onClick={(e) => { if (e.target === e.currentTarget) onCerrar(); }}>
      <div className="w-full max-w-4xl rounded-2xl bg-slate-50 shadow-2xl">
        <div className="sticky top-0 z-10 flex flex-wrap items-center justify-between gap-2 rounded-t-2xl border-b border-slate-200 bg-white px-4 py-3">
          <div>
            <h3 className="text-base font-bold text-slate-900">Laboratorio — {fechaCorta(dia)}</h3>
            {datos && <p className="text-xs text-slate-600">{resumenDia(datos.resumen)}</p>}
          </div>
          <div className="flex items-center gap-3">
            <label className="flex items-center gap-1 text-xs text-slate-700">
              <input type="checkbox" checked={soloFuera} onChange={(e) => setSoloFuera(e.target.checked)} />
              Solo fuera de rango
            </label>
            <button type="button" onClick={onCerrar} className="rounded-full px-2 text-xl leading-none text-slate-500 hover:bg-slate-100" aria-label="Cerrar">×</button>
          </div>
        </div>

        <div className="space-y-4 p-4">
          {!datos && !error && <p className="text-sm text-slate-500">Cargando…</p>}
          {error && <p className="text-sm text-red-600">{error}</p>}
          {datos && datos.ordenes.length === 0 && <p className="text-sm text-slate-500">No hay exámenes de laboratorio para este día.</p>}
          {datos?.ordenes.map((o) => (
            <div key={o.orden_id} className="space-y-2">
              <p className="text-[11px] text-slate-500">
                Orden #{o.orden_id}
                {o.solicito ? ` · Solicitó: ${o.solicito}` : ""}
                {o.firmado_por ? ` · Firmó: ${o.firmado_por}` : ""}
                {o.fecha_resultado ? ` · Resultado: ${o.fecha_resultado.slice(11, 16)}` : ""}
              </p>
              {o.examenes.map((e, i) => <BloqueExamen key={`${o.orden_id}-${e.id || i}`} examen={e} soloFuera={soloFuera} />)}
            </div>
          ))}
          {datos?.resumen?.sin_referencia > 0 && (
            <p className="rounded-lg bg-amber-50 p-2 text-[11px] text-amber-900">
              Algunos parámetros no se marcan como normales o anormales porque no se pudo determinar su referencia (por ejemplo, el paciente no tiene edad registrada). Se muestran las referencias posibles.
            </p>
          )}
        </div>
      </div>
    </div>
  );
}
