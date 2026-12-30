import { useEffect, useState } from "react";
import { authFetch } from "../utils/apiClient";
import { CONFIG_COBRO_POR_DEFECTO, normalizarConfigCobro } from "../utils/configCobro";

// Se pide una vez por pestaña y se comparte entre pantallas de cobro. Si falla, rigen los valores de siempre.
let cache = null;
let pendiente = null;

export function invalidarConfigCobro() {
  cache = null;
  pendiente = null;
}

function cargar() {
  if (cache) return Promise.resolve(cache);
  if (!pendiente) {
    pendiente = authFetch("api_config_cobro.php", { cache: "no-store" })
      .then((r) => r.json())
      .then((json) => {
        cache = normalizarConfigCobro(json?.success ? json.config : {});
        return cache;
      })
      .catch(() => normalizarConfigCobro({}))
      .finally(() => { pendiente = null; });
  }
  return pendiente;
}

/** { config, listo }: ajustes del cobro (comprobante, método por defecto, métodos visibles). */
export default function useConfigCobro() {
  const [estado, setEstado] = useState({ config: cache || { ...CONFIG_COBRO_POR_DEFECTO }, listo: Boolean(cache) });
  useEffect(() => {
    let activo = true;
    cargar().then((config) => { if (activo) setEstado({ config, listo: true }); });
    return () => { activo = false; };
  }, []);
  return estado;
}
