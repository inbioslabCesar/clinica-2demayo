import React from "react";
import { formatProfesionalName } from "../../utils/profesionalDisplay";
import { etiquetaEspecialidadTarifa } from "../../utils/especialidadTarifa";

const formatMoney = (value) => `S/ ${Number(value || 0).toFixed(2)}`;

// Tarifa general con reparto definido en la ficha de cada médico.
const tieneReparto = (tarifa) => !tarifa?.medico_id && Array.isArray(tarifa?.reglas_medicos) && tarifa.reglas_medicos.length > 0;

const describirRepartoRegla = (regla, precio) => {
  const p = Number(precio || 0);
  const v = Number(regla.valor || 0);
  if (regla.modo === "monto_fijo_medico") return `Médico ${formatMoney(v)} · Clínica ${formatMoney(Math.max(0, p - v))}`;
  if (regla.modo === "monto_fijo_clinica") return `Clínica ${formatMoney(v)} · Médico ${formatMoney(Math.max(0, p - v))}`;
  return `Médico ${v.toFixed(2)}% · Clínica ${(100 - v).toFixed(2)}%`;
};

function TarifasTable({ tarifas, obtenerLabelServicio, abrirModal, eliminarTarifa, medicos, idsSinEspecialidad = null }) {
  const sinEspecialidad = (tarifa) => idsSinEspecialidad instanceof Set && idsSinEspecialidad.has(Number(tarifa?.id));
  return (
    <div className="bg-white rounded-lg shadow overflow-hidden">
      {/* Vista tipo card en móvil */}
      <div className="block sm:hidden p-2">
        <div className="space-y-4">
          {tarifas.length === 0 ? (
            <div className="text-center py-8 text-gray-500">No hay tarifas registradas para este filtro</div>
          ) : tarifas.map((tarifa) => {
            const medico = medicos && tarifa.medico_id ? medicos.find(m => m.id === parseInt(tarifa.medico_id)) : null;
            const nombreMedico = medico ? `${formatProfesionalName(medico)}${medico.especialidad ? ` - ${medico.especialidad}` : ""}` : "General";
            return (
              <div key={tarifa.id} className={`rounded-xl shadow-lg border border-blue-100 bg-gradient-to-br from-blue-50 via-white to-blue-100 p-4 flex flex-col gap-2 ${tarifa.activo !== 1 ? "opacity-60 bg-yellow-50" : ""}`}>
                <div className="flex items-center justify-between mb-2">
                  <span className="font-bold text-blue-800 text-lg">{obtenerLabelServicio(tarifa.servicio_tipo)}</span>
                  {tarifa.activo !== 1 && (
                    <span className="px-2 py-1 rounded-full text-xs font-semibold bg-yellow-200 text-yellow-900 flex items-center gap-1">
                      <span role="img" aria-label="inactivo">⚠️</span> Inactiva
                    </span>
                  )}
                </div>
                <div className="text-sm text-gray-700 mb-1"><span className="font-bold">Médico:</span> {nombreMedico}</div>
                <div className="text-sm text-gray-700 mb-1"><span className="font-bold">Descripción:</span> {tarifa.descripcion}</div>
                <div className="grid grid-cols-1 gap-1 text-xs text-gray-600 mb-1">
                  <span>Total: <span className="font-bold text-blue-800">{formatMoney(tarifa.precio_particular)}</span></span>
                  <span>Monto fijo Médico: <span className="font-bold">{formatMoney(tarifa.monto_medico)}</span></span>
                  <span>Monto fijo Clínica: <span className="font-bold">{formatMoney(tarifa.monto_clinica)}</span></span>
                </div>
                <div className="mt-2 flex gap-2 justify-end">
                  <button
                    onClick={() => abrirModal(tarifa)}
                    className="p-2 rounded-full bg-blue-100 hover:bg-blue-200 text-blue-700 shadow flex items-center justify-center"
                    title="Editar"
                  >
                    <svg xmlns="http://www.w3.org/2000/svg" className="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M15.232 5.232l3.536 3.536M9 13l6.293-6.293a1 1 0 011.414 0l1.586 1.586a1 1 0 010 1.414L11 15H9v-2z" /></svg>
                  </button>
                  <button
                    onClick={() => eliminarTarifa(tarifa.id, tarifa.descripcion)}
                    className="p-2 rounded-full bg-red-100 hover:bg-red-200 text-red-700 shadow flex items-center justify-center"
                    title="Eliminar"
                  >
                    <svg xmlns="http://www.w3.org/2000/svg" className="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12" /></svg>
                  </button>
                </div>
              </div>
            );
          })}
        </div>
      </div>
      {/* Vista tabla en desktop */}
      <div className="hidden sm:block">
        <div className="overflow-x-auto">
          <table className="w-full">
            <thead className="bg-gray-50">
              <tr>
                <th className="hidden sm:table-cell px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Médico</th>
                <th className="px-3 md:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Servicio</th>
                <th className="hidden sm:table-cell px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Descripción</th>
                <th className="px-3 md:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Total</th>
                <th className="hidden lg:table-cell px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Monto fijo Médico</th>
                <th className="hidden lg:table-cell px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Monto fijo Clínica</th>
                <th className="px-3 md:px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Acciones</th>
              </tr>
            </thead>
            <tbody className="bg-white divide-y divide-gray-200">
              {tarifas.map((tarifa) => (
                <tr
                  key={tarifa.id}
                  className={`hover:bg-gray-50 transition-all ${tarifa.activo !== 1 ? "opacity-60 bg-yellow-50" : ""}`}
                >
                  <td className="hidden sm:table-cell px-6 py-4">
                    <div className="text-sm font-medium text-gray-900">
                      {(() => {
                        const medico = medicos && tarifa.medico_id ? medicos.find(m => m.id === parseInt(tarifa.medico_id)) : null;
                        if (medico) {
                          const nombreCompleto = formatProfesionalName(medico);
                          const especialidad = medico.especialidad ? ` - ${medico.especialidad}` : "";
                          return `${nombreCompleto}${especialidad}`;
                        }
                        return "General";
                      })()}
                    </div>
                  </td>
                  <td className="px-3 md:px-6 py-4 whitespace-nowrap">
                    <div className="flex flex-col sm:flex-row sm:items-center">
                      <div className="flex items-center mb-1 sm:mb-0">
                        <span className="text-lg mr-2">🏥</span>
                        <span className="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800">
                          {obtenerLabelServicio(tarifa.servicio_tipo)}
                        </span>
                        {tarifa.activo !== 1 && (
                          <span className="ml-2 px-2 py-0.5 rounded-full text-xs font-semibold bg-yellow-200 text-yellow-900 flex items-center gap-1">
                            <span role="img" aria-label="inactivo">⚠️</span> Inactiva
                          </span>
                        )}
                      </div>
                      {/* Eliminado: No mostrar fuente farmacia/laboratorio */}
                      <div className="sm:hidden mt-2 text-sm font-medium text-gray-900">{tarifa.descripcion}</div>
                    </div>
                  </td>
                  <td className="hidden sm:table-cell px-6 py-4">
                    <div className="text-sm font-medium text-gray-900">
                      {tarifa.descripcion}
                    </div>
                    {sinEspecialidad(tarifa) && (
                      <span
                        className="mt-1 inline-flex items-center rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 border border-amber-200"
                        title="Este médico tiene varias consultas. Sin especialidad, la HC de esta consulta se abre con la plantilla de la especialidad principal del médico. Edita la tarifa y elige su especialidad."
                      >
                        ⚠ Sin especialidad: la HC usará la principal del médico
                      </span>
                    )}
                    {etiquetaEspecialidadTarifa(tarifa) && (
                      <span className="mt-1 inline-flex items-center rounded-full bg-indigo-50 px-2 py-0.5 text-xs font-medium text-indigo-700 border border-indigo-100">
                        {etiquetaEspecialidadTarifa(tarifa)}
                      </span>
                    )}
                    {tieneReparto(tarifa) && (
                      <ul className="mt-1 space-y-0.5 text-xs text-gray-500">
                        {tarifa.reglas_medicos.slice(0, 4).map((r) => (
                          <li key={`${r.medico}-${r.modo}`}>
                            <span className="font-medium text-gray-700">{r.medico || "Médico"}:</span> {describirRepartoRegla(r, tarifa.precio_particular)}
                          </li>
                        ))}
                        {tarifa.reglas_medicos.length > 4 && <li>+{tarifa.reglas_medicos.length - 4} médico(s) más</li>}
                      </ul>
                    )}
                  </td>
                  <td className="px-3 md:px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                    <div className="font-medium">{formatMoney(tarifa.precio_particular)}</div>
                    <div className="block lg:hidden text-xs text-gray-500 mt-1">
                      {tieneReparto(tarifa) ? (
                        <div>Reparto según médico ({tarifa.reglas_medicos.length} regla(s))</div>
                      ) : (
                        <>
                          <div>Médico: {formatMoney(tarifa.monto_medico)}</div>
                          <div>Clínica: {formatMoney(tarifa.monto_clinica)}</div>
                        </>
                      )}
                    </div>
                  </td>
                  <td className="hidden lg:table-cell px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                    {tieneReparto(tarifa) ? <span className="px-2 py-0.5 rounded bg-blue-50 text-blue-700 text-xs font-medium" title="El reparto se define en la ficha de cada médico">Según médico</span> : formatMoney(tarifa.monto_medico)}
                  </td>
                  <td className="hidden lg:table-cell px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                    {tieneReparto(tarifa) ? <span className="text-xs text-gray-500">{tarifa.reglas_medicos.length} regla(s)</span> : formatMoney(tarifa.monto_clinica)}
                  </td>
                  {/* Estado eliminado */}
                  <td className="px-3 md:px-6 py-4 whitespace-nowrap text-sm font-medium">
                    <div className="flex flex-col sm:flex-row sm:space-x-2 space-y-1 sm:space-y-0">
                      {/* Estado eliminado */}
                      <div className="flex flex-col sm:flex-row space-y-1 sm:space-y-0 sm:space-x-2">
                        <button
                          onClick={() => abrirModal(tarifa)}
                          className="text-blue-600 hover:text-blue-900 px-2 py-1 bg-blue-100 rounded text-xs sm:text-sm"
                        >
                          ✏️ Editar
                        </button>
                        <button
                          onClick={() => eliminarTarifa(tarifa.id, tarifa.descripcion)}
                          className="text-red-600 hover:text-red-900 px-2 py-1 bg-red-100 rounded text-xs sm:text-sm"
                        >
                          🗑️ Eliminar
                        </button>
                      </div>
                    </div>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>
    </div>
  );
}

export default TarifasTable;
