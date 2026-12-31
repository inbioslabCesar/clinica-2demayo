import { nombreCompletoPaciente } from "../../utils/nombrePaciente";
import AvatarPaciente from "../paciente/AvatarPaciente";
import React, { memo } from "react";
import { evaluarRegistroPaciente, textoMotivosRegistroIncompleto } from "../../utils/pacienteRegistroEstado";

const PacienteListCards = memo(function PacienteListCards({ pacientes, onEditar, onEliminar, onDescargarCaratula, onNavigate, onCotizarPaciente, cotizarLabel = "Cotizar", page, setPage, totalPages }) {
  return (
    <>
      <div className="lg:hidden grid grid-cols-1 md:grid-cols-2 gap-4">
        {(pacientes || []).map(p => {
          const contratoEstado = Number(p?.contrato_activo || 0);
          const tieneContrato = contratoEstado > 0;
          const registroEval = evaluarRegistroPaciente(p);
          const registroIncompleto = registroEval.incompleto;
          const registroTooltip = textoMotivosRegistroIncompleto(registroEval.motivos);
          const tipoSeguroRaw = String(p?.tipo_seguro || "").trim();
          const tipoSeguroNormalizado = tipoSeguroRaw.toUpperCase() === "PENDIENTE_COMPLETAR" ? "" : tipoSeguroRaw;
          return (
          <div key={p.id} className="bg-gradient-to-br from-blue-50 to-purple-50 border border-blue-200 rounded-lg p-4 shadow-sm hover:shadow-md transition-shadow">
            {/* Header con HC y acciones */}
            <div className="flex justify-between items-start mb-3">
              <div>
                <div className="text-lg font-bold text-purple-800">HC: {p.historia_clinica}</div>
                <div className="text-sm text-gray-600">DNI: {p.dni}</div>
              </div>
              <div className="flex flex-wrap justify-end gap-1 max-w-[220px]">
                <button onClick={() => onEditar(p)} className="bg-yellow-400 hover:bg-yellow-500 text-white p-2 rounded-full transition-colors" title="Editar paciente">
                  <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                  </svg>
                </button>
                <button onClick={() => onEliminar(p)} className="bg-red-500 hover:bg-red-600 text-white p-2 rounded-full transition-colors" title="Eliminar paciente">
                  <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" />
                  </svg>
                </button>
                <button
                  onClick={() => (onCotizarPaciente ? onCotizarPaciente(p) : onNavigate(`/seleccionar-servicio?paciente_id=${p.id}`))}
                  className="inline-flex items-center gap-1.5 bg-indigo-600 hover:bg-indigo-700 text-white px-2.5 py-2 rounded-lg transition-colors"
                  title={cotizarLabel === "Agendar" ? "Seleccionar y agendar consulta" : "Cotizar / seleccionar servicio"}
                >
                  <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M7 8h10M7 12h6m-6 4h10M5 3h14a2 2 0 012 2v14a2 2 0 01-2 2H5a2 2 0 01-2-2V5a2 2 0 012-2z" />
                  </svg>
                  <span className="text-[11px] font-semibold leading-none">Cotizar</span>
                </button>
                <button
                  onClick={() => onNavigate(`/consumo-paciente/${p.id}`)}
                  className="inline-flex items-center gap-1.5 bg-cyan-600 hover:bg-cyan-700 text-white px-2.5 py-2 rounded-lg transition-colors"
                  title="Ver consumo total"
                >
                  <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M5 12h3v7H5v-7zm5-5h3v12h-3V7zm5 3h3v9h-3v-9z" />
                  </svg>
                  <span className="text-[11px] font-semibold leading-none">Consumo</span>
                </button>
                {tieneContrato && (
                  <button onClick={() => onNavigate(`/estado-cuenta/${p.id}`)} className={contratoEstado === 2 ? "bg-emerald-600 hover:bg-emerald-700 text-white p-2 rounded-full transition-colors" : "bg-slate-500 hover:bg-slate-600 text-white p-2 rounded-full transition-colors"} title={contratoEstado === 2 ? "Estado de cuenta (contrato vigente)" : "Estado de cuenta (historial)"}>
                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <rect x="4" y="3" width="16" height="18" rx="2" stroke="currentColor" strokeWidth="2" fill="none" />
                      <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M8 8h8M8 12h8M8 16h5" />
                    </svg>
                  </button>
                )}
                <button onClick={() => onDescargarCaratula(p)} className="bg-purple-600 hover:bg-purple-700 text-white p-2 rounded-full transition-colors" title="Descargar carátula">
                  <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                  </svg>
                </button>
              </div>
            </div>
            {/* Información del paciente */}
            <div className="space-y-2">
              <div className="flex justify-between">
                <span className="inline-flex items-center gap-2"><AvatarPaciente pacienteId={p.id} nombre={p.nombre} apellido={p.apellido} tamano={32} ampliable /><span className="font-medium text-blue-800">{nombreCompletoPaciente(p)}</span></span>
                <span className="text-sm bg-blue-100 px-2 py-1 rounded">
                  {p.edad !== null ? `${p.edad} años` : 'Edad no registrada'}
                </span>
              </div>
              {(tipoSeguroNormalizado || registroIncompleto) && (
                <div className="flex items-center gap-2">
                  <svg className="w-4 h-4 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z" />
                  </svg>
                  <span className={`text-sm font-medium ${registroIncompleto ? "text-amber-700" : "text-green-700"}`}>
                    {registroIncompleto ? "Registro incompleto" : tipoSeguroNormalizado}
                  </span>
                </div>
              )}
              {registroIncompleto && (
                <div className="rounded-md border border-amber-200 bg-amber-50 px-2 py-1 text-xs text-amber-800" title={registroTooltip}>
                  {registroTooltip}
                </div>
              )}
              {(p.telefono || p.email) && (
                <div className="pt-2 border-t border-blue-200">
                  {p.telefono && (
                    <div className="flex items-center gap-2 text-sm text-gray-600">
                      <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M3 5a2 2 0 012-2h3.28a1 1 0 01.948.684l1.498 4.493a1 1 0 01-.502 1.21l-2.257 1.13a11.042 11.042 0 005.516 5.516l1.13-2.257a1 1 0 011.21-.502l4.493 1.498a1 1 0 01.684.949V19a2 2 0 01-2 2h-1C9.716 21 3 14.284 3 6V5z" />
                      </svg>
                      {p.telefono}
                    </div>
                  )}
                  {p.email && (
                    <div className="flex items-center gap-2 text-sm text-gray-600 mt-1">
                      <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" />
                      </svg>
                      {p.email}
                    </div>
                  )}
                </div>
              )}
            </div>
          </div>
        )})}
      </div>
      {/* Paginación solo en móvil/tablet */}
      <div className="flex justify-end items-center gap-2 mt-4 lg:hidden">
        <button
          onClick={() => setPage(page - 1)}
          disabled={page === 1}
          className="px-3 py-1 rounded bg-gray-200 text-gray-700 font-semibold disabled:opacity-50"
        >Anterior</button>
        <span className="font-semibold">Página {page} de {totalPages}</span>
        <button
          onClick={() => setPage(page + 1)}
          disabled={page === totalPages}
          className="px-3 py-1 rounded bg-gray-200 text-gray-700 font-semibold disabled:opacity-50"
        >Siguiente</button>
      </div>
    </>
  );
});

export default PacienteListCards;
