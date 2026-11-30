import { useState } from "react";
import { FaPills } from "react-icons/fa";
import Swal from "sweetalert2";
import { resolveAppUrl } from "../../utils/apiClient";
import { rutaMiniatura } from "../../utils/imagenMedicamento";

// Miniatura cuadrada del medicamento (con icono de relleno si no tiene foto). Con `ampliable`, al hacer clic muestra la foto grande.
export default function MiniaturaMedicamento({ medicamento, tamano = 40, ampliable = true, className = "" }) {
  const ruta = medicamento?.imagen_url || "";
  const [fallo, setFallo] = useState({ ruta: "", error: false });
  const hayFoto = Boolean(ruta) && !(fallo.error && fallo.ruta === ruta);
  const caja = { width: tamano, height: tamano, minWidth: tamano };

  if (!hayFoto) {
    return (
      <span
        className={`inline-flex items-center justify-center rounded-lg bg-slate-100 text-slate-400 flex-shrink-0 ${className}`}
        style={caja}
        aria-hidden="true"
      >
        <FaPills size={Math.round(tamano * 0.42)} />
      </span>
    );
  }

  const ampliar = (e) => {
    e.stopPropagation();
    Swal.fire({
      title: medicamento?.nombre || "Medicamento",
      text: [medicamento?.presentacion, medicamento?.concentracion].filter(Boolean).join(" · "),
      imageUrl: resolveAppUrl(ruta),
      imageAlt: medicamento?.nombre || "Medicamento",
      imageWidth: 360,
      showConfirmButton: false,
      showCloseButton: true,
    });
  };

  const imagen = (
    <img
      src={resolveAppUrl(rutaMiniatura(ruta))}
      alt={medicamento?.nombre || "Medicamento"}
      width={tamano}
      height={tamano}
      loading="lazy"
      decoding="async"
      onError={() => setFallo({ ruta, error: true })}
      className="h-full w-full rounded-lg border border-slate-200 bg-white object-contain"
    />
  );

  if (!ampliable) {
    return <span className={`inline-block flex-shrink-0 ${className}`} style={caja}>{imagen}</span>;
  }
  return (
    <button
      type="button"
      onClick={ampliar}
      title="Ver foto"
      className={`inline-block flex-shrink-0 cursor-zoom-in ${className}`}
      style={caja}
    >
      {imagen}
    </button>
  );
}
