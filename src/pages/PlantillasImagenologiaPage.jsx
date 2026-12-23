import { useState, useEffect, useCallback } from "react";
import { authFetch } from "../utils/apiClient";
import ConfigCampoPlantilla from "../components/imagenologia/ConfigCampoPlantilla";
import EncabezadoPdfPlantilla from "../components/imagenologia/EncabezadoPdfPlantilla";
import { encabezadoVacio, encabezadoDesdeEstructura, encabezadoParaEstructura } from "../utils/encabezadoPdf";
import { campoParaEstructura, TIPOS_CAMPO, esTipoComplejo } from "../utils/imagenologiaCampos";

const TIPOS = [
  { key: "ecografia",  label: "Ecografía",  emoji: "🫀", color: "violet" },
  { key: "rayosx",     label: "Rayos X",    emoji: "🩻", color: "sky"    },
  { key: "tomografia", label: "Tomografía", emoji: "🔬", color: "amber"  },
];

// ─ Helpers ─────────────────────────────────────────────────────────────────
let _idCounter = 0;
const nextId = (prefix = "x") => `${prefix}_${++_idCounter}`;

function slugify(text) {
  return String(text || "")
    .toLowerCase()
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .replace(/[^a-z0-9]+/g, "_")
    .replace(/^_+|_+$/g, "")
    .replace(/_+/g, "_") || "campo";
}

function ensureUniqueId(baseCandidate, usedIds = new Set()) {
  const base = slugify(baseCandidate || "campo");
  if (!usedIds.has(base)) return base;
  let i = 2;
  let candidate = `${base}_${i}`;
  while (usedIds.has(candidate)) {
    i += 1;
    candidate = `${base}_${i}`;
  }
  return candidate;
}

function normalizeCampoWidth(width) {
  const token = String(width || "full").trim().toLowerCase();
  return ["sixth", "quarter", "third", "half", "full"].includes(token) ? token : "full";
}

function widthToPreviewClass(width) {
  switch (normalizeCampoWidth(width)) {
    case "sixth":
      return "col-span-12 sm:col-span-2";
    case "quarter":
      return "col-span-12 sm:col-span-3";
    case "third":
      return "col-span-12 sm:col-span-4";
    case "half":
      return "col-span-12 sm:col-span-6";
    case "full":
    default:
      return "col-span-12";
  }
}

function isCheckedLike(value) {
  const token = String(value || "").trim().toLowerCase();
  return ["1", "true", "si", "s", "x", "checked", "marcado"].includes(token);
}

function previewSampleValue(campo = {}) {
  const type = String(campo.type || "textarea").trim().toLowerCase();
  if (type === "checkbox") {
    return isCheckedLike(campo.valor_base) ? "☑" : "☐";
  }
  if (type === "number") {
    return "0";
  }
  if (type === "text") {
    return campo.placeholder || campo.valor_base || "Texto corto";
  }
  return campo.placeholder || campo.valor_base || "Texto largo de ejemplo";
}

function vistaPreviaBloque(c) {
  const n = (arr) => (Array.isArray(arr) ? arr.length : 0);
  switch (c.type) {
    case "select": return `▾ Lista: ${(c.options || []).slice(0, 4).join(" / ") || "sin opciones"}`;
    case "radio": return `◉ ${(c.options || []).join("  ◯ ") || "sin opciones"}`;
    case "multiselect": return `☑ ${(c.options || []).join("  ☐ ") || "sin opciones"}`;
    case "date": return "📅 dd/mm/aaaa";
    case "sentence": return (c.template || "Frase sin definir").replace(/\{\{\s*[a-z0-9_]+\s*\}\}/gi, "[___]");
    case "checklist": return `Checklist: ${n(c.items)} estructura(s) × ${(c.options || []).join(" / ")}`;
    case "table": return `Tabla: ${n(c.rows)} fila(s) × ${n(c.columns)} columna(s)`;
    case "image": return c.asset_id ? `🖼 Imagen de la plantilla${c.marcas_editables ? " (con marcas que coloca el médico)" : ""}` : "🖼 Imagen: falta subir el archivo";
    case "ficha": return `Ficha ${c.col_estructura || "ESTRUCTURA"} / ${c.col_descripcion || "DESCRIPCIÓN"}: ${n(c.filas)} fila(s)`;
    case "nota": return `🔒 Nota fija: ${String(c.texto || "").slice(0, 80) || "sin texto"}`;
    case "group": return `Grupo repetible${n(c.titulos) ? ` (${c.titulos.join(" / ")})` : ""}: ${n(c.campos)} campo(s) por elemento`;
    default: return "";
  }
}

function createCampo(label = "Nuevo campo", usedIds = new Set()) {
  return {
    _id: nextId("c"),
    id: ensureUniqueId(slugify(label), usedIds),
    label,
    type: "textarea",
    width: "full",
    break_after: false,
    placeholder: "",
    valor_base: "",
    usar_valor_base_si_vacio: true,
    required: false,
  };
}

function createSeccion(nombre = "Nueva sección", usedIds = new Set()) {
  return { _id: nextId("s"), id: ensureUniqueId(slugify(nombre), usedIds), nombre, campos: [createCampo()] };
}

const ESCALAS_LETRA_PDF = [
  { value: "pequena", label: "Pequeña" },
  { value: "normal", label: "Normal" },
  { value: "grande", label: "Grande" },
  { value: "muy_grande", label: "Muy grande" },
];

function normalizarEscalaLetra(v) {
  const s = String(v || "").trim().toLowerCase();
  return ESCALAS_LETRA_PDF.some((e) => e.value === s) ? s : "normal";
}

function estructuraToBuilder(estructura) {
  const sections = Array.isArray(estructura?.sections) ? estructura.sections : [];
  const pdfLayoutMode = String(estructura?.pdf_layout_mode || "normal").trim().toLowerCase() === "compact"
    ? "compact"
    : "normal";
  return {
    pdf_layout_mode: pdfLayoutMode,
    pdf_font_scale: normalizarEscalaLetra(estructura?.pdf_font_scale),
    encabezado: encabezadoDesdeEstructura(estructura?.encabezado_pdf),
    secciones: sections.map((s) => ({
    _id: nextId("s"),
    id: String(s.id || ""),
    nombre: String(s.nombre || ""),
    sin_titulo: Boolean(s.sin_titulo),
    columnas: [2, 3, 4].includes(Number(s.columnas)) ? Number(s.columnas) : 1,
    disposicion: s.disposicion === "texto_imagen" ? "texto_imagen" : "",
    nueva_hoja: Boolean(s.nueva_hoja),
    encabezado_titulo: String(s.encabezado_titulo || ""),
    campos: (Array.isArray(s.campos) ? s.campos : []).map((c) => ({
      ...c,
      _id: nextId("c"),
      id: String(c.id || ""),
      label: String(c.label || ""),
      type: TIPOS_CAMPO.includes(String(c.type || "").toLowerCase()) ? String(c.type).toLowerCase() : "textarea",
      width: normalizeCampoWidth(c.width),
      break_after: Boolean(c.break_after ?? c.breakAfter ?? false),
      placeholder: String(c.placeholder || ""),
      valor_base: String(c.valor_base || ""),
      usar_valor_base_si_vacio: c.usar_valor_base_si_vacio !== false,
      required: Boolean(c.required),
    })),
    })),
  };
}

function builderToEstructura(secciones, pdfLayoutMode = "normal", encabezado = null, pdfFontScale = "normal") {
  const safePdfLayoutMode = String(pdfLayoutMode || "normal").trim().toLowerCase() === "compact"
    ? "compact"
    : "normal";
  const encabezadoPdf = encabezadoParaEstructura(encabezado);
  return {
    pdf_layout_mode: safePdfLayoutMode,
    pdf_font_scale: normalizarEscalaLetra(pdfFontScale),
    ...(encabezadoPdf ? { encabezado_pdf: encabezadoPdf } : {}),
    sections: secciones.map((s) => ({
      id: s.id || slugify(s.nombre),
      nombre: s.nombre,
      ...(s.sin_titulo ? { sin_titulo: true } : {}),
      ...([2, 3, 4].includes(Number(s.columnas)) ? { columnas: Number(s.columnas) } : {}),
      ...(s.disposicion === "texto_imagen" ? { disposicion: "texto_imagen" } : {}),
      ...(s.nueva_hoja ? { nueva_hoja: true } : {}),
      ...(String(s.encabezado_titulo || "").trim() ? { encabezado_titulo: String(s.encabezado_titulo).trim().slice(0, 80) } : {}),
      campos: (s.campos || []).map((c) => campoParaEstructura(c, normalizeCampoWidth)),
    })),
  };
}

function getDuplicatedStructureError(secciones) {
  const sectionIds = new Set();
  for (const sec of secciones) {
    const secId = slugify(sec?.id || sec?.nombre || "");
    if (sectionIds.has(secId)) {
      return `ID de sección duplicado: "${secId}". Cada sección debe tener un ID único.`;
    }
    sectionIds.add(secId);

    const fieldIds = new Set();
    for (const campo of (sec?.campos || [])) {
      const fieldId = slugify(campo?.id || campo?.label || "");
      if (fieldIds.has(fieldId)) {
        return `En la sección "${sec?.nombre || secId}", el ID de campo "${fieldId}" está repetido.`;
      }
      fieldIds.add(fieldId);
    }
  }
  return "";
}

function emptyForm(tipo = "ecografia") {
  return {
    id: 0,
    nombre: "",
    tipo_examen: tipo,
    descripcion: "",
    es_activa: 1,
    pdf_layout_mode: "normal",
    pdf_font_scale: "normal",
    encabezado: encabezadoVacio(),
    secciones: [
      createSeccion("Hallazgos"),
      createSeccion("Conclusión"),
    ],
  };
}

// ─ Componente principal ──────────────────────────────────────────────────────
export default function PlantillasImagenologiaPage() {
  const [tipoActivo, setTipoActivo]   = useState("ecografia");
  const [plantillas, setPlantillas]   = useState([]);
  const [loading, setLoading]         = useState(true);
  const [saving, setSaving]           = useState(false);
  const [msg, setMsg]                 = useState("");
  const [msgType, setMsgType]         = useState("info");
  const [form, setForm]               = useState(null);
  const [showList, setShowList]       = useState(true);
  const [isMobileListOpen, setIsMobileListOpen] = useState(false);
  const [searchTerm, setSearchTerm]   = useState("");

  const showMsg = (text, type = "info") => {
    setMsg(text);
    setMsgType(type);
    if (type === "success") setTimeout(() => setMsg(""), 3000);
  };

  const cargarLista = useCallback(async () => {
    setLoading(true);
    try {
      const res = await authFetch("api_imagenologia_plantillas.php?mode=list");
      const data = await res.json();
      if (data.success) setPlantillas(data.plantillas || []);
      else showMsg(data.error || "Error cargando lista", "error");
    } catch {
      showMsg("Error de conexión", "error");
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => { cargarLista(); }, [cargarLista]);

  const cargarPlantilla = async (id) => {
    setMsg("");
    try {
      const res = await authFetch(`api_imagenologia_plantillas.php?id=${id}`);
      const data = await res.json();
      if (data.success && data.plantilla) {
        const p = data.plantilla;
        const parsedBuilder = estructuraToBuilder(p.estructura_json);
        setForm({
          id: p.id,
          nombre: p.nombre,
          tipo_examen: p.tipo_examen,
          descripcion: p.descripcion || "",
          es_activa: Number(p.es_activa ?? 1),
          pdf_layout_mode: parsedBuilder.pdf_layout_mode,
          pdf_font_scale: parsedBuilder.pdf_font_scale,
          encabezado: parsedBuilder.encabezado,
          secciones: parsedBuilder.secciones,
        });
        setShowList(false);
      } else {
        showMsg(data.error || "Error cargando plantilla", "error");
      }
    } catch {
      showMsg("Error de conexión", "error");
    }
  };

  const handleNueva = () => {
    setMsg("");
    setForm(emptyForm(tipoActivo));
    setShowList(false);
  };

  const handleGuardar = async () => {
    if (!form) return;
    if (!form.nombre.trim()) { showMsg("El nombre es requerido", "error"); return; }
    if (!form.secciones.length) { showMsg("Agrega al menos una sección", "error"); return; }
    for (const s of form.secciones) {
      if (!s.nombre.trim()) { showMsg(`Una sección no tiene nombre`, "error"); return; }
      if (!s.campos.length) { showMsg(`La sección "${s.nombre}" no tiene campos`, "error"); return; }
    }

    const duplicatedError = getDuplicatedStructureError(form.secciones);
    if (duplicatedError) { showMsg(duplicatedError, "error"); return; }

    setSaving(true);
    try {
      const payload = {
        id: form.id,
        nombre: form.nombre.trim(),
        tipo_examen: form.tipo_examen,
        descripcion: form.descripcion.trim(),
        es_activa: form.es_activa,
        estructura_json: builderToEstructura(form.secciones, form.pdf_layout_mode, form.encabezado, form.pdf_font_scale),
      };
      const res = await authFetch("api_imagenologia_plantillas.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      const data = await res.json();
      if (data.success) {
        showMsg("Plantilla guardada correctamente", "success");
        if (data.id && !form.id) setForm((f) => ({ ...f, id: data.id }));
        await cargarLista();
      } else {
        showMsg(data.error || "Error al guardar", "error");
      }
    } catch {
      showMsg("Error de conexión", "error");
    } finally {
      setSaving(false);
    }
  };

  const handleToggleActiva = async (p) => {
    try {
      const res = await authFetch("api_imagenologia_plantillas.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({
          id: p.id,
          nombre: p.nombre,
          tipo_examen: p.tipo_examen,
          descripcion: p.descripcion || "",
          es_activa: p.es_activa ? 0 : 1,
          estructura_json: p.estructura_json || { sections: [] },
        }),
      });
      const data = await res.json();
      if (data.success) {
        await cargarLista();
        if (form?.id === p.id) setForm((f) => ({ ...f, es_activa: p.es_activa ? 0 : 1 }));
      }
    } catch {
      // No-op: el toggle es best-effort y no debe interrumpir el flujo UI.
    }
  };

  // ─ Builder helpers ──────────────────────────────────────────────────────────
  const addSeccion  = () => setForm((f) => {
    const usedSectionIds = new Set((f.secciones || []).map((s) => slugify(s.id || s.nombre || "")));
    return { ...f, secciones: [...f.secciones, createSeccion("Nueva sección", usedSectionIds)] };
  });
  const removeSeccion = (sid) => setForm((f) => ({ ...f, secciones: f.secciones.filter((s) => s._id !== sid) }));
  const updateSeccion = (sid, patch) => setForm((f) => ({
    ...f, secciones: f.secciones.map((s) => s._id === sid ? { ...s, ...patch } : s),
  }));
  const moveSeccion = (sid, dir) => setForm((f) => {
    const arr = [...f.secciones];
    const i = arr.findIndex((s) => s._id === sid);
    const j = i + dir;
    if (j < 0 || j >= arr.length) return f;
    [arr[i], arr[j]] = [arr[j], arr[i]];
    return { ...f, secciones: arr };
  });
  const addCampo = (sid) => setForm((f) => ({
    ...f,
    secciones: f.secciones.map((s) => {
      if (s._id !== sid) return s;
      const usedFieldIds = new Set((s.campos || []).map((c) => slugify(c.id || c.label || "")));
      return { ...s, campos: [...s.campos, createCampo("Nuevo campo", usedFieldIds)] };
    }),
  }));
  const removeCampo = (sid, cid) => setForm((f) => ({
    ...f, secciones: f.secciones.map((s) => s._id === sid ? { ...s, campos: s.campos.filter((c) => c._id !== cid) } : s),
  }));
  const updateCampo = (sid, cid, patch) => setForm((f) => ({
    ...f, secciones: f.secciones.map((s) => s._id === sid
      ? { ...s, campos: s.campos.map((c) => c._id === cid ? { ...c, ...patch } : c) }
      : s),
  }));
  const moveCampo = (sid, cid, dir) => setForm((f) => {
    const secciones = f.secciones.map((s) => {
      if (s._id !== sid) return s;
      const arr = [...s.campos];
      const i = arr.findIndex((c) => c._id === cid);
      const j = i + dir;
      if (j < 0 || j >= arr.length) return s;
      [arr[i], arr[j]] = [arr[j], arr[i]];
      return { ...s, campos: arr };
    });
    return { ...f, secciones };
  });

  // ─ Biblioteca de secciones reutilizables ───────────────────────────────────
  const [bibliotecaAbierta, setBibliotecaAbierta] = useState(false);
  const [biblioteca, setBiblioteca] = useState([]);

  const cargarBiblioteca = async () => {
    try {
      const res = await authFetch("api_imagenologia_biblioteca.php");
      const data = await res.json();
      if (data.success) setBiblioteca(data.secciones || []);
      else showMsg(data.error || "No se pudo cargar la biblioteca", "error");
    } catch {
      showMsg("Error de conexión con la biblioteca", "error");
    }
  };

  const abrirBiblioteca = () => {
    setBibliotecaAbierta(true);
    cargarBiblioteca();
  };

  const guardarEnBiblioteca = async (sec) => {
    const nombre = window.prompt("Nombre para guardar la sección en la biblioteca:", sec.nombre || "");
    if (!nombre || !nombre.trim()) return;
    const [seccion] = builderToEstructura([sec], form.pdf_layout_mode, null, form.pdf_font_scale).sections;
    try {
      const res = await authFetch("api_imagenologia_biblioteca.php", {
        method: "POST",
        body: JSON.stringify({ nombre: nombre.trim(), seccion }),
      });
      const data = await res.json();
      if (data.success) {
        showMsg(`Sección «${nombre.trim()}» guardada en la biblioteca`, "success");
        if (bibliotecaAbierta) cargarBiblioteca();
      } else showMsg(data.error || "No se pudo guardar en la biblioteca", "error");
    } catch {
      showMsg("Error de conexión con la biblioteca", "error");
    }
  };

  const insertarDesdeBiblioteca = (item) => {
    // Copia independiente con ids de sección y de campos libres de choques en esta plantilla.
    const copia = estructuraToBuilder({ sections: [item.seccion] }).secciones[0];
    if (!copia) return;
    setForm((f) => {
      const usados = new Set((f.secciones || []).map((x) => slugify(x.id || x.nombre || "")));
      copia.id = ensureUniqueId(copia.id || copia.nombre, usados);
      return { ...f, secciones: [...f.secciones, copia] };
    });
    showMsg(`Sección «${item.nombre}» insertada al final; puedes moverla y editarla`, "success");
  };

  const quitarDeBiblioteca = async (item) => {
    if (!window.confirm(`¿Quitar «${item.nombre}» de la biblioteca? Las plantillas que ya la usan no cambian.`)) return;
    try {
      const res = await authFetch(`api_imagenologia_biblioteca.php?id=${item.id}`, { method: "DELETE" });
      const data = await res.json();
      if (data.success) cargarBiblioteca();
      else showMsg(data.error || "No se pudo quitar", "error");
    } catch {
      showMsg("Error de conexión con la biblioteca", "error");
    }
  };

  // Campos de tipo Fecha de toda la plantilla (para el cálculo de edad gestacional)
  const fechasDisponibles = (form?.secciones || []).flatMap((sec) => (sec.campos || [])
    .filter((c) => c.type === "date" && c.id)
    .map((c) => ({ ref: `${sec.id || slugify(sec.nombre)}.${c.id}`, label: `${sec.nombre || sec.id} › ${c.label || c.id}` })));

  // Al cambiar el tipo se parte de una configuración válida para ese tipo.
  const tipoPatch = (tipo) => {
    const base = { type: tipo };
    if (["select", "radio", "multiselect"].includes(tipo)) return { ...base, options: [] };
    if (tipo === "sentence") return { ...base, width: "full", template: "", slots: [] };
    if (tipo === "checklist") return { ...base, width: "full", options: ["Normal", "Anormal", "No visible"], items: [], default: "", comentario: false };
    if (tipo === "table") return { ...base, width: "full", row_header: "", columns: [], rows: [] };
    if (tipo === "group") return { ...base, width: "full", campos: [], titulos: [], min: 0, max: 12, item_label: "" };
    if (tipo === "ficha") return { ...base, width: "full", col_estructura: "ESTRUCTURA", col_descripcion: "DESCRIPCIÓN", filas: [] };
    if (tipo === "nota") return { ...base, width: "full", texto: "", tamano: "normal" };
    if (tipo === "image") return { ...base, width: "full", asset_id: 0, ancho_mm: 90, alineacion: "center", leyenda: "", marcas_editables: false, imprimir_sin_marcas: true };
    return base;
  };

  const plantillasFiltradas = plantillas.filter((p) => {
    if (p.tipo_examen !== tipoActivo) return false;
    const needle = String(searchTerm || "").trim().toLowerCase();
    if (needle === "") return true;
    const nombre = String(p.nombre || "").toLowerCase();
    const descripcion = String(p.descripcion || "").toLowerCase();
    return nombre.includes(needle) || descripcion.includes(needle);
  });

  const renderListaPlantillas = ({ compact = false, onAfterAction = null } = {}) => (
    <div className={compact ? "h-full overflow-y-auto p-4 space-y-3" : "space-y-3"}>
      <div className="rounded-xl border border-slate-200 bg-white p-2">
        <input
          type="text"
          value={searchTerm}
          onChange={(e) => setSearchTerm(e.target.value)}
          placeholder="Buscar plantilla por nombre..."
          className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm text-slate-700 focus:outline-none focus:ring-2 focus:ring-indigo-200"
        />
      </div>

      <button
        type="button"
        onClick={() => {
          handleNueva();
          if (onAfterAction) onAfterAction();
        }}
        className="w-full rounded-xl bg-indigo-600 text-white py-2.5 px-4 text-sm font-semibold hover:bg-indigo-700 transition flex items-center justify-center gap-2"
      >
        <span>+</span> Nueva plantilla
      </button>

      {loading ? (
        <div className="rounded-xl border border-slate-200 bg-white p-8 text-center text-sm text-slate-400">
          Cargando...
        </div>
      ) : plantillasFiltradas.length === 0 ? (
        <div className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-400 space-y-2">
          <div className="text-3xl">{TIPOS.find((t) => t.key === tipoActivo)?.emoji}</div>
          <p>No hay coincidencias en {TIPOS.find((t) => t.key === tipoActivo)?.label}.</p>
          <p className="text-xs">Prueba otro término de búsqueda o crea una nueva.</p>
        </div>
      ) : (
        plantillasFiltradas.map((p) => (
          <div
            key={p.id}
            onClick={() => {
              cargarPlantilla(p.id);
              if (onAfterAction) onAfterAction();
            }}
            className={`rounded-xl border p-4 cursor-pointer transition-all select-none ${
              form?.id === p.id
                ? "border-indigo-400 bg-indigo-50 shadow-md"
                : "border-slate-200 bg-white hover:border-indigo-300 hover:shadow-sm"
            }`}
          >
            <div className="flex items-start justify-between gap-2">
              <div className="min-w-0 flex-1">
                <p className="font-semibold text-sm text-slate-800 truncate">{p.nombre}</p>
                {p.descripcion && (
                  <p className="text-xs text-slate-500 mt-0.5 truncate">{p.descripcion}</p>
                )}
              </div>
              <span className={`flex-shrink-0 text-xs px-2 py-0.5 rounded-full font-medium ${
                Number(p.es_activa) ? "bg-emerald-100 text-emerald-700" : "bg-slate-100 text-slate-500"
              }`}>
                {Number(p.es_activa) ? "Activa" : "Inactiva"}
              </span>
            </div>
          </div>
        ))
      )}
    </div>
  );

  const msgClass = msgType === "error"
    ? "bg-red-50 text-red-700 border-red-200"
    : msgType === "success"
      ? "bg-emerald-50 text-emerald-700 border-emerald-200"
      : "bg-blue-50 text-blue-700 border-blue-200";

  return (
    <div className="min-h-screen px-4 py-8" style={{
      background: "radial-gradient(circle at top left, rgba(99,102,241,.12), transparent 30%), linear-gradient(180deg,#f8fafc 0%,#eef2ff 100%)"
    }}>
      <div className="mx-auto max-w-7xl space-y-6">

        {/* ── Header ─────────────────────────────────────────────────────── */}
        <div className="rounded-2xl overflow-hidden border border-slate-200 bg-white shadow-lg">
          <div className="bg-gradient-to-r from-indigo-700 via-purple-700 to-pink-600 px-6 py-6 text-white">
            <p className="text-xs font-semibold uppercase tracking-widest text-indigo-200">
              Configuración Imagenología
            </p>
            <h1 className="mt-2 text-3xl font-black tracking-tight">
              Plantillas de Informes
            </h1>
            <p className="mt-1 text-sm text-indigo-100 max-w-2xl">
              Crea y edita plantillas por tipo de examen. El sistema elige automáticamente la correcta al redactar un informe según el tipo de orden (Ecografía, Rayos X o Tomografía).
            </p>
          </div>

          {/* Tipo tabs */}
          <div className="flex border-b border-slate-200">
            {TIPOS.map((t) => {
              const activas = plantillas.filter((p) => p.tipo_examen === t.key && Number(p.es_activa)).length;
              return (
                <button
                  key={t.key}
                  type="button"
                  onClick={() => { setTipoActivo(t.key); setMsg(""); }}
                  className={`flex items-center gap-2 px-5 py-4 text-sm font-semibold border-b-2 transition-colors flex-1 justify-center ${
                    tipoActivo === t.key
                      ? "border-indigo-600 text-indigo-700 bg-indigo-50"
                      : "border-transparent text-slate-500 hover:text-slate-800 hover:bg-slate-50"
                  }`}
                >
                  <span className="text-base">{t.emoji}</span>
                  <span className="hidden sm:inline">{t.label}</span>
                  <span className={`text-xs rounded-full px-2 py-0.5 font-medium ${
                    tipoActivo === t.key ? "bg-indigo-100 text-indigo-700" : "bg-slate-100 text-slate-500"
                  }`}>
                    {activas}
                  </span>
                </button>
              );
            })}
          </div>
        </div>

        <div className="flex items-center justify-end gap-2">
          <button
            type="button"
            onClick={() => setIsMobileListOpen(true)}
            className="inline-flex lg:hidden rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 transition"
          >
            Ver plantillas
          </button>
          <button
            type="button"
            onClick={() => setShowList((v) => !v)}
            className="hidden lg:inline-flex rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50 transition"
          >
            {showList ? "Ocultar panel" : "Mostrar panel"}
          </button>
        </div>

        {isMobileListOpen && (
          <div className="fixed inset-0 z-50 lg:hidden">
            <button
              type="button"
              aria-label="Cerrar lista"
              onClick={() => setIsMobileListOpen(false)}
              className="absolute inset-0 bg-black/40"
            />
            <div className="absolute inset-y-0 left-0 w-[92vw] max-w-sm bg-white shadow-2xl border-r border-slate-200">
              <div className="flex items-center justify-between px-4 py-3 border-b border-slate-200">
                <p className="text-sm font-bold text-slate-800">Plantillas</p>
                <button
                  type="button"
                  onClick={() => setIsMobileListOpen(false)}
                  className="rounded-md border border-slate-300 px-2 py-1 text-xs font-semibold text-slate-700"
                >
                  Cerrar
                </button>
              </div>
              {renderListaPlantillas({ compact: true, onAfterAction: () => setIsMobileListOpen(false) })}
            </div>
          </div>
        )}

        {/* ── Layout ──────────────────────────────────────────────────────── */}
        <div className="relative">
          <aside
            className={`hidden lg:block absolute inset-y-0 left-0 w-[310px] z-10 transition-all duration-300 ${
              showList ? "translate-x-0 opacity-100" : "-translate-x-[105%] opacity-0 pointer-events-none"
            }`}
          >
            <div className="h-full rounded-2xl border border-slate-200 bg-white shadow-sm overflow-y-auto p-3">
              {renderListaPlantillas()}
            </div>
          </aside>

          {/* ── Editor ──────────────────────────────────────────────────── */}
          <div className={`rounded-2xl border border-slate-200 bg-white shadow-sm transition-all duration-300 ${showList ? "lg:ml-[326px]" : "lg:ml-0"}`}>
            {!form ? (
              <div className="flex flex-col items-center justify-center h-64 text-slate-400 gap-3">
                <div className="text-5xl">📋</div>
                <p className="text-sm">Selecciona una plantilla o crea una nueva</p>
              </div>
            ) : (
              <div className="p-6 space-y-6">
                {/* Título del editor */}
                <div className="flex items-center justify-between">
                  <h2 className="text-lg font-bold text-slate-800">
                    {form.id === 0 ? "Nueva plantilla" : "Editando plantilla"}
                  </h2>
                  {form.id > 0 && (
                    <button
                      type="button"
                      onClick={() => handleToggleActiva({ id: form.id, nombre: form.nombre, tipo_examen: form.tipo_examen, descripcion: form.descripcion, es_activa: form.es_activa, estructura_json: form.id > 0 ? null : null })}
                      className={`text-xs px-3 py-1.5 rounded-lg border font-medium transition ${
                        form.es_activa
                          ? "border-slate-300 text-slate-600 hover:bg-slate-50"
                          : "border-emerald-300 text-emerald-700 bg-emerald-50 hover:bg-emerald-100"
                      }`}
                    >
                      {form.es_activa ? "Desactivar" : "Activar"}
                    </button>
                  )}
                </div>

                {/* ── Datos básicos ─────────────────────────────────────── */}
                <div className="grid gap-4 sm:grid-cols-2">
                  <div className="sm:col-span-2">
                    <label className="block text-sm font-semibold text-slate-700 mb-1">
                      Nombre <span className="text-red-500">*</span>
                    </label>
                    <input
                      type="text"
                      value={form.nombre}
                      onChange={(e) => setForm((f) => ({ ...f, nombre: e.target.value }))}
                      className="w-full px-3 py-2.5 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-200"
                      placeholder="Ej: Ecografía Abdominal Completa"
                    />
                  </div>

                  <div>
                    <label className="block text-sm font-semibold text-slate-700 mb-1">Tipo de examen</label>
                    <select
                      value={form.tipo_examen}
                      onChange={(e) => setForm((f) => ({ ...f, tipo_examen: e.target.value }))}
                      className="w-full px-3 py-2.5 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-200"
                    >
                      {TIPOS.map((t) => (
                        <option key={t.key} value={t.key}>{t.emoji} {t.label}</option>
                      ))}
                    </select>
                  </div>

                  <div>
                    <label className="block text-sm font-semibold text-slate-700 mb-1">Estado</label>
                    <label className="flex items-center gap-3 px-3 py-2.5 border border-slate-200 rounded-xl cursor-pointer hover:bg-slate-50">
                      <input
                        type="checkbox"
                        checked={Boolean(form.es_activa)}
                        onChange={(e) => setForm((f) => ({ ...f, es_activa: e.target.checked ? 1 : 0 }))}
                        className="w-4 h-4 rounded text-indigo-600"
                      />
                      <span className="text-sm text-slate-700">
                        {form.es_activa ? "Activa (disponible en el sistema)" : "Inactiva (oculta del sistema)"}
                      </span>
                    </label>
                  </div>

                  <div className="sm:col-span-2">
                    <label className="block text-sm font-semibold text-slate-700 mb-1">Descripción</label>
                    <input
                      type="text"
                      value={form.descripcion}
                      onChange={(e) => setForm((f) => ({ ...f, descripcion: e.target.value }))}
                      className="w-full px-3 py-2.5 border border-slate-300 rounded-xl text-sm focus:outline-none focus:ring-2 focus:ring-indigo-200"
                      placeholder="Descripción breve (opcional)"
                    />
                  </div>

                  <div className="sm:col-span-2">
                    <label className="flex items-center gap-3 px-3 py-2.5 border border-slate-200 rounded-xl cursor-pointer hover:bg-slate-50">
                      <input
                        type="checkbox"
                        checked={String(form.pdf_layout_mode || "normal") === "compact"}
                        onChange={(e) => setForm((f) => ({ ...f, pdf_layout_mode: e.target.checked ? "compact" : "normal" }))}
                        className="w-4 h-4 rounded text-indigo-600"
                      />
                      <span className="text-sm text-slate-700">
                        Usar formato PDF compacto en esta plantilla
                      </span>
                    </label>
                    <p className="mt-1 text-xs text-slate-500">
                      Si está desactivado, el PDF usa espaciado estándar para no afectar formatos clásicos.
                    </p>
                  </div>

                  <div className="sm:col-span-2">
                    <label className="block text-sm font-medium text-slate-700 mb-1">Tamaño de letra del PDF</label>
                    <select
                      value={normalizarEscalaLetra(form.pdf_font_scale)}
                      onChange={(e) => setForm((f) => ({ ...f, pdf_font_scale: e.target.value }))}
                      className="w-full sm:w-64 px-3 py-2 border border-slate-200 rounded-xl text-sm"
                    >
                      {ESCALAS_LETRA_PDF.map((e) => <option key={e.value} value={e.value}>{e.label}</option>)}
                    </select>
                    <p className="mt-1 text-xs text-slate-500">
                      Agranda o reduce todas las letras del informe (no el encabezado ni el pie). Afecta también a los informes ya creados con esta plantilla.
                    </p>
                  </div>
                </div>

                <EncabezadoPdfPlantilla
                  valor={form.encabezado || encabezadoVacio()}
                  onChange={(encabezado) => setForm((f) => ({ ...f, encabezado }))}
                />

                <div className="grid gap-6 xl:grid-cols-[1.25fr_0.75fr]">
                  {/* ── Builder de secciones ────────────────────────────── */}
                  <div>
                    <div className="flex items-center justify-between mb-3">
                      <h3 className="text-base font-bold text-slate-800">
                        Secciones del informe
                      </h3>
                      <div className="flex flex-wrap items-center gap-2">
                        <button
                          type="button"
                          onClick={abrirBiblioteca}
                          className="text-sm px-3 py-1.5 bg-white text-slate-700 rounded-lg border border-slate-300 hover:bg-slate-50 transition"
                        >
                          📚 Insertar de la biblioteca
                        </button>
                        <button
                          type="button"
                          onClick={addSeccion}
                          className="text-sm px-3 py-1.5 bg-indigo-50 text-indigo-700 rounded-lg border border-indigo-200 hover:bg-indigo-100 transition"
                        >
                          + Agregar sección
                        </button>
                      </div>
                    </div>

                    {bibliotecaAbierta ? (
                      <div className="mb-4 rounded-xl border border-indigo-200 bg-indigo-50/40 p-3">
                        <div className="flex items-center justify-between mb-2">
                          <p className="text-sm font-semibold text-slate-800">Biblioteca de secciones</p>
                          <button type="button" onClick={() => setBibliotecaAbierta(false)} className="text-xs text-slate-500 hover:text-slate-800">Cerrar</button>
                        </div>
                        {biblioteca.length === 0 ? (
                          <p className="text-xs text-slate-500">
                            Aún no hay secciones guardadas. Usa «📚 Guardar» en el encabezado de una sección para reutilizarla en otras plantillas
                            (datos de paciente, fetometría, notas legales, recomendaciones…).
                          </p>
                        ) : (
                          <ul className="space-y-1.5">
                            {biblioteca.map((b) => (
                              <li key={b.id} className="flex items-center gap-2 bg-white border border-slate-200 rounded-lg px-3 py-2">
                                <div className="flex-1 min-w-0">
                                  <p className="text-sm font-medium text-slate-800 truncate">{b.nombre}</p>
                                  <p className="text-[11px] text-slate-500">{(b.seccion?.campos || []).length} campo(s) · se inserta como una copia editable</p>
                                </div>
                                <button type="button" onClick={() => insertarDesdeBiblioteca(b)} className="text-xs px-2.5 py-1 bg-indigo-600 text-white rounded-lg hover:bg-indigo-700">Insertar</button>
                                <button type="button" onClick={() => quitarDeBiblioteca(b)} className="text-xs px-2 py-1 text-red-600 hover:underline">Quitar</button>
                              </li>
                            ))}
                          </ul>
                        )}
                      </div>
                    ) : null}

                    <div className="space-y-4">
                      {form.secciones.map((sec, sIdx) => (
                        <div key={sec._id} className="border border-slate-200 rounded-xl overflow-hidden">
                        {/* Header de la sección */}
                        <div className="flex items-center gap-3 bg-slate-50 px-4 py-3 border-b border-slate-200">
                          <div className="flex flex-col gap-0.5">
                            <button
                              type="button"
                              onClick={() => moveSeccion(sec._id, -1)}
                              disabled={sIdx === 0}
                              className="text-slate-400 hover:text-slate-700 disabled:opacity-20 text-xs leading-none"
                              title="Subir"
                            >▲</button>
                            <button
                              type="button"
                              onClick={() => moveSeccion(sec._id, 1)}
                              disabled={sIdx === form.secciones.length - 1}
                              className="text-slate-400 hover:text-slate-700 disabled:opacity-20 text-xs leading-none"
                              title="Bajar"
                            >▼</button>
                          </div>

                          <div className="flex-1 grid grid-cols-2 gap-3">
                            <div>
                              <label className="block text-xs font-semibold text-slate-500 mb-1">Nombre de sección</label>
                              <input
                                type="text"
                                value={sec.nombre}
                                onChange={(e) => {
                                  const nombre = e.target.value;
                                  updateSeccion(sec._id, { nombre, id: sec.id || slugify(nombre) });
                                }}
                                className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-indigo-200"
                                placeholder="Hallazgos"
                              />
                            </div>
                            <div>
                              <label className="block text-xs font-semibold text-slate-500 mb-1">
                                ID técnico
                                <span className="ml-1 text-slate-400 font-normal">(clave de datos)</span>
                              </label>
                              <input
                                type="text"
                                value={sec.id}
                                onChange={(e) => updateSeccion(sec._id, { id: slugify(e.target.value) })}
                                className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg text-xs font-mono bg-white text-slate-600 focus:outline-none focus:ring-1 focus:ring-indigo-200"
                                placeholder="hallazgos"
                              />
                            </div>
                          </div>

                          <label className="flex items-center gap-1.5 text-[11px] text-slate-600" title="Reparte las frases de esta sección en columnas en el PDF (solo secciones con frases)">
                            Columnas
                            <select value={sec.columnas || 1} onChange={(e) => updateSeccion(sec._id, { columnas: Number(e.target.value) })} className="rounded border border-slate-300 bg-white px-1 py-0.5 text-[11px]">
                              <option value={1}>1</option>
                              <option value={2}>2</option>
                              <option value={3}>3</option>
                              <option value={4}>4</option>
                            </select>
                          </label>
                          <label className="flex items-center gap-1.5 text-[11px] text-slate-600 cursor-pointer" title="En el PDF, el texto va a la izquierda y la imagen a la derecha (la sección debe tener una imagen y un texto)">
                            <input type="checkbox" checked={sec.disposicion === "texto_imagen"} onChange={(e) => updateSeccion(sec._id, { disposicion: e.target.checked ? "texto_imagen" : "" })} />
                            Texto + imagen
                          </label>
                          <label className="flex items-center gap-1.5 text-[11px] text-slate-600 cursor-pointer" title="En el PDF, esta sección empieza en una hoja nueva (útil cuando un informe junta varias ecografías)">
                            <input type="checkbox" checked={Boolean(sec.nueva_hoja)} onChange={(e) => updateSeccion(sec._id, { nueva_hoja: e.target.checked })} />
                            Hoja nueva
                          </label>
                          <input
                            type="text"
                            maxLength={80}
                            value={sec.encabezado_titulo || ""}
                            onChange={(e) => updateSeccion(sec._id, { encabezado_titulo: e.target.value })}
                            placeholder="Título del banner en sus hojas"
                            title="Título que muestra el encabezado en las hojas de esta sección (vacío = el de la plantilla)"
                            className="w-44 rounded-lg border border-slate-300 px-2 py-0.5 text-[11px]"
                          />
                          <label className="ml-auto flex items-center gap-1.5 text-[11px] text-slate-600 cursor-pointer" title="No imprimir el nombre de la sección como título en el PDF">
                            <input type="checkbox" checked={Boolean(sec.sin_titulo)} onChange={(e) => updateSeccion(sec._id, { sin_titulo: e.target.checked })} />
                            Ocultar título en PDF
                          </label>
                          <button
                            type="button"
                            onClick={() => guardarEnBiblioteca(sec)}
                            className="text-xs px-2.5 py-1 text-slate-600 border border-slate-300 rounded-lg hover:bg-white transition"
                            title="Guardar esta sección en la biblioteca para reutilizarla"
                          >📚 Guardar</button>
                          <button
                            type="button"
                            onClick={() => removeSeccion(sec._id)}
                            disabled={form.secciones.length <= 1}
                            className="text-slate-400 hover:text-red-500 transition disabled:opacity-20 text-lg leading-none"
                            title="Eliminar sección"
                          >✕</button>
                        </div>

                        {/* Campos */}
                        <div className="p-4 space-y-2.5">
                          {sec.campos.map((campo, cIdx) => (
                            <div key={campo._id} className="flex gap-2 items-start bg-slate-50 rounded-lg border border-slate-100 p-3">
                              {/* Ordenar campo */}
                              <div className="flex flex-col gap-0.5 pt-5">
                                <button type="button" onClick={() => moveCampo(sec._id, campo._id, -1)} disabled={cIdx === 0} className="text-slate-400 hover:text-slate-700 disabled:opacity-20 text-xs leading-none">▲</button>
                                <button type="button" onClick={() => moveCampo(sec._id, campo._id, 1)} disabled={cIdx === sec.campos.length - 1} className="text-slate-400 hover:text-slate-700 disabled:opacity-20 text-xs leading-none">▼</button>
                              </div>

                              <div className="flex-1 grid grid-cols-12 gap-2 min-w-0">
                                {/* Etiqueta */}
                                <div className="col-span-12 sm:col-span-4">
                                  <label className="block text-xs font-semibold text-slate-500 mb-1">Etiqueta</label>
                                  <input
                                    type="text"
                                    value={campo.label}
                                    onChange={(e) => {
                                      const label = e.target.value;
                                      updateCampo(sec._id, campo._id, { label, id: campo.id || slugify(label) });
                                    }}
                                    className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-sm focus:outline-none focus:ring-2 focus:ring-indigo-200"
                                    placeholder="Hígado"
                                  />
                                </div>
                                {/* ID */}
                                <div className="col-span-6 sm:col-span-2">
                                  <label className="block text-xs font-semibold text-slate-500 mb-1">ID</label>
                                  <input
                                    type="text"
                                    value={campo.id}
                                    onChange={(e) => updateCampo(sec._id, campo._id, { id: slugify(e.target.value) })}
                                    className="w-full px-2.5 py-1.5 border border-slate-200 rounded-lg text-xs font-mono bg-white text-slate-600 focus:outline-none focus:ring-1"
                                    placeholder="higado"
                                  />
                                </div>
                                {/* Tipo */}
                                <div className="col-span-6 sm:col-span-2">
                                  <label className="block text-xs font-semibold text-slate-500 mb-1">Tipo</label>
                                  <select
                                    value={campo.type}
                                    onChange={(e) => updateCampo(sec._id, campo._id, tipoPatch(e.target.value))}
                                    className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs focus:outline-none"
                                  >
                                    <optgroup label="Básicos">
                                      <option value="textarea">Texto largo</option>
                                      <option value="text">Texto corto</option>
                                      <option value="number">Número</option>
                                      <option value="date">Fecha</option>
                                      <option value="checkbox">Casilla (marcar)</option>
                                    </optgroup>
                                    <optgroup label="Con opciones">
                                      <option value="select">Lista desplegable</option>
                                      <option value="radio">Opción única (botones)</option>
                                      <option value="multiselect">Selección múltiple</option>
                                    </optgroup>
                                    <optgroup label="Bloques">
                                      <option value="sentence">Frase con huecos</option>
                                      <option value="checklist">Checklist Normal / Anormal</option>
                                      <option value="table">Tabla</option>
                                      <option value="ficha">Ficha Estructura / Descripción</option>
                                      <option value="group">Grupo repetible</option>
                                      <option value="image">Imagen / diagrama</option>
                                      <option value="nota">Nota fija (texto legal)</option>
                                    </optgroup>
                                  </select>
                                </div>
                                {/* Ancho */}
                                <div className="col-span-6 sm:col-span-2">
                                  <label className="block text-xs font-semibold text-slate-500 mb-1">Ancho</label>
                                  <select
                                    value={campo.width || "full"}
                                    onChange={(e) => updateCampo(sec._id, campo._id, { width: e.target.value })}
                                    className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs focus:outline-none"
                                  >
                                    <option value="sixth">Mini (1/6)</option>
                                    <option value="quarter">Corto (1/4)</option>
                                    <option value="third">Medio (1/3)</option>
                                    <option value="half">Normal (1/2)</option>
                                    <option value="full">Completo</option>
                                  </select>
                                </div>

                                {/* Placeholder */}
                                <div className="col-span-6 sm:col-span-2">
                                  <label className="block text-xs font-semibold text-slate-500 mb-1">Placeholder</label>
                                  <input
                                    type="text"
                                    value={campo.placeholder}
                                    onChange={(e) => updateCampo(sec._id, campo._id, { placeholder: e.target.value })}
                                    className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs focus:outline-none"
                                    placeholder="Describe..."
                                  />
                                </div>
                                {/* Requerido */}
                                <div className="col-span-2 sm:col-span-1 flex items-end justify-center pb-1">
                                  <label className="flex flex-col items-center gap-1 cursor-pointer" title="Obligatorio">
                                    <span className="text-xs font-semibold text-slate-500">Req.</span>
                                    <input
                                      type="checkbox"
                                      checked={campo.required}
                                      onChange={(e) => updateCampo(sec._id, campo._id, { required: e.target.checked })}
                                      className="w-4 h-4 rounded text-indigo-600"
                                    />
                                  </label>
                                </div>

                                <div className="col-span-4 sm:col-span-1 flex items-end justify-center pb-1">
                                  <label className="flex flex-col items-center gap-1 cursor-pointer" title="Cortar fila despues de este campo">
                                    <span className="text-xs font-semibold text-slate-500">Fila</span>
                                    <input
                                      type="checkbox"
                                      checked={Boolean(campo.break_after)}
                                      onChange={(e) => updateCampo(sec._id, campo._id, { break_after: e.target.checked })}
                                      className="w-4 h-4 rounded text-indigo-600"
                                    />
                                  </label>
                                </div>

                                {/* Configuración propia del tipo (opciones, frase, checklist, tabla, grupo, cálculo) */}
                                <ConfigCampoPlantilla
                                  key={`${campo._id}_${campo.type}`}
                                  campo={campo}
                                  fechas={fechasDisponibles}
                                  onChange={(patch) => updateCampo(sec._id, campo._id, patch)}
                                />

                                {/* Texto base automatico */}
                                {!["sentence", "checklist", "table", "group", "image", "ficha", "nota"].includes(campo.type) ? (<>
                                <div className="col-span-12 sm:col-span-11">
                                  <label className="block text-xs font-semibold text-slate-500 mb-1">
                                    Texto base automatico
                                  </label>
                                  <textarea
                                    value={campo.valor_base || ""}
                                    onChange={(e) => updateCampo(sec._id, campo._id, { valor_base: e.target.value })}
                                    className="w-full px-2.5 py-1.5 border border-slate-300 rounded-lg text-xs focus:outline-none"
                                    placeholder="Texto que aparecera por defecto al redactar y se podra ajustar segun hallazgos."
                                    rows={2}
                                  />
                                </div>

                                <div className="col-span-12 sm:col-span-1 flex items-end pb-1">
                                  <label className="flex items-center gap-2 cursor-pointer" title="Usar texto base en PDF cuando este campo se deje vacio">
                                    <input
                                      type="checkbox"
                                      checked={campo.usar_valor_base_si_vacio !== false}
                                      onChange={(e) => updateCampo(sec._id, campo._id, { usar_valor_base_si_vacio: e.target.checked })}
                                      className="w-4 h-4 rounded text-indigo-600"
                                    />
                                    <span className="text-[11px] text-slate-600">Fallback PDF</span>
                                  </label>
                                </div>
                                </>) : null}
                              </div>

                              {/* Eliminar campo */}
                              <button
                                type="button"
                                onClick={() => removeCampo(sec._id, campo._id)}
                                disabled={sec.campos.length <= 1}
                                className="mt-5 text-slate-400 hover:text-red-500 transition disabled:opacity-20 flex-shrink-0 text-lg leading-none"
                                title="Eliminar campo"
                              >✕</button>
                            </div>
                          ))}

                          <button
                            type="button"
                            onClick={() => addCampo(sec._id)}
                            className="w-full py-2 text-sm text-slate-500 border border-dashed border-slate-300 rounded-lg hover:border-indigo-400 hover:text-indigo-600 transition"
                          >
                            + Agregar campo
                          </button>
                        </div>
                        </div>
                      ))}
                    </div>
                  </div>

                  {/* ── Vista previa ────────────────────────────────────── */}
                  <div className="rounded-2xl border border-slate-200 bg-slate-50 p-4">
                    <p className="text-xs font-semibold uppercase tracking-[0.2em] text-slate-500">
                      Vista previa
                    </p>
                    <h3 className="mt-1 text-base font-bold text-slate-800">Como se vera el formulario</h3>
                    <p className="mt-1 text-xs text-slate-500">
                      Se actualiza en tiempo real segun tipo, ancho y saltos de fila.
                    </p>

                    <div className="mt-4 space-y-3 max-h-[66vh] overflow-auto pr-1">
                      {form.secciones.length === 0 ? (
                        <div className="rounded-xl border border-dashed border-slate-300 bg-white px-4 py-6 text-center text-xs text-slate-500">
                          Agrega secciones y campos para ver la previsualizacion.
                        </div>
                      ) : (
                        form.secciones.map((sec, secIndex) => (
                          <div key={`pv_${sec._id}`} className="rounded-xl border border-slate-200 bg-white p-3">
                            <div className="mb-2 flex items-center justify-between gap-2">
                              <p className="text-sm font-semibold text-slate-800">
                                {sec.nombre || `Seccion ${secIndex + 1}`}
                              </p>
                              <span className="text-[11px] text-slate-500">{(sec.campos || []).length} campo(s)</span>
                            </div>

                            <div className="grid grid-cols-12 gap-2">
                              {(sec.campos || []).map((campo, fieldIndex) => (
                                <div key={`pvf_${campo._id}`} className="contents">
                                  <div className={widthToPreviewClass(campo.width)}>
                                    <label className="mb-1 block text-[11px] font-semibold text-slate-700">
                                      {campo.label || `Campo ${fieldIndex + 1}`}
                                      {campo.required ? <span className="text-rose-500"> *</span> : null}
                                    </label>

                                    {esTipoComplejo(campo.type) || ["select", "radio", "date"].includes(String(campo.type || "").toLowerCase()) ? (
                                      <div className="rounded-lg border border-dashed border-indigo-200 bg-indigo-50/40 px-2 py-2 text-[11px] text-slate-600">
                                        {vistaPreviaBloque(campo)}
                                      </div>
                                    ) : String(campo.type || "").toLowerCase() === "checkbox" ? (
                                      <div className="rounded-lg border border-slate-300 bg-white px-2 py-2 text-xs text-slate-700">
                                        {previewSampleValue(campo)} Marcar
                                      </div>
                                    ) : String(campo.type || "").toLowerCase() === "number" ? (
                                      <input
                                        type="number"
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2 py-2 text-xs text-slate-700"
                                        value={previewSampleValue(campo)}
                                        readOnly
                                      />
                                    ) : String(campo.type || "").toLowerCase() === "text" ? (
                                      <input
                                        type="text"
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2 py-2 text-xs text-slate-700"
                                        value={previewSampleValue(campo)}
                                        readOnly
                                      />
                                    ) : (
                                      <textarea
                                        className="w-full rounded-lg border border-slate-300 bg-white px-2 py-2 text-xs text-slate-700"
                                        rows={2}
                                        value={previewSampleValue(campo)}
                                        readOnly
                                      />
                                    )}
                                  </div>

                                  {Boolean(campo.break_after) ? <div className="col-span-12 h-0" /> : null}
                                </div>
                              ))}
                            </div>
                          </div>
                        ))
                      )}
                    </div>
                  </div>
                </div>

                {/* Mensaje */}
                {msg && (
                  <div className={`rounded-xl px-4 py-3 text-sm font-medium border ${msgClass}`}>
                    {msg}
                  </div>
                )}

                {/* Botón guardar */}
                <div className="flex gap-3 pt-2 border-t border-slate-100">
                  <button
                    type="button"
                    onClick={handleGuardar}
                    disabled={saving}
                    className="px-6 py-2.5 bg-indigo-600 text-white rounded-xl text-sm font-semibold hover:bg-indigo-700 disabled:opacity-50 transition"
                  >
                    {saving ? "Guardando..." : "💾 Guardar plantilla"}
                  </button>
                  <button
                    type="button"
                    onClick={() => { setForm(null); setMsg(""); }}
                    className="px-4 py-2.5 border border-slate-300 text-slate-600 rounded-xl text-sm font-semibold hover:bg-slate-50 transition"
                  >
                    Cancelar
                  </button>
                </div>
              </div>
            )}
          </div>
        </div>
      </div>
    </div>
  );
}
