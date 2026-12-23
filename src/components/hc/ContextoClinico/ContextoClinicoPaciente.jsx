import { useCallback, useEffect, useMemo, useState } from "react";
import { authFetch } from "../../../utils/apiClient";
import {
  CARDS_DEFAULT,
  ETIQUETA_CARD,
  cargarConfig,
  guardarConfig,
  moverCard,
  alternarCard,
  unirAlertas,
  clasesSeveridad,
  fechaCorta,
  agruparPorDia,
  conReintentos,
} from "./contextoClinicoUtils";
import DetalleLaboratorioDia from "./DetalleLaboratorioDia";
import InformeImagenologiaLectura from "./InformeImagenologiaLectura";

const TIPOS = [
  ["alergia", "Alergia"],
  ["enfermedad_cronica", "Enfermedad crónica"],
  ["medicacion", "Medicación"],
  ["riesgo", "Riesgo"],
  ["otro", "Otro"],
];
const SEVERIDADES = [
  ["critica", "Crítica"],
  ["alta", "Alta"],
  ["media", "Media"],
  ["info", "Informativa"],
];

function Chip({ alerta, onClick }) {
  const c = clasesSeveridad(alerta.severidad);
  return (
    <button
      type="button"
      onClick={onClick}
      title={alerta.detalle ? `${alerta.titulo}: ${alerta.detalle}` : alerta.titulo}
      className={`inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs font-medium ${c.chip}`}
    >
      {alerta.fijada && <span aria-hidden="true">📌</span>}
      <span className="font-semibold">{alerta.titulo}</span>
      {alerta.detalle && <span className="opacity-80 max-w-[12rem] truncate">{alerta.detalle}</span>}
    </button>
  );
}

function TarjetaAlertas({ alertas, readOnly, onFijar, onQuitar, ocupado }) {
  const [texto, setTexto] = useState("");
  const [tipo, setTipo] = useState("alergia");
  const [severidad, setSeveridad] = useState("alta");
  const sugeridas = alertas.filter((a) => !a.fijada && (a.origen === "hc"));
  const fijadas = alertas.filter((a) => a.fijada);
  const automaticas = alertas.filter((a) => !a.fijada && a.origen !== "hc");
  const Fila = ({ a, acciones }) => (
    <li className={`rounded-lg border px-3 py-2 ${clasesSeveridad(a.severidad).caja}`}>
      <div className="flex items-start justify-between gap-2">
        <div className="min-w-0">
          <p className="text-sm font-semibold">{a.fijada ? "📌 " : ""}{a.titulo}</p>
          {a.detalle && <p className="text-xs opacity-90 break-words">{a.detalle}</p>}
          <p className="text-[11px] opacity-70 mt-0.5">
            {a.origen === "signos" ? "Signos vitales" : a.origen === "laboratorio" ? "Laboratorio" : a.origen === "hc" ? "Detectado en una HC anterior" : `Fijada por ${a.creado_por || "el médico"}`}
            {a.fecha ? ` · ${fechaCorta(a.fecha)}` : ""}
          </p>
        </div>
        {acciones}
      </div>
    </li>
  );
  return (
    <div className="space-y-3">
      {alertas.length === 0 && <p className="text-sm text-slate-500">Sin alertas clínicas registradas.</p>}
      {fijadas.length > 0 && (
        <ul className="space-y-2">
          {fijadas.map((a) => (
            <Fila
              key={`f${a.id}`}
              a={a}
              acciones={!readOnly && (
                <button type="button" disabled={ocupado} onClick={() => onQuitar(a)} className="text-xs text-slate-600 underline shrink-0">Resolver</button>
              )}
            />
          ))}
        </ul>
      )}
      {automaticas.length > 0 && (
        <ul className="space-y-2">{automaticas.map((a, i) => <Fila key={`a${i}`} a={a} />)}</ul>
      )}
      {sugeridas.length > 0 && (
        <div>
          <p className="text-xs font-semibold text-slate-600 mb-1">Detectado en HC anteriores (confirma para fijarlo)</p>
          <ul className="space-y-2">
            {sugeridas.map((a, i) => (
              <Fila
                key={`s${i}`}
                a={a}
                acciones={!readOnly && (
                  <button
                    type="button"
                    disabled={ocupado}
                    onClick={() => onFijar({ texto: `${a.titulo}${a.detalle && a.tipo === "alergia" ? `: ${a.detalle}` : ""}`, tipo: a.tipo, severidad: a.severidad })}
                    className="text-xs font-semibold text-blue-700 underline shrink-0"
                  >
                    Fijar
                  </button>
                )}
              />
            ))}
          </ul>
        </div>
      )}
      {!readOnly && (
        <form
          className="rounded-lg border border-dashed border-slate-300 p-2 space-y-2"
          onSubmit={(e) => {
            e.preventDefault();
            if (!texto.trim()) return;
            onFijar({ texto, tipo, severidad }).then((ok) => ok && setTexto(""));
          }}
        >
          <input
            value={texto}
            onChange={(e) => setTexto(e.target.value)}
            maxLength={255}
            placeholder="Fijar una alerta (ej. Alergia a la penicilina)"
            className="w-full rounded border border-slate-300 px-2 py-1 text-sm"
          />
          <div className="flex gap-2">
            <select value={tipo} onChange={(e) => setTipo(e.target.value)} className="flex-1 rounded border border-slate-300 px-1 py-1 text-xs">
              {TIPOS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
            </select>
            <select value={severidad} onChange={(e) => setSeveridad(e.target.value)} className="flex-1 rounded border border-slate-300 px-1 py-1 text-xs">
              {SEVERIDADES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
            </select>
            <button type="submit" disabled={ocupado || !texto.trim()} className="rounded bg-blue-600 px-3 py-1 text-xs font-semibold text-white disabled:opacity-50">Fijar</button>
          </div>
        </form>
      )}
    </div>
  );
}

const ROLES_CAMPO = [["auto", "Automático"], ["alergia", "Alergias"], ["antecedente", "Antecedentes"], ["ignorar", "No usar"]];

function ConfigCampos({ onCambio }) {
  const [campos, setCampos] = useState(null);
  const [error, setError] = useState("");
  const [abierto, setAbierto] = useState(false);
  useEffect(() => {
    if (!abierto || campos) return;
    authFetch("api_contexto_clinico.php?accion=claves")
      .then((r) => r.json())
      .then((d) => (d?.success ? setCampos(d.campos || []) : setError(d?.error || "No se pudo cargar")))
      .catch(() => setError("Error de red"));
  }, [abierto, campos]);
  const cambiar = (clave, rol) => {
    setCampos((cs) => cs.map((c) => (c.clave === clave ? { ...c, rol } : c)));
    authFetch("api_contexto_clinico.php?accion=claves_guardar", {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ claves: { [clave]: rol } }),
    })
      .then((r) => r.json())
      .then((d) => (d?.success ? onCambio() : setError(d?.error || "No se pudo guardar")))
      .catch(() => setError("Error de red"));
  };
  return (
    <div className="mt-3 border-t border-slate-200 pt-2">
      <button type="button" onClick={() => setAbierto((v) => !v)} className="text-xs font-semibold text-slate-700 underline">
        {abierto ? "Ocultar" : "Campos de la HC que generan alertas (toda la clínica)"}
      </button>
      {abierto && (
        <div className="mt-2 space-y-1">
          <p className="text-[11px] text-slate-500">Elige qué campos de tus plantillas son alergias o antecedentes. “Automático” los reconoce por su nombre.</p>
          {error && <p className="text-xs text-red-600">{error}</p>}
          {!campos && !error && <p className="text-xs text-slate-500">Cargando…</p>}
          {campos?.map((c) => (
            <div key={c.clave} className="flex items-center gap-2 text-xs">
              <span className="flex-1 truncate" title={`${c.seccion} / ${c.clave}`}>{c.etiqueta}{c.rol === "auto" && c.automatico ? <em className="ml-1 text-slate-400">({c.automatico})</em> : null}</span>
              <select value={c.rol} onChange={(e) => cambiar(c.clave, e.target.value)} className="rounded border border-slate-300 px-1 py-0.5">
                {ROLES_CAMPO.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
              </select>
            </div>
          ))}
        </div>
      )}
    </div>
  );
}

function TarjetaSignos({ tendencia }) {
  if (!tendencia || tendencia.length === 0) return <p className="text-sm text-slate-500">Sin signos vitales registrados.</p>;
  const filas = [...tendencia].reverse(); // más reciente primero
  const sistolicas = tendencia.map((t) => t.sistolica).filter((n) => Number.isFinite(n));
  const max = Math.max(180, ...sistolicas);
  const min = Math.min(80, ...sistolicas);
  const puntos = sistolicas.map((v, i) => {
    const x = sistolicas.length === 1 ? 50 : (i / (sistolicas.length - 1)) * 100;
    const y = 100 - ((v - min) / (max - min || 1)) * 100;
    return `${x.toFixed(1)},${y.toFixed(1)}`;
  }).join(" ");
  return (
    <div className="space-y-2">
      {sistolicas.length >= 2 && (
        <div>
          <p className="text-[11px] text-slate-500">Tendencia de la presión sistólica</p>
          <svg viewBox="0 0 100 100" preserveAspectRatio="none" className="w-full h-12 bg-slate-50 rounded">
            <line x1="0" x2="100" y1={100 - ((140 - min) / (max - min || 1)) * 100} y2={100 - ((140 - min) / (max - min || 1)) * 100} stroke="#f59e0b" strokeDasharray="3 3" strokeWidth="1" vectorEffect="non-scaling-stroke" />
            <polyline fill="none" stroke="#2563eb" strokeWidth="2" points={puntos} vectorEffect="non-scaling-stroke" />
          </svg>
        </div>
      )}
      <div className="overflow-x-auto">
        <table className="w-full text-xs">
          <thead>
            <tr className="text-left text-slate-500">
              <th className="pr-2 font-medium">Fecha</th><th className="pr-2 font-medium">PA</th><th className="pr-2 font-medium">FC</th><th className="pr-2 font-medium">T°</th><th className="font-medium">SpO₂</th>
            </tr>
          </thead>
          <tbody>
            {filas.map((t, i) => (
              <tr key={i} className="border-t border-slate-100">
                <td className="pr-2 py-1">{fechaCorta(t.fecha)}</td>
                <td className={`pr-2 ${t.sistolica >= 140 || t.diastolica >= 90 ? "text-red-600 font-semibold" : ""}`}>{t.presion_arterial || "—"}</td>
                <td className="pr-2">{t.frecuencia_cardiaca ?? "—"}</td>
                <td className={`pr-2 ${t.temperatura >= 38 ? "text-red-600 font-semibold" : ""}`}>{t.temperatura ?? "—"}</td>
                <td className={t.saturacion && t.saturacion < 92 ? "text-red-600 font-semibold" : ""}>{t.saturacion ?? "—"}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </div>
  );
}

function ItemHistorial({ it, pacienteId }) {
  const [leyendo, setLeyendo] = useState(false);
  return (
    <li className="rounded-lg border border-slate-200 bg-white px-3 py-2">
      <div className="flex items-start justify-between gap-2">
        <p className="text-sm font-semibold text-slate-800 break-words">{it.titulo}</p>
        <span className="text-[11px] text-slate-500 shrink-0">{fechaCorta(it.fecha)}</span>
      </div>
      <p className="text-xs text-slate-600">{it.resumen}</p>
      {it.destacados?.length > 0 && (
        <div className="mt-1 flex flex-wrap gap-1">
          {it.destacados.map((d, i) => <span key={i} className="rounded bg-amber-100 px-1.5 py-0.5 text-[11px] text-amber-900">{d}</span>)}
        </div>
      )}
      {(it.solicito || it.realizo) && (
        <p className="mt-1 text-[11px] text-slate-500">
          {it.solicito ? `Solicitó: ${it.solicito}` : ""}{it.solicito && it.realizo ? " · " : ""}{it.realizo ? `Realizó: ${it.realizo}` : ""}
        </p>
      )}
      {it.categoria === "imagenologia" && it.tiene_resultado && it.informe_id && !/borrador/i.test(String(it.resumen || "")) && (
        <button type="button" onClick={() => setLeyendo(true)} className="mt-1.5 rounded border border-blue-300 bg-blue-50 px-2 py-0.5 text-[11px] font-semibold text-blue-800 hover:bg-blue-100">Ver informe</button>
      )}
      {leyendo && <InformeImagenologiaLectura pacienteId={pacienteId} informeId={it.informe_id} onCerrar={() => setLeyendo(false)} />}
    </li>
  );
}

/** Laboratorio: las órdenes de un mismo día juntas, con un botón para ver TODOS los parámetros de ese día. */
export function GrupoLaboratorioDia({ grupo, onVerDia }) {
  return (
    <li className="rounded-xl border border-slate-200 bg-white">
      <div className="flex items-center justify-between gap-2 border-b border-slate-100 bg-slate-50 px-3 py-2 rounded-t-xl">
        <p className="text-sm font-bold text-slate-800">{fechaCorta(grupo.dia)}</p>
        <span className="text-[11px] text-slate-500">{grupo.items.length} {grupo.items.length === 1 ? "orden" : "órdenes"}</span>
      </div>
      <ul className="space-y-1 p-2">
        {grupo.items.map((it) => (
          <li key={it.id} className="rounded-lg px-2 py-1">
            <p className="text-sm font-semibold text-slate-800 break-words">{it.titulo}</p>
            <p className="text-xs text-slate-600">{it.resumen}</p>
          </li>
        ))}
      </ul>
      {grupo.destacados.length > 0 && (
        <div className="flex flex-wrap gap-1 px-3 pb-1">
          {grupo.destacados.map((d, i) => <span key={i} className="rounded bg-amber-100 px-1.5 py-0.5 text-[11px] text-amber-900">{d}</span>)}
        </div>
      )}
      {grupo.solicitantes.length > 0 && <p className="px-3 pb-1 text-[11px] text-slate-500">Solicitó: {grupo.solicitantes.join(", ")}</p>}
      <div className="p-2 pt-1">
        <button type="button" onClick={() => onVerDia(grupo.dia)} className="w-full rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-blue-700">
          Ver todos los parámetros del día
        </button>
      </div>
    </li>
  );
}

function TarjetaHistorial({ pacienteId, categoria, abierta }) {
  const [estado, setEstado] = useState({ items: [], total: 0, pagina: 0, cargando: false, error: "" });
  const [diaAbierto, setDiaAbierto] = useState(null);
  const cargar = useCallback((pagina) => {
    setEstado((e) => ({ ...e, cargando: true, error: "" }));
    authFetch(`api_contexto_clinico.php?accion=historial&paciente_id=${pacienteId}&categoria=${categoria}&pagina=${pagina}&por_pagina=5`)
      .then((r) => r.json())
      .then((d) => {
        if (!d?.success) throw new Error(d?.error || "No se pudo cargar");
        setEstado((e) => ({ items: pagina === 1 ? d.items : [...e.items, ...d.items], total: d.total, pagina, cargando: false, error: "" }));
      })
      .catch((err) => setEstado((e) => ({ ...e, cargando: false, error: err.message || "Error de red" })));
  }, [pacienteId, categoria]);

  useEffect(() => {
    setEstado({ items: [], total: 0, pagina: 0, cargando: false, error: "" });
  }, [pacienteId]);
  useEffect(() => {
    if (abierta && estado.pagina === 0 && !estado.cargando && !estado.error) cargar(1);
  }, [abierta, estado.pagina, estado.cargando, estado.error, cargar]);

  if (!abierta) return null;
  return (
    <div className="space-y-2">
      {estado.cargando && estado.items.length === 0 && <p className="text-sm text-slate-500">Cargando…</p>}
      {estado.error && <p className="text-sm text-red-600">{estado.error} <button type="button" className="underline" onClick={() => cargar(Math.max(1, estado.pagina))}>Reintentar</button></p>}
      {!estado.cargando && !estado.error && estado.total === 0 && <p className="text-sm text-slate-500">Sin registros para este paciente.</p>}
      {estado.items.length > 0 && categoria === "laboratorio" && (
        <ul className="space-y-2">{agruparPorDia(estado.items).map((g) => <GrupoLaboratorioDia key={g.dia} grupo={g} onVerDia={setDiaAbierto} />)}</ul>
      )}
      {estado.items.length > 0 && categoria !== "laboratorio" && <ul className="space-y-2">{estado.items.map((it) => <ItemHistorial key={`${it.categoria}-${it.id}`} it={it} pacienteId={pacienteId} />)}</ul>}
      {diaAbierto && <DetalleLaboratorioDia pacienteId={pacienteId} dia={diaAbierto} onCerrar={() => setDiaAbierto(null)} />}
      {estado.items.length < estado.total && (
        <button type="button" disabled={estado.cargando} onClick={() => cargar(estado.pagina + 1)} className="w-full rounded border border-slate-300 py-1 text-xs text-slate-700 hover:bg-slate-50 disabled:opacity-50">
          {estado.cargando ? "Cargando…" : `Ver más (${estado.total - estado.items.length})`}
        </button>
      )}
    </div>
  );
}

export default function ContextoClinicoPaciente({ pacienteId, consultaId, refrescarKey = "", readOnly = false, onResumen = null }) {
  const [datos, setDatos] = useState(null);
  const [error, setError] = useState("");
  const [abierto, setAbierto] = useState(false);
  const [personalizar, setPersonalizar] = useState(false);
  const [ocupado, setOcupado] = useState(false);
  const [config, setConfig] = useState(() => cargarConfig());
  const [cardsAbiertas, setCardsAbiertas] = useState({ alertas: true, signos: false, laboratorio: false, imagenologia: false, procedimientos: false });

  const pid = Number(pacienteId || 0);
  const cargarResumen = useCallback(() => {
    if (pid <= 0) return Promise.resolve();
    // Se reintenta un par de veces: un corte pasajero de conexión no debe dejar la barra de alertas en rojo.
    return conReintentos(() => authFetch(`api_contexto_clinico.php?accion=resumen&paciente_id=${pid}&consulta_id=${Number(consultaId || 0)}`)
      .then((r) => r.json())
      .then((d) => {
        if (!d?.success) throw new Error(d?.error || "No se pudo cargar el contexto clínico");
        return d;
      }))
      .then((d) => {
        setDatos(d);
        setError("");
        if (typeof onResumen === "function") onResumen(d);
      })
      .catch((e) => setError(e.message || "Error de red"));
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [pid, consultaId]);

  useEffect(() => { cargarResumen(); }, [cargarResumen, refrescarKey]);

  const alertas = useMemo(() => unirAlertas(datos), [datos]);
  const criticas = alertas.filter((a) => a.severidad === "critica" || a.severidad === "alta").length;

  const actualizarConfig = (nueva) => { setConfig(nueva); guardarConfig(nueva); };

  const accionAlerta = async (accion, cuerpo) => {
    setOcupado(true);
    try {
      const r = await authFetch(`api_contexto_clinico.php?accion=${accion}`, {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ paciente_id: pid, consulta_id: Number(consultaId || 0), ...cuerpo }),
      });
      const d = await r.json();
      if (!d?.success) throw new Error(d?.error || "No se pudo guardar");
      setDatos((prev) => (prev ? { ...prev, fijadas: d.fijadas || [] } : prev));
      return true;
    } catch (e) {
      setError(e.message || "Error de red");
      return false;
    } finally {
      setOcupado(false);
    }
  };

  if (pid <= 0) return null;

  const visibles = config.orden.filter((c) => !config.ocultas.includes(c) && (c === "alertas" || c === "signos" || datos?.categorias?.some((k) => k.clave === c)));
  const chips = alertas.slice(0, 6);

  return (
    <>
      {/* Barra de alertas: siempre visible, una línea, no invasiva */}
      <div className="sticky top-0 z-30 mb-4 rounded-xl border border-slate-200 bg-white/95 backdrop-blur px-3 py-2 shadow-sm">
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-xs font-semibold text-slate-600">Alertas clínicas</span>
          {!datos && !error && <span className="text-xs text-slate-400">cargando…</span>}
          {error && (
            <span className="text-xs text-red-600">
              No se pudieron cargar las alertas{" "}
              <button type="button" className="underline" onClick={() => { setError(""); cargarResumen(); }}>Reintentar</button>
            </span>
          )}
          {datos && alertas.length === 0 && <span className="text-xs text-slate-500">Sin alertas</span>}
          {chips.map((a, i) => <Chip key={i} alerta={a} onClick={() => { setAbierto(true); setCardsAbiertas((c) => ({ ...c, alertas: true })); }} />)}
          {alertas.length > chips.length && <span className="text-xs text-slate-500">+{alertas.length - chips.length} más</span>}
          <button
            type="button"
            onClick={() => setAbierto((v) => !v)}
            className={`ml-auto rounded-full px-3 py-1 text-xs font-semibold ${criticas > 0 ? "bg-red-600 text-white" : "bg-blue-600 text-white"}`}
          >
            {abierto ? "Cerrar contexto clínico" : "Contexto clínico del paciente"}
          </button>
        </div>
      </div>

      {abierto && (
        <aside className="fixed right-0 top-0 z-40 h-full w-full sm:w-[26rem] overflow-y-auto border-l border-slate-200 bg-slate-50 shadow-2xl" aria-label="Contexto clínico del paciente">
          <div className="sticky top-0 z-10 flex items-center justify-between border-b border-slate-200 bg-white px-4 py-3">
            <h2 className="text-sm font-bold text-slate-800">Contexto clínico</h2>
            <div className="flex items-center gap-3">
              <button type="button" onClick={() => setPersonalizar((v) => !v)} className="text-xs text-blue-700 underline">{personalizar ? "Listo" : "Personalizar"}</button>
              <button type="button" onClick={() => setAbierto(false)} className="text-lg leading-none text-slate-500" aria-label="Cerrar">×</button>
            </div>
          </div>

          {personalizar && (
            <div className="m-3 rounded-lg border border-slate-200 bg-white p-3">
              <p className="mb-2 text-xs font-semibold text-slate-600">Tarjetas (se guardan en este navegador)</p>
              <ul className="space-y-1">
                {config.orden.map((c, i) => (
                  <li key={c} className="flex items-center gap-2 text-sm">
                    <input type="checkbox" checked={!config.ocultas.includes(c)} onChange={() => actualizarConfig(alternarCard(config, c))} />
                    <span className="flex-1">{ETIQUETA_CARD[c] || c}</span>
                    <button type="button" disabled={i === 0} onClick={() => actualizarConfig(moverCard(config, c, -1))} className="px-1 text-slate-500 disabled:opacity-30" aria-label="Subir">↑</button>
                    <button type="button" disabled={i === config.orden.length - 1} onClick={() => actualizarConfig(moverCard(config, c, 1))} className="px-1 text-slate-500 disabled:opacity-30" aria-label="Bajar">↓</button>
                  </li>
                ))}
              </ul>
              <button type="button" onClick={() => actualizarConfig({ orden: [...CARDS_DEFAULT], ocultas: [] })} className="mt-2 text-xs text-slate-500 underline">Restablecer</button>
              {!readOnly && <ConfigCampos onCambio={cargarResumen} />}
            </div>
          )}

          <div className="space-y-3 p-3">
            {visibles.map((c) => {
              const abierta = !!cardsAbiertas[c];
              const cuenta = c === "alertas" ? alertas.length : c === "signos" ? datos?.tendencia_signos?.length : null;
              return (
                <section key={c} className="rounded-xl border border-slate-200 bg-white">
                  <button type="button" onClick={() => setCardsAbiertas((s) => ({ ...s, [c]: !abierta }))} className="flex w-full items-center justify-between px-3 py-2 text-left">
                    <span className="text-sm font-semibold text-slate-800">{ETIQUETA_CARD[c] || c}{cuenta ? <span className="ml-2 rounded-full bg-slate-100 px-2 py-0.5 text-[11px] text-slate-600">{cuenta}</span> : null}</span>
                    <span className="text-slate-400">{abierta ? "▾" : "▸"}</span>
                  </button>
                  {abierta && (
                    <div className="border-t border-slate-100 p-3">
                      {c === "alertas" && <TarjetaAlertas alertas={alertas} readOnly={readOnly} ocupado={ocupado} onFijar={(p) => accionAlerta("alerta_fijar", p)} onQuitar={(a) => accionAlerta("alerta_resolver", { id: a.id })} />}
                      {c === "signos" && <TarjetaSignos tendencia={datos?.tendencia_signos} />}
                      {c !== "alertas" && c !== "signos" && <TarjetaHistorial pacienteId={pid} categoria={c} abierta={abierta} />}
                    </div>
                  )}
                </section>
              );
            })}
          </div>
        </aside>
      )}
    </>
  );
}
