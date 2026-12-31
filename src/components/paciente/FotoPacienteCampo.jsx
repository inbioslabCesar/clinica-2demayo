import { useEffect, useRef, useState } from "react";
import usePacienteFoto from "../../hooks/usePacienteFoto";
import { validarFoto } from "../../utils/fotoPaciente";
import AvatarPaciente from "./AvatarPaciente";

// Campo "Foto del paciente" del registro: archivo o cámara, con la autorización del paciente (obligatoria) y "Quitar".
// No sube nada por sí mismo: el formulario la envía al guardar al paciente.
export default function FotoPacienteCampo({ pacienteId = 0, nombre = "", apellido = "", valor, onChange }) {
  const { archivo, autoriza, quitar } = valor;
  const fotoActual = usePacienteFoto(pacienteId);
  const entrada = useRef(null);
  const video = useRef(null);
  const flujo = useRef(null);
  const [camaraAbierta, setCamaraAbierta] = useState(false);
  const [error, setError] = useState("");
  const [vistaPrevia, setVistaPrevia] = useState("");

  useEffect(() => {
    if (!archivo) { setVistaPrevia(""); return undefined; }
    const url = URL.createObjectURL(archivo);
    setVistaPrevia(url);
    return () => URL.revokeObjectURL(url);
  }, [archivo]);

  const detenerCamara = () => {
    flujo.current?.getTracks().forEach((t) => t.stop());
    flujo.current = null;
    setCamaraAbierta(false);
  };
  useEffect(() => detenerCamara, []);

  const elegir = (e) => {
    const f = e.target.files?.[0];
    if (!f) return;
    const msg = validarFoto(f);
    if (msg) { setError(msg); e.target.value = ""; return; }
    setError("");
    onChange({ ...valor, archivo: f, quitar: false });
  };

  const abrirCamara = async () => {
    setError("");
    if (!navigator.mediaDevices?.getUserMedia) { setError("Este navegador no permite usar la cámara. Sube un archivo."); return; }
    try {
      const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: "user", width: { ideal: 960 }, height: { ideal: 960 } }, audio: false });
      flujo.current = stream;
      setCamaraAbierta(true);
      window.setTimeout(() => { if (video.current) { video.current.srcObject = stream; video.current.play?.(); } }, 0);
    } catch {
      setError("No se pudo abrir la cámara. Revisa el permiso del navegador o sube un archivo.");
    }
  };

  const capturar = () => {
    const v = video.current;
    if (!v || !v.videoWidth) return;
    const lado = Math.min(v.videoWidth, v.videoHeight);
    const canvas = document.createElement("canvas");
    canvas.width = 640;
    canvas.height = 640;
    canvas.getContext("2d").drawImage(v, (v.videoWidth - lado) / 2, (v.videoHeight - lado) / 2, lado, lado, 0, 0, 640, 640);
    canvas.toBlob((blob) => {
      if (!blob) { setError("No se pudo capturar la foto."); return; }
      onChange({ ...valor, archivo: new File([blob], "camara.jpg", { type: "image/jpeg" }), quitar: false });
      detenerCamara();
    }, "image/jpeg", 0.9);
  };

  const hayFoto = Boolean(vistaPrevia) || (Boolean(fotoActual) && !quitar);

  return (
    <div className="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
      <h4 className="text-lg font-semibold text-gray-800">📷 Foto del paciente <span className="text-sm font-normal text-gray-500">(opcional)</span></h4>
      <div className="flex flex-wrap items-center gap-4">
        {vistaPrevia ? (
          <img src={vistaPrevia} alt="Vista previa" className="h-20 w-20 rounded-full border border-slate-200 object-cover" />
        ) : (
          <AvatarPaciente pacienteId={quitar ? 0 : pacienteId} nombre={nombre} apellido={apellido} tamano={80} />
        )}
        <div className="space-y-2">
          <div className="flex flex-wrap gap-2">
            <button type="button" onClick={() => entrada.current?.click()} className="rounded-lg border border-indigo-300 bg-white px-3 py-1.5 text-sm font-semibold text-indigo-700 hover:bg-indigo-50">{hayFoto ? "Cambiar archivo" : "Subir archivo"}</button>
            <button type="button" onClick={abrirCamara} disabled={camaraAbierta} className="rounded-lg border border-indigo-300 bg-white px-3 py-1.5 text-sm font-semibold text-indigo-700 hover:bg-indigo-50 disabled:opacity-50">📸 Tomar con la cámara</button>
            {hayFoto && (
              <button type="button" onClick={() => { setError(""); if (entrada.current) entrada.current.value = ""; onChange({ archivo: null, autoriza: false, quitar: Boolean(fotoActual) }); }} className="rounded-lg px-3 py-1.5 text-sm font-semibold text-red-600 hover:bg-red-50">Quitar foto</button>
            )}
          </div>
          <p className="text-xs text-gray-500">Solo con la autorización del paciente. Es privada: la ve únicamente el personal de la clínica.</p>
        </div>
      </div>

      {camaraAbierta && (
        <div className="space-y-2 rounded-lg bg-slate-900 p-3 text-center">
          <video ref={video} playsInline muted className="mx-auto max-h-64 rounded-lg" />
          <div className="flex justify-center gap-2">
            <button type="button" onClick={capturar} className="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700">Capturar</button>
            <button type="button" onClick={detenerCamara} className="rounded-lg bg-white/90 px-4 py-2 text-sm font-semibold text-slate-700">Cancelar</button>
          </div>
        </div>
      )}

      {archivo && (
        <label className="flex items-start gap-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
          <input type="checkbox" checked={Boolean(autoriza)} onChange={(e) => onChange({ ...valor, autoriza: e.target.checked })} className="mt-0.5 h-4 w-4" />
          <span><b>El paciente autoriza que se guarde su foto.</b> Sin esta casilla la foto no se guarda.</span>
        </label>
      )}
      <input ref={entrada} type="file" accept="image/jpeg,image/png,image/webp" className="hidden" onChange={elegir} />
      {error && <p className="text-sm text-red-600">{error}</p>}
    </div>
  );
}
