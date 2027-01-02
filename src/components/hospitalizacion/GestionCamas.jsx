import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { cargarTablero, enviarAccion } from "../../api/hospitalizacionApi";

const VACIA = { id: 0, codigo: "", nombre: "", area: "", tipo: "general", precio_dia: "", activa: true };
const CAMPO = "w-full rounded-lg border border-slate-300 px-3 py-2 text-sm";

/** Configuración de camas (solo administrador): agregar, editar, activar o desactivar. La clínica puede crecer agregando más. */
export default function GestionCamas() {
  const [camas, setCamas] = useState(null);
  const [form, setForm] = useState(VACIA);
  const [guardando, setGuardando] = useState(false);

  const cargar = useCallback(() => { cargarTablero().then((d) => setCamas(d.camas)).catch((e) => Swal.fire("Error", e.message, "error")); }, []);
  useEffect(() => { cargar(); }, [cargar]);

  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.type === "checkbox" ? e.target.checked : e.target.value }));

  const guardar = async (e) => {
    e.preventDefault();
    setGuardando(true);
    try {
      await enviarAccion({ accion: "guardar_cama", ...form, precio_dia: form.precio_dia === "" ? 0 : Number(form.precio_dia) });
      setForm(VACIA);
      cargar();
    } catch (err) { Swal.fire("No se pudo guardar", err.message, "error"); }
    setGuardando(false);
  };

  const alternar = async (c) => {
    try { await enviarAccion({ accion: "guardar_cama", id: c.id, codigo: c.codigo, nombre: c.nombre, area: c.area, tipo: c.tipo, precio_dia: c.precio_dia, activa: !c.activa }); cargar(); }
    catch (err) { Swal.fire("No se pudo", err.message, "error"); }
  };

  return (
    <div className="space-y-4">
      <form onSubmit={guardar} className="grid gap-2 rounded-2xl border border-slate-200 bg-white p-4 sm:grid-cols-6">
        <input className={`${CAMPO} sm:col-span-1`} placeholder="Código *" value={form.codigo} onChange={set("codigo")} maxLength={20} required />
        <input className={`${CAMPO} sm:col-span-2`} placeholder="Nombre (opcional)" value={form.nombre} onChange={set("nombre")} maxLength={80} />
        <input className={CAMPO} placeholder="Área / piso" value={form.area} onChange={set("area")} maxLength={60} />
        <input className={CAMPO} placeholder="Tipo (general, UCI…)" value={form.tipo} onChange={set("tipo")} maxLength={40} />
        <input className={CAMPO} placeholder="S/ por día" type="number" min="0" step="0.01" value={form.precio_dia} onChange={set("precio_dia")} />
        <div className="flex gap-2 sm:col-span-6">
          <button type="submit" disabled={guardando} className="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{form.id ? "Guardar cambios" : "Agregar cama"}</button>
          {form.id > 0 && <button type="button" onClick={() => setForm(VACIA)} className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar edición</button>}
        </div>
      </form>
      {camas === null ? <div className="text-sm text-slate-500">Cargando…</div> : (
        <div className="overflow-x-auto rounded-2xl border border-slate-200 bg-white">
          <table className="min-w-full text-sm">
            <thead className="bg-slate-100 text-left text-xs font-semibold uppercase text-slate-600">
              <tr><th className="px-4 py-2">Código</th><th className="px-4 py-2">Nombre</th><th className="px-4 py-2">Área</th><th className="px-4 py-2">Tipo</th><th className="px-4 py-2 text-right">S/ día</th><th className="px-4 py-2">Estado</th><th className="px-4 py-2 text-right">Acciones</th></tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {camas.length === 0 && <tr><td colSpan={7} className="px-4 py-5 text-center text-slate-500">Todavía no hay camas. Agrega la primera arriba.</td></tr>}
              {camas.map((c) => (
                <tr key={c.id} className={c.activa ? "" : "opacity-50"}>
                  <td className="px-4 py-2 font-semibold">{c.codigo}</td><td className="px-4 py-2">{c.nombre}</td><td className="px-4 py-2">{c.area}</td><td className="px-4 py-2">{c.tipo}</td>
                  <td className="px-4 py-2 text-right">{Number(c.precio_dia).toFixed(2)}</td>
                  <td className="px-4 py-2">{c.ocupada ? "Ocupada" : c.activa ? "Activa" : "Desactivada"}</td>
                  <td className="space-x-2 px-4 py-2 text-right">
                    <button type="button" className="text-xs font-semibold text-indigo-700 underline" onClick={() => { setForm({ id: c.id, codigo: c.codigo, nombre: c.nombre, area: c.area, tipo: c.tipo, precio_dia: c.precio_dia, activa: c.activa }); window.scrollTo({ top: 0, behavior: "smooth" }); }}>Editar</button>
                    <button type="button" className="text-xs font-semibold text-slate-700 underline" onClick={() => alternar(c)}>{c.activa ? "Desactivar" : "Activar"}</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}
