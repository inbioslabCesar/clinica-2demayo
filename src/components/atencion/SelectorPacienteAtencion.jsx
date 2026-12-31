import { useEffect, useRef, useState } from "react";
import { useNavigate } from "react-router-dom";
import AvatarPaciente from "../paciente/AvatarPaciente";
import { authFetch } from "../../utils/apiClient";
import { nombreCompletoPaciente } from "../../utils/nombrePaciente";

// "¿Para quién?": busca al paciente (DNI, historia clínica o nombre) y lo entrega; o sigue "sin datos" (solo cotización) o registra uno nuevo.
// No decide qué se hace después: quien lo abre recibe la elección en onElegir / onSinDatos.
export default function SelectorPacienteAtencion({ titulo = "¿Para quién es la atención?", onElegir, onSinDatos, onCerrar, permitirSinDatos = true }) {
  const navigate = useNavigate();
  const [consulta, setConsulta] = useState("");
  const [estado, setEstado] = useState("idle"); // idle | buscando | listo
  const [resultados, setResultados] = useState([]);
  const [nombreReferencial, setNombreReferencial] = useState("");
  const abortRef = useRef(null);

  const tipoBusqueda = (v) => {
    const t = String(v || "").trim();
    if (/^HC\d+$/i.test(t)) return "historia";
    if (/^\d{8}$/.test(t)) return "dni";
    return "nombre";
  };

  useEffect(() => {
    const q = consulta.trim();
    if (q.length < 2) { setEstado("idle"); setResultados([]); return undefined; }
    const espera = window.setTimeout(async () => {
      abortRef.current?.abort();
      const controller = new AbortController();
      abortRef.current = controller;
      setEstado("buscando");
      try {
        const res = await authFetch("api_pacientes_buscar.php", {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          signal: controller.signal,
          body: JSON.stringify({ tipo: tipoBusqueda(q), valor: q }),
        });
        const data = await res.json();
        setResultados(Array.isArray(data?.pacientes) ? data.pacientes.slice(0, 8) : []);
        setEstado("listo");
      } catch (e) {
        if (e?.name !== "AbortError") { setResultados([]); setEstado("listo"); }
      }
    }, 350);
    return () => window.clearTimeout(espera);
  }, [consulta]);

  useEffect(() => {
    const onKey = (e) => { if (e.key === "Escape") onCerrar?.(); };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [onCerrar]);

  const registrarNuevo = () => {
    const q = consulta.trim();
    onCerrar?.();
    navigate("/pacientes", { state: { prefillDni: /^\d{6,12}$/.test(q) ? q : "", openModal: true } });
  };

  return (
    <div className="fixed inset-0 z-[60] flex items-end justify-center bg-slate-900/50 sm:items-center sm:p-4" role="dialog" aria-modal="true" aria-label={titulo} onClick={onCerrar}>
      <div className="flex max-h-[92vh] w-full flex-col overflow-hidden rounded-t-3xl bg-slate-50 shadow-2xl sm:max-w-xl sm:rounded-3xl" onClick={(e) => e.stopPropagation()}>
        <div className="flex items-center justify-between border-b border-slate-200 bg-white px-5 py-3">
          <h2 className="text-xl font-bold text-slate-900">{titulo}</h2>
          <button type="button" onClick={onCerrar} className="rounded-full px-3 py-1 text-sm font-semibold text-slate-500 hover:bg-slate-100" aria-label="Cerrar">✕ Cerrar</button>
        </div>
        <div className="flex-1 space-y-3 overflow-y-auto px-5 py-4">
          <input
            type="search"
            value={consulta}
            onChange={(e) => setConsulta(e.target.value)}
            placeholder="DNI, N° de historia clínica (HC…) o nombre"
            className="w-full rounded-xl border border-slate-300 bg-white px-3 py-3 text-base"
            autoFocus
          />
          {estado === "buscando" && <div className="text-sm text-slate-500">Buscando…</div>}
          {estado === "listo" && resultados.length === 0 && (
            <div className="rounded-xl bg-amber-50 p-3 text-sm text-amber-900">No se encontró a "{consulta.trim()}". Puedes registrarlo como paciente nuevo.</div>
          )}
          <div className="space-y-2">
            {resultados.map((p) => (
              <button key={p.id} type="button" onClick={() => onElegir?.(p)} className="flex w-full items-center gap-3 rounded-2xl border border-slate-300 bg-white px-4 py-3 text-left hover:border-slate-400 hover:bg-slate-50">
                <AvatarPaciente pacienteId={p.id} nombre={p.nombre} apellido={p.apellido} tamano={44} />
                <span className="min-w-0 flex-1">
                  <span className="block truncate text-base font-semibold text-slate-900">{nombreCompletoPaciente(p)}</span>
                  <span className="block truncate text-xs text-slate-500">DNI {p.dni || "-"} · HC {p.historia_clinica || "-"}</span>
                </span>
              </button>
            ))}
          </div>
          <button type="button" onClick={registrarNuevo} className="w-full rounded-xl border border-emerald-300 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800 hover:bg-emerald-100">➕ Paciente nuevo (registrar)</button>
          {permitirSinDatos && onSinDatos && (
            <div className="space-y-2 rounded-xl border border-slate-200 bg-white p-3">
              <div className="text-sm font-semibold text-slate-700">Sin datos (solo cotización)</div>
              <input type="text" value={nombreReferencial} onChange={(e) => setNombreReferencial(e.target.value)} placeholder="Nombre referencial (opcional)" className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm" />
              <button type="button" onClick={() => onSinDatos(nombreReferencial.trim())} className="w-full rounded-lg bg-slate-800 px-4 py-2.5 text-sm font-semibold text-white hover:bg-slate-900">Cotizar sin datos</button>
            </div>
          )}
        </div>
      </div>
    </div>
  );
}
