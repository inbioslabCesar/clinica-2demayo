import { useEffect, useMemo, useState } from "react";
import { useNavigate } from "react-router-dom";
import { authFetch } from "../../utils/apiClient";

const CANALES = [
  ["whatsapp", "WhatsApp"], ["llamada", "Llamada"], ["presencial", "Presencial"],
  ["instagram", "Instagram"], ["facebook", "Facebook"], ["referido", "Referido"], ["otro", "Otro"],
];

function ymd(d) {
  return d.toLocaleDateString("en-CA");
}

function mas(dias) {
  const d = new Date();
  d.setDate(d.getDate() + dias);
  return ymd(d);
}

/**
 * Reserva rápida de consulta: paciente -> médico -> día y hora libre -> canal, y pasa al formulario de reserva ya lleno
 * (el cobro, la cobertura de contratos y la validación de agenda siguen siendo los del flujo de siempre).
 */
export default function ReservaRapida({ onClose, volverA = "/agenda-del-dia" }) {
  const navigate = useNavigate();
  const [busqueda, setBusqueda] = useState("");
  const [resultados, setResultados] = useState([]);
  const [paciente, setPaciente] = useState(null);
  const [medicos, setMedicos] = useState([]);
  const [medicoId, setMedicoId] = useState("");
  const [fecha, setFecha] = useState(mas(0));
  const [horas, setHoras] = useState([]);
  const [hora, setHora] = useState("");
  const [cargandoHoras, setCargandoHoras] = useState(false);
  const [canal, setCanal] = useState("whatsapp");

  useEffect(() => {
    authFetch("api_medicos.php", { cache: "no-store" })
      .then((r) => r.json())
      .then((j) => setMedicos(Array.isArray(j?.medicos) ? j.medicos : []))
      .catch(() => setMedicos([]));
  }, []);

  useEffect(() => {
    const q = busqueda.trim();
    if (paciente || q.length < 3) { setResultados([]); return undefined; }
    const t = window.setTimeout(() => {
      authFetch(`api_pacientes.php?busqueda=${encodeURIComponent(q)}&limit=8`, { cache: "no-store" })
        .then((r) => r.json())
        .then((j) => setResultados(Array.isArray(j?.pacientes) ? j.pacientes : []))
        .catch(() => setResultados([]));
    }, 250);
    return () => window.clearTimeout(t);
  }, [busqueda, paciente]);

  useEffect(() => {
    setHora("");
    if (!medicoId || !fecha) { setHoras([]); return undefined; }
    const controller = new AbortController();
    setCargandoHoras(true);
    authFetch(`api_horarios_disponibles.php?medico_id=${medicoId}&fecha=${fecha}`, { cache: "no-store", signal: controller.signal })
      .then((r) => r.json())
      .then((j) => {
        const libres = (j?.horarios_disponibles || []).map((h) => String(h?.hora || h?.hora_db || h).slice(0, 5)).filter(Boolean);
        setHoras(Array.from(new Set(libres)));
      })
      .catch(() => setHoras([]))
      .finally(() => setCargandoHoras(false));
    return () => controller.abort();
  }, [medicoId, fecha]);

  const listo = Boolean(paciente && medicoId && fecha && hora);
  const nombreMedico = useMemo(() => {
    const m = medicos.find((x) => String(x.id) === String(medicoId));
    return m ? `${m.nombre || ""} ${m.apellido || ""}`.trim() : "";
  }, [medicos, medicoId]);

  const continuar = () => {
    if (!listo) return;
    const params = new URLSearchParams({
      paciente_id: String(paciente.id), medico_id: String(medicoId), fecha, hora, canal, back_to: volverA,
    });
    onClose?.();
    navigate(`/agendar-consulta?${params.toString()}`);
  };

  return (
    <div className="fixed inset-0 z-50 flex items-start justify-center overflow-auto bg-black/40 p-4" onClick={onClose}>
      <div className="mt-10 w-full max-w-2xl rounded-xl bg-white p-5 shadow-xl" onClick={(e) => e.stopPropagation()}>
        <div className="mb-3 flex items-center justify-between">
          <h3 className="text-xl font-bold text-gray-800">Reservar cita rápido</h3>
          <button type="button" onClick={onClose} className="rounded px-2 text-xl text-gray-500 hover:bg-gray-100">×</button>
        </div>

        <div className="mb-4">
          <div className="mb-1 text-xs font-semibold text-gray-600">1 · Paciente</div>
          {paciente ? (
            <div className="flex items-center justify-between rounded border border-emerald-300 bg-emerald-50 px-3 py-2 text-sm">
              <span><b>{paciente.nombre} {paciente.apellido}</b> · DNI {paciente.dni || "—"}</span>
              <button type="button" className="text-xs text-gray-600 underline" onClick={() => { setPaciente(null); setBusqueda(""); }}>cambiar</button>
            </div>
          ) : (
            <>
              <input autoFocus value={busqueda} onChange={(e) => setBusqueda(e.target.value)} placeholder="DNI, nombre o N° de historia clínica (mín. 3 caracteres)" className="w-full rounded border px-3 py-2 text-sm" />
              {resultados.length > 0 && (
                <div className="mt-1 max-h-48 overflow-auto rounded border">
                  {resultados.map((p) => (
                    <button type="button" key={p.id} onClick={() => setPaciente(p)} className="block w-full border-b px-3 py-2 text-left text-sm last:border-b-0 hover:bg-indigo-50">
                      <b>{p.nombre} {p.apellido}</b> <span className="text-xs text-gray-500">DNI {p.dni || "—"} · HC {p.historia_clinica || "—"}</span>
                    </button>
                  ))}
                </div>
              )}
              {busqueda.trim().length >= 3 && resultados.length === 0 && (
                <div className="mt-1 text-xs text-gray-500">Sin resultados. ¿Es un paciente nuevo? <button type="button" className="text-indigo-700 underline" onClick={() => { onClose?.(); navigate("/pacientes"); }}>Registrarlo en Pacientes</button></div>
              )}
            </>
          )}
        </div>

        <div className="mb-4 grid grid-cols-1 gap-3 md:grid-cols-2">
          <label className="text-sm">
            <span className="mb-1 block text-xs font-semibold text-gray-600">2 · Médico</span>
            <select value={medicoId} onChange={(e) => setMedicoId(e.target.value)} className="w-full rounded border px-3 py-2">
              <option value="">Elegir médico…</option>
              {medicos.map((m) => <option key={m.id} value={m.id}>{`${m.nombre || ""} ${m.apellido || ""}`.trim()}{m.especialidad ? ` · ${m.especialidad}` : ""}</option>)}
            </select>
          </label>
          <div className="text-sm">
            <span className="mb-1 block text-xs font-semibold text-gray-600">3 · Día</span>
            <div className="flex flex-wrap items-center gap-1">
              {[["Hoy", 0], ["Mañana", 1], ["+2", 2], ["+7", 7]].map(([t, d]) => (
                <button type="button" key={t} onClick={() => setFecha(mas(d))} className={`rounded-full border px-2.5 py-1 text-xs font-semibold ${fecha === mas(d) ? "border-indigo-600 bg-indigo-600 text-white" : "bg-white hover:bg-gray-50"}`}>{t}</button>
              ))}
              <input type="date" value={fecha} onChange={(e) => e.target.value && setFecha(e.target.value)} className="rounded border px-2 py-1 text-xs" />
            </div>
          </div>
        </div>

        <div className="mb-4">
          <div className="mb-1 text-xs font-semibold text-gray-600">4 · Hora {horas.length > 0 && medicoId ? "(consulta programada)" : ""} {nombreMedico && <span className="font-normal text-gray-500">de {nombreMedico}</span>}</div>
          {!medicoId ? <div className="text-xs text-gray-400">Elige un médico para ver sus horas libres.</div>
            : cargandoHoras ? <div className="text-xs text-gray-500">Cargando horas…</div>
            : horas.length === 0 ? (
              <div className="rounded border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                {fecha === mas(0)
                  ? <>El médico no tiene turnos libres hoy. Escribe la hora: se registrará como <b>consulta espontánea</b> (requiere tu caja abierta).</>
                  : fecha > mas(0)
                    ? <>El médico no tiene turnos libres ese día. Escribe la hora: se registrará como <b>reservada sin turno</b>.</>
                    : <>Esa fecha ya pasó.</>}
              </div>
            ) : (
              <div className="flex max-h-28 flex-wrap gap-1 overflow-auto">
                {horas.map((h) => <button type="button" key={h} onClick={() => setHora(h)} className={`rounded border px-2 py-1 text-xs font-semibold ${hora === h ? "border-emerald-600 bg-emerald-600 text-white" : "bg-white hover:bg-gray-50"}`}>{h}</button>)}
              </div>
            )}
          {medicoId && !cargandoHoras && (
            <label className="mt-2 flex items-center gap-2 text-xs text-gray-600">
              {horas.length > 0 ? "¿Otra hora?" : "Hora:"}
              <input type="time" value={hora} onChange={(e) => setHora(e.target.value)} className="rounded border px-2 py-1 text-sm" />
            </label>
          )}
        </div>

        <div className="mb-5">
          <div className="mb-1 text-xs font-semibold text-gray-600">5 · ¿Por dónde pidió la cita?</div>
          <div className="flex flex-wrap gap-1">
            {CANALES.map(([v, t]) => <button type="button" key={v} onClick={() => setCanal(v)} className={`rounded-full border px-3 py-1 text-xs font-semibold ${canal === v ? "border-indigo-600 bg-indigo-600 text-white" : "bg-white hover:bg-gray-50"}`}>{t}</button>)}
          </div>
        </div>

        <div className="flex items-center justify-between">
          <span className="text-xs text-gray-500">Siguiente paso: confirmar y cobrar o cotizar.</span>
          <button type="button" disabled={!listo} onClick={continuar} className="rounded bg-emerald-600 px-5 py-2 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">Continuar →</button>
        </div>
      </div>
    </div>
  );
}
