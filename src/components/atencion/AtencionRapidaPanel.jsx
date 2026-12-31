import { useState } from "react";
import { useNavigate } from "react-router-dom";
import LanzadorAtencion from "./LanzadorAtencion";
import { urlMesaAtencion } from "../../utils/inicioAtencion";

// Entrada rápida del Dashboard: cotizar, cotizar sin datos (solo precios) o reservar una cita. Todo abre el mismo asistente
// de la Mesa de atención, así que las reglas (agenda, carrito, farmacia, fotos) son las mismas en todas partes.
export default function AtencionRapidaPanel() {
  const navigate = useNavigate();
  const [abierto, setAbierto] = useState("");

  const sinDatos = () => navigate(urlMesaAtencion({ pacienteId: 0 }), { state: { pacienteId: 0, pacienteTemporal: { nombre: "Particular", apellido: "", dni: "" } } });

  const boton = "flex flex-1 items-center justify-center gap-2 rounded-xl border px-4 py-4 text-base font-semibold transition-colors";
  return (
    <div className="rounded-xl border border-slate-200 bg-white p-4">
      <div className="mb-3">
        <h3 className="text-sm font-bold text-slate-800">Atención rápida</h3>
        <p className="text-xs text-slate-500">Un asistente te va preguntando paso a paso: paciente, servicio, médico, día y hora.</p>
      </div>
      <div className="flex flex-col gap-2 sm:flex-row">
        <button type="button" onClick={() => setAbierto("cotizar")} className={`${boton} border-transparent text-white`} style={{ backgroundColor: "var(--color-primary)" }}>🧾 Cotizar atención</button>
        <button type="button" onClick={() => setAbierto("reserva")} className={`${boton} border-slate-300 bg-white text-slate-800 hover:bg-slate-50`}>📅 Reservar cita</button>
        <button type="button" onClick={sinDatos} className={`${boton} border-slate-300 bg-white text-slate-800 hover:bg-slate-50`}>💲 Precio sin datos</button>
      </div>
      {abierto === "cotizar" && <LanzadorAtencion onCerrar={() => setAbierto("")} />}
      {abierto === "reserva" && <LanzadorAtencion modo="reserva" volverA="/" onCerrar={() => setAbierto("")} />}
    </div>
  );
}
