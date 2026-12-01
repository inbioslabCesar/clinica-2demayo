import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { authFetch } from "../../utils/apiClient";

const money = (v) => `S/ ${Number(v || 0).toFixed(2)}`;

/**
 * Asistente: une paquetes idénticos (mismo precio, componentes y montos) que solo difieren en el médico.
 * Queda un paquete con "médico del paquete" y los demás se inactivan (no se borran). Se puede deshacer.
 */
export default function FusionPaquetesModal({ abierto, onClose, onCambio }) {
  const [grupos, setGrupos] = useState([]);
  const [historial, setHistorial] = useState([]);
  const [nombres, setNombres] = useState({});
  const [cargando, setCargando] = useState(false);
  const [trabajando, setTrabajando] = useState(false);

  const cargar = useCallback(async () => {
    setCargando(true);
    try {
      const res = await authFetch("api_paquetes_fusion.php", { credentials: "include", cache: "no-store" });
      const data = await res.json();
      const lista = data?.success ? data.grupos || [] : [];
      setGrupos(lista);
      setHistorial(data?.success ? data.historial || [] : []);
      setNombres(Object.fromEntries(lista.map((g) => [g.key, g.nombre_propuesto])));
    } catch {
      setGrupos([]);
      setHistorial([]);
    } finally {
      setCargando(false);
    }
  }, []);

  useEffect(() => { if (abierto) cargar(); }, [abierto, cargar]);

  const post = async (body) => {
    const res = await authFetch("api_paquetes_fusion.php", {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(body),
    });
    return res.json().catch(() => ({ success: false, error: "Respuesta inválida del servidor" }));
  };

  const fusionar = async (g) => {
    const nombre = String(nombres[g.key] || "").trim() || g.nombre_propuesto;
    const ok = await Swal.fire({
      title: "¿Fusionar estos paquetes?",
      html: `Quedará <b>${nombre}</b> con el médico elegido al cotizar.<br/>Los otros ${g.ids.length - 1} paquete(s) se <b>inactivan</b> (no se borran) y puedes deshacerlo.`,
      icon: "question",
      showCancelButton: true,
      confirmButtonText: "Fusionar",
      cancelButtonText: "Cancelar",
    });
    if (!ok.isConfirmed) return;
    setTrabajando(true);
    const r = await post({ accion: "fusionar", ids: g.ids, nombre });
    setTrabajando(false);
    if (!r?.success) { Swal.fire("No se pudo fusionar", r?.error || "Error", "error"); return; }
    await cargar();
    onCambio?.();
    Swal.fire("Listo", `Paquete "${r.nombre}" unificado (${r.paquetes_inactivados} inactivado(s)).`, "success");
  };

  const deshacer = async (item) => {
    const ok = await Swal.fire({
      title: "¿Deshacer fusión?",
      text: `Se reactivarán los paquetes y "${item.nombre_nuevo}" volverá a sus médicos y nombre originales.`,
      icon: "warning",
      showCancelButton: true,
      confirmButtonText: "Deshacer",
      cancelButtonText: "Cancelar",
    });
    if (!ok.isConfirmed) return;
    setTrabajando(true);
    const r = await post({ accion: "deshacer", log_id: item.id });
    setTrabajando(false);
    if (!r?.success) { Swal.fire("No se pudo deshacer", r?.error || "Error", "error"); return; }
    await cargar();
    onCambio?.();
  };

  if (!abierto) return null;

  return (
    <div className="fixed inset-0 bg-black bg-opacity-50 flex justify-center items-center z-50">
      <div className="bg-white rounded-lg w-full max-w-4xl mx-2 sm:mx-4 flex flex-col" style={{ maxHeight: "92vh" }}>
        <div className="px-6 py-4 border-b flex items-start justify-between gap-4">
          <div>
            <h2 className="text-xl font-bold">Fusionar paquetes idénticos</h2>
            <p className="text-sm text-gray-600 mt-1">
              Paquetes con el mismo precio, componentes y montos que solo cambian de médico. Si el precio o algún monto es distinto, no se tocan.
            </p>
          </div>
          <button type="button" onClick={onClose} className="text-gray-500 hover:text-gray-800 text-2xl leading-none" aria-label="Cerrar">×</button>
        </div>

        <div className="px-6 py-4 overflow-y-auto space-y-4">
          {cargando ? (
            <div className="text-gray-500">Buscando paquetes idénticos…</div>
          ) : grupos.length === 0 ? (
            <div className="text-gray-500">No hay paquetes idénticos para fusionar.</div>
          ) : (
            grupos.map((g) => (
              <div key={g.key} className={`border rounded-lg p-3 ${g.fusionable ? "" : "bg-gray-50"}`}>
                <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-3">
                  <div className="flex-1 min-w-0">
                    <div className="text-xs text-gray-500">{g.ids.length} paquetes · {money(g.precio)}</div>
                    <label className="block text-xs font-semibold text-gray-600 mt-1">Nombre del paquete resultante</label>
                    <input
                      type="text"
                      disabled={!g.fusionable}
                      value={nombres[g.key] ?? ""}
                      onChange={(e) => setNombres((prev) => ({ ...prev, [g.key]: e.target.value }))}
                      className="w-full border rounded px-2 py-1 text-sm bg-white disabled:bg-gray-100"
                    />
                  </div>
                  <button
                    type="button"
                    disabled={!g.fusionable || trabajando}
                    onClick={() => fusionar(g)}
                    className="px-3 py-1.5 text-sm rounded border border-blue-300 text-blue-700 hover:bg-blue-50 disabled:opacity-40 disabled:cursor-not-allowed whitespace-nowrap"
                  >
                    Fusionar
                  </button>
                </div>

                <ul className="mt-2 text-sm divide-y">
                  {g.paquetes.map((p) => (
                    <li key={p.id} className="py-1.5 flex flex-col sm:flex-row sm:justify-between gap-1">
                      <span className="font-medium text-gray-800">{p.nombre}</span>
                      <span className="text-gray-600">{p.medicos.length ? p.medicos.join(", ") : "sin médico fijo"}</span>
                    </li>
                  ))}
                </ul>
                <div className="mt-2 text-xs text-gray-500">Componentes: {g.componentes.join(" · ")}</div>
                {g.a_convertir.length > 0 && (
                  <div className="mt-1 text-xs text-emerald-700">
                    Pasarán a "médico del paquete" (se elige al cotizar): {g.a_convertir.map((c) => c.descripcion).join(", ")}.
                  </div>
                )}
                {g.bloqueos.map((b) => (
                  <div key={b} className="mt-1 text-xs text-amber-700">⚠ {b}</div>
                ))}
              </div>
            ))
          )}

          {historial.length > 0 && (
            <div>
              <h3 className="font-semibold text-gray-800 mb-2">Fusiones recientes</h3>
              <ul className="text-sm divide-y border rounded-lg">
                {historial.map((h) => (
                  <li key={h.id} className="px-3 py-2 flex items-center justify-between gap-3">
                    <div>
                      <span className="font-medium">{h.nombre_nuevo}</span>
                      <span className="text-xs text-gray-500"> · {h.n_inactivados} paquete(s) inactivado(s) · {h.usuario_nombre} · {String(h.created_at).slice(0, 16)}</span>
                    </div>
                    {h.deshecho_at ? (
                      <span className="text-xs text-gray-400">Deshecha</span>
                    ) : (
                      <button type="button" disabled={trabajando} onClick={() => deshacer(h)} className="text-xs text-red-600 hover:underline disabled:opacity-50">Deshacer</button>
                    )}
                  </li>
                ))}
              </ul>
            </div>
          )}
        </div>

        <div className="px-6 py-3 border-t flex justify-end">
          <button type="button" onClick={onClose} className="px-4 py-2 text-gray-600 border border-gray-300 rounded hover:bg-gray-50">Cerrar</button>
        </div>
      </div>
    </div>
  );
}
