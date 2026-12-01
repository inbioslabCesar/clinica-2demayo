import { useCallback, useEffect, useState } from "react";
import Swal from "sweetalert2";
import { BASE_URL } from "../../config/config";
import { authFetch } from "../../utils/apiClient";

const money = (v) => `S/ ${Number(v || 0).toFixed(2)}`;

const describirRegla = (regla, precio) => {
  if (!regla) return "Sin reparto propio (usará el de la tarifa general)";
  if (regla.modo === "monto_fijo_medico") return `Médico ${money(regla.valor)} · Clínica ${money(Math.max(0, precio - regla.valor))}`;
  if (regla.modo === "monto_fijo_clinica") return `Clínica ${money(regla.valor)} · Médico ${money(Math.max(0, precio - regla.valor))}`;
  return `Médico ${Number(regla.valor).toFixed(2)}% · Clínica ${(100 - Number(regla.valor)).toFixed(2)}%`;
};

const ETIQUETA_TIPO = { consulta: "Consulta", ecografia: "Ecografía", rayosx: "Rayos X", procedimientos: "Procedimiento", operacion: "Operación" };

/**
 * Asistente: convierte tarifas repetidas por médico (mismo servicio y precio) en UNA tarifa general
 * más una regla de reparto por médico. Las tarifas originales se desactivan (no se borran) y se puede deshacer.
 */
export default function FusionTarifasModal({ abierto, onClose, onCambio }) {
  const [grupos, setGrupos] = useState([]);
  const [historial, setHistorial] = useState([]);
  const [cargando, setCargando] = useState(false);
  const [trabajando, setTrabajando] = useState(false);

  const cargar = useCallback(async () => {
    setCargando(true);
    try {
      const res = await authFetch(`${BASE_URL}api_tarifas_fusion.php`, { credentials: "include", cache: "no-store" });
      const data = await res.json();
      setGrupos(data?.success ? data.grupos || [] : []);
      setHistorial(data?.success ? data.historial || [] : []);
    } catch {
      setGrupos([]);
      setHistorial([]);
    } finally {
      setCargando(false);
    }
  }, []);

  useEffect(() => { if (abierto) cargar(); }, [abierto, cargar]);

  const post = async (body) => {
    const res = await authFetch(`${BASE_URL}api_tarifas_fusion.php`, {
      method: "POST",
      credentials: "include",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify(body),
    });
    return res.json().catch(() => ({ success: false, error: "Respuesta inválida del servidor" }));
  };

  const fusionarGrupos = async (lista) => {
    if (lista.length === 0) return;
    const ok = await Swal.fire({
      title: lista.length === 1 ? "¿Fusionar esta tarifa?" : `¿Fusionar ${lista.length} grupos?`,
      html: "Se creará una tarifa general por grupo y cada médico conservará su reparto como regla.<br/>Las tarifas por médico se <b>ocultan de las listas</b> (no se borran ni se desactivan): cotizaciones, paquetes y contratos antiguos siguen funcionando. Puedes deshacerlo.",
      icon: "question",
      showCancelButton: true,
      confirmButtonText: "Fusionar",
      cancelButtonText: "Cancelar",
    });
    if (!ok.isConfirmed) return;
    setTrabajando(true);
    let hechos = 0;
    let error = "";
    for (const g of lista) {
      const r = await post({ accion: "fusionar", ids: g.ids });
      if (!r?.success) { error = r?.error || "Error al fusionar"; break; }
      hechos += 1;
    }
    setTrabajando(false);
    await cargar();
    onCambio?.();
    if (error) Swal.fire("Fusión incompleta", `Se fusionaron ${hechos} grupo(s). ${error}`, "warning");
    else Swal.fire("Listo", `Se fusionaron ${hechos} grupo(s).`, "success");
  };

  const deshacer = async (item) => {
    const ok = await Swal.fire({
      title: "¿Deshacer fusión?",
      text: `Se mostrarán de nuevo las tarifas por médico de "${item.descripcion}" y se quitarán las reglas creadas.`,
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
            <h2 className="text-xl font-bold">Fusionar tarifas duplicadas por médico</h2>
            <p className="text-sm text-gray-600 mt-1">
              Servicios con el mismo nombre y precio repetidos para varios médicos. Quedan como una sola tarifa general y el reparto de cada médico pasa a su ficha.
            </p>
          </div>
          <button type="button" onClick={onClose} className="text-gray-500 hover:text-gray-800 text-2xl leading-none" aria-label="Cerrar">×</button>
        </div>

        <div className="px-6 py-4 overflow-y-auto space-y-4">
          {cargando ? (
            <div className="text-gray-500">Buscando duplicadas…</div>
          ) : grupos.length === 0 ? (
            <div className="text-gray-500">No hay tarifas duplicadas para fusionar.</div>
          ) : (
            <>
              <div className="flex items-center justify-between">
                <span className="text-sm text-gray-700">{grupos.length} grupo(s) fusionable(s)</span>
                <button
                  type="button"
                  disabled={trabajando}
                  onClick={() => fusionarGrupos(grupos)}
                  className="px-3 py-2 text-sm rounded bg-blue-600 text-white hover:bg-blue-700 disabled:opacity-50"
                >
                  Fusionar todos
                </button>
              </div>
              {grupos.map((g) => (
                <div key={g.key} className="border rounded-lg p-3">
                  <div className="flex items-start justify-between gap-3">
                    <div>
                      <div className="font-semibold text-gray-900">{g.descripcion}</div>
                      <div className="text-xs text-gray-500">{ETIQUETA_TIPO[g.servicio_tipo] || g.servicio_tipo} · {money(g.precio)} · {g.ids.length} tarifas{g.general_id > 0 ? " (ya existe una general)" : ""}</div>
                    </div>
                    <button
                      type="button"
                      disabled={trabajando}
                      onClick={() => fusionarGrupos([g])}
                      className="px-3 py-1.5 text-sm rounded border border-blue-300 text-blue-700 hover:bg-blue-50 disabled:opacity-50 whitespace-nowrap"
                    >
                      Fusionar
                    </button>
                  </div>
                  <ul className="mt-2 text-sm divide-y">
                    {g.reglas.map((r) => (
                      <li key={r.tarifa_id} className="py-1.5">
                        <div className="flex flex-col sm:flex-row sm:justify-between gap-1">
                          <span className="font-medium text-gray-800">{r.medico || `Médico #${r.medico_id}`}</span>
                          <span className="text-gray-600">{describirRegla(r.regla, g.precio)}</span>
                        </div>
                        {r.advertencias.map((a) => (
                          <div key={a} className="text-xs text-amber-700">⚠ {a}</div>
                        ))}
                      </li>
                    ))}
                  </ul>
                </div>
              ))}
            </>
          )}

          {historial.length > 0 && (
            <div>
              <h3 className="font-semibold text-gray-800 mb-2">Fusiones recientes</h3>
              <ul className="text-sm divide-y border rounded-lg">
                {historial.map((h) => (
                  <li key={h.id} className="px-3 py-2 flex items-center justify-between gap-3">
                    <div>
                      <span className="font-medium">{h.descripcion}</span>
                      <span className="text-xs text-gray-500"> · {h.n_tarifas} tarifa(s) → general #{h.general_id} · {h.usuario_nombre} · {String(h.created_at).slice(0, 16)}</span>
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
