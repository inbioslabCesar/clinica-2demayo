import React from "react";
import { medicosParaTarifa } from "../../utils/especialidadTarifa";

/**
 * Selector del médico que atiende un servicio con tarifa general (sin médico fijo).
 * No se muestra si la tarifa ya trae un médico asignado.
 */
export default function SelectorMedicoTarifaGeneral({ tarifa, medicos = [], onChange, opcional = false }) {
  if (!tarifa?.medico_general) return null;
  const valor = Number(tarifa.medico_id || 0);
  // Una tarifa con especialidad (p. ej. "Consulta Ginecología") solo ofrece a los médicos que la tienen.
  const lista = medicosParaTarifa(tarifa, medicos);

  return (
    <label className="mt-2 flex items-center gap-2 text-xs text-slate-700">
      <span className="font-semibold whitespace-nowrap">{opcional ? "Médico (opcional):" : "Médico que atiende:"}</span>
      <select
        value={valor > 0 ? String(valor) : ""}
        onChange={(e) => onChange?.(tarifa.id, e.target.value)}
        className={`border rounded-lg px-2 py-1 bg-white max-w-[260px] ${valor > 0 || opcional ? "border-slate-300" : "border-amber-400 ring-1 ring-amber-300"}`}
      >
        <option value="">{opcional ? "Asignar después" : "Seleccionar médico…"}</option>
        {lista.map((m) => (
          <option key={m.id} value={m.id}>
            {`${m.nombres || m.nombre || ""} ${m.apellidos || m.apellido || ""}`.trim()}
          </option>
        ))}
      </select>
    </label>
  );
}
