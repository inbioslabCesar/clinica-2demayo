import LanzadorAtencion from "../atencion/LanzadorAtencion";

/**
 * Reserva rápida de consulta: ahora usa el mismo asistente que la cotización (paciente → médico por ranking → día → hora → canal)
 * y continúa en "Agendar consulta" con todo ya lleno. Se conserva este componente para no cambiar las pantallas que lo abren.
 * Props: onClose, volverA (ruta a la que volver), medicoId y fecha opcionales (para empezar con ese médico y día).
 */
export default function ReservaRapida({ onClose, volverA = "/recordatorios-citas", medicoId = 0, fecha = "" }) {
  return <LanzadorAtencion modo="reserva" medicoId={medicoId} fecha={fecha} volverA={volverA} onCerrar={onClose} />;
}
