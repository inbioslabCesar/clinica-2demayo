import { useCallback, useEffect, useState } from "react";
import { listarVigenciasOcupacionales, registrarAvisoVigenciaOcupacional } from "../../api/ocupacionalApi";

const FILTROS = [
  ["alerta", "Por vencer y vencidos"],
  ["vencido", "Solo vencidos"],
  ["por_vencer", "Solo por vencer"],
  ["vigente", "Vigentes"],
  ["todos", "Todos"],
];

const ESTILO_ESTADO = {
  vencido: "border-red-200 bg-red-50 text-red-700",
  por_vencer: "border-amber-200 bg-amber-50 text-amber-800",
  vigente: "border-emerald-200 bg-emerald-50 text-emerald-700",
};

function fechaLegible(valor) {
  const m = String(valor || "").match(/^(\d{4})-(\d{2})-(\d{2})/);
  return m ? `${m[3]}/${m[2]}/${m[1]}` : String(valor || "");
}

function textoDias(fila) {
  if (fila.dias_restantes < 0) return `venció hace ${Math.abs(fila.dias_restantes)} d`;
  if (fila.dias_restantes === 0) return "vence hoy";
  return `faltan ${fila.dias_restantes} d`;
}

export default function VigenciasOcupacionalesPage() {
  const [filtro, setFiltro] = useState("alerta");
  const [q, setQ] = useState("");
  const [filas, setFilas] = useState([]);
  const [meta, setMeta] = useState({});
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState("");
  const [msg, setMsg] = useState("");

  const cargar = useCallback(async () => {
    setLoading(true);
    setError("");
    try {
      const r = await listarVigenciasOcupacionales({ estado: filtro, q });
      setFilas(r.data);
      setMeta(r.meta);
    } catch (e) {
      setError(e.message || "No se pudo cargar las vigencias");
    } finally {
      setLoading(false);
    }
  }, [filtro, q]);

  useEffect(() => {
    const t = setTimeout(cargar, 250);
    return () => clearTimeout(t);
  }, [cargar]);

  const avisar = async (fila) => {
    if (!fila.url_whatsapp) return;
    window.open(fila.url_whatsapp, "_blank", "noopener,noreferrer");
    if (meta.avisos_habilitados) {
      try {
        await registrarAvisoVigenciaOcupacional({ ordenId: fila.orden_id, destino: fila.telefono_destino, mensaje: fila.mensaje });
        setMsg(`Aviso registrado para ${fila.trabajador || "el trabajador"}`);
        await cargar();
      } catch (e) {
        setError(e.message || "El aviso se abrió pero no se pudo registrar");
      }
    }
  };

  return (
    <div className="space-y-4">
      <div>
        <h1 className="text-2xl font-bold text-slate-900">Salud Ocupacional - Vigencias y avisos</h1>
        <p className="mt-1 text-sm text-slate-600">
          Evaluaciones que vencen a los {meta.vigencia_meses || 12} meses; se avisa a la empresa {meta.aviso_dias_antes || 30} días antes. Retiro no aplica.
          Si no hay botón de WhatsApp, la empresa no tiene un teléfono válido (se registra en Empresas).
        </p>
      </div>
      <div className="flex flex-wrap items-center gap-2">
        <select className="rounded border border-slate-300 px-2 py-1.5 text-sm" value={filtro} onChange={(e) => setFiltro(e.target.value)}>
          {FILTROS.map(([v, t]) => <option key={v} value={v}>{t}</option>)}
        </select>
        <input className="min-w-64 rounded border border-slate-300 px-2 py-1.5 text-sm" placeholder="Buscar trabajador, empresa o documento" value={q} onChange={(e) => setQ(e.target.value)} />
        {meta.resumen ? (
          <span className="text-xs text-slate-600">Vencidos: <strong>{meta.resumen.vencido}</strong> · Por vencer: <strong>{meta.resumen.por_vencer}</strong></span>
        ) : null}
      </div>
      {error ? <p className="rounded border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700">{error}</p> : null}
      {msg ? <p className="rounded border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-700">{msg}</p> : null}
      {!meta.avisos_habilitados && meta.avisos_habilitados !== undefined ? (
        <p className="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">El registro de avisos aún no está habilitado en esta base (falta la migración); los avisos se pueden enviar pero no quedan registrados.</p>
      ) : null}
      <div className="overflow-x-auto rounded border border-slate-200 bg-white">
        <table className="w-full min-w-[900px] text-xs">
          <thead className="bg-slate-50 text-left text-slate-600">
            <tr>
              <th className="p-2">Trabajador</th><th className="p-2">Empresa</th><th className="p-2">Evaluación</th><th className="p-2">Aptitud</th>
              <th className="p-2">Vence</th><th className="p-2">Estado</th><th className="p-2">Último aviso</th><th className="p-2">Aviso</th>
            </tr>
          </thead>
          <tbody>
            {filas.map((f) => (
              <tr key={f.orden_id} className="border-t border-slate-100">
                <td className="p-2"><p className="font-semibold text-slate-900">{f.trabajador || "-"}</p><p className="text-slate-500">{f.documento_numero} · {f.puesto_trabajo}</p></td>
                <td className="p-2">{f.empresa}</td>
                <td className="p-2">{f.tipo}<br /><span className="text-slate-500">{fechaLegible(f.fecha_evaluacion)}</span></td>
                <td className="p-2">{String(f.aptitud_final || "").replace(/_/g, " ")}</td>
                <td className="p-2">{fechaLegible(f.vence)}</td>
                <td className="p-2"><span className={`rounded border px-1.5 py-0.5 font-semibold ${ESTILO_ESTADO[f.estado] || ""}`}>{textoDias(f)}</span></td>
                <td className="p-2">{f.ultimo_aviso ? fechaLegible(f.ultimo_aviso) : "-"}</td>
                <td className="p-2">
                  {f.url_whatsapp ? (
                    <button type="button" className="rounded border border-emerald-400 bg-emerald-50 px-2 py-1 font-semibold text-emerald-800 hover:bg-emerald-100" onClick={() => avisar(f)} title={f.mensaje}>Avisar por WhatsApp</button>
                  ) : <span className="text-slate-400">Sin teléfono</span>}
                </td>
              </tr>
            ))}
            {!loading && filas.length === 0 ? <tr><td colSpan={8} className="p-4 text-center text-slate-500">No hay evaluaciones en este filtro.</td></tr> : null}
          </tbody>
        </table>
      </div>
    </div>
  );
}
