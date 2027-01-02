import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { cargarTablero, enviarAccion } from "../../api/hospitalizacionApi";
import IngresoModal from "./IngresoModal";
import CuentaModal from "./CuentaModal";

function fechaHora(v) {
  const m = String(v || "").match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
  return m ? `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}` : "";
}

/** Tablero de camas: libres y ocupadas, con ingreso, traslado y alta. */
export default function TableroCamas() {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");
  const [ingresando, setIngresando] = useState(null);
  const [cuentaId, setCuentaId] = useState(0);

  const cargar = useCallback(() => {
    cargarTablero().then((d) => { setDatos(d); setError(""); }).catch((e) => setError(e.message));
  }, []);
  useEffect(() => { cargar(); }, [cargar]);

  const ejecutar = async (cuerpo, exito) => {
    try { await enviarAccion(cuerpo); Swal.fire({ toast: true, position: "top-end", icon: "success", title: exito, showConfirmButton: false, timer: 1800 }); cargar(); }
    catch (e) { Swal.fire("No se pudo", e.message, "error"); }
  };

  const alta = async (cama) => {
    const r = await Swal.fire({ title: `Alta de ${cama.hospitalizacion.paciente}`, text: `Lleva ${cama.hospitalizacion.dias} día(s). Queda libre la cama ${cama.codigo}.`, input: "text", inputPlaceholder: "Observación (opcional)", showCancelButton: true, confirmButtonText: "Dar de alta", cancelButtonText: "Cancelar" });
    if (r.isConfirmed) { await ejecutar({ accion: "alta", hospitalizacion_id: cama.hospitalizacion.id, observacion: r.value || "" }, "Alta registrada"); if (datos.puede_cobrar) setCuentaId(cama.hospitalizacion.id); }
  };

  const trasladar = async (cama) => {
    const libres = datos.camas.filter((c) => c.activa && !c.ocupada);
    if (libres.length === 0) { Swal.fire("Sin camas libres", "No hay otra cama libre para el traslado.", "info"); return; }
    const opciones = Object.fromEntries(libres.map((c) => [c.id, `${c.codigo}${c.nombre ? ` · ${c.nombre}` : ""}${c.area ? ` (${c.area})` : ""}`]));
    const r = await Swal.fire({ title: `Trasladar a ${cama.hospitalizacion.paciente}`, input: "select", inputOptions: opciones, inputPlaceholder: "Cama destino", showCancelButton: true, confirmButtonText: "Trasladar", cancelButtonText: "Cancelar" });
    if (r.isConfirmed && r.value) ejecutar({ accion: "trasladar", hospitalizacion_id: cama.hospitalizacion.id, cama_id: Number(r.value) }, "Paciente trasladado");
  };

  if (error) return <div className="rounded-xl bg-amber-50 p-4 text-sm text-amber-800">{error}</div>;
  if (!datos) return <div className="py-8 text-center text-sm text-slate-500">Cargando camas…</div>;

  const camas = datos.camas.filter((c) => c.activa);
  const ocupadas = camas.filter((c) => c.ocupada).length;

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-3 text-sm">
        <span className="rounded-full bg-emerald-100 px-3 py-1 font-semibold text-emerald-800">{camas.length - ocupadas} libres</span>
        <span className="rounded-full bg-rose-100 px-3 py-1 font-semibold text-rose-800">{ocupadas} ocupadas</span>
        <button type="button" onClick={cargar} className="ml-auto rounded-lg border border-slate-300 bg-white px-3 py-1.5 font-semibold text-slate-700 hover:bg-slate-50">Actualizar</button>
      </div>
      {camas.length === 0 && (
        <div className="rounded-xl bg-slate-50 p-5 text-sm text-slate-600">Aún no hay camas. {datos.es_admin ? "Créalas en la pestaña «Camas»." : "Pida al administrador que cree las camas."}</div>
      )}
      <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        {camas.map((c) => (
          <div key={c.id} className={`rounded-2xl border p-4 ${c.ocupada ? "border-rose-200 bg-rose-50/50" : "border-emerald-200 bg-emerald-50/50"}`}>
            <div className="flex items-start justify-between gap-2">
              <div>
                <div className="text-lg font-bold text-slate-900">Cama {c.codigo}</div>
                <div className="text-xs text-slate-500">{[c.nombre, c.area, c.tipo].filter(Boolean).join(" · ")}</div>
              </div>
              <span className={`rounded-full px-2 py-0.5 text-xs font-semibold ${c.ocupada ? "bg-rose-100 text-rose-800" : "bg-emerald-100 text-emerald-800"}`}>{c.ocupada ? "Ocupada" : "Libre"}</span>
            </div>
            {c.ocupada ? (
              <div className="mt-3 space-y-1 text-sm text-slate-700">
                <div className="font-semibold text-slate-900">{c.hospitalizacion.paciente}</div>
                <div className="text-xs text-slate-500">DNI {c.hospitalizacion.dni || "-"}{c.hospitalizacion.medico ? ` · Dr(a). ${c.hospitalizacion.medico}` : ""}</div>
                <div className="text-xs text-slate-500">Ingreso {fechaHora(c.hospitalizacion.ingreso_en)} · {c.hospitalizacion.dias} día(s)</div>
                {c.hospitalizacion.motivo && <div className="text-xs text-slate-600">{c.hospitalizacion.motivo}</div>}
                {datos.puede_operar && (
                  <div className="flex flex-wrap gap-2 pt-2">
                    <button type="button" onClick={() => setCuentaId(c.hospitalizacion.id)} className="rounded-lg border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-800 hover:bg-indigo-100">Cuenta</button>
                    <button type="button" onClick={() => trasladar(c)} className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Trasladar</button>
                    <button type="button" onClick={() => alta(c)} className="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700">Dar de alta</button>
                  </div>
                )}
              </div>
            ) : (
              datos.puede_operar && <button type="button" onClick={() => setIngresando(c)} className="mt-3 w-full rounded-lg bg-emerald-600 px-3 py-2 text-sm font-semibold text-white hover:bg-emerald-700">Ingresar paciente</button>
            )}
          </div>
        ))}
      </div>
      {datos.altas_pendientes?.length > 0 && (
        <div className="rounded-2xl border border-amber-200 bg-amber-50 p-4">
          <div className="mb-2 text-sm font-bold text-amber-900">Altas con cuenta pendiente de cobrar</div>
          <div className="space-y-1">
            {datos.altas_pendientes.map((a) => (
              <div key={a.id} className="flex flex-wrap items-center justify-between gap-2 text-sm text-slate-700">
                <span><b>{a.paciente}</b> · cama {a.cama} · pendiente S/ {Number(a.pendiente).toFixed(2)}</span>
                <button type="button" onClick={() => setCuentaId(a.id)} className="rounded-lg bg-amber-600 px-3 py-1 text-xs font-semibold text-white hover:bg-amber-700">Ver cuenta</button>
              </div>
            ))}
          </div>
        </div>
      )}
      {cuentaId > 0 && <CuentaModal hospitalizacionId={cuentaId} puedeCobrar={Boolean(datos.puede_cobrar)} onCerrar={() => setCuentaId(0)} onCambio={cargar} />}
      {ingresando && <IngresoModal cama={ingresando} medicos={datos.medicos} onCerrar={() => setIngresando(null)} onHecho={() => { setIngresando(null); cargar(); }} />}
    </div>
  );
}
