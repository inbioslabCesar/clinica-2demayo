import Swal from "sweetalert2";
import usePacienteFoto from "../../hooks/usePacienteFoto";
import { authFetch } from "../../utils/apiClient";
import { getMedicoAccentColor, getMedicoSoftColor } from "../../utils/medicoAccent";

// Foto redonda del paciente (solo si la autorizó); sin foto, su inicial. Con `ampliable`, clic para verla grande.
export default function AvatarPaciente({ pacienteId, nombre = "", apellido = "", tamano = 40, ampliable = false, className = "" }) {
  const url = usePacienteFoto(pacienteId);
  const completo = `${nombre || ""} ${apellido || ""}`.trim();
  const caja = { width: tamano, height: tamano, minWidth: tamano };

  if (!url) {
    const clave = completo || "paciente";
    return (
      <span
        className={`inline-flex flex-shrink-0 items-center justify-center rounded-full font-bold ${className}`}
        style={{ ...caja, fontSize: Math.max(10, Math.round(tamano * 0.4)), backgroundColor: getMedicoSoftColor(clave), color: getMedicoAccentColor(clave) }}
        aria-hidden="true"
      >
        {(String(nombre || apellido || "?").trim().charAt(0) || "?").toUpperCase()}
      </span>
    );
  }

  const ampliar = async (e) => {
    e.stopPropagation();
    try {
      const r = await authFetch(`api_paciente_foto.php?paciente_id=${Number(pacienteId)}`, { __skipAuthEvent: true });
      if (!r.ok) throw new Error("sin foto");
      const grande = URL.createObjectURL(await r.blob());
      await Swal.fire({ title: completo || "Paciente", imageUrl: grande, imageAlt: completo, imageWidth: 320, showConfirmButton: false, showCloseButton: true });
      URL.revokeObjectURL(grande);
    } catch { /* sin foto grande */ }
  };

  const imagen = <img src={url} alt={completo} title={completo} className={`flex-shrink-0 rounded-full border border-slate-200 object-cover ${className}`} style={caja} />;
  if (!ampliable) return imagen;
  return (
    <button type="button" onClick={ampliar} className="flex-shrink-0 rounded-full focus:outline-none focus:ring-2 focus:ring-slate-400" aria-label={`Ver foto de ${completo}`}>{imagen}</button>
  );
}
