import { useEffect, useRef, useState } from "react";
import { validarFoto } from "../../utils/fotoMedico";
import AvatarMedico from "./AvatarMedico";

// Campo "Foto del médico" del registro: elegir, cambiar o quitar. No sube nada por sí mismo: el formulario guarda el
// archivo elegido junto con el médico (la foto se sube al guardar).
export default function FotoMedicoCampo({ nombre = "", apellido = "", fotoActual = "", archivo = null, quitar = false, onChange }) {
  const entrada = useRef(null);
  const [error, setError] = useState("");
  const [vistaPrevia, setVistaPrevia] = useState("");

  useEffect(() => {
    if (!archivo) { setVistaPrevia(""); return undefined; }
    const url = URL.createObjectURL(archivo);
    setVistaPrevia(url);
    return () => URL.revokeObjectURL(url);
  }, [archivo]);

  const elegir = (e) => {
    const f = e.target.files?.[0];
    if (!f) return;
    const msg = validarFoto(f);
    if (msg) { setError(msg); e.target.value = ""; return; }
    setError("");
    onChange({ archivo: f, quitar: false });
  };

  const hayFoto = Boolean(vistaPrevia) || (Boolean(fotoActual) && !quitar);

  return (
    <div className="space-y-2">
      <div className="flex items-center gap-4">
        {vistaPrevia ? (
          <img src={vistaPrevia} alt="Vista previa" className="h-20 w-20 rounded-full border border-slate-200 object-cover" />
        ) : (
          <AvatarMedico nombre={nombre} apellido={apellido} foto={quitar ? "" : fotoActual} tamano={80} />
        )}
        <div className="space-y-1.5">
          <div className="flex flex-wrap gap-2">
            <button type="button" onClick={() => entrada.current?.click()} className="rounded-lg border border-indigo-300 bg-white px-3 py-1.5 text-sm font-semibold text-indigo-700 hover:bg-indigo-50">
              {hayFoto ? "Cambiar foto" : "Elegir foto"}
            </button>
            {hayFoto && (
              <button type="button" onClick={() => { setError(""); if (entrada.current) entrada.current.value = ""; onChange({ archivo: null, quitar: Boolean(fotoActual) }); }} className="rounded-lg px-3 py-1.5 text-sm font-semibold text-red-600 hover:bg-red-50">
                Quitar
              </button>
            )}
          </div>
          <p className="text-xs text-gray-500">JPG, PNG o WebP, hasta 8 MB. Se recorta en cuadrado. Se guarda al guardar el médico.</p>
        </div>
      </div>
      <input ref={entrada} type="file" accept="image/jpeg,image/png,image/webp" className="hidden" onChange={elegir} />
      {error && <p className="text-sm text-red-600">{error}</p>}
    </div>
  );
}
