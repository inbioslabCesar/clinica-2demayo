import { useCallback, useEffect, useMemo, useState } from "react";
import { authFetch } from "../utils/apiClient";
import {
  ESTILO_NIVEL,
  etiquetaVencimiento,
  formatearFecha,
  nivelVencimiento,
  resumenAlertas,
  unidadesATexto,
} from "../utils/lotesMedicamento";

const FILTROS = [
  { clave: "todos", titulo: "Todos" },
  { clave: "vencidos", titulo: "Vencidos" },
  { clave: "30", titulo: "Vencen en 30 d" },
  { clave: "90", titulo: "Vencen en 90 d" },
];

/**
 * Panel de farmacia con los lotes vencidos y por vencer (90 días). Mismo origen de datos que el aviso de la cabecera.
 * recargar: cambia de valor para volver a consultar (p. ej. tras registrar o dar de baja un lote).
 */
export default function PanelLotesPorVencer({ onAbrirLotes, recargar }) {
  const [datos, setDatos] = useState(null);
  const [abierto, setAbierto] = useState(true);
  const [filtro, setFiltro] = useState("todos");

  const cargar = useCallback(async () => {
    try {
      const res = await authFetch("api_medicamentos_lotes.php?alertas=1&dias=90&limite=200", { cache: "no-store" });
      const data = await res.json();
      setDatos(data?.success ? data : null);
    } catch {
      setDatos(null);
    }
  }, []);

  useEffect(() => {
    cargar();
  }, [cargar, recargar]);

  const lotes = useMemo(() => {
    const todos = Array.isArray(datos?.lotes) ? datos.lotes : [];
    if (filtro === "vencidos") return todos.filter((l) => l.dias_para_vencer < 0);
    if (filtro === "30") return todos.filter((l) => l.dias_para_vencer >= 0 && l.dias_para_vencer <= 30);
    if (filtro === "90") return todos.filter((l) => l.dias_para_vencer >= 0 && l.dias_para_vencer <= 90);
    return todos;
  }, [datos, filtro]);

  if (!datos?.habilitado) return null;
  const resumen = resumenAlertas(datos);
  if (!resumen) {
    return (
      <div className="mb-6 rounded-lg border border-green-200 bg-green-50 px-3 py-2 text-sm text-green-800">
        ✅ No hay lotes vencidos ni por vencer en los próximos 90 días.
      </div>
    );
  }

  return (
    <div className="mb-6 rounded-lg border-2 border-red-200 bg-red-50/60 shadow-sm">
      <button type="button" className="flex w-full items-center justify-between gap-2 px-3 py-2 text-left" onClick={() => setAbierto((v) => !v)}>
        <span className="font-semibold text-red-900">⏰ Lotes por vencer y vencidos: <span className="font-normal">{resumen}</span></span>
        <span className="text-sm text-red-700">{abierto ? "Ocultar ▲" : "Ver ▼"}</span>
      </button>
      {abierto && (
        <div className="border-t border-red-200 p-3">
          <div className="mb-2 flex flex-wrap gap-2">
            {FILTROS.map((f) => (
              <button
                key={f.clave}
                type="button"
                onClick={() => setFiltro(f.clave)}
                className={`rounded-full border px-3 py-1 text-xs font-semibold ${filtro === f.clave ? "border-red-600 bg-red-600 text-white" : "border-red-300 bg-white text-red-800 hover:bg-red-100"}`}
              >
                {f.titulo}
              </button>
            ))}
          </div>
          <div className="max-h-72 overflow-y-auto rounded border border-red-200 bg-white">
            <table className="min-w-full text-xs sm:text-sm">
              <thead className="sticky top-0 bg-red-100 text-left uppercase tracking-wide">
                <tr>
                  <th className="px-2 py-1.5">Medicamento</th>
                  <th className="px-2 py-1.5">Lote</th>
                  <th className="px-2 py-1.5">Vencimiento</th>
                  <th className="px-2 py-1.5 text-right">Cantidad</th>
                  <th className="px-2 py-1.5" />
                </tr>
              </thead>
              <tbody>
                {lotes.length === 0 && (
                  <tr><td colSpan={5} className="px-2 py-4 text-center text-gray-400">Ningún lote en este grupo.</td></tr>
                )}
                {lotes.map((l) => {
                  const estilo = ESTILO_NIVEL[nivelVencimiento(l.dias_para_vencer)];
                  return (
                    <tr key={l.lote_id} className="border-t">
                      <td className="px-2 py-1.5 font-medium">
                        {l.nombre}
                        <div className="text-[10px] font-normal text-gray-500">{l.codigo}{l.presentacion ? ` · ${l.presentacion}` : ""}</div>
                      </td>
                      <td className="px-2 py-1.5 font-mono">
                        {l.lote_codigo}
                        {l.estado_lote === "cuarentena" && <span className="ml-1 rounded bg-yellow-100 px-1 text-[10px] text-yellow-800">cuarentena</span>}
                      </td>
                      <td className="px-2 py-1.5">
                        {formatearFecha(l.fecha_vencimiento)}
                        <span className={`ml-1 inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[10px] font-semibold ${estilo.clases}`}>
                          {estilo.icono} {etiquetaVencimiento(l.dias_para_vencer)}
                        </span>
                      </td>
                      <td className="px-2 py-1.5 text-right">{unidadesATexto(l.cantidad_actual, l.unidades_por_caja)}</td>
                      <td className="px-2 py-1.5 text-right">
                        <button
                          type="button"
                          className="rounded border border-purple-300 px-2 py-1 text-xs text-purple-700 hover:bg-purple-50"
                          onClick={() => onAbrirLotes({ id: l.medicamento_id, nombre: l.nombre, codigo: l.codigo, unidades_por_caja: l.unidades_por_caja })}
                        >
                          Ver lotes
                        </button>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        </div>
      )}
    </div>
  );
}
