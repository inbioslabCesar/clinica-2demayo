import { useEffect, useState } from "react";
import { authFetch } from "../utils/apiClient";

// Mapa id -> { id, nombre, apellido, foto } de los médicos, cargado una sola vez y compartido por todas las pantallas
// (carrito, cotizaciones, asistente…) para mostrar su foto sin repetir la consulta.
let cacheMapa = null;
let cachePromesa = null;

export function invalidarCacheMedicos() {
  cacheMapa = null;
  cachePromesa = null;
}

function cargar() {
  if (cacheMapa) return Promise.resolve(cacheMapa);
  if (!cachePromesa) {
    cachePromesa = authFetch("api_medicos.php", { cache: "no-store" })
      .then((r) => r.json())
      .then((d) => {
        const mapa = {};
        for (const m of Array.isArray(d?.medicos) ? d.medicos : []) {
          mapa[Number(m.id)] = { id: Number(m.id), nombre: m.nombre || "", apellido: m.apellido || "", foto: m.foto || "" };
        }
        cacheMapa = mapa;
        return mapa;
      })
      .catch(() => {
        cachePromesa = null;
        return {};
      });
  }
  return cachePromesa;
}

export default function useMedicosPorId() {
  const [mapa, setMapa] = useState(cacheMapa || {});
  useEffect(() => {
    let cancelado = false;
    cargar().then((m) => { if (!cancelado) setMapa(m); });
    return () => { cancelado = true; };
  }, []);
  return mapa;
}
