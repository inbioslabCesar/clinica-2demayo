import { useState } from "react";
import Swal from "sweetalert2";
import { resolveAppUrl } from "../../utils/apiClient";
import { getMedicoAccentColor, getMedicoSoftColor } from "../../utils/medicoAccent";
import { inicialesMedico, rutaMiniatura } from "../../utils/fotoMedico";

// Foto redonda del médico (miniatura); sin foto, sus iniciales con el color propio del médico.
// Con `ampliable`, al hacer clic se ve la foto grande.
export default function AvatarMedico({ medico, nombre = "", apellido = "", foto = "", tamano = 36, ampliable = false, className = "" }) {
  const nom = medico?.nombre ?? nombre;
  const ape = medico?.apellido ?? apellido;
  const ruta = medico?.foto ?? foto ?? "";
  const [fallo, setFallo] = useState({ ruta: "", error: false });
  const hayFoto = Boolean(ruta) && !(fallo.error && fallo.ruta === ruta);
  const nombreCompleto = `${nom || ""} ${ape || ""}`.trim();
  const caja = { width: tamano, height: tamano, minWidth: tamano };

  if (!hayFoto) {
    const clave = nombreCompleto || "medico";
    return (
      <span
        className={`inline-flex flex-shrink-0 items-center justify-center rounded-full font-bold ${className}`}
        style={{ ...caja, fontSize: Math.max(10, Math.round(tamano * 0.38)), backgroundColor: getMedicoSoftColor(clave), color: getMedicoAccentColor(clave) }}
        aria-hidden="true"
        title={nombreCompleto}
      >
        {inicialesMedico(nom, ape)}
      </span>
    );
  }

  const ampliar = (e) => {
    e.stopPropagation();
    Swal.fire({ title: nombreCompleto || "Médico", imageUrl: resolveAppUrl(ruta), imageAlt: nombreCompleto, imageWidth: 320, showConfirmButton: false, showCloseButton: true });
  };

  const imagen = (
    <img
      src={resolveAppUrl(rutaMiniatura(ruta))}
      alt={nombreCompleto}
      title={nombreCompleto}
      loading="lazy"
      onError={() => setFallo({ ruta, error: true })}
      className={`flex-shrink-0 rounded-full border border-slate-200 object-cover ${className}`}
      style={caja}
    />
  );
  if (!ampliable) return imagen;
  return (
    <button type="button" onClick={ampliar} className="flex-shrink-0 rounded-full focus:outline-none focus:ring-2 focus:ring-slate-400" aria-label={`Ver foto de ${nombreCompleto}`}>
      {imagen}
    </button>
  );
}
