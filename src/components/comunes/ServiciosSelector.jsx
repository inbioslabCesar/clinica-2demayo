import { nombreCompletoPaciente } from "../../utils/nombrePaciente";
import { useState } from "react";
import { useNavigate } from "react-router-dom";
import Swal from "sweetalert2";
import CobroModuloFinal from "../cobro/CobroModuloFinal";
import { authFetch } from "../../utils/apiClient";

import { useEffect } from "react";

const serviciosBase = [
  { key: "consulta", label: "Consulta Médica", icon: "👨‍⚕️", requiresPayment: false },
  { key: "laboratorio", label: "Laboratorio", icon: "🔬", requiresPayment: true },
  { key: "farmacia", label: "Farmacia", icon: "💊", requiresPayment: true },
  { key: "rayosx", label: "Rayos X", icon: "🩻", requiresPayment: true },
  { key: "ecografia", label: "Ecografía", icon: "🩺", requiresPayment: true },
  { key: "operacion", label: "Operaciones/Cirugías Mayores", icon: "🩼", requiresPayment: true }
];

const EXCLUIR_SERVICIOS = ["consulta", "laboratorio", "farmacia", "ecografia", "rayosx"];

function ServiciosSelector({ paciente }) {
  const navigate = useNavigate();
  const [servicioSeleccionado, setServicioSeleccionado] = useState(null);
  const [mostrarCobro, setMostrarCobro] = useState(false);
  const [procedimientos, setProcedimientos] = useState([]);

  useEffect(() => {
    // Obtener servicios de tarifas activos y filtrar los excluidos
    authFetch("api_tarifas.php")
      .then(r => r.json())
      .then(data => {
        if (data.success && Array.isArray(data.tarifas)) {
          const proc = data.tarifas.filter(t =>
            t.activo === 1 && !EXCLUIR_SERVICIOS.includes(t.servicio_tipo)
          ).map(t => ({
            key: t.servicio_tipo + "_" + t.id,
            label: t.descripcion,
            icon: "🛠️",
            requiresPayment: true,
            tarifaId: t.id
          }));
          setProcedimientos(proc);
        }
      });
  }, []);

  const esPacienteTemporal = Number(paciente?.id || 0) <= 0;
  const pacienteIdRuta = esPacienteTemporal ? 0 : Number(paciente?.id || 0);
  const pacienteTemporalState = esPacienteTemporal
    ? {
        nombre: String(paciente?.nombre || "Particular").trim() || "Particular",
        apellido: String(paciente?.apellido || "").trim(),
        dni: String(paciente?.dni || "").trim(),
        tipo_documento: String(paciente?.tipo_documento || "dni").trim() || "dni",
      }
    : null;

  const navegarCotizador = (path) => {
    navigate(path, {
      state: pacienteTemporalState ? { pacienteTemporal: pacienteTemporalState } : undefined,
    });
  };

  const manejarSeleccionServicio = (servicio) => {
    if (servicio.key === "consulta") {
      navigate("/agendar-consulta", {
        state: {
          pacienteId: pacienteIdRuta,
          ...(pacienteTemporalState ? { pacienteTemporal: pacienteTemporalState } : {}),
        },
      });
    } else if (servicio.key === "laboratorio") {
      navegarCotizador(`/cotizar-laboratorio/${pacienteIdRuta}`);
    } else if (servicio.key === "farmacia") {
      navegarCotizador(`/cotizar-farmacia/${pacienteIdRuta}`);
    } else if (servicio.key === "rayosx") {
      navegarCotizador(`/cotizar-rayosx/${pacienteIdRuta}`);
    } else if (servicio.key === "ecografia") {
      navegarCotizador(`/cotizar-ecografia/${pacienteIdRuta}`);
    } else if (servicio.key === "operacion") {
      navegarCotizador(`/cotizar-operacion/${pacienteIdRuta}`);
    } else if (servicio.key === "procedimiento") {
      // Navegar a la página de cotización de procedimientos (flujo igual que laboratorio)
      navegarCotizador(`/cotizar-procedimientos/${pacienteIdRuta}`);
    } else if (servicio.requiresPayment) {
      setServicioSeleccionado(servicio);
      setMostrarCobro(true);
    } else {
      registrarAtencion(servicio);
    }
  };

  const manejarCobroCompleto = async (cobroId, servicio) => {
    setMostrarCobro(false);
    Swal.fire({
      title: "💰 Pago Procesado",
      text: `Servicio de ${servicio.label} pagado exitosamente.`,
      icon: "success",
      confirmButtonText: "OK"
    });
  };

  const manejarCancelarCobro = () => {
    setMostrarCobro(false);
    setServicioSeleccionado(null);
  };

  const registrarAtencion = async (servicio) => {
    const usuario = JSON.parse(sessionStorage.getItem("usuario") || "{}");
    if (!usuario.id) {
      Swal.fire("Error", "No se pudo identificar al usuario", "error");
      return;
    }
    try {
      const res = await authFetch("api_atenciones.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          paciente_id: paciente.id,
          usuario_id: usuario.id,
          servicio: servicio.key,
          observaciones: ""
        })
      });
      const data = await res.json();
      if (data.success) {
        Swal.fire({
          title: "Atención registrada",
          text: `Atención registrada para ${servicio.label}.`,
          icon: "success",
          confirmButtonText: "OK"
        });
      } else {
        Swal.fire({
          title: "Error", 
          text: data.error || "No se pudo registrar la atención",
          icon: "error",
          confirmButtonText: "OK"
        });
      }
    } catch (error) {
      console.error("Error:", error);
      Swal.fire("Error", "Error de conexión", "error");
    }
  };

  // Evitar mostrar el módulo de cobros para laboratorio
  if (mostrarCobro && servicioSeleccionado && servicioSeleccionado.key !== "laboratorio") {
    return (
      <CobroModuloFinal
        paciente={paciente}
        servicio={servicioSeleccionado}
        onCobroCompleto={manejarCobroCompleto}
        onCancelar={manejarCancelarCobro}
      />
    );
  }

  return (
    <div className="mt-4 rounded-xl border border-blue-200 bg-gradient-to-r from-blue-50 to-cyan-50 p-4">
      <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
        <h3 className="text-lg font-semibold text-blue-800">
          Paso 3: Cotizar servicio para {nombreCompletoPaciente(paciente)}
        </h3>
        <span className="rounded-full bg-white px-3 py-1 text-xs font-bold text-blue-700 border border-blue-200">
          Acciones rapidas
        </span>
      </div>
      <p className="mb-3 text-sm text-blue-700">
        Selecciona el servicio y el sistema te llevara directamente al flujo de cotizacion o agendamiento.
      </p>
      
      <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
        {serviciosBase.map((servicio) => (
          <button
            key={servicio.key}
            onClick={() => manejarSeleccionServicio(servicio)}
            className="flex items-center justify-center gap-2 p-4 bg-white border border-blue-300 rounded-lg hover:bg-blue-100 hover:border-blue-400 transition-colors font-medium text-blue-700 hover:text-blue-800"
          >
            <span className="text-2xl">{servicio.icon}</span>
            <span>{servicio.label}</span>
            {servicio.requiresPayment && (
              <span className="text-green-600 text-sm">💰</span>
            )}
          </button>
        ))}

        <button
          key="procedimientos"
          onClick={() => manejarSeleccionServicio({ key: "procedimiento", label: "Procedimientos", icon: "🛠️", requiresPayment: true })}
          className="flex items-center justify-center gap-2 p-4 bg-white border border-orange-300 rounded-lg hover:bg-orange-100 hover:border-orange-400 transition-colors font-medium text-orange-700 hover:text-orange-800"
        >
          <span className="text-2xl">🛠️</span>
          <span>Procedimientos</span>
          <span className="text-green-600 text-sm">💰</span>
        </button>
      </div>
      
      <div className="mt-3 rounded-lg border border-blue-100 bg-white px-3 py-2 text-xs text-gray-700 text-center">
        💰 Requiere pago previo | Consulta medica se agenda primero y se cobra segun flujo.
      </div>
    </div>
  );
}

export default ServiciosSelector;
