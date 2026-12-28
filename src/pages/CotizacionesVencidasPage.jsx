import { useCallback, useEffect, useState } from "react";
import { useNavigate } from "react-router-dom";
import Swal from "sweetalert2";
import { authFetch } from "../utils/apiClient";

const MOTIVO_LABEL = {
  tiene_movimientos_de_pago: "Tiene movimientos de pago",
  tiene_paquete_o_perfil: "Incluye paquete o perfil",
  consulta_ya_atendida: "La consulta ya se atendió",
  consulta_futura_o_de_hoy: "Consulta de hoy o futura",
  agenda_futura_o_atendida: "Agenda futura o ya atendida",
  laboratorio_con_resultados: "Laboratorio con resultados",
  laboratorio_con_muestra_o_completado: "Laboratorio con muestra tomada",
  imagenologia_con_archivos_o_informe: "Imagenología con archivos o informe",
};

function soles(n) {
  return `S/ ${Number(n || 0).toFixed(2)}`;
}

export default function CotizacionesVencidasPage() {
  const navigate = useNavigate();
  const [cargando, setCargando] = useState(true);
  const [error, setError] = useState("");
  const [data, setData] = useState(null);
  const [diasServicios, setDiasServicios] = useState(0);
  const [diasFarmacia, setDiasFarmacia] = useState(0);
  const [seleccion, setSeleccion] = useState(new Set());
  const [progreso, setProgreso] = useState(null);

  const cargar = useCallback(async () => {
    setCargando(true);
    setError("");
    try {
      const res = await authFetch(`api_cotizaciones_vencidas.php?_t=${Date.now()}`, { cache: "no-store" });
      const json = await res.json();
      if (!json?.success) throw new Error(json?.error || "No se pudo cargar");
      setData(json);
      setDiasServicios(Number(json.config?.dias_servicios || 0));
      setDiasFarmacia(Number(json.config?.dias_farmacia || 0));
      setSeleccion(new Set((json.seguras || []).map((c) => c.id)));
    } catch (err) {
      setError(err?.message || "No se pudo cargar");
    } finally {
      setCargando(false);
    }
  }, []);

  useEffect(() => { cargar(); }, [cargar]);

  const guardarConfig = async () => {
    try {
      const res = await authFetch("api_cotizaciones_vencidas.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ accion: "guardar_config", dias_servicios: Number(diasServicios || 0), dias_farmacia: Number(diasFarmacia || 0) }),
      });
      const json = await res.json();
      if (!json?.success) throw new Error(json?.error || "No se pudo guardar");
      await cargar();
    } catch (err) {
      Swal.fire("Error", err?.message || "No se pudo guardar", "error");
    }
  };

  const anularSeleccionadas = async () => {
    const lista = (data?.seguras || []).filter((c) => seleccion.has(c.id));
    if (lista.length === 0) return;
    const total = lista.reduce((a, c) => a + Number(c.saldo || 0), 0);
    const ok = await Swal.fire({
      title: `Anular ${lista.length} cotizaciones vencidas`,
      html: `Se anularán <b>${lista.length}</b> cotizaciones sin ningún pago (suman <b>${soles(total)}</b>) con el motivo "<i>${data?.motivo || "Vencida sin pago"}</i>".<br/>Cada una se vuelve a verificar antes de anularse. Esta acción no se puede deshacer en bloque.`,
      icon: "warning",
      showCancelButton: true,
      confirmButtonText: "Sí, anular",
      cancelButtonText: "Cancelar",
    });
    if (!ok.isConfirmed) return;
    let hechas = 0;
    let rechazadas = 0;
    for (const c of lista) {
      setProgreso({ actual: hechas + rechazadas + 1, total: lista.length });
      try {
        const res = await authFetch("api_cotizaciones.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: JSON.stringify({ accion: "anular", cotizacion_id: c.id, vencida: true, motivo: `${data?.motivo || "Vencida sin pago"} (${c.dias} días)` }),
        });
        const json = await res.json();
        if (json?.success) hechas += 1; else rechazadas += 1;
      } catch {
        rechazadas += 1;
      }
    }
    setProgreso(null);
    await Swal.fire("Listo", `Anuladas: ${hechas}. No anuladas (ya no cumplían las condiciones): ${rechazadas}.`, hechas > 0 ? "success" : "info");
    cargar();
  };

  const seguras = data?.seguras || [];
  const revisar = data?.revisar || [];
  const apagado = !Number(data?.config?.dias_servicios) && !Number(data?.config?.dias_farmacia);

  return (
    <div className="mx-auto max-w-6xl p-4 md:p-8">
      <div className="rounded-xl border border-gray-200 bg-white p-4 shadow md:p-6">
        <div className="mb-4 flex items-center justify-between gap-3">
          <h2 className="text-2xl font-bold" style={{ color: "var(--color-primary-dark)" }}>Limpieza de cotizaciones viejas sin pago</h2>
          <button type="button" onClick={() => navigate("/cotizaciones")} className="rounded border px-3 py-1.5 text-sm hover:bg-gray-50">← Volver a Atenciones</button>
        </div>
        <p className="mb-4 text-sm text-gray-600">
          Cotizaciones sin ningún pago que ya pasaron los días de espera. Solo se anulan las <b>seguras</b>: sin pagos, sin atención ya realizada,
          sin agenda futura y sin paquetes. Las demás quedan abajo para revisarlas una por una. Empieza apagado (0 días).
        </p>

        <div className="mb-5 grid grid-cols-1 gap-3 rounded-lg border bg-gray-50 p-3 md:grid-cols-3">
          <label className="text-sm">
            Días de espera · servicios (0 = apagado)
            <input type="number" min="0" max="365" value={diasServicios} onChange={(e) => setDiasServicios(e.target.value)} className="mt-1 w-full rounded border px-3 py-2" />
            <span className="text-xs text-gray-500">Sugerido: 30. Mínimo 7.</span>
          </label>
          <label className="text-sm">
            Días de espera · solo farmacia (0 = apagado)
            <input type="number" min="0" max="365" value={diasFarmacia} onChange={(e) => setDiasFarmacia(e.target.value)} className="mt-1 w-full rounded border px-3 py-2" />
            <span className="text-xs text-gray-500">Sugerido: 7. Mínimo 3.</span>
          </label>
          <div className="flex items-end">
            <button type="button" onClick={guardarConfig} className="w-full rounded bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Guardar y ver simulacro</button>
          </div>
        </div>

        {error && <div className="mb-3 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}
        {cargando && <div className="text-sm text-gray-500">Cargando…</div>}

        {!cargando && apagado && (
          <div className="rounded border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800">La limpieza está apagada. Indica los días de espera y guarda para ver el simulacro (no anula nada).</div>
        )}

        {!cargando && !apagado && (
          <>
            <h3 className="mb-2 mt-2 text-lg font-semibold text-emerald-800">Seguras para anular ({seguras.length}) · suman {soles(data?.total_seguras)}</h3>
            {seguras.length === 0 ? (
              <div className="mb-4 text-sm text-gray-500">No hay cotizaciones seguras para anular con estos días.</div>
            ) : (
              <>
                <div className="mb-2 flex flex-wrap items-center gap-3">
                  <label className="text-sm"><input type="checkbox" checked={seleccion.size === seguras.length} onChange={(e) => setSeleccion(e.target.checked ? new Set(seguras.map((c) => c.id)) : new Set())} /> Seleccionar todas</label>
                  <button type="button" disabled={seleccion.size === 0 || Boolean(progreso)} onClick={anularSeleccionadas} className="rounded bg-red-600 px-4 py-1.5 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50">
                    {progreso ? `Anulando ${progreso.actual}/${progreso.total}…` : `Anular ${seleccion.size} seleccionadas`}
                  </button>
                </div>
                <div className="mb-6 max-h-96 overflow-auto rounded border">
                  <table className="w-full text-sm">
                    <thead className="sticky top-0 bg-gray-100 text-left"><tr><th className="p-2"></th><th className="p-2">Cotización</th><th className="p-2">Paciente</th><th className="p-2">Tipo</th><th className="p-2">Días</th><th className="p-2 text-right">Saldo</th></tr></thead>
                    <tbody>
                      {seguras.map((c) => (
                        <tr key={c.id} className="border-t">
                          <td className="p-2"><input type="checkbox" checked={seleccion.has(c.id)} onChange={(e) => { const n = new Set(seleccion); if (e.target.checked) n.add(c.id); else n.delete(c.id); setSeleccion(n); }} /></td>
                          <td className="p-2">#{c.id}</td><td className="p-2">{c.paciente || "—"}</td><td className="p-2">{c.tipo === "farmacia" ? "Farmacia" : "Servicios"}</td><td className="p-2">{c.dias}</td><td className="p-2 text-right">{soles(c.saldo)}</td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </>
            )}

            <h3 className="mb-2 text-lg font-semibold text-amber-800">A revisar, no se anulan solas ({revisar.length})</h3>
            {revisar.length === 0 ? (
              <div className="text-sm text-gray-500">Nada por revisar.</div>
            ) : (
              <div className="max-h-96 overflow-auto rounded border">
                <table className="w-full text-sm">
                  <thead className="sticky top-0 bg-gray-100 text-left"><tr><th className="p-2">Cotización</th><th className="p-2">Paciente</th><th className="p-2">Días</th><th className="p-2 text-right">Saldo</th><th className="p-2">Por qué no es segura</th></tr></thead>
                  <tbody>
                    {revisar.map((c) => (
                      <tr key={c.id} className="border-t">
                        <td className="p-2"><button type="button" className="text-indigo-700 underline" onClick={() => navigate(`/cotizaciones/${c.id}/detalle`)}>#{c.id}</button></td>
                        <td className="p-2">{c.paciente || "—"}</td><td className="p-2">{c.dias}</td><td className="p-2 text-right">{soles(c.saldo)}</td>
                        <td className="p-2 text-xs">{(c.motivos || []).map((m) => MOTIVO_LABEL[m] || m).join(" · ")}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </>
        )}
      </div>
    </div>
  );
}
