// Lógica compartida de paquetes y perfiles (componentes, médico del paquete y horarios en bloque).
// La usan el cotizador de paquetes y el asistente de atención, para que ambos armen exactamente lo mismo.
import { getReferenceHorarioFromCart } from "./cartScheduling.js";
import { itemUsaMedicoPaquete } from "./paqueteMedico.js";
import { normalizeDateYmd, normalizeHourHm } from "./dateTime.js";

export const SERVICE_TYPE_LABELS = {
  consulta: "Consulta",
  ecografia: "Ecografia",
  rayosx: "Rayos X",
  procedimiento: "Procedimiento",
  operacion: "Operacion",
  laboratorio: "Laboratorio",
  farmacia: "Farmacia",
};

export const PRESENTIAL_AGENDABLE_TYPES = new Set(["consulta", "ecografia", "rayosx", "procedimiento", "operacion"]);

export function normalizeServiceType(value) {
  const base = String(value || "").toLowerCase().trim();
  if (!base) return "procedimiento";
  if (base === "rayos_x" || base === "rayos x" || base === "rx") return "rayosx";
  if (base === "operaciones") return "operacion";
  if (base === "procedimientos") return "procedimiento";
  return base;
}

export function isPresentialAgendableType(value) {
  return PRESENTIAL_AGENDABLE_TYPES.has(normalizeServiceType(value));
}

export function secuenciarComponentesPaquete({
  componentes,
  fechaBase,
  horaBase,
}) {
  const cloned = Array.isArray(componentes) ? componentes.map((c) => ({ ...c })) : [];
  const fechaInicial = normalizeDateYmd(fechaBase);
  const horaInicial = normalizeHourHm(horaBase);
  if (!fechaInicial || !horaInicial) {
    return { componentes: cloned, startFecha: fechaInicial, startHora: horaInicial };
  }

  cloned.forEach((comp, idx) => {
    if (!isPresentialAgendableType(comp?.servicio_tipo || comp?.source_type)) return;
    cloned[idx] = {
      ...cloned[idx],
      fecha_programada: fechaInicial,
      hora_programada: horaInicial,
    };
  });

  return {
    componentes: cloned,
    startFecha: fechaInicial,
    startHora: horaInicial,
  };
}

export function normalizarPaquetesSecuenciales(detailItems, cartItems, fallbackDate, fallbackTime) {
  const referencia = getReferenceHorarioFromCart(cartItems);
  const primerPaqueteProgramado = (Array.isArray(detailItems) ? detailItems : []).find((item) => (
    normalizeDateYmd(item?.fechaProgramada || item?.fecha_programada || "")
    && normalizeHourHm(item?.horaProgramada || item?.hora_programada || "")
  ));
  const fechaGrupo = normalizeDateYmd(
    referencia?.fecha
    || primerPaqueteProgramado?.fechaProgramada
    || primerPaqueteProgramado?.fecha_programada
    || fallbackDate
    || ""
  );
  const horaGrupo = normalizeHourHm(
    referencia?.hora
    || primerPaqueteProgramado?.horaProgramada
    || primerPaqueteProgramado?.hora_programada
    || fallbackTime
    || ""
  );

  const out = [];
  for (const item of Array.isArray(detailItems) ? detailItems : []) {
    const scheduled = secuenciarComponentesPaquete({
      componentes: item?.componentes,
      fechaBase: fechaGrupo,
      horaBase: horaGrupo,
    });
    out.push({
      ...item,
      componentes: scheduled.componentes,
      fechaProgramada: String(scheduled.startFecha || fechaGrupo || "").slice(0, 10),
      horaProgramada: String(scheduled.startHora || horaGrupo || "").slice(0, 5),
    });
  }
  return out;
}

export function parsePackageMeta(metaRaw) {
  if (metaRaw && typeof metaRaw === "object" && !Array.isArray(metaRaw)) return metaRaw;
  if (typeof metaRaw === "string" && metaRaw.trim()) {
    try {
      const parsed = JSON.parse(metaRaw);
      if (parsed && typeof parsed === "object" && !Array.isArray(parsed)) return parsed;
    } catch {
      return {};
    }
  }
  return {};
}

export function buildPackageComponents(pkg, cotizacionId) {
  const items = Array.isArray(pkg?.items) ? pkg.items : [];
  const meta = parsePackageMeta(pkg?.meta);
  const montoClinicaFijo = Number(meta?.reparto_campana?.monto_clinica_fijo || 0);
  return items
    .map((it) => {
      const cantidad = Math.max(1, Number(it.cantidad || 1));
      const precio = Number(it.precio_lista_snapshot || 0);
      const subtotalBase = Number(it.subtotal_snapshot || precio * cantidad);
      return {
        source_type: String(it.source_type || "procedimiento"),
        source_id: Number(it.source_id || 0),
        examen_version_id: Number(it.examen_version_id || 0) || null,
        servicio_tipo: normalizeServiceType(it.source_type),
        servicio_id: Number(it.source_id || 0),
        descripcion_snapshot: String(it.descripcion_snapshot || ""),
        descripcion: String(it.descripcion_snapshot || "Item"),
        cantidad,
        precio_lista_snapshot: precio,
        precio_unitario: precio,
        subtotal_snapshot: Number(subtotalBase.toFixed(2)),
        subtotal: Number(subtotalBase.toFixed(2)),
        es_derivado: Boolean(it.es_derivado),
        derivado: Boolean(it.es_derivado),
        laboratorio_referencia: String(it.laboratorio_referencia || ""),
        tipo_derivacion: String(it.tipo_derivacion || ""),
        valor_derivacion: Number(it.valor_derivacion || 0),
        medico_id: Number(it.medico_id || 0) || null,
        medico_modo: itemUsaMedicoPaquete(it) ? "paquete" : "fijo",
        honorario_regla: it.honorario_regla || null,
        paquete_monto_clinica_fijo: montoClinicaFijo > 0 ? Number(montoClinicaFijo.toFixed(2)) : null,
        cotizacion_id: Number(cotizacionId || 0) || null,
      };
    })
    .filter((it) => it.servicio_id > 0 || String(it.descripcion || "").trim() !== "");
}

export function getPackageServiceBadges(pkg) {
  const items = Array.isArray(pkg?.items) ? pkg.items : [];
  const seen = new Set();
  const badges = [];

  for (const it of items) {
    const normalized = normalizeServiceType(it?.source_type || it?.servicio_tipo || "");
    if (!normalized || seen.has(normalized)) continue;
    seen.add(normalized);
    badges.push(SERVICE_TYPE_LABELS[normalized] || normalized);
  }

  return badges;
}

export function getPackageServiceTypes(pkg) {
  const items = Array.isArray(pkg?.items) ? pkg.items : [];
  const setTypes = new Set();
  for (const it of items) {
    const normalized = normalizeServiceType(it?.source_type || it?.servicio_tipo || "");
    if (normalized) setTypes.add(normalized);
  }
  return Array.from(setTypes);
}

export function resolvePaqueteMedicoId(pkg) {
  const items = Array.isArray(pkg?.items) ? pkg.items : [];
  const medicos = Array.from(
    new Set(
      items
        .map((it) => Number(it?.medico_id || 0))
        .filter((id) => id > 0)
    )
  );
  if (medicos.length !== 1) return 0;
  return medicos[0];
}

export function resolvePaqueteMedicoIds(pkg, cotizacionId) {
  const componentes = buildPackageComponents(pkg, cotizacionId);
  return Array.from(new Set(
    componentes
      .map((it) => Number(it?.medico_id || 0))
      .filter((id) => id > 0)
  ));
}
