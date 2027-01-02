import { useState } from "react";
import TableroCamas from "../components/hospitalizacion/TableroCamas";
import GestionCamas from "../components/hospitalizacion/GestionCamas";
import MisHospitalizados from "../components/hospitalizacion/MisHospitalizados";

export default function HospitalizacionPage({ usuario }) {
  const esAdmin = usuario?.rol === "administrador";
  const esMedico = usuario?.rol === "medico" || esAdmin;
  const [tab, setTab] = useState(usuario?.rol === "medico" ? "mis" : "tablero");
  const boton = (clave, texto) => (
    <button type="button" onClick={() => setTab(clave)} className={`rounded-t px-4 py-2 text-sm font-semibold ${tab === clave ? "bg-indigo-600 text-white" : "bg-slate-200 text-slate-700"}`}>{texto}</button>
  );
  return (
    <main className="min-h-full bg-slate-50 px-4 py-5 sm:px-6 lg:px-8">
      <div className="mx-auto max-w-6xl space-y-4">
        <header className="border-b border-slate-200 pb-4">
          <p className="text-xs font-semibold uppercase tracking-wide text-indigo-700">Hospitalización</p>
          <h1 className="mt-1 text-2xl font-bold text-slate-900">Camas y pacientes hospitalizados</h1>
        </header>
        <div className="flex gap-2">{esMedico && boton("mis", "Mis hospitalizados")}{boton("tablero", "Tablero de camas")}{esAdmin && boton("camas", "Camas (configuración)")}</div>
        {tab === "mis" ? <MisHospitalizados /> : tab === "tablero" ? <TableroCamas /> : <GestionCamas />}
      </div>
    </main>
  );
}
