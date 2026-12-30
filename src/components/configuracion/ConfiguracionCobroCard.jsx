import { useEffect, useState } from "react";
import Swal from "sweetalert2";
import { authFetch } from "../../utils/apiClient";
import { METODOS, METODO_LABEL, normalizarConfigCobro } from "../../utils/configCobro";
import { invalidarConfigCobro } from "../../hooks/useConfigCobro";

const TICKET_OPCIONES = [
  ["principal", "Imprimir como principal", "Aparece la ventana del comprobante con «Imprimir» destacado (como hasta ahora)."],
  ["preguntar", "Preguntar cada vez", "Aparece la ventana con «Imprimir» y «Listo» iguales."],
  ["siempre", "Imprimir siempre", "Se imprime solo al cobrar, sin preguntar. Para clínicas con etiquetera."],
  ["nunca", "No imprimir", "No se ofrece imprimir al cobrar (clínicas sin etiquetera). El ticket se reimprime desde Atenciones."],
];

const DEFECTO_OPCIONES = [
  ["efectivo", "Siempre Efectivo"],
  ["ultimo", "El último que usó esa persona"],
  ["ninguno", "Ninguno (se elige con un clic cada vez)"],
];

/** Ajustes del cobro por clínica: comprobante, método de pago marcado por defecto y métodos que se muestran. */
export default function ConfiguracionCobroCard() {
  const [config, setConfig] = useState(null);
  const [guardando, setGuardando] = useState(false);

  useEffect(() => {
    authFetch("api_config_cobro.php", { cache: "no-store" })
      .then((r) => r.json())
      .then((j) => setConfig(normalizarConfigCobro(j?.success ? j.config : {})))
      .catch(() => setConfig(normalizarConfigCobro({})));
  }, []);

  if (!config) return null;

  const alternarMetodo = (m) => {
    const visibles = config.metodos_visibles.includes(m)
      ? config.metodos_visibles.filter((x) => x !== m)
      : [...config.metodos_visibles, m];
    if (visibles.length === 0) return; // siempre debe quedar al menos uno
    setConfig(normalizarConfigCobro({ ...config, metodos_visibles: visibles }));
  };

  const guardar = async () => {
    setGuardando(true);
    try {
      const res = await authFetch("api_config_cobro.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(config),
      });
      const json = await res.json();
      if (!json?.success) throw new Error(json?.error || "No se pudo guardar");
      setConfig(normalizarConfigCobro(json.config));
      invalidarConfigCobro();
      Swal.fire({ toast: true, position: "top-end", icon: "success", title: "Ajustes de cobro guardados", showConfirmButton: false, timer: 2200 });
    } catch (err) {
      Swal.fire("Error", err?.message || "No se pudo guardar", "error");
    } finally {
      setGuardando(false);
    }
  };

  return (
    <div className="bg-white rounded-lg shadow-lg p-6 mb-6">
      <h2 className="text-xl font-semibold mb-1 text-gray-800">Cobro: comprobante y método de pago</h2>
      <p className="mb-4 text-sm text-gray-500">Estos ajustes agilizan el cobro en recepción. Se guardan con su propio botón.</p>

      <div className="mb-5">
        <div className="mb-2 text-sm font-medium text-gray-700">Comprobante (ticket) al cobrar</div>
        <div className="grid grid-cols-1 gap-2 md:grid-cols-2">
          {TICKET_OPCIONES.map(([valor, titulo, ayuda]) => (
            <label key={valor} className={`cursor-pointer rounded-lg border p-3 ${config.ticket_modo === valor ? "border-blue-500 bg-blue-50" : "border-gray-200 hover:bg-gray-50"}`}>
              <input type="radio" name="ticket_modo" className="mr-2" checked={config.ticket_modo === valor} onChange={() => setConfig({ ...config, ticket_modo: valor })} />
              <span className="font-semibold">{titulo}</span>
              <span className="mt-1 block text-xs text-gray-500">{ayuda}</span>
            </label>
          ))}
        </div>
      </div>

      <div className="mb-5">
        <div className="mb-2 text-sm font-medium text-gray-700">Método de pago marcado al abrir el cobro</div>
        <select
          value={config.metodo_defecto}
          onChange={(e) => setConfig(normalizarConfigCobro({ ...config, metodo_defecto: e.target.value }))}
          className="w-full rounded-md border border-gray-300 px-3 py-2 md:w-96"
        >
          {DEFECTO_OPCIONES.map(([valor, titulo]) => <option key={valor} value={valor}>{titulo}</option>)}
        </select>
      </div>

      <div className="mb-5">
        <div className="mb-2 text-sm font-medium text-gray-700">Métodos de pago que se muestran como botones</div>
        <div className="flex flex-wrap gap-2">
          {METODOS.map((m) => (
            <label key={m} className={`cursor-pointer rounded-full border px-4 py-1.5 text-sm font-semibold ${config.metodos_visibles.includes(m) ? "border-blue-600 bg-blue-600 text-white" : "border-gray-300 bg-white text-gray-600"}`}>
              <input type="checkbox" className="sr-only" checked={config.metodos_visibles.includes(m)} onChange={() => alternarMetodo(m)} />
              {METODO_LABEL[m]}
            </label>
          ))}
        </div>
      </div>

      <button type="button" onClick={guardar} disabled={guardando} className="rounded-md bg-blue-600 px-5 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-50">
        {guardando ? "Guardando…" : "Guardar ajustes de cobro"}
      </button>
    </div>
  );
}
