import { Link } from "react-router-dom";
import { Icon } from "@fluentui/react";
import useModulos from "../../hooks/useModulos";

// Enlace "Hospitalización" del menú: solo si la instalación tiene el módulo activo y el usuario el permiso.
// `can` es la función de permisos del menú; `variante` "simple" es el estilo de los menús de médico y enfermería.
export default function EnlaceHospitalizacion({ can = () => true, onClose, variante = "panel", style }) {
  const { tiene } = useModulos();
  if (!tiene("hospitalizacion") || !can("ver_hospitalizacion")) return null;
  if (variante === "simple") {
    return (
      <Link to="/hospitalizacion" className="py-2 px-3 rounded-lg hover:bg-white/70 font-medium flex items-center gap-2" style={style} onClick={onClose}>
        <Icon iconName="Hospital" className="text-xl" />
        Hospitalización
      </Link>
    );
  }
  return (
    <Link
      to="/hospitalizacion"
      className="py-2.5 px-3 rounded-lg text-indigo-700 hover:bg-gradient-to-r hover:from-indigo-50 hover:to-blue-100 font-medium flex items-center gap-3 transition-all duration-300"
      onClick={onClose}
    >
      <Icon iconName="Hospital" className="text-lg text-indigo-600" />
      <span>Hospitalización</span>
    </Link>
  );
}
