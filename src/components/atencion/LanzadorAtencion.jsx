import { useNavigate } from "react-router-dom";
import SelectorPacienteAtencion from "./SelectorPacienteAtencion";
import { urlMesaAtencion } from "../../utils/inicioAtencion";

// Abre "¿Para quién?" y, al elegir, lleva a la Mesa de atención (asistente) con el modo pedido:
//   modo "consulta": cotizar empezando por una consulta (opcionalmente con médico y fecha); modo "reserva": reservar una cita.
//   sin modo: cotización normal (el asistente pregunta qué necesita).
export default function LanzadorAtencion({ modo = "", medicoId = 0, fecha = "", volverA = "", titulo, permitirSinDatos, onCerrar }) {
  const navigate = useNavigate();
  const sinDatosPermitido = permitirSinDatos ?? modo !== "reserva";

  const irConPaciente = (p) => {
    onCerrar?.();
    navigate(urlMesaAtencion({ pacienteId: p.id, modo, medicoId, fecha, volverA }), { state: { pacienteId: Number(p.id) } });
  };
  const irSinDatos = (nombre) => {
    onCerrar?.();
    navigate(urlMesaAtencion({ pacienteId: 0, modo, medicoId, fecha, volverA }), {
      state: { pacienteId: 0, pacienteTemporal: { nombre: nombre || "Particular", apellido: "", dni: "" } },
    });
  };

  return (
    <SelectorPacienteAtencion
      titulo={titulo || (modo === "reserva" ? "¿Para quién es la cita?" : "¿Para quién es la atención?")}
      onElegir={irConPaciente}
      onSinDatos={sinDatosPermitido ? irSinDatos : undefined}
      onCerrar={onCerrar}
      permitirSinDatos={sinDatosPermitido}
    />
  );
}
