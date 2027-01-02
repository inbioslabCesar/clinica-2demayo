import { useCallback, useEffect, useState } from "react";
import useModulos from "./useModulos";
import { estadoOperaciones } from "../api/hospitalizacionApi";

/** Estado de la hospitalización vinculada a cada operación (solo si la clínica tiene el módulo). `ids`: ids de línea de cotización. */
export default function useHospitalizacionOperaciones(ids) {
  const { tiene } = useModulos();
  const activo = tiene("hospitalizacion");
  const clave = (ids || []).filter((n) => Number(n) > 0).join(",");
  const [estados, setEstados] = useState({});
  const [puedeIndicar, setPuedeIndicar] = useState(false);

  const recargar = useCallback(() => {
    if (!activo || !clave) { setEstados({}); return; }
    estadoOperaciones(clave.split(",")).then((d) => { setEstados(d.estados || {}); setPuedeIndicar(Boolean(d.puede_indicar)); }).catch(() => setEstados({}));
  }, [activo, clave]);
  useEffect(() => { recargar(); }, [recargar]);

  return { activo, estados, puedeIndicar, recargar };
}
