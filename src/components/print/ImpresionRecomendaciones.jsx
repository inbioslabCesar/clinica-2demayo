import { BASE_URL } from "../../config/config";
import { formatColegiatura, formatProfesionalName } from "../../utils/profesionalDisplay";
import { resolverEdadDisplayClinica } from "../../utils/edadClinica";
import { obtenerCodigoDiagnostico, obtenerNombreDiagnostico } from "../../utils/diagnosticoImpresion";
import { parsearRecomendaciones } from "../../utils/recomendacionesImpresion";

function resolveLogoUrl(rawValue) {
  const raw = String(rawValue || "").trim();
  if (!raw) return "/2demayo.svg";
  if (/^(https?:\/\/|data:|blob:)/i.test(raw)) return raw;
  return `${BASE_URL}${raw.replace(/^\/+/, "")}`;
}

function formatearFecha(fecha) {
  return fecha.toLocaleDateString("es-PE", { day: "2-digit", month: "2-digit", year: "numeric" });
}

function formatearHora(fecha) {
  return fecha.toLocaleTimeString("es-PE", { hour: "2-digit", minute: "2-digit" });
}

const UNIDAD_EM = 1.6;

function LineaRecomendacion({ linea }) {
  if (linea.tipo === "vacia") return <div style={{ height: "0.7em" }} aria-hidden="true" />;

  const sangria = `${linea.nivel * UNIDAD_EM}em`;
  const estiloTexto = { whiteSpace: "pre-wrap", overflowWrap: "anywhere", minWidth: 0 };

  if (linea.tipo === "item") {
    return (
      <div className="flex items-start" style={{ marginLeft: sangria, breakInside: "avoid", pageBreakInside: "avoid", marginBottom: "0.15em" }}>
        <span style={{ minWidth: `${(linea.hueco || 1) * UNIDAD_EM}em`, paddingRight: "0.3em", flexShrink: 0 }}>{linea.marcador}</span>
        <span style={estiloTexto}>{linea.texto}</span>
      </div>
    );
  }

  return <p style={{ ...estiloTexto, marginLeft: sangria, breakInside: "avoid", pageBreakInside: "avoid", marginBottom: "0.15em" }}>{linea.texto}</p>;
}

/** Hoja A4 vertical con SOLO las recomendaciones del paciente (texto tal como se guardó), con los datos del médico y su firma. */
export default function ImpresionRecomendaciones({ paciente, medicoInfo, configuracionClinica, diagnosticos, recomendaciones }) {
  const ahora = new Date();
  const logoSrc = resolveLogoUrl(configuracionClinica?.logo_url);
  const firma = medicoInfo?.firma || null;
  const websiteDisplay = String(configuracionClinica?.website || "").trim().replace(/^https?:\/\//i, "") || "-";

  const nombrePaciente = `${paciente?.nombre || paciente?.nombres || ""} ${paciente?.apellido || paciente?.apellidos || ""}`.trim();
  const edad = resolverEdadDisplayClinica(paciente);
  const edadTexto = edad === "No registrada" ? "-" : edad;
  const diagnosticosArray = Array.isArray(diagnosticos) ? diagnosticos : [];
  const lineas = parsearRecomendaciones(recomendaciones);

  return (
    <div
      className="bg-white text-slate-900 print:text-black"
      style={{ width: "186mm", margin: "0 auto", position: "relative", fontFamily: "Arial, sans-serif", fontSize: "11.5pt", lineHeight: 1.4 }}
    >
      <div style={{ position: "relative", zIndex: 1 }}>
        <header className="border-b-2 border-slate-900 pb-2 mb-3">
          <div className="flex items-start justify-between gap-3">
            <div className="flex items-center gap-3">
              <img src={logoSrc} alt={configuracionClinica?.nombre_clinica || "Logo"} className="h-14 w-auto shrink-0 object-contain" />
              <div>
                <h1 className="font-bold uppercase" style={{ fontSize: "13pt", lineHeight: 1.2 }}>{configuracionClinica?.nombre_clinica || "Centro Médico"}</h1>
                {configuracionClinica?.slogan && <p style={{ fontSize: "9pt", color: configuracionClinica.slogan_color || "#374151" }}>{configuracionClinica.slogan}</p>}
                <p style={{ fontSize: "9pt" }}>RUC: {configuracionClinica?.ruc || "-"}</p>
                <p style={{ fontSize: "9pt" }}>Dirección: {configuracionClinica?.direccion || "-"}</p>
                <p style={{ fontSize: "9pt" }}>Tel: {configuracionClinica?.telefono || "-"} · Web: {websiteDisplay}</p>
              </div>
            </div>
            <div className="shrink-0 text-right" style={{ fontSize: "9.5pt" }}>
              <p className="font-bold">{formatProfesionalName(medicoInfo || {})}</p>
              <p>{medicoInfo?.especialidad}</p>
              <p>{formatColegiatura(medicoInfo || {})}</p>
              {medicoInfo?.rne && <p>RNE: {medicoInfo.rne}</p>}
            </div>
          </div>
        </header>

        <section className="mb-3 text-center">
          <h2 className="font-bold uppercase tracking-wide" style={{ fontSize: "16pt" }}>Recomendaciones para el paciente</h2>
          <p style={{ fontSize: "9.5pt", color: "#475569" }}>Fecha: {formatearFecha(ahora)} · Hora: {formatearHora(ahora)}</p>
        </section>

        <section className="mb-3 rounded border border-slate-300 p-2" style={{ breakInside: "avoid" }}>
          <p className="mb-1 border-b border-slate-300 font-semibold uppercase" style={{ fontSize: "10pt" }}>Datos del paciente</p>
          <div className="grid grid-cols-3 gap-x-3 gap-y-0.5" style={{ fontSize: "10.5pt" }}>
            <p className="col-span-3"><span className="font-semibold">Paciente:</span> {nombrePaciente || "-"}</p>
            <p><span className="font-semibold">DNI:</span> {paciente?.dni || "-"}</p>
            <p><span className="font-semibold">Edad:</span> {edadTexto}</p>
            <p><span className="font-semibold">Sexo:</span> {paciente?.sexo || "-"}</p>
          </div>
        </section>

        {diagnosticosArray.length > 0 && (
          <section className="mb-3 rounded border border-slate-300 p-2" style={{ breakInside: "avoid" }}>
            <p className="mb-1 border-b border-slate-300 font-semibold uppercase" style={{ fontSize: "10pt" }}>Diagnóstico</p>
            <div style={{ fontSize: "10.5pt" }}>
              {diagnosticosArray.map((diagnostico, index) => {
                const codigo = obtenerCodigoDiagnostico(diagnostico);
                return (
                  <p key={index}>
                    <span className="font-semibold">{codigo}</span>
                    {codigo ? " - " : ""}
                    {obtenerNombreDiagnostico(diagnostico)}
                  </p>
                );
              })}
            </div>
          </section>
        )}

        <section className="mb-4" style={{ fontSize: "11.5pt" }}>
          {lineas.map((linea, index) => <LineaRecomendacion key={index} linea={linea} />)}
        </section>

        <footer className="mt-6 flex justify-end" style={{ breakInside: "avoid", pageBreakInside: "avoid" }}>
          <div className="flex flex-col items-center text-center">
            {firma ? (
              <div className="relative z-10 mb-[-8px]">
                <img src={firma} alt="Firma digital del médico" className="firma-img-receta mx-auto block max-h-16 w-auto bg-transparent p-0" />
              </div>
            ) : (
              <div className="mb-[-2px] flex h-14 w-40 items-center justify-center border border-dashed border-slate-400">
                <span className="text-slate-500" style={{ fontSize: "9pt" }}>[Firma Manual]</span>
              </div>
            )}
            <div className="min-w-52 border-t border-slate-900 pt-1" style={{ fontSize: "9pt", lineHeight: 1.25 }}>
              <p className="font-bold">{formatProfesionalName(medicoInfo || {})}</p>
              <p>{medicoInfo?.especialidad}</p>
              <p>
                {formatColegiatura(medicoInfo || {})}
                {medicoInfo?.rne ? ` | RNE: ${medicoInfo.rne}` : ""}
              </p>
              <p className="font-bold uppercase" style={{ fontSize: "8.5pt" }}>Firma del médico</p>
            </div>
          </div>
        </footer>
        <p className="mt-2 text-center text-slate-500" style={{ fontSize: "8pt" }}>Documento emitido desde Historia Clínica Digital.</p>
      </div>
    </div>
  );
}
