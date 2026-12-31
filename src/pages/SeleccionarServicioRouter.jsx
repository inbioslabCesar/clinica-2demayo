import { lazy, Suspense } from "react";
import { useLocation } from "react-router-dom";
import { usaMesaAtencion } from "../utils/mesaAtencion";

const SeleccionarServicioPage = lazy(() => import("./SeleccionarServicioPage.jsx"));
const MesaAtencionPage = lazy(() => import("./MesaAtencionPage.jsx"));

export default function SeleccionarServicioRouter({ usuario }) {
  const location = useLocation();
  const Pantalla = usaMesaAtencion(location.search, location.state) ? MesaAtencionPage : SeleccionarServicioPage;
  return (
    <Suspense fallback={<div className="p-6 text-center text-sm text-slate-500">Cargando…</div>}>
      <Pantalla usuario={usuario} />
    </Suspense>
  );
}
