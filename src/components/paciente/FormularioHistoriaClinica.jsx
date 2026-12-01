
import { useState } from "react";
import { rolCampoAlerta, alertaDesdeCampo, etiquetaPrecarga } from "../hc/ContextoClinico/contextoClinicoUtils";
import { gestaExtraVisibleHasta, ordinalGestaExtra, siguienteGestaExtra } from "../../utils/gestasExtra";

// Fields handled by dedicated sections elsewhere on the HC page — skip them here.
const EXCLUDED_FIELDS = new Set(["tratamiento", "receta", "diagnosticos", "template"]);
const EXCLUDED_SECTIONS = new Set(["plan", "tratamiento", "receta"]);
const COMMON_ACRONYMS = new Set(["fur", "ram", "tbc", "epoc", "hta", "dm", "dm2", "vih", "its", "ira"]);

// Shown when no template is configured yet so the form is never blank.
const DEFAULT_TEMPLATE_SECTIONS = {
  anamnesis: {
    tiempo_enfermedad: { type: "text", width: "third", rows: 2, options: [] },
    forma_inicio: { type: "text", width: "third", rows: 2, options: [] },
    curso: { type: "text", width: "third", rows: 2, options: [] },
    descripcion_general: { type: "textarea", width: "full", rows: 3, options: [] },
  },
  antecedentes: { antecedentes: { type: "textarea", width: "full", rows: 3, options: [] } },
  examen_fisico: { examen_fisico: { type: "textarea", width: "full", rows: 3, options: [] } },
};

function normalizeFieldMeta(rawMeta = {}) {
  const type = String(rawMeta?.type || "textarea").trim().toLowerCase();
  const width = String(rawMeta?.width || "half").trim().toLowerCase();
  const rowsRaw = Number(rawMeta?.rows ?? 2);
  const optionsRaw = Array.isArray(rawMeta?.options)
    ? rawMeta.options
    : String(rawMeta?.options || "")
        .split(",")
        .map((item) => item.trim())
        .filter(Boolean);

  return {
    type: ["text", "textarea", "number", "select"].includes(type) ? type : "textarea",
    width: ["sixth", "quarter", "third", "half", "full"].includes(width) ? width : "half",
    rows: Number.isFinite(rowsRaw) ? Math.max(1, Math.min(8, Math.trunc(rowsRaw))) : 2,
    options: optionsRaw,
    breakAfter: Boolean(rawMeta?.breakAfter ?? rawMeta?.break_after ?? false),
    label: String(rawMeta?.label || "").trim(),
  };
}

function widthToClass(width) {
  switch (width) {
    case "sixth":
      return "col-span-12 md:col-span-2";
    case "quarter":
      return "col-span-12 md:col-span-3";
    case "third":
      return "col-span-12 md:col-span-4";
    case "full":
      return "col-span-12";
    case "half":
    default:
      return "col-span-12 md:col-span-6";
  }
}

function formatFieldLabel(fieldKey, explicitLabel = "") {
  const custom = String(explicitLabel || "").trim();
  if (custom) return custom;

  const key = String(fieldKey || "").trim();
  if (!key) return "Campo";

  return key
    .replace(/_/g, " ")
    .replace(/\s+/g, " ")
    .trim()
    .split(" ")
    .map((token) => {
      const lower = token.toLowerCase();
      if (COMMON_ACRONYMS.has(lower)) return lower.toUpperCase();
      return lower.charAt(0).toUpperCase() + lower.slice(1);
    })
    .join(" ");
}

export default function FormularioHistoriaClinica({ hc, setHc, templateSections = {}, readOnly = false, clavesAlerta = null, onFijarAlerta = null, precargados = null }) {
  // Campos de alergias/antecedentes ya fijados como alerta (clave + texto), para mostrar "Fijada".
  const [fijados, setFijados] = useState({});
  // Mayor gesta extra (G5, G6 ...) que el médico agregó con el botón, por sección.
  const [gestaAgregada, setGestaAgregada] = useState({});
  const effectiveSections =
    Object.keys(templateSections || {}).length > 0 ? templateSections : DEFAULT_TEMPLATE_SECTIONS;

  const renderableSections = Object.entries(effectiveSections).reduce(
    (acc, [sectionKey, sectionFields]) => {
      if (EXCLUDED_SECTIONS.has(sectionKey)) return acc;
      if (!sectionFields || typeof sectionFields !== "object" || Array.isArray(sectionFields))
        return acc;

      const fields = Object.entries(sectionFields)
        .filter(([fieldKey]) => !EXCLUDED_FIELDS.has(fieldKey))
        .map(([fieldKey, fieldMeta]) => ({
          fieldKey,
          meta: normalizeFieldMeta(fieldMeta),
        }));

      if (fields.length > 0) acc.push({ sectionKey, fields });
      return acc;
    },
    []
  );

  return (
    <>
      {renderableSections.map(({ sectionKey, fields }) => {
        // Gestas extra (g5..): solo se muestran cuando hacen falta (ver utils/gestasExtra.js).
        const ordinales = fields.map(({ fieldKey }) => ordinalGestaExtra(fieldKey)).filter((n) => n > 0);
        const visibleHasta = gestaExtraVisibleHasta(ordinales, hc, {
          agregadoManual: gestaAgregada[sectionKey] || 0,
          soloLectura: readOnly,
        });
        const ultimaVisible = ordinales.filter((n) => n <= visibleHasta).sort((a, b) => a - b).pop() || 0;
        const siguiente = siguienteGestaExtra(ordinales, visibleHasta);
        const campoSiguiente = siguiente > 0 ? fields.find(({ fieldKey }) => ordinalGestaExtra(fieldKey) === siguiente) : null;
        const botonAgregarGesta = campoSiguiente && !readOnly ? (
          <div key={`${sectionKey}_agregar_gesta`} className="col-span-12">
            <button
              type="button"
              onClick={() => setGestaAgregada((current) => ({ ...current, [sectionKey]: siguiente }))}
              className="rounded border border-violet-300 bg-white px-2 py-1 text-xs font-semibold text-violet-700 hover:bg-violet-50"
            >
              + Agregar gesta {formatFieldLabel(campoSiguiente.fieldKey, campoSiguiente.meta.label)}
            </button>
          </div>
        ) : null;

        return (
        <div key={sectionKey}>
          <div className="mb-2 mt-4 rounded-lg border border-violet-200 bg-violet-50 px-3 py-2">
            <h3 className="text-lg font-bold text-violet-900">{formatFieldLabel(sectionKey)}</h3>
          </div>
          <div className="mb-3 grid grid-cols-12 gap-2">
            {fields.flatMap(({ fieldKey, meta }) => {
              const ordinalExtra = ordinalGestaExtra(fieldKey);
              const extraVacia = ordinalExtra > 0 && String(hc?.[fieldKey] ?? "").trim() === "";
              if (ordinalExtra > 0 && (ordinalExtra > visibleHasta || (readOnly && extraVacia))) {
                // Gesta extra oculta. Si todavía no se ve ninguna, el botón va donde empezarían.
                return ordinalExtra === siguiente && ultimaVisible === 0 && botonAgregarGesta ? [botonAgregarGesta] : [];
              }

              const nodes = [
                <div key={fieldKey} className={widthToClass(meta.width)}>
                <label className="block font-semibold mb-1 text-sm">
                  {formatFieldLabel(fieldKey, meta.label)}:
                </label>

                {meta.type === "select" ? (
                  <select
                    className="w-full border rounded p-1 bg-white"
                    value={hc[fieldKey] ?? ""}
                    onChange={(e) =>
                      setHc((current) => ({ ...current, [fieldKey]: e.target.value }))
                    }
                  >
                    <option value="">Seleccionar...</option>
                    {meta.options.map((opt) => (
                      <option key={`${fieldKey}_${opt}`} value={opt}>
                        {opt}
                      </option>
                    ))}
                  </select>
                ) : meta.type === "number" ? (
                  <input
                    type="number"
                    className="w-full border rounded p-1"
                    value={hc[fieldKey] ?? ""}
                    onChange={(e) =>
                      setHc((current) => ({ ...current, [fieldKey]: e.target.value }))
                    }
                  />
                ) : meta.type === "text" ? (
                  <input
                    type="text"
                    className="w-full border rounded p-1"
                    value={hc[fieldKey] ?? ""}
                    onChange={(e) =>
                      setHc((current) => ({ ...current, [fieldKey]: e.target.value }))
                    }
                  />
                ) : (
                  <textarea
                    className="w-full border rounded p-1"
                    rows={meta.rows || 2}
                    value={hc[fieldKey] ?? ""}
                    onChange={(e) =>
                      setHc((current) => ({ ...current, [fieldKey]: e.target.value }))
                    }
                  />
                )}
                {!readOnly && etiquetaPrecarga(precargados, fieldKey, hc?.[fieldKey]) && (
                  <span className="mt-1 block text-[11px] text-slate-500">{etiquetaPrecarga(precargados, fieldKey, hc?.[fieldKey])}</span>
                )}
                {!readOnly && typeof onFijarAlerta === "function" && (() => {
                  const rol = rolCampoAlerta(fieldKey, clavesAlerta);
                  const alerta = alertaDesdeCampo(rol, hc?.[fieldKey]);
                  if (!alerta) return null;
                  const marca = `${fieldKey}|${alerta.texto}`;
                  return fijados[marca] ? (
                    <span className="mt-1 inline-block text-xs text-green-700">📌 Fijada como alerta</span>
                  ) : (
                    <button
                      type="button"
                      onClick={() => Promise.resolve(onFijarAlerta(alerta)).then((ok) => ok && setFijados((cur) => ({ ...cur, [marca]: true })))}
                      className="mt-1 text-xs font-semibold text-blue-700 underline"
                      title="Queda visible en las próximas consultas del paciente"
                    >
                      📌 Fijar como alerta
                    </button>
                  );
                })()}
              </div>
              ];

              if (meta.breakAfter) {
                nodes.push(<div key={`${fieldKey}_break`} className="col-span-12 h-0" />);
              }

              // Tras la última gesta extra visible: salto de línea y botón para agregar la siguiente.
              if (ordinalExtra > 0 && ordinalExtra === ultimaVisible) {
                if (!meta.breakAfter) nodes.push(<div key={`${fieldKey}_break_extra`} className="col-span-12 h-0" />);
                if (botonAgregarGesta) nodes.push(botonAgregarGesta);
              }

              return nodes;
            })}
          </div>
        </div>
        );
      })}
    </>
  );
}
