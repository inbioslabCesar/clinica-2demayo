import { useCallback, useEffect, useMemo, useState } from "react";
import * as XLSX from "xlsx";
import { authFetch } from "../utils/apiClient";
import LlegadaBadge from "../components/LlegadaBadge";
import QuickAccessNav from "../components/comunes/QuickAccessNav";
import ReservaRapida from "../components/agenda/ReservaRapida";

const CANAL_LABEL = { whatsapp: "WhatsApp", llamada: "Llamada", presencial: "Presencial", instagram: "Instagram", facebook: "Facebook", referido: "Referido", otro: "Otro" };
const METODO_LABEL = { efectivo: "Efectivo", tarjeta: "Tarjeta", yape: "Yape", plin: "Plin", transferencia: "Transferencia", otro: "Otro" };

function soles(n) {
  return `S/ ${Number(n || 0).toFixed(2)}`;
}

function hoyYmd() {
  return new Date().toLocaleDateString("en-CA");
}

function sumarDias(ymd, dias) {
  const d = new Date(`${ymd}T12:00:00`);
  d.setDate(d.getDate() + dias);
  return d.toLocaleDateString("en-CA");
}

function estadoPagoLabel(c) {
  const e = String(c.pago_estado || "").toLowerCase();
  if (!c.cotizacion_id) return { texto: "Sin cobro", cls: "bg-slate-100 text-slate-600 border-slate-200" };
  if (e === "pagado" || e === "control" || e === "exonerada") return { texto: "Pagado", cls: "bg-emerald-100 text-emerald-800 border-emerald-200" };
  if (e === "parcial") return { texto: `Parcial · debe ${soles(c.saldo)}`, cls: "bg-amber-100 text-amber-800 border-amber-200" };
  if (e === "anulada") return { texto: "Anulada", cls: "bg-slate-100 text-slate-500 border-slate-200" };
  return { texto: `Debe ${soles(c.saldo)}`, cls: "bg-rose-100 text-rose-800 border-rose-200" };
}

function etiquetasIngreso(c) {
  const t = [];
  if (c.proxima_cita) t.push("📌 Próxima cita");
  if (c.reprogramada) t.push("🔁 Reprogramada");
  if (c.control) t.push("🔄 Control");
  if (c.espontanea) t.push("⚡ Espontánea");
  if (!c.proxima_cita && !c.reprogramada && !c.control && !c.espontanea) t.push(c.reservada_antes ? "📅 Reservada antes" : "🆕 Registrada hoy");
  return t;
}

export default function AgendaDelDiaPage() {
  const [fecha, setFecha] = useState(hoyYmd());
  const [data, setData] = useState(null);
  const [cargando, setCargando] = useState(true);
  const [error, setError] = useState("");
  const [busqueda, setBusqueda] = useState("");
  const [tipo, setTipo] = useState("todos");
  const [reservando, setReservando] = useState(false);

  const cargar = useCallback(async () => {
    setCargando(true);
    setError("");
    try {
      const res = await authFetch(`api_agenda_dia.php?fecha=${fecha}&_t=${Date.now()}`, { cache: "no-store" });
      const json = await res.json();
      if (!json?.success) throw new Error(json?.error || "No se pudo cargar la agenda");
      setData(json);
    } catch (err) {
      setError(err?.message || "No se pudo cargar la agenda");
    } finally {
      setCargando(false);
    }
  }, [fecha]);

  useEffect(() => { cargar(); }, [cargar]);

  const citas = useMemo(() => {
    const q = busqueda.trim().toLowerCase();
    return (data?.citas || []).filter((c) => {
      if (tipo === "consulta" && c.tipo !== "consulta") return false;
      if (tipo === "servicio" && c.tipo !== "servicio") return false;
      if (tipo === "por_cobrar" && !(Number(c.saldo) > 0)) return false;
      if (tipo === "sin_llegada" && c.llegada_en) return false;
      if (!q) return true;
      return [c.paciente, c.dni, c.telefono, c.servicio, c.medico].some((v) => String(v || "").toLowerCase().includes(q));
    });
  }, [data, busqueda, tipo]);

  const coincide = (valores) => {
    const q = busqueda.trim().toLowerCase();
    return !q || valores.some((v) => String(v || "").toLowerCase().includes(q));
  };
  const ventas = (data?.ventas_mostrador || []).filter((v) => coincide([v.paciente, v.productos, v.cotizacion_id]));
  const pagosAnteriores = (data?.pagos_cuentas_anteriores || []).filter((v) => coincide([v.paciente, v.concepto, v.cotizacion_id]));

  const exportarExcel = () => {
    if (!data) return;
    const filas = citas.map((c) => ({
      Hora: c.hora,
      Paciente: c.paciente,
      DNI: c.dni || "",
      Teléfono: c.telefono || "",
      Servicio: c.servicio,
      Médico: c.medico || "",
      Precio: c.precio ?? "",
      Pago: estadoPagoLabel(c).texto,
      Saldo: c.saldo ?? "",
      "Hora de llegada": c.llegada_en ? String(c.llegada_en).slice(11, 16) : "",
      Tipo: etiquetasIngreso(c).join(" / "),
      Canal: CANAL_LABEL[c.canal] || "",
      "Registrado por": c.registrado_por || "",
      Observación: c.observacion || "",
    }));
    const wb = XLSX.utils.book_new();
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(filas), "Agenda");
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(ventas.map((v) => ({
      Hora: v.hora, Cotización: v.cotizacion_id, Paciente: v.paciente, Productos: v.productos || "", Total: v.total, Cobrado: v.cobrado, Saldo: v.saldo, "Método": v.metodos || "", Registró: v.registrado_por || "",
    }))), "Farmacia");
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(pagosAnteriores.map((v) => ({
      Hora: v.hora, Cotización: v.cotizacion_id, Paciente: v.paciente, Concepto: v.concepto || "", "Cotizada el": String(v.cotizacion_fecha || "").slice(0, 10), Monto: v.monto, "Método": v.metodo, "Saldo restante": v.saldo_restante, Registró: v.registrado_por || "",
    }))), "Pagos anteriores");
    const resumen = [
      { Concepto: "Citas", Valor: data.resumen.total_citas },
      { Concepto: "Pacientes", Valor: data.resumen.pacientes },
      { Concepto: "Llegaron", Valor: data.resumen.llegaron },
      { Concepto: "Por cobrar", Valor: data.resumen.por_cobrar_monto },
      ...data.resumen.cobrado_por_metodo.map((m) => ({ Concepto: `Cobrado ${METODO_LABEL[m.metodo] || m.metodo}`, Valor: m.monto })),
      { Concepto: "Farmacia vendido", Valor: data.resumen.ventas_mostrador_total },
      { Concepto: "Farmacia cobrado", Valor: data.resumen.ventas_mostrador_cobrado },
      { Concepto: "Pagos de cuentas anteriores", Valor: data.resumen.pagos_anteriores_total },
      { Concepto: "Total cobrado", Valor: data.resumen.cobrado_total },
    ];
    XLSX.utils.book_append_sheet(wb, XLSX.utils.json_to_sheet(resumen), "Resumen");
    XLSX.writeFile(wb, `agenda_${fecha}.xlsx`);
  };

  const r = data?.resumen;
  const esHoy = fecha === hoyYmd();

  return (
    <div className="mx-auto max-w-[1500px] p-4 md:p-8">
      {reservando && <ReservaRapida onClose={() => setReservando(false)} volverA="/agenda-del-dia" />}
      <div className="rounded-xl border border-gray-200 bg-white p-4 shadow md:p-6">
        <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
          <h2 className="text-2xl font-bold" style={{ color: "var(--color-primary-dark)" }}>Agenda del día</h2>
          <div className="flex flex-wrap items-center gap-2">
            <button type="button" onClick={() => setFecha(sumarDias(fecha, -1))} className="rounded border px-3 py-1.5 text-sm hover:bg-gray-50">← Anterior</button>
            <input type="date" value={fecha} onChange={(e) => e.target.value && setFecha(e.target.value)} className="rounded border px-3 py-1.5 text-sm" />
            <button type="button" onClick={() => setFecha(sumarDias(fecha, 1))} className="rounded border px-3 py-1.5 text-sm hover:bg-gray-50">Siguiente →</button>
            {!esHoy && <button type="button" onClick={() => setFecha(hoyYmd())} className="rounded border border-indigo-300 bg-indigo-50 px-3 py-1.5 text-sm text-indigo-700">Hoy</button>}
            <button type="button" onClick={cargar} className="rounded border px-3 py-1.5 text-sm hover:bg-gray-50">Actualizar</button>
            <button type="button" onClick={() => setReservando(true)} className="rounded bg-indigo-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-indigo-700">➕ Reservar cita</button>
            <button type="button" onClick={exportarExcel} disabled={!data} className="rounded bg-emerald-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">Exportar Excel</button>
          </div>
        </div>

        <QuickAccessNav keys={["pacientes", "recordatorios", "cotizaciones", "reporteCaja"]} className="mb-4" />

        {error && <div className="mb-3 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700">{error}</div>}

        {r && (
          <div className="mb-4 grid grid-cols-2 gap-3 md:grid-cols-4 xl:grid-cols-6">
            <div className="rounded-lg border p-3"><div className="text-xs text-gray-500">Citas</div><div className="text-2xl font-bold">{r.total_citas}</div><div className="text-xs text-gray-500">{r.pacientes} pacientes</div></div>
            <div className="rounded-lg border p-3"><div className="text-xs text-gray-500">Llegaron</div><div className="text-2xl font-bold text-emerald-700">{r.llegaron}</div><div className="text-xs text-gray-500">de {r.total_citas}</div></div>
            <div className="rounded-lg border border-rose-200 bg-rose-50 p-3"><div className="text-xs text-rose-700">Por cobrar</div><div className="text-2xl font-bold text-rose-700">{soles(r.por_cobrar_monto)}</div><div className="text-xs text-rose-700">{r.por_cobrar_cotizaciones} cotizaciones</div></div>
            <div className="rounded-lg border border-emerald-200 bg-emerald-50 p-3"><div className="text-xs text-emerald-700">Cobrado hoy</div><div className="text-2xl font-bold text-emerald-700">{soles(r.cobrado_total)}</div></div>
            <div className="col-span-2 rounded-lg border p-3">
              <div className="text-xs text-gray-500">Cobrado por método</div>
              {r.cobrado_por_metodo.length === 0 ? <div className="text-sm text-gray-400">Sin cobros</div> : (
                <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-sm">
                  {r.cobrado_por_metodo.map((m) => <span key={m.metodo}><b>{METODO_LABEL[m.metodo] || m.metodo}:</b> {soles(m.monto)} <span className="text-xs text-gray-400">({m.cantidad})</span></span>)}
                </div>
              )}
            </div>
          </div>
        )}

        <div className="mb-3 flex flex-wrap items-center gap-2">
          <input value={busqueda} onChange={(e) => setBusqueda(e.target.value)} placeholder="Buscar paciente, DNI, teléfono, servicio o médico" className="min-w-[260px] flex-1 rounded border px-3 py-2 text-sm" />
          {[["todos", "Todas"], ["consulta", "Consultas"], ["servicio", "Servicios"], ["por_cobrar", "Con deuda"], ["sin_llegada", "Sin llegada"]].map(([v, t]) => (
            <button key={v} type="button" onClick={() => setTipo(v)} className={`rounded-full border px-3 py-1 text-xs font-semibold ${tipo === v ? "border-indigo-600 bg-indigo-600 text-white" : "bg-white text-gray-700 hover:bg-gray-50"}`}>{t}</button>
          ))}
        </div>

        <div className="overflow-x-auto rounded border">
          <table className="w-full text-sm">
            <thead className="bg-gray-100 text-left">
              <tr>
                <th className="p-2">Hora</th><th className="p-2">Paciente</th><th className="p-2">Servicio</th><th className="p-2">Médico</th>
                <th className="p-2 text-right">Precio</th><th className="p-2">Pago</th><th className="p-2">Llegada</th><th className="p-2">Teléfono</th><th className="p-2">Tipo</th><th className="p-2">Canal</th><th className="p-2">Registró</th>
              </tr>
            </thead>
            <tbody>
              {cargando && <tr><td colSpan={11} className="p-4 text-center text-gray-500">Cargando…</td></tr>}
              {!cargando && citas.length === 0 && <tr><td colSpan={11} className="p-4 text-center text-gray-500">No hay citas para este día.</td></tr>}
              {!cargando && citas.map((c) => {
                const pago = estadoPagoLabel(c);
                const tel = String(c.telefono || "").replace(/\D/g, "");
                return (
                  <tr key={`${c.tipo}-${c.ref_id}`} className="border-t align-top hover:bg-gray-50">
                    <td className="p-2 font-semibold">{c.hora || "—"}</td>
                    <td className="p-2"><div className="font-medium">{c.paciente}</div><div className="text-xs text-gray-500">DNI {c.dni || "—"}</div></td>
                    <td className="p-2">{c.servicio}{c.observacion && <div className="text-xs text-gray-500">{c.observacion}</div>}</td>
                    <td className="p-2">{c.medico || <span className="text-xs text-gray-400">Sin médico</span>}</td>
                    <td className="p-2 text-right">{c.precio !== null ? soles(c.precio) : "—"}</td>
                    <td className="p-2"><span className={`inline-flex rounded-full border px-2 py-0.5 text-xs font-semibold ${pago.cls}`}>{pago.texto}</span></td>
                    <td className="p-2">{c.llegada_en ? <LlegadaBadge llegadaEn={c.llegada_en} esperaMin={c.espera_min} /> : <span className="text-xs text-gray-400">Aún no llegó</span>}</td>
                    <td className="p-2">{tel ? <a className="text-emerald-700 underline" href={`https://wa.me/51${tel}`} target="_blank" rel="noreferrer">{c.telefono}</a> : <span className="text-xs text-gray-400">Sin teléfono</span>}</td>
                    <td className="p-2 text-xs">{etiquetasIngreso(c).map((t) => <div key={t}>{t}</div>)}</td>
                    <td className="p-2 text-xs">{CANAL_LABEL[c.canal] || <span className="text-gray-400">—</span>}</td>
                    <td className="p-2 text-xs text-gray-600">{c.registrado_por || "—"}</td>
                  </tr>
                );
              })}
            </tbody>
          </table>
        </div>

        <h3 className="mb-2 mt-8 text-lg font-semibold text-gray-800">
          Ventas de mostrador (farmacia) <span className="text-sm font-normal text-gray-500">· vendido {soles(r?.ventas_mostrador_total)} · cobrado {soles(r?.ventas_mostrador_cobrado)} · saldo {soles(r?.ventas_mostrador_saldo)}</span>
        </h3>
        <div className="overflow-x-auto rounded border">
          <table className="w-full text-sm">
            <thead className="bg-gray-100 text-left"><tr><th className="p-2">Hora</th><th className="p-2">Cot.</th><th className="p-2">Paciente</th><th className="p-2">Productos</th><th className="p-2 text-right">Total</th><th className="p-2 text-right">Cobrado</th><th className="p-2">Método</th><th className="p-2">Estado</th><th className="p-2">Registró</th></tr></thead>
            <tbody>
              {!cargando && ventas.length === 0 && <tr><td colSpan={9} className="p-3 text-center text-gray-500">Sin ventas de farmacia este día.</td></tr>}
              {ventas.map((v) => (
                <tr key={v.cotizacion_id} className="border-t align-top">
                  <td className="p-2">{v.hora}</td><td className="p-2">#{v.cotizacion_id}</td><td className="p-2">{v.paciente}</td><td className="p-2">{v.productos}</td>
                  <td className="p-2 text-right">{soles(v.total)}</td><td className="p-2 text-right">{soles(v.cobrado)}</td><td className="p-2">{METODO_LABEL[String(v.metodos || "").split(",")[0].trim()] || v.metodos || "—"}</td>
                  <td className="p-2">{Number(v.saldo) > 0 ? <span className="rounded-full border border-rose-200 bg-rose-100 px-2 py-0.5 text-xs font-semibold text-rose-800">Debe {soles(v.saldo)}</span> : <span className="rounded-full border border-emerald-200 bg-emerald-100 px-2 py-0.5 text-xs font-semibold text-emerald-800">Pagado</span>}</td>
                  <td className="p-2 text-xs text-gray-600">{v.registrado_por || "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>

        <h3 className="mb-2 mt-8 text-lg font-semibold text-gray-800">
          Pagos recibidos hoy de cuentas anteriores <span className="text-sm font-normal text-gray-500">· {soles(r?.pagos_anteriores_total)}</span>
        </h3>
        <div className="overflow-x-auto rounded border">
          <table className="w-full text-sm">
            <thead className="bg-gray-100 text-left"><tr><th className="p-2">Hora</th><th className="p-2">Cot.</th><th className="p-2">Paciente</th><th className="p-2">Concepto</th><th className="p-2">Cotizada el</th><th className="p-2 text-right">Pagó</th><th className="p-2">Método</th><th className="p-2 text-right">Saldo restante</th><th className="p-2">Registró</th></tr></thead>
            <tbody>
              {!cargando && pagosAnteriores.length === 0 && <tr><td colSpan={9} className="p-3 text-center text-gray-500">Sin pagos de cuentas anteriores este día.</td></tr>}
              {pagosAnteriores.map((v, i) => (
                <tr key={`${v.cotizacion_id}-${i}`} className="border-t align-top">
                  <td className="p-2">{v.hora}</td><td className="p-2">#{v.cotizacion_id}</td><td className="p-2">{v.paciente}</td><td className="p-2">{v.concepto || "—"}</td>
                  <td className="p-2">{String(v.cotizacion_fecha || "").slice(0, 10)}</td><td className="p-2 text-right">{soles(v.monto)}</td><td className="p-2">{METODO_LABEL[v.metodo] || v.metodo}</td>
                  <td className="p-2 text-right">{Number(v.saldo_restante) > 0 ? soles(v.saldo_restante) : "Cancelado"}</td><td className="p-2 text-xs text-gray-600">{v.registrado_por || "—"}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}
