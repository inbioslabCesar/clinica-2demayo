import DiagnosticoCIE10Selector from "../diagnostico/DiagnosticoCIE10Selector";
import { EVAL_MED_SISTEMAS } from "../../utils/evaluacionMedicaOcupacional";
import { OFT_ANTECEDENTES, OFT_AV_OPCIONES, OFT_HALLAZGOS } from "../../utils/oftalmologiaOcupacional";
import { EKG_IMAGEN_MAX_CHARS, EKG_PARAMETROS } from "../../utils/ekgOcupacional";

function CampoClinico({ label, value, onChange, type = "text", unit = "", multiline = false, disabled = false }) {
  return (
    <label className="block min-w-0 text-xs font-medium text-slate-700">
      <span className="mb-1 block">{label}</span>
      <span className="flex items-center rounded border border-slate-300 bg-white focus-within:border-cyan-500 focus-within:ring-1 focus-within:ring-cyan-500">
        {multiline ? (
          <textarea className="min-h-20 w-full resize-y rounded border-0 px-2 py-1.5 text-xs outline-none" value={value ?? ""} onChange={(event) => onChange(event.target.value)} disabled={disabled} />
        ) : (
          <input type={type} className="min-w-0 flex-1 rounded border-0 px-2 py-1.5 text-xs outline-none" value={value ?? ""} onChange={(event) => onChange(event.target.value)} disabled={disabled} />
        )}
        {!multiline && unit ? <span className="shrink-0 pr-2 text-[11px] text-slate-500">{unit}</span> : null}
      </span>
    </label>
  );
}

function SeleccionClinica({ label, value, options, onChange, disabled }) {
  return (
    <label className="block min-w-0 text-xs font-medium text-slate-700">
      <span className="mb-1 block">{label}</span>
      <select className="h-9 w-full rounded border border-slate-300 bg-white px-2 text-xs outline-none focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500" value={value ?? ""} onChange={(event) => onChange(event.target.value)} disabled={disabled}>
        {options.map(([optionValue, optionLabel]) => <option key={optionValue} value={optionValue}>{optionLabel}</option>)}
      </select>
    </label>
  );
}

function SeccionClinica({ title, children }) {
  return (
    <section className="overflow-hidden rounded border border-slate-200 bg-white">
      <h4 className="border-b border-cyan-200 bg-cyan-50 px-3 py-2 text-xs font-bold uppercase text-cyan-900">{title}</h4>
      <div className="p-3">{children}</div>
    </section>
  );
}

const EPWORTH_QUESTIONS = [
  ["p1", "Sentado leyendo"],
  ["p2", "Viendo televisión"],
  ["p3", "Sentado inactivo en lugar público"],
  ["p4", "Como pasajero en auto por una hora"],
  ["p5", "Descansando echado por la tarde"],
  ["p6", "Sentado charlando con alguien"],
  ["p7", "Sentado después de una comida sin alcohol"],
  ["p8", "En auto detenido unos minutos en tráfico"],
];

const FOBIA_ESTRES_QUESTIONS = [
  ["p1", "Tendencia a sufrir frecuentes dolores de cabeza"],
  ["p2", "Sensación constante de tensión"],
  ["p3", "Cansancio excesivo la mayor parte del tiempo"],
  ["p4", "Sensación de presión en la cabeza"],
  ["p5", "Falta de energía e impulso"],
  ["p6", "Temblores, sudoración o taquicardia"],
  ["p7", "Problemas de sueño o pesadillas"],
  ["p8", "Sensación de ahogo sin razón"],
  ["p9", "Conclusiones catastróficas con facilidad"],
  ["p10", "Hipersensibilidad emocional"],
  ["p11", "Encontrar algo por lo que preocuparse"],
  ["p12", "Pensamientos negativos al relajarse"],
  ["p13", "Conciencia excesiva de sensaciones corporales"],
  ["p14", "Reaccionar en exceso a problemas pequeños"],
  ["p15", "Anticipar que sucederá lo peor"],
  ["p16", "Necesidad de controlar todo a distancia"],
  ["p17", "Tomarse a nivel personal lo que sale mal"],
  ["p18", "Sobresaltos ante estímulos menores"],
  ["p19", "Dificultad para concentrarse"],
  ["p20", "Oleadas de miedo o pánico sin causa"],
  ["p21", "Indecisión excesiva"],
  ["p22", "Sensación de perder el control de situaciones"],
];

function formatearResumenLaboratorio(parametros) {
  if (!Array.isArray(parametros) || parametros.length === 0) return "";
  const lineas = parametros
    .filter((parametro) => parametro && typeof parametro === "object")
    .map((parametro) => {
      const nombre = String(parametro.nombre || "").trim();
      const valor = String(parametro.valor || "").trim();
      const unidad = String(parametro.unidad || "").trim();
      if (!nombre || !valor) return "";
      return unidad ? `${nombre}: ${valor} ${unidad}` : `${nombre}: ${valor}`;
    })
    .filter((linea) => linea !== "");
  return lineas.join("\n");
}

/** Reduce una imagen (máx. 1100 px de lado, JPEG) y la devuelve como data URL; baja la calidad hasta que quepa en `maxChars`. */
function reducirImagenADataUrl(archivo, maxChars) {
  return new Promise((resolve, reject) => {
    if (!archivo.type.startsWith("image/")) {
      reject(new Error("Seleccione un archivo de imagen"));
      return;
    }
    const url = URL.createObjectURL(archivo);
    const img = new Image();
    img.onload = () => {
      URL.revokeObjectURL(url);
      const escala = Math.min(1, 1100 / Math.max(img.width, img.height));
      const canvas = document.createElement("canvas");
      canvas.width = Math.max(1, Math.round(img.width * escala));
      canvas.height = Math.max(1, Math.round(img.height * escala));
      const ctx = canvas.getContext("2d");
      ctx.fillStyle = "#ffffff";
      ctx.fillRect(0, 0, canvas.width, canvas.height);
      ctx.drawImage(img, 0, 0, canvas.width, canvas.height);
      for (const calidad of [0.85, 0.7, 0.55, 0.4]) {
        const dataUrl = canvas.toDataURL("image/jpeg", calidad);
        if (dataUrl.length <= maxChars) {
          resolve(dataUrl);
          return;
        }
      }
      reject(new Error("La imagen es demasiado grande incluso reducida; use una de menor resolución"));
    };
    img.onerror = () => {
      URL.revokeObjectURL(url);
      reject(new Error("No se pudo leer la imagen"));
    };
    img.src = url;
  });
}

export default function FormatoClinicoCampos({ templateCode, datos, onChange, onAudiometriaChange, onParametroChange, disabled, otrosResultados = [] }) {
  const safeDatos = datos && typeof datos === "object" ? datos : {};
  const field = (key, label, options = {}) => <CampoClinico key={key} label={label} value={safeDatos[key]} onChange={(value) => onChange(key, value)} disabled={disabled} {...options} />;

  if (templateCode === "triaje_clinico") {
    return (
      <div className="space-y-3 rounded border border-slate-200 bg-slate-50 p-3">
        <h4 className="text-sm font-semibold text-slate-800">Signos vitales y antropometria</h4>
        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
          {field("presion_sistolica", "Presion sistolica", { type: "number", unit: "mmHg" })}
          {field("presion_diastolica", "Presion diastolica", { type: "number", unit: "mmHg" })}
          {field("frecuencia_cardiaca", "Frecuencia cardiaca", { type: "number", unit: "lpm" })}
          {field("frecuencia_respiratoria", "Frecuencia respiratoria", { type: "number", unit: "rpm" })}
          {field("temperatura", "Temperatura", { type: "number", unit: "°C" })}
          {field("saturacion_oxigeno", "Saturacion de oxigeno", { type: "number", unit: "%" })}
          {field("peso_kg", "Peso", { type: "number", unit: "kg" })}
          {field("talla_cm", "Talla", { type: "number", unit: "cm" })}
          {field("perimetro_abdominal_cm", "Perimetro abdominal", { type: "number", unit: "cm" })}
          <CampoClinico label="IMC" value={safeDatos.imc} onChange={() => {}} unit="kg/m2" disabled />
        </div>
        {field("observaciones", "Observaciones", { multiline: true })}
      </div>
    );
  }

  if (templateCode === "audiometria_basica") {
    const frequencies = ["500", "1000", "2000", "3000", "4000", "6000", "8000"];
    return (
      <div className="space-y-3 rounded border border-slate-200 bg-slate-50 p-3">
        <h4 className="text-sm font-semibold text-slate-800">Umbrales audiometricos</h4>
        <div className="overflow-x-auto">
          <table className="w-full min-w-[680px] border-collapse text-xs">
            <thead><tr><th className="border border-slate-300 bg-slate-100 p-2 text-left">Oido</th>{frequencies.map((frequency) => <th key={frequency} className="border border-slate-300 bg-slate-100 p-2 text-center">{frequency} Hz</th>)}</tr></thead>
            <tbody>{[["od", "Derecho"], ["oi", "Izquierdo"]].map(([ear, label]) => <tr key={ear}><th className="border border-slate-300 p-2 text-left">{label}</th>{frequencies.map((frequency) => <td key={frequency} className="border border-slate-300 p-1"><input type="number" className="w-full min-w-16 rounded border border-slate-200 px-1 py-1 text-center" value={safeDatos[ear]?.[frequency] ?? ""} onChange={(event) => onAudiometriaChange(ear, frequency, event.target.value)} disabled={disabled} /></td>)}</tr>)}</tbody>
          </table>
        </div>
        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">{field("otoscopia_od", "Otoscopia OD")}{field("otoscopia_oi", "Otoscopia OI")}</div>
        {field("impresion", "Impresion audiometrica", { multiline: true })}
        {field("recomendaciones", "Recomendaciones", { multiline: true })}
      </div>
    );
  }
  if (templateCode === "lab_basico") {
    const parametros = Array.isArray(safeDatos.parametros) ? safeDatos.parametros : [];
        const resumenAuto = formatearResumenLaboratorio(parametros);
        const resumenActual = String(safeDatos.resultado_laboratorio_resumen || "").trim();
        const resumenVisible = resumenActual || resumenAuto;
    return (
      <div className="space-y-3 rounded border border-slate-200 bg-slate-50 p-3">
        <SeccionClinica title="Datos de la evaluación">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
            {field("responsable_evaluacion", "Responsable de la evaluación")}
            {field("tipo_muestra", "Tipo de muestra")}
            {field("condiciones_muestra", "Condiciones de la muestra")}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Resultados de laboratorio (resumen)">
          <CampoClinico
            label="Texto único de laboratorio"
            value={resumenVisible}
            multiline
            disabled={disabled}
            onChange={(value) => onChange("resultado_laboratorio_resumen", value)}
          />
          <p className="mt-2 text-[11px] text-slate-500">
            Se muestra en formato resumido para evitar renderizar todos los parámetros en esta vista.
          </p>
        </SeccionClinica>
        <SeccionClinica title="Interpretación">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {field("hallazgos", "Hallazgos", { multiline: true })}
            {field("conclusion", "Conclusión", { multiline: true })}
            <div className="md:col-span-2">{field("recomendaciones", "Recomendaciones", { multiline: true })}</div>
          </div>
        </SeccionClinica>
      </div>
    );
  }

  if (templateCode === "evaluacion_medica_ocupacional") {
    const legacyData = ["examen_fisico", "diagnostico", "antecedentes_personales", "antecedentes_ocupacionales"].some((value) => String(safeDatos[value] || "").trim() !== "");
    const diagnosticos = Array.isArray(safeDatos.diagnosticos) ? safeDatos.diagnosticos : [];
    const todosSin = EVAL_MED_SISTEMAS.every(([clave]) => safeDatos[`sis_${clave}`] !== "con");
    const marcarTodos = (estado) => EVAL_MED_SISTEMAS.forEach(([clave]) => onChange(`sis_${clave}`, estado));
    return (
      <div className="space-y-3 rounded border border-slate-200 bg-slate-50 p-3">
        <SeccionClinica title="Anamnesis, ectoscopia y estado mental">
          <div className="grid grid-cols-1 gap-3">
            {field("anamnesis", "Anamnesis", { multiline: true })}
            <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
              {field("ectoscopia", "Ectoscopia")}
              {field("estado_mental", "Estado mental")}
            </div>
          </div>
        </SeccionClinica>
        <SeccionClinica title="Examen físico por órganos y sistemas">
          <div className="mb-2 flex flex-wrap items-center gap-2">
            <button type="button" className="rounded border border-emerald-300 bg-emerald-50 px-2 py-1 text-xs font-semibold text-emerald-800 disabled:opacity-50" onClick={() => marcarTodos("sin")} disabled={disabled || todosSin}>Todo sin hallazgos</button>
            <span className="text-[11px] text-slate-500">Marque «Con hallazgos» solo en los sistemas alterados y descríbalos.</span>
          </div>
          <div className="space-y-1.5">
            {EVAL_MED_SISTEMAS.map(([clave, etiqueta]) => {
              const con = safeDatos[`sis_${clave}`] === "con";
              return (
                <div key={clave} className={`grid grid-cols-1 items-center gap-2 rounded border p-2 md:grid-cols-[200px_210px_1fr] ${con ? "border-amber-300 bg-amber-50" : "border-slate-200 bg-white"}`}>
                  <p className="text-xs font-semibold text-slate-700">{etiqueta}</p>
                  <div className="flex gap-3 text-xs">
                    <label className="flex items-center gap-1"><input type="radio" name={`sis_${clave}`} checked={!con} onChange={() => onChange(`sis_${clave}`, "sin")} disabled={disabled} />Sin hallazgos</label>
                    <label className="flex items-center gap-1"><input type="radio" name={`sis_${clave}`} checked={con} onChange={() => onChange(`sis_${clave}`, "con")} disabled={disabled} />Con hallazgos</label>
                  </div>
                  {con ? (
                    <input className="min-w-0 rounded border border-amber-300 bg-white px-2 py-1.5 text-xs outline-none focus:ring-1 focus:ring-amber-500" placeholder="Describa los hallazgos" value={safeDatos[`sis_${clave}_desc`] ?? ""} onChange={(event) => onChange(`sis_${clave}_desc`, event.target.value)} disabled={disabled} />
                  ) : <span />}
                </div>
              );
            })}
          </div>
        </SeccionClinica>
        {Array.isArray(otrosResultados) && otrosResultados.length > 0 ? (
          <SeccionClinica title="Conclusiones de los demás exámenes de la orden (solo lectura)">
            <div className="space-y-2">
              {otrosResultados.map((r) => (
                <div key={r.detalle_id} className="rounded border border-slate-200 bg-white p-2">
                  <p className="text-[11px] font-bold uppercase text-slate-500">{r.examen}</p>
                  <p className="mt-0.5 whitespace-pre-line text-xs text-slate-800">{r.texto}</p>
                </div>
              ))}
            </div>
          </SeccionClinica>
        ) : null}
        <SeccionClinica title="Diagnóstico médico ocupacional">
          <div className="space-y-3">
            {field("conclusion", "Diagnóstico principal", { multiline: true })}
            <DiagnosticoCIE10Selector
              diagnosticos={diagnosticos}
              setDiagnosticos={(updater) => onChange("diagnosticos", typeof updater === "function" ? updater(diagnosticos) : updater)}
            />
            {field("conclusion_otros", "Otros (conclusiones adicionales)", { multiline: true })}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Recomendaciones">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {field("recomendaciones", "Recomendaciones", { multiline: true })}
            {field("observaciones", "Observaciones", { multiline: true })}
          </div>
        </SeccionClinica>
        {legacyData ? (
          <SeccionClinica title="Información del formato anterior">
            <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
              {field("motivo_evaluacion", "Motivo (anterior)")}
              {field("antecedentes_ocupacionales", "Antecedentes ocupacionales (anterior)", { multiline: true })}
              {field("antecedentes_personales", "Antecedentes personales (anterior)", { multiline: true })}
              {field("examen_fisico", "Examen físico (anterior)", { multiline: true })}
              {field("diagnostico", "Diagnóstico (anterior)", { multiline: true })}
            </div>
          </SeccionClinica>
        ) : null}
      </div>
    );
  }

  if (templateCode === "oftalmologia_basica") {
    const legacyData = ["agudeza_visual_od", "agudeza_visual_oi", "vision_colores", "impresion"].some((value) => String(safeDatos[value] || "").trim() !== "");
    const opcionesAv = (conVacio) => [...(conVacio ? [["", "—"]] : []), ...OFT_AV_OPCIONES.map((v) => [v, v])];
    const siNo = (key, label) => (
      <div key={key} className="flex items-center justify-between gap-2 rounded border border-slate-200 bg-white px-2 py-1.5 text-xs">
        <span className="font-medium text-slate-700">{label}</span>
        <span className="flex gap-3">
          <label className="flex items-center gap-1"><input type="radio" name={key} checked={String(safeDatos[key]) === "1"} onChange={() => onChange(key, "1")} disabled={disabled} />Sí</label>
          <label className="flex items-center gap-1"><input type="radio" name={key} checked={String(safeDatos[key]) !== "1"} onChange={() => onChange(key, "0")} disabled={disabled} />No</label>
        </span>
      </div>
    );
    const par = (base, label, options = {}) => (
      <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
        {field(`${base}_od`, `${label} — OD`, options)}
        {field(`${base}_oi`, `${label} — OI`, options)}
      </div>
    );
    return (
      <div className="space-y-3 rounded border border-slate-200 bg-slate-50 p-3">
        <SeccionClinica title="Evaluador">{field("evaluador", "Evaluado por")}</SeccionClinica>
        <SeccionClinica title="Antecedentes oculares">
          <div className="grid grid-cols-1 gap-2 md:grid-cols-3">
            {OFT_ANTECEDENTES.map(([key, label]) => siNo(key, label))}
          </div>
          {String(safeDatos.a_otros) === "1" ? <div className="mt-2">{field("a_otros_desc", "Especifique «Otros»")}</div> : null}
        </SeccionClinica>
        <SeccionClinica title="Agudeza visual">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {[["viscer", "Visión de cerca"], ["vislej", "Visión de lejos"]].map(([k, titulo]) => (
              <div key={k} className="rounded border border-slate-200 bg-white p-2">
                <p className="mb-2 text-xs font-bold uppercase text-slate-600">{titulo}</p>
                <div className="grid grid-cols-2 gap-2">
                  <SeleccionClinica label="Sin correctores — OD" value={safeDatos[`av_${k}_sc_od`]} options={opcionesAv(false)} onChange={(v) => onChange(`av_${k}_sc_od`, v)} disabled={disabled} />
                  <SeleccionClinica label="Sin correctores — OI" value={safeDatos[`av_${k}_sc_oi`]} options={opcionesAv(false)} onChange={(v) => onChange(`av_${k}_sc_oi`, v)} disabled={disabled} />
                  <SeleccionClinica label="Con correctores — OD" value={safeDatos[`av_${k}_cc_od`]} options={opcionesAv(true)} onChange={(v) => onChange(`av_${k}_cc_od`, v)} disabled={disabled} />
                  <SeleccionClinica label="Con correctores — OI" value={safeDatos[`av_${k}_cc_oi`]} options={opcionesAv(true)} onChange={(v) => onChange(`av_${k}_cc_oi`, v)} disabled={disabled} />
                </div>
              </div>
            ))}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Hallazgos (marcar los presentes)">
          <div className="overflow-x-auto">
            <table className="w-full text-xs">
              <thead><tr className="text-left text-slate-500"><th className="py-1">Hallazgo</th><th className="w-16 text-center">OD</th><th className="w-16 text-center">OI</th></tr></thead>
              <tbody>
                {OFT_HALLAZGOS.map(([k, label]) => (
                  <tr key={k} className="border-t border-slate-200">
                    <td className="py-1 font-medium text-slate-700">{label}</td>
                    {["od", "oi"].map((ojo) => (
                      <td key={ojo} className="text-center"><input type="checkbox" checked={String(safeDatos[`h_${k}_${ojo}`]) === "1"} onChange={(e) => onChange(`h_${k}_${ojo}`, e.target.checked ? "1" : "0")} disabled={disabled} /></td>
                    ))}
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
          {String(safeDatos.h_otros_od) === "1" || String(safeDatos.h_otros_oi) === "1" ? <div className="mt-2">{field("h_otros_desc", "Especifique «Otros»")}</div> : null}
        </SeccionClinica>
        <SeccionClinica title="Pruebas complementarias">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {par("cp", "Campimetría por confrontación")}
            {par("t", "Tonometría", { unit: "mmHg" })}
            {field("vp", "Visión de profundidad")}
            {field("vc_vn", "Visión nocturna")}
            {par("vc", "Visión de colores (Ishihara)")}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Fondo de ojo">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {par("fo_rcd", "R.C.D.")}
            {par("fo_av", "A.V.")}
            {par("fo_macula", "Mácula")}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Diagnóstico">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {field("d_od", "Ojo derecho", { multiline: true })}
            {field("d_oi", "Ojo izquierdo", { multiline: true })}
            <div className="md:col-span-2">{field("obs", "Observaciones", { multiline: true })}</div>
          </div>
        </SeccionClinica>
        {legacyData ? (
          <SeccionClinica title="Información del formato anterior">
            <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
              {field("agudeza_visual_od", "Agudeza visual OD (anterior)")}
              {field("agudeza_visual_oi", "Agudeza visual OI (anterior)")}
              {field("vision_colores", "Visión de colores (anterior)")}
              {field("impresion", "Impresión (anterior)", { multiline: true })}
            </div>
          </SeccionClinica>
        ) : null}
      </div>
    );
  }

  if (templateCode === "ekg_basico") {
    const legacyData = ["frecuencia", "eje", "hallazgos"].some((value) => String(safeDatos[value] || "").trim() !== "");
    return (
      <div className="space-y-3 rounded border border-slate-200 bg-slate-50 p-3">
        <SeccionClinica title="Evaluador y antecedentes">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {field("evaluador", "Evaluado por")}
            {field("antecedentes", "Antecedentes patológicos", { multiline: true })}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Trazado del electrocardiograma">
          {safeDatos.imagen ? <img src={safeDatos.imagen} alt="Trazado del electrocardiograma" className="mx-auto mb-2 max-h-72 rounded border border-slate-200 bg-white" /> : <p className="mb-2 text-xs text-slate-500">Sin imagen. Adjunte una foto o captura del trazado (se reduce automáticamente).</p>}
          <div className="flex flex-wrap items-center gap-2 text-xs">
            <label className={`cursor-pointer rounded border border-cyan-300 bg-cyan-50 px-3 py-1.5 font-semibold text-cyan-800 ${disabled ? "pointer-events-none opacity-50" : ""}`}>
              {safeDatos.imagen ? "Reemplazar imagen" : "Adjuntar imagen"}
              <input type="file" accept="image/*" className="hidden" disabled={disabled} onChange={async (event) => {
                const archivo = event.target.files?.[0];
                event.target.value = "";
                if (!archivo) return;
                try {
                  onChange("imagen", await reducirImagenADataUrl(archivo, EKG_IMAGEN_MAX_CHARS));
                } catch (err) {
                  window.alert(err?.message || "No se pudo cargar la imagen");
                }
              }} />
            </label>
            {safeDatos.imagen ? <button type="button" className="rounded border border-slate-300 px-3 py-1.5 text-slate-700 disabled:opacity-50" onClick={() => onChange("imagen", "")} disabled={disabled}>Quitar</button> : null}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Parámetros">
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {EKG_PARAMETROS.map(([key, label]) => field(key, label))}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Conclusión">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {field("conclusion", "Conclusión", { multiline: true })}
            {field("comentario", "Comentario", { multiline: true })}
            <div className="md:col-span-2">{field("obs", "Observaciones", { multiline: true })}</div>
          </div>
        </SeccionClinica>
        {legacyData ? (
          <SeccionClinica title="Información del formato anterior">
            <div className="grid grid-cols-1 gap-3 md:grid-cols-3">
              {field("frecuencia", "Frecuencia (anterior)")}
              {field("eje", "Eje (anterior)")}
              {field("hallazgos", "Hallazgos (anterior)", { multiline: true })}
            </div>
          </SeccionClinica>
        ) : null}
      </div>
    );
  }

  if (templateCode === "psicologia_basica") {
    const legacyData = [safeDatos.hallazgos, safeDatos.diagnostico, safeDatos.conclusion].some((value) => String(value || "").trim() !== "");
    const select = (key, label, options) => <SeleccionClinica key={key} label={label} value={safeDatos[key]} options={options} onChange={(value) => onChange(key, value)} disabled={disabled} />;
    return (
      <div className="space-y-3 rounded border border-slate-200 bg-slate-50 p-3">
        <SeccionClinica title="Responsable y motivo de evaluación">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {field("responsable_evaluacion", "Responsable de la evaluación")}
            {field("motivo_evaluacion", "Motivo de evaluación")}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Observación de conductas">
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
            {select("presentacion", "Presentación", [["adecuada", "Adecuada"], ["inadecuada", "Inadecuada"]])}
            {select("postura", "Postura", [["erguida", "Erguida"], ["encorvada", "Encorvada"]])}
            {select("discurso_ritmo", "Ritmo del discurso", [["lento", "Lento"], ["rapido", "Rápido"], ["fluido", "Fluido"]])}
            {select("discurso_tono", "Tono del discurso", [["bajo", "Bajo"], ["moderado", "Moderado"], ["alto", "Alto"]])}
            {select("discurso_articulacion", "Articulación", [["con_dificultad", "Con dificultad"], ["sin_dificultad", "Sin dificultad"]])}
            {select("orientacion_tiempo", "Orientación en tiempo", [["orientado", "Orientado"], ["desorientado", "Desorientado"]])}
            {select("orientacion_espacio", "Orientación en espacio", [["orientado", "Orientado"], ["desorientado", "Desorientado"]])}
            {select("orientacion_persona", "Orientación en persona", [["orientado", "Orientado"], ["desorientado", "Desorientado"]])}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Resultados de la evaluación">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
            {field("nivel_intelectual", "Nivel intelectual")}
            {field("coordinacion_visomotriz", "Coordinación visomotriz")}
            {field("nivel_memoria", "Nivel de memoria")}
            {field("personalidad", "Personalidad")}
            {field("afectividad", "Afectividad")}
          </div>
        </SeccionClinica>
        <SeccionClinica title="Conclusiones y recomendaciones">
          <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
            {field("conclusion_cognitiva", "Área cognitiva", { multiline: true })}
            {field("conclusion_emocional", "Área emocional", { multiline: true })}
            {field("recomendaciones", "Recomendaciones", { multiline: true })}
            {field("observaciones", "Observaciones", { multiline: true })}
          </div>
        </SeccionClinica>
        {legacyData ? (
          <SeccionClinica title="Información del formato anterior">
            <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
              {field("hallazgos", "Hallazgos anteriores", { multiline: true })}
              {field("diagnostico", "Diagnóstico anterior", { multiline: true })}
              <div className="md:col-span-2">{field("conclusion", "Conclusión anterior", { multiline: true })}</div>
            </div>
          </SeccionClinica>
        ) : null}
      </div>
    );
  }

  if (templateCode === "epworth_test") {
    const total = EPWORTH_QUESTIONS.reduce((acc, [key]) => acc + Number(safeDatos[key] || 0), 0);
    const optionLabel = [
      ["", "Seleccionar"],
      ["0", "0 - Nunca se adormilaría"],
      ["1", "1 - Pocas posibilidades"],
      ["2", "2 - Moderadas posibilidades"],
      ["3", "3 - Grandes posibilidades"],
    ];
    return (
      <div className="space-y-3 rounded border border-slate-200 bg-slate-50 p-3">
        <SeccionClinica title="Test de Epworth">
          <p className="mb-3 text-xs text-slate-600">Valorar cada respuesta como promedio de todos los días y a lo largo de todo el día.</p>
          <div className="space-y-2">
            {EPWORTH_QUESTIONS.map(([key, label], index) => (
              <div key={key} className="grid grid-cols-1 gap-2 rounded border border-slate-200 bg-white p-2 md:grid-cols-[1fr_280px]">
                <p className="text-xs font-medium text-slate-700">{index + 1}. {label}</p>
                <SeleccionClinica label="Respuesta" value={safeDatos[key]} options={optionLabel} onChange={(value) => onChange(key, value)} disabled={disabled} />
              </div>
            ))}
          </div>
          <div className="mt-3 rounded border border-cyan-200 bg-cyan-50 px-3 py-2 text-xs font-semibold text-cyan-900">Suma total de puntos: {Number.isFinite(total) ? total : 0}</div>
        </SeccionClinica>
        <SeccionClinica title="Observaciones">
          {field("obs", "Observaciones", { multiline: true })}
        </SeccionClinica>
      </div>
    );
  }

  if (templateCode === "fobia_estres") {
    const totalSi = FOBIA_ESTRES_QUESTIONS.reduce((acc, [key]) => acc + (String(safeDatos[key] || "").toUpperCase() === "SI" ? 1 : 0), 0);
    const optionLabel = [
      ["", "Seleccionar"],
      ["SI", "SI"],
      ["NO", "NO"],
    ];
    return (
      <div className="space-y-3 rounded border border-slate-200 bg-slate-50 p-3">
        <SeccionClinica title="Test de Fobias y Estrés">
          <p className="mb-3 text-xs text-slate-600">Responder SI si te afecta habitualmente, y NO si no te afecta en absoluto.</p>
          <div className="space-y-2">
            {FOBIA_ESTRES_QUESTIONS.map(([key, label], index) => (
              <div key={key} className="grid grid-cols-1 gap-2 rounded border border-slate-200 bg-white p-2 md:grid-cols-[1fr_180px]">
                <p className="text-xs font-medium text-slate-700">{index + 1}. {label}</p>
                <SeleccionClinica label="Respuesta" value={String(safeDatos[key] || "").toUpperCase()} options={optionLabel} onChange={(value) => onChange(key, String(value || "").toUpperCase())} disabled={disabled} />
              </div>
            ))}
          </div>
          <div className="mt-3 rounded border border-amber-200 bg-amber-50 px-3 py-2 text-xs font-semibold text-amber-900">Respuestas "SI": {totalSi}</div>
        </SeccionClinica>
        <SeccionClinica title="Observaciones">
          {field("obs", "Observaciones", { multiline: true })}
        </SeccionClinica>
      </div>
    );
  }

  const camposPorTemplate = templateCode === "evaluacion_medica_ocupacional"
    ? [["motivo_evaluacion", "Motivo de evaluacion"], ["antecedentes_ocupacionales", "Antecedentes ocupacionales"], ["antecedentes_personales", "Antecedentes personales"], ["anamnesis", "Anamnesis"], ["examen_fisico", "Examen fisico"], ["diagnostico", "Diagnostico"], ["conclusion", "Conclusion"], ["recomendaciones", "Recomendaciones"]]
    : templateCode === "oftalmologia_basica"
      ? [["agudeza_visual_od", "Agudeza visual OD"], ["agudeza_visual_oi", "Agudeza visual OI"], ["vision_colores", "Vision de colores"], ["impresion", "Impresion oftalmologica"], ["recomendaciones", "Recomendaciones"]]
      : templateCode === "ekg_basico"
        ? [["ritmo", "Ritmo"], ["frecuencia", "Frecuencia"], ["eje", "Eje"], ["hallazgos", "Hallazgos"], ["conclusion", "Conclusion"]]
        : [["motivo", "Motivo"], ["hallazgos", "Hallazgos"], ["conclusion", "Conclusion"], ["recomendaciones", "Recomendaciones"]];

  return <div className="grid grid-cols-1 gap-3 rounded border border-slate-200 bg-slate-50 p-3 md:grid-cols-2">{camposPorTemplate.map(([key, label]) => field(key, label, { multiline: true }))}</div>;
}