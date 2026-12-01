import { useCallback, useEffect, useMemo, useState } from "react";
import Swal from "sweetalert2";
import { BASE_URL } from "../../config/config";
import { authFetch } from "../../utils/apiClient";

const TIPOS = [
  { value: "consulta", label: "Consultas" },
  { value: "ecografia", label: "Ecografías" },
  { value: "rayosx", label: "Rayos X" },
  { value: "procedimientos", label: "Procedimientos" },
  { value: "operacion", label: "Operaciones" },
];

const MODOS = [
  { value: "monto_fijo_clinica", label: "Deja a la clínica un monto fijo (S/) y el resto es del médico" },
  { value: "monto_fijo_medico", label: "El médico recibe un monto fijo (S/)" },
  { value: "porcentaje_medico", label: "El médico recibe un porcentaje (%)" },
];

const etiquetaModo = (r) => {
  if (r.modo === "monto_fijo_clinica") return `Clínica S/ ${Number(r.valor).toFixed(2)} · resto médico`;
  if (r.modo === "monto_fijo_medico") return `Médico S/ ${Number(r.valor).toFixed(2)}`;
  return `Médico ${Number(r.valor).toFixed(2)}%`;
};

const EMPTY = { alcance: "general", servicio_tipo: "ecografia", tarifa_id: "", modo: "monto_fijo_clinica", valor: "" };

/**
 * Reglas de reparto médico/clínica de un médico (solo aplica a médicos pagados por acto médico).
 * Se guardan al instante, independientes del botón "Actualizar Médico".
 * Prioridad al cobrar: servicio específico > tipo de servicio > todos los servicios > reparto por defecto de la tarifa.
 */
export default function ReglasRepartoMedico({ medicoId }) {
  const [reglas, setReglas] = useState([]);
  const [tarifas, setTarifas] = useState([]);
  const [cargando, setCargando] = useState(false);
  const [form, setForm] = useState(EMPTY);

  const cargar = useCallback(async () => {
    if (!medicoId) return;
    setCargando(true);
    try {
      const res = await authFetch(`${BASE_URL}api_medico_reglas_reparto.php?medico_id=${medicoId}`, { credentials: "include" });
      const data = await res.json();
      setReglas(data?.success ? data.reglas || [] : []);
    } catch {
      setReglas([]);
    } finally {
      setCargando(false);
    }
  }, [medicoId]);

  useEffect(() => { cargar(); }, [cargar]);

  useEffect(() => {
    authFetch(`${BASE_URL}api_tarifas.php`, { credentials: "include" })
      .then((r) => r.json())
      .then((d) => {
        const permitidos = new Set(["consulta", "ecografia", "rayosx", "procedimiento", "procedimientos", "operacion"]);
        setTarifas((d?.tarifas || []).filter((t) => permitidos.has(t.servicio_tipo) && !(Number(t.medico_id || 0) > 0) && Number(t.activo ?? 1) === 1));
      })
      .catch(() => setTarifas([]));
  }, []);

  const tarifasDelTipo = useMemo(() => {
    const tipo = form.servicio_tipo === "procedimientos" ? ["procedimiento", "procedimientos"] : [form.servicio_tipo];
    return tarifas.filter((t) => tipo.includes(t.servicio_tipo));
  }, [tarifas, form.servicio_tipo]);

  const guardar = async () => {
    const valor = Number(form.valor);
    if (!(valor >= 0) || form.valor === "") {
      Swal.fire("Atención", "Ingresa el valor del reparto.", "info");
      return;
    }
    if (form.alcance === "tarifa" && !form.tarifa_id) {
      Swal.fire("Atención", "Selecciona el servicio.", "info");
      return;
    }
    const body = {
      medico_id: medicoId,
      modo: form.modo,
      valor,
      tarifa_id: form.alcance === "tarifa" ? Number(form.tarifa_id) : 0,
      servicio_tipo: form.alcance === "tipo" ? form.servicio_tipo : "",
    };
    const res = await authFetch(`${BASE_URL}api_medico_reglas_reparto.php`, {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(body),
    });
    const data = await res.json().catch(() => ({}));
    if (!data?.success) {
      Swal.fire("No se pudo guardar", data?.error || "Error al guardar la regla", "error");
      return;
    }
    setForm((f) => ({ ...EMPTY, alcance: f.alcance, servicio_tipo: f.servicio_tipo, modo: f.modo }));
    cargar();
  };

  const eliminar = async (regla) => {
    const ok = await Swal.fire({ title: "¿Eliminar regla?", text: "El reparto volverá a la configuración de la tarifa.", icon: "question", showCancelButton: true, confirmButtonText: "Eliminar", cancelButtonText: "Cancelar" });
    if (!ok.isConfirmed) return;
    await authFetch(`${BASE_URL}api_medico_reglas_reparto.php?id=${regla.id}`, { method: "DELETE", credentials: "include" });
    cargar();
  };

  const alcanceTexto = (r) => {
    if (r.tarifa_id > 0) return r.tarifa_descripcion || `Servicio #${r.tarifa_id}`;
    if (r.servicio_tipo) return `Todas las ${(TIPOS.find((t) => t.value === r.servicio_tipo)?.label || r.servicio_tipo).toLowerCase()}`;
    return "Todos los servicios";
  };

  const noEnter = (e) => { if (e.key === "Enter") e.preventDefault(); };
  const campo = "border border-gray-300 rounded-lg px-3 py-2 text-sm bg-white focus:outline-none focus:ring-2 focus:ring-emerald-500/50";

  return (
    <div className="space-y-3 rounded-xl border border-emerald-200 bg-emerald-50/50 p-4">
      <div>
        <h5 className="text-sm font-semibold text-gray-800">Reparto por servicio (pago por acto médico)</h5>
        <p className="text-xs text-gray-600">
          Define una vez cuánto deja este médico a la clínica. Se aplica sobre la tarifa general del servicio, sin crear una tarifa por médico.
          Prioridad: servicio específico, luego tipo de servicio, luego todos los servicios.
        </p>
      </div>

      <div className="grid grid-cols-1 md:grid-cols-2 gap-2" onKeyDown={noEnter}>
        <select className={campo} value={form.alcance} onChange={(e) => setForm({ ...form, alcance: e.target.value, tarifa_id: "" })}>
          <option value="general">Todos los servicios</option>
          <option value="tipo">Un tipo de servicio</option>
          <option value="tarifa">Un servicio específico</option>
        </select>

        {form.alcance !== "general" && (
          <select className={campo} value={form.servicio_tipo} onChange={(e) => setForm({ ...form, servicio_tipo: e.target.value, tarifa_id: "" })}>
            {TIPOS.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
          </select>
        )}

        {form.alcance === "tarifa" && (
          <select className={`${campo} md:col-span-2`} value={form.tarifa_id} onChange={(e) => setForm({ ...form, tarifa_id: e.target.value })}>
            <option value="">Seleccionar servicio…</option>
            {tarifasDelTipo.map((t) => <option key={t.id} value={t.id}>{t.descripcion || t.nombre} (S/ {Number(t.precio_particular || 0).toFixed(2)})</option>)}
          </select>
        )}

        <select className={`${campo} md:col-span-2`} value={form.modo} onChange={(e) => setForm({ ...form, modo: e.target.value })}>
          {MODOS.map((m) => <option key={m.value} value={m.value}>{m.label}</option>)}
        </select>

        <input
          type="number" min="0" step="0.01" className={campo}
          placeholder={form.modo === "porcentaje_medico" ? "Porcentaje (ej. 60)" : "Monto en S/ (ej. 30)"}
          value={form.valor} onChange={(e) => setForm({ ...form, valor: e.target.value })}
        />
        <button type="button" onClick={guardar} className="px-4 py-2 rounded-lg bg-emerald-600 text-white text-sm font-semibold hover:bg-emerald-700">
          Guardar regla
        </button>
      </div>

      {cargando ? (
        <div className="text-xs text-gray-500">Cargando reglas…</div>
      ) : reglas.length === 0 ? (
        <div className="text-xs text-gray-500">Sin reglas: se usa el reparto configurado en cada tarifa.</div>
      ) : (
        <ul className="divide-y divide-emerald-100 rounded-lg border border-emerald-100 bg-white">
          {reglas.map((r) => (
            <li key={r.id} className="flex items-center justify-between gap-3 px-3 py-2 text-sm">
              <span className="font-medium text-gray-800">{alcanceTexto(r)}</span>
              <span className="text-gray-600">{etiquetaModo(r)}</span>
              <button type="button" onClick={() => eliminar(r)} className="text-xs text-red-600 hover:underline">Quitar</button>
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}
