import { useEffect, useState } from "react";
import { authFetch } from "../../utils/apiClient";
import useHospitalizacionOperaciones from "../../hooks/useHospitalizacionOperaciones";
import HospitalizarOperacion from "../hospitalizacion/HospitalizarOperacion";

const ESTADO_ATENCION = { pendiente: "Pendiente", en_proceso: "En proceso", atendido: "Realizada", no_realizado: "No realizada" };
const CLASE_ATENCION = { atendido: "bg-emerald-100 text-emerald-800", en_proceso: "bg-amber-100 text-amber-800", no_realizado: "bg-rose-100 text-rose-700" };

function fechaHora(it) {
  const f = String(it.fecha_programada || it.fecha_consulta || it.fecha_cotizacion || "").slice(0, 10);
  const h = String(it.hora_programada || it.hora_consulta || "").slice(0, 5);
  if (!f) return "Sin fecha";
  const [a, m, d] = f.split("-");
  return `${d}/${m}/${a}${h ? ` · ${h}` : ""}`;
}

/** Operaciones cotizadas del paciente (solo lectura) para el médico que las tiene asignadas. */
export default function OperacionesPacienteHC({ pacienteId, medicoId = 0 }) {
  const [items, setItems] = useState(null);
  const [error, setError] = useState("");
  const { activo: hospActivo, estados: hospEstados, puedeIndicar: hospPuede, recargar: recargarHosp } = useHospitalizacionOperaciones((items || []).map((it) => it.detalle_id));

  useEffect(() => {
    if (!(Number(pacienteId) > 0)) { setItems([]); return undefined; }
    let cancelado = false;
    const params = new URLSearchParams({ tipo_servicio: "operacion", paciente_id: String(pacienteId), estado_panel: "todas", vista: "todos", filtro_pago_panel: "todas", limit: "50" });
    if (Number(medicoId) > 0) params.set("medico_id", String(medicoId));
    authFetch(`api_medico_procedimientos.php?${params}`, { cache: "no-store" })
      .then((r) => r.json())
      .then((j) => { if (cancelado) return; if (!j?.success && /autorizado/i.test(String(j?.error || ""))) { setItems([]); return; } if (!j?.success) throw new Error(j?.error || "No se pudo cargar"); setItems(Array.isArray(j.items) ? j.items : []); })
      .catch((e) => { if (!cancelado) { setError(e?.message || "No se pudo cargar"); setItems([]); } });
    return () => { cancelado = true; };
  }, [pacienteId, medicoId]);

  if (items === null) return <div className="py-4 text-sm text-slate-500">Cargando operaciones…</div>;
  if (error) return <div className="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{error}</div>;
  if (items.length === 0) return <div className="rounded-lg bg-slate-50 p-4 text-sm text-slate-600">Este paciente no tiene operaciones cotizadas con este médico.</div>;

  return (
    <div className="space-y-2">
      {items.map((it) => {
        const est = String(it.estado_atencion || "pendiente");
        const pagado = Number(it.saldo_pendiente || 0) <= 0;
        return (
          <div key={it.detalle_id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-rose-200 bg-rose-50/40 px-4 py-3">
            <div>
              <div className="font-semibold text-slate-900">{it.procedimiento_nombre || "Operación"}</div>
              <div className="text-xs text-slate-500">{fechaHora(it)} · Cotización #{it.cotizacion_id}</div>
              {hospActivo && <div className="mt-1"><HospitalizarOperacion detalleId={Number(it.detalle_id)} nombre={it.procedimiento_nombre} estado={hospEstados[it.detalle_id]} puedeIndicar={hospPuede} onHecho={recargarHosp} /></div>}
            </div>
            <div className="flex gap-2 text-xs font-semibold">
              <span className={`rounded-full px-2 py-0.5 ${pagado ? "bg-emerald-100 text-emerald-800" : "bg-rose-100 text-rose-700"}`}>{pagado ? "Pagada" : `Saldo S/ ${Number(it.saldo_pendiente || 0).toFixed(2)}`}</span>
              <span className={`rounded-full px-2 py-0.5 ${CLASE_ATENCION[est] || "bg-slate-100 text-slate-700"}`}>{ESTADO_ATENCION[est] || est}</span>
            </div>
          </div>
        );
      })}
    </div>
  );
}
