import { useCallback, useEffect, useMemo, useState } from "react";

const normTipo = (s) => String(s || "").toLowerCase().replace(/[^a-z]/g, "");

/**
 * Permite usar UNA tarifa general (sin médico) y elegir el médico que atiende al cotizar.
 *
 * - Las tarifas con médico fijo no cambian.
 * - En las tarifas generales, el médico elegido se inyecta en `medico_id` del resultado, de modo que
 *   agenda, disponibilidad, carrito y honorarios lo usan sin más cambios en la página.
 * - En edición de una cotización, se precarga el médico guardado en cada detalle.
 *
 * @param {Array} tarifasBase           tarifas tal como llegan de api_tarifas.php
 * @param {Array} detallesOriginales    detalles de la cotización en edición (opcional)
 * @param {string} servicioTipo         tipo del servicio de la página ("ecografia", "rayosx", ...)
 */
export default function useMedicoPorTarifaGeneral(tarifasBase, detallesOriginales = [], servicioTipo = "") {
  const [medicoElegido, setMedicoElegido] = useState({});

  useEffect(() => {
    if (!Array.isArray(detallesOriginales) || detallesOriginales.length === 0 || !Array.isArray(tarifasBase)) return;
    const tipo = normTipo(servicioTipo);
    const semilla = {};
    detallesOriginales.forEach((d) => {
      const medicoId = Number(d?.medico_id || 0);
      const servicioId = Number(d?.servicio_id || 0);
      if (medicoId <= 0 || servicioId <= 0) return;
      if (tipo && !normTipo(d?.servicio_tipo).startsWith(tipo.slice(0, 6))) return;
      const tarifa = tarifasBase.find((t) => Number(t.id) === servicioId);
      if (tarifa && !(Number(tarifa.medico_id || 0) > 0)) semilla[servicioId] = medicoId;
    });
    if (Object.keys(semilla).length === 0) return;
    setMedicoElegido((prev) => ({ ...semilla, ...prev }));
  }, [tarifasBase, detallesOriginales, servicioTipo]);

  const tarifas = useMemo(() => (Array.isArray(tarifasBase) ? tarifasBase : []).map((t) => {
    if (Number(t?.medico_id || 0) > 0) return t;
    const elegido = Number(medicoElegido[Number(t.id)] || 0);
    return { ...t, medico_general: true, medico_id: elegido > 0 ? elegido : t.medico_id };
  }), [tarifasBase, medicoElegido]);

  const elegirMedico = useCallback((tarifaId, medicoId) => {
    setMedicoElegido((prev) => ({ ...prev, [Number(tarifaId)]: Number(medicoId) || 0 }));
  }, []);

  /** true si la tarifa es general y todavía no tiene médico elegido. */
  const faltaMedico = useCallback((tarifa) => Boolean(tarifa?.medico_general) && !(Number(tarifa?.medico_id || 0) > 0), []);

  return { tarifas, elegirMedico, faltaMedico };
}
