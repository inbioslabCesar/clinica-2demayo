import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { cargarTablero, enviarAccion, saldosAntesDelAlta } from "../../api/hospitalizacionApi";
import IngresoModal from "./IngresoModal";
import CuentaModal from "./CuentaModal";
import ControlesModal from "./ControlesModal";
import EvolucionModal from "./EvolucionModal";
import IndicarEgresoModal from "./IndicarEgresoModal";
import EpicrisisModal from "./EpicrisisModal";
import MedicamentosModal from "./MedicamentosModal";
import NotasEnfermeriaModal from "./NotasEnfermeriaModal";
import ConsentimientosModal from "./ConsentimientosModal";
import AccesosModal from "./AccesosModal";
import LaboratorioModal from "./LaboratorioModal";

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
  const [controlesDe, setControlesDe] = useState(null);
  const [evolucionDe, setEvolucionDe] = useState(null);
  const [egresoDe, setEgresoDe] = useState(null);
  const [epicrisisDe, setEpicrisisDe] = useState(null);
  const [medsDe, setMedsDe] = useState(null);
  const [notasDe, setNotasDe] = useState(null);
  const [consDe, setConsDe] = useState(null);
  const [accesosDe, setAccesosDe] = useState(null);
  const [labDe, setLabDe] = useState(null);

  const cargar = useCallback(() => {
    cargarTablero().then((d) => { setDatos(d); setError(""); }).catch((e) => setError(e.message));
  }, []);
  useEffect(() => { cargar(); }, [cargar]);

  const ejecutar = async (cuerpo, exito) => {
    try { await enviarAccion(cuerpo); Swal.fire({ toast: true, position: "top-end", icon: "success", title: exito, showConfirmButton: false, timer: 1800 }); cargar(); }
    catch (e) { Swal.fire("No se pudo", e.message, "error"); }
  };

  // Alta efectiva (la ejecuta enfermería/recepción con la orden del médico). Los saldos pendientes no bloquean: se muestran y se confirman.
  const ejecutarAlta = async (hospId, paciente, directo = false) => {
    let saldos = null;
    try { saldos = await saldosAntesDelAlta(hospId); } catch { /* el servidor volverá a validar */ }
    let html = "";
    if (saldos?.hay_pendientes) {
      html = `<div style="text-align:left;font-size:14px"><b>Revise los saldos pendientes:</b><br/>` +
        (saldos.cargos_sin_cotizar > 0 ? `• Cargos de la cuenta sin cotizar: S/ ${Number(saldos.cargos_sin_cotizar).toFixed(2)}<br/>` : "") +
        (saldos.cotizaciones_impagas || []).map((c) => `• Cotización #${c.id}${c.origen === "laboratorio" ? " (laboratorio pedido en la hospitalización)" : ""}: saldo S/ ${Number(c.saldo).toFixed(2)}`).join("<br/>") +
        `<br/><br/>El alta no se bloquea, pero quedará constancia de que se dio con saldo pendiente.</div>`;
    }
    const r = await Swal.fire({ title: `Ejecutar el alta de ${paciente}`, html: html || "No hay saldos pendientes.", icon: saldos?.hay_pendientes ? "warning" : "question", input: "text", inputPlaceholder: "Observación (opcional)", showCancelButton: true, confirmButtonText: saldos?.hay_pendientes ? "Dar el alta con saldo" : "Dar el alta", cancelButtonText: "Cancelar" });
    if (!r.isConfirmed) return;
    await ejecutar({ accion: "alta", hospitalizacion_id: hospId, observacion: r.value || "", confirmar_saldos: true, directo }, "Alta registrada");
    if (datos.puede_cobrar) setCuentaId(hospId);
  };

  const registrarFuga = async (cama) => {
    const r = await Swal.fire({ title: `Registrar fuga de ${cama.hospitalizacion.paciente}`, text: "No hay orden médica: describa las circunstancias. Se libera la cama.", input: "text", inputPlaceholder: "Circunstancias (obligatorio)", showCancelButton: true, confirmButtonText: "Registrar fuga", cancelButtonText: "Cancelar", inputValidator: (v) => (!v?.trim() ? "Describa las circunstancias" : undefined) });
    if (r.isConfirmed) ejecutar({ accion: "registrar_fuga", hospitalizacion_id: cama.hospitalizacion.id, observacion: r.value }, "Fuga registrada");
  };

  const asignarCama = async (ind) => {
    const libres = datos.camas.filter((c) => c.activa && !c.ocupada);
    if (libres.length === 0) { Swal.fire("Sin camas libres", "No hay ninguna cama libre para asignar.", "info"); return; }
    const sugerida = libres.filter((c) => ind.tipo_cama_sugerido && c.tipo.toLowerCase() === ind.tipo_cama_sugerido.toLowerCase());
    const opciones = Object.fromEntries([...sugerida, ...libres.filter((c) => !sugerida.includes(c))].map((c) => [c.id, `${c.codigo}${c.nombre ? ` · ${c.nombre}` : ""} — ${c.tipo}${c.area ? ` (${c.area})` : ""}${sugerida.includes(c) ? " ★ tipo sugerido" : ""}`]));
    const r = await Swal.fire({ title: `Asignar cama a ${ind.paciente}`, text: ind.tipo_cama_sugerido ? `El médico sugirió cama: ${ind.tipo_cama_sugerido}` : undefined, input: "select", inputOptions: opciones, inputPlaceholder: "Cama", showCancelButton: true, confirmButtonText: "Ingresar", cancelButtonText: "Cancelar" });
    if (r.isConfirmed && r.value) ejecutar({ accion: "asignar_cama", hospitalizacion_id: ind.id, cama_id: Number(r.value) }, "Paciente ingresado");
  };

  const cancelarIndicacion = async (ind) => {
    const r = await Swal.fire({ title: "¿Anular la indicación?", text: `${ind.paciente} ya no aparecerá en «Por ingresar».`, icon: "warning", showCancelButton: true, confirmButtonText: "Anular indicación", cancelButtonText: "Volver" });
    if (r.isConfirmed) ejecutar({ accion: "cancelar_indicacion", hospitalizacion_id: ind.id }, "Indicación anulada");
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
      {datos.por_ingresar?.length > 0 && (
        <div className="rounded-2xl border border-rose-200 bg-rose-50 p-4">
          <div className="mb-2 text-sm font-bold text-rose-900">Por ingresar (indicadas por el médico)</div>
          <div className="space-y-2">
            {datos.por_ingresar.map((i) => (
              <div key={i.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white px-3 py-2 text-sm text-slate-700">
                <div>
                  <span className={`mr-2 rounded-full px-2 py-0.5 text-xs font-bold ${i.prioridad === "emergencia" ? "bg-red-600 text-white" : i.prioridad === "urgente" ? "bg-amber-500 text-white" : "bg-slate-200 text-slate-700"}`}>{i.prioridad}</span>
                  <b>{i.paciente}</b> · DNI {i.dni || "-"}
                  <div className="text-xs text-slate-500">{i.operacion ? <span className="font-semibold text-rose-700">🩺 Operación: {i.operacion}{i.fecha_prevista ? ` · ${String(i.fecha_prevista).slice(8, 10)}/${String(i.fecha_prevista).slice(5, 7)}/${String(i.fecha_prevista).slice(0, 4)}` : ""}</span> : null}{i.operacion ? " · " : ""}{i.operacion ? null : (i.diagnostico || i.motivo)}{i.tipo_cama_sugerido ? ` · cama sugerida: ${i.tipo_cama_sugerido}` : ""}{i.medico ? ` · Dr(a). ${i.medico}` : ""}</div>
                </div>
                {datos.puede_operar && (
                  <div className="flex gap-2">
                    <button type="button" onClick={() => asignarCama(i)} className="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">Asignar cama</button>
                    <button type="button" onClick={() => cancelarIndicacion(i)} className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Anular</button>
                  </div>
                )}
              </div>
            ))}
          </div>
        </div>
      )}
      {datos.altas_por_ejecutar?.length > 0 && (
        <div className="rounded-2xl border border-amber-300 bg-amber-50 p-4">
          <div className="mb-2 text-sm font-bold text-amber-900">Altas médicas por ejecutar</div>
          <div className="space-y-2">
            {datos.altas_por_ejecutar.map((a) => (
              <div key={a.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white px-3 py-2 text-sm text-slate-700">
                <div><b>{a.paciente}</b> · cama {a.cama} · <span className="font-semibold">{a.tipo_etiqueta}</span><div className="text-xs text-slate-500">{a.destino ? `Destino: ${a.destino} · ` : ""}Egreso: {a.diagnostico}{a.indicaciones ? ` · ${a.indicaciones}` : ""}</div></div>
                {datos.puede_operar && <button type="button" onClick={() => ejecutarAlta(a.id, a.paciente)} className="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700">Ejecutar alta</button>}
              </div>
            ))}
          </div>
        </div>
      )}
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
                {c.hospitalizacion.estado === "alta_medica" && <div className="rounded-lg bg-amber-100 px-2 py-1 text-xs font-semibold text-amber-900">{c.hospitalizacion.tipo_egreso && c.hospitalizacion.tipo_egreso !== "alta" ? `${String(c.hospitalizacion.tipo_egreso).replace("_", " ")} indicado` : "Alta médica indicada"} · falta ejecutarlo</div>}
                {c.hospitalizacion.diagnostico && <div className="text-xs text-slate-600">Dx: {c.hospitalizacion.diagnostico}</div>}
                {c.hospitalizacion.operacion && <div className="text-xs font-semibold text-rose-700">🩺 Operación: {c.hospitalizacion.operacion}</div>}
                {c.hospitalizacion.estado === "ingresado" && c.hospitalizacion.sin_evolucion_hoy && <div className="rounded-lg bg-red-50 px-2 py-1 text-xs font-semibold text-red-700">Sin evolución médica hoy</div>}
                {c.hospitalizacion.lab_muestras_pendientes > 0 && <div className="rounded-lg bg-cyan-50 px-2 py-1 text-xs font-semibold text-cyan-800">🧪 {c.hospitalizacion.lab_muestras_pendientes} muestra(s) de laboratorio por tomar</div>}
                {c.hospitalizacion.consentimientos_pendientes > 0 && <div className="rounded-lg bg-amber-50 px-2 py-1 text-xs font-semibold text-amber-800">📝 {c.hospitalizacion.consentimientos_pendientes} consentimiento(s) sin firma</div>}
                {c.hospitalizacion.meds_atrasadas > 0 && <div className="rounded-lg bg-red-50 px-2 py-1 text-xs font-semibold text-red-700">💊 {c.hospitalizacion.meds_atrasadas} dosis atrasada(s)</div>}
                {c.hospitalizacion.control && (
                  <div className={`rounded-lg px-2 py-1 text-xs font-semibold ${c.hospitalizacion.control.atrasado ? "bg-red-100 text-red-800" : "bg-sky-50 text-sky-800"}`}>
                    {c.hospitalizacion.control.atrasado ? "⏰ Control atrasado" : "Próximo control"}{c.hospitalizacion.control.proximo ? ` · ${String(c.hospitalizacion.control.proximo).slice(11, 16)}` : ""}{c.hospitalizacion.dieta ? ` · Dieta: ${c.hospitalizacion.dieta}` : ""}
                  </div>
                )}
                <div className="flex flex-wrap gap-2 pt-2">
                  {datos.ve_clinico && <button type="button" onClick={() => setEvolucionDe({ id: c.hospitalizacion.id, paciente: c.hospitalizacion.paciente })} className="rounded-lg border border-indigo-300 bg-white px-3 py-1.5 text-xs font-semibold text-indigo-800 hover:bg-indigo-50">Evolución</button>}
                  {datos.ve_clinico && <button type="button" onClick={() => setMedsDe({ id: c.hospitalizacion.id, paciente: c.hospitalizacion.paciente })} className="rounded-lg border border-emerald-300 bg-emerald-50 px-3 py-1.5 text-xs font-semibold text-emerald-800 hover:bg-emerald-100">Medicamentos</button>}
                  {datos.ve_clinico && <button type="button" onClick={() => setNotasDe({ id: c.hospitalizacion.id, paciente: c.hospitalizacion.paciente })} className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Notas enf.</button>}
                  {datos.ve_clinico && <button type="button" onClick={() => setControlesDe({ id: c.hospitalizacion.id, paciente: c.hospitalizacion.paciente })} className="rounded-lg border border-sky-300 bg-sky-50 px-3 py-1.5 text-xs font-semibold text-sky-800 hover:bg-sky-100">Controles</button>}
                  {datos.ve_clinico && <button type="button" onClick={() => setLabDe({ id: c.hospitalizacion.id, paciente: c.hospitalizacion.paciente })} className="rounded-lg border border-cyan-300 bg-cyan-50 px-3 py-1.5 text-xs font-semibold text-cyan-800 hover:bg-cyan-100">Laboratorio</button>}
                  {datos.ve_clinico && <button type="button" onClick={() => setConsDe({ id: c.hospitalizacion.id, paciente: c.hospitalizacion.paciente, operacion: c.hospitalizacion.operacion })} className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-900 hover:bg-amber-100">Consentimientos</button>}
                  {datos.es_admin && <button type="button" onClick={() => setAccesosDe({ id: c.hospitalizacion.id, paciente: c.hospitalizacion.paciente })} className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-50" title="Quién abrió la historia">Accesos</button>}
                  {datos.puede_operar && <button type="button" onClick={() => setCuentaId(c.hospitalizacion.id)} className="rounded-lg border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-xs font-semibold text-indigo-800 hover:bg-indigo-100">Cuenta</button>}
                  {datos.puede_operar && <button type="button" onClick={() => trasladar(c)} className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Trasladar</button>}
                  {datos.puede_indicar && c.hospitalizacion.estado === "ingresado" && <button type="button" onClick={() => setEgresoDe({ id: c.hospitalizacion.id, paciente: c.hospitalizacion.paciente })} className="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700">Indicar egreso</button>}
                  {datos.puede_fuga && c.hospitalizacion.estado === "ingresado" && <button type="button" onClick={() => registrarFuga(c)} className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700 hover:bg-slate-50">Fuga</button>}
                  {c.hospitalizacion.estado === "alta_medica" && datos.puede_indicar && <button type="button" onClick={() => setEpicrisisDe({ id: c.hospitalizacion.id, paciente: c.hospitalizacion.paciente })} className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-900 hover:bg-amber-100">Epicrisis</button>}
                  {datos.puede_operar && c.hospitalizacion.estado === "alta_medica" && <button type="button" onClick={() => ejecutarAlta(c.hospitalizacion.id, c.hospitalizacion.paciente)} className="rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-rose-700">Ejecutar alta</button>}
                  {datos.es_admin && c.hospitalizacion.estado === "ingresado" && <button type="button" onClick={() => ejecutarAlta(c.hospitalizacion.id, c.hospitalizacion.paciente, true)} className="rounded-lg border border-rose-300 bg-white px-3 py-1.5 text-xs font-semibold text-rose-700 hover:bg-rose-50" title="Excepción del administrador: alta sin orden del médico">Alta directa</button>}
                </div>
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
      {labDe && <LaboratorioModal hospitalizacionId={labDe.id} paciente={labDe.paciente} onCerrar={() => setLabDe(null)} onCambio={cargar} />}
      {consDe && <ConsentimientosModal hospitalizacionId={consDe.id} paciente={consDe.paciente} procedimientoSugerido={consDe.operacion} onCerrar={() => setConsDe(null)} onCambio={cargar} />}
      {accesosDe && <AccesosModal hospitalizacionId={accesosDe.id} paciente={accesosDe.paciente} onCerrar={() => setAccesosDe(null)} />}
      {medsDe && <MedicamentosModal hospitalizacionId={medsDe.id} paciente={medsDe.paciente} onCerrar={() => setMedsDe(null)} onCambio={cargar} />}
      {notasDe && <NotasEnfermeriaModal hospitalizacionId={notasDe.id} paciente={notasDe.paciente} onCerrar={() => setNotasDe(null)} />}
      {egresoDe && <IndicarEgresoModal hospitalizacion={egresoDe.id} paciente={egresoDe.paciente} onCerrar={() => setEgresoDe(null)} onHecho={() => { setEgresoDe(null); cargar(); }} />}
      {epicrisisDe && <EpicrisisModal hospitalizacionId={epicrisisDe.id} paciente={epicrisisDe.paciente} onCerrar={() => setEpicrisisDe(null)} onCambio={cargar} />}
      {evolucionDe && <EvolucionModal hospitalizacionId={evolucionDe.id} paciente={evolucionDe.paciente} onCerrar={() => setEvolucionDe(null)} onCambio={cargar} />}
      {controlesDe && <ControlesModal hospitalizacionId={controlesDe.id} paciente={controlesDe.paciente} onCerrar={() => setControlesDe(null)} onCambio={cargar} />}
      {cuentaId > 0 && <CuentaModal hospitalizacionId={cuentaId} puedeCobrar={Boolean(datos.puede_cobrar)} onCerrar={() => setCuentaId(0)} onCambio={cargar} />}
      {ingresando && <IngresoModal cama={ingresando} medicos={datos.medicos} onCerrar={() => setIngresando(null)} onHecho={() => { setIngresando(null); cargar(); }} />}
    </div>
  );
}
