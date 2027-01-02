import { Link } from "react-router-dom";
import useModulos from "../../hooks/useModulos";
import EnlaceHospitalizacion from "./EnlaceHospitalizacion";

export default function SidebarEnfermero({ onClose }) {
  const { tiene } = useModulos();
  const itemStyle = {
    color: "var(--color-secondary)",
  };

  return (
    <>
      <Link to="/panel-enfermero" className="py-2 px-3 rounded-lg hover:bg-white/70 font-medium" style={itemStyle} onClick={onClose}>
        Panel Enfermería
      </Link>
      <EnlaceHospitalizacion variante="simple" onClose={onClose} style={itemStyle} />
      {tiene("ocupacional") && (
        <Link to="/mis-triajes-ocupacionales" className="py-2 px-3 rounded-lg hover:bg-white/70 font-medium" style={itemStyle} onClick={onClose}>
          Triaje Ocupacional
        </Link>
      )}
      <Link to="/mi-firma-profesional" className="py-2 px-3 rounded-lg hover:bg-white/70 font-medium" style={itemStyle} onClick={onClose}>
        Mi Firma Profesional
      </Link>
    </>
  );
}