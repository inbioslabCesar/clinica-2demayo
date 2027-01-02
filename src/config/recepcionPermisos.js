export const RECEPCION_PERMISOS = [
  { key: "ver_pacientes", label: "Pacientes" },
  { key: "ver_usuarios", label: "Usuarios" },
  { key: "ver_medicos", label: "Medicos / registrar medico" },
  { key: "ver_panel_enfermeria", label: "Panel enfermeria" },
  { key: "ver_gestion_tarifas", label: "Gestión de Tarifas" },
  { key: "ver_inventario_general", label: "Inventario General" },
  { key: "ver_panel_laboratorio", label: "Panel laboratorio" },
  { key: "operar_resultados_laboratorio", label: "Llenar resultados laboratorio" },
  { key: "ver_inventario_laboratorio", label: "Inventario laboratorio" },
  { key: "ver_modulo_quimico", label: "Modulo quimico / farmacia" },
  { key: "ver_contabilidad", label: "Contabilidad y reportes" },
  { key: "ver_paquetes_perfiles", label: "Paquetes y Perfiles" },
  { key: "ver_cotizaciones", label: "Atenciones" },
  { key: "ver_contratos", label: "Contratos" },
  { key: "ver_lista_consultas", label: "Lista de Consultas" },
  { key: "ver_operaciones", label: "Operaciones (ver las de todos los médicos)" },
  { key: "ver_hospitalizacion", label: "Hospitalización y camas (ingresar, trasladar, alta)", modulo: "hospitalizacion" },
  { key: "ver_recordatorios_citas", label: "Recordatorios de Citas" },
  { key: "ver_web_servicios", label: "Web servicios" },
  { key: "ver_web_ofertas", label: "Web ofertas" },
  { key: "ver_web_banners", label: "Web banners" },
  { key: "ver_configuracion", label: "Configuración" },
  { key: "ver_plantillas_hc", label: "Plantillas HC" },
  { key: "ver_plantillas_imagen", label: "Plantillas Imagenología" },
  { key: "informar_imagenologia", label: "Llenar informes de imagenología" },
  { key: "asignar_medico_servicios", label: "Asignar / reasignar médico a servicios cotizados" },
  // Personalización visual: ahora es exclusiva del panel Engineer. La clave se conserva (oculta) para que un usuario que ya la
  // tenga guardada no pierda su lista de permisos ni caiga en el acceso de compatibilidad.
  { key: "ver_tema", label: "Personalización", oculto: true },
  { key: "ver_reabrir_caja", label: "Reabrir Cajas" },
  { key: "anular_eliminar_atenciones", label: "Anular cotizaciones y eliminar consumos cobrados" },
  { key: "gestionar_portal_pacientes", label: "Portal del paciente (PIN y liberación de resultados)", modulo: "portal_pacientes" },
  { key: "access_salud_ocupacional", label: "Acceso Salud Ocupacional", modulo: "ocupacional" },
  { key: "gestionar_empresas_ocupacional", label: "Gestionar Empresas Ocupacional", modulo: "ocupacional" },
  { key: "registrar_trabajadores_ocupacional", label: "Registrar Trabajadores Ocupacional", modulo: "ocupacional" },
  { key: "baja_trabajadores_ocupacional", label: "Baja de Trabajadores Ocupacional", modulo: "ocupacional" },
  { key: "autorizar_exoneraciones_ocupacional", label: "Exonerar exámenes ocupacionales", modulo: "ocupacional" }
];

// Los permisos de un módulo solo se ofrecen si la instalación lo tiene activo.
export function permisosDisponibles(tieneModulo) {
  return RECEPCION_PERMISOS.filter((p) => !p.oculto && (!p.modulo || tieneModulo(p.modulo)));
}

// Compatibilidad para recepcionistas antiguos (sin permisos persistidos):
// solo se habilitan los modulos historicamente visibles en su sidebar.
// Salud ocupacional NUNCA se concede por compatibilidad (datos confidenciales): se asigna siempre de forma explícita.
export const RECEPCION_PERMISOS_LEGACY = [
  "ver_pacientes",
  "ver_contabilidad",
  "ver_paquetes_perfiles",
  "ver_medicos",
  "ver_panel_enfermeria",
  "ver_panel_laboratorio",
  "ver_modulo_quimico",
  "ver_cotizaciones",
  "ver_contratos",
  "ver_lista_consultas",
  "ver_recordatorios_citas"
];

const RECEPCION_KEYS = new Set(RECEPCION_PERMISOS.map((p) => p.key));

export function normalizePermisos(permisos) {
  let source = permisos;
  if (typeof source === "string") {
    try {
      source = JSON.parse(source);
    } catch {
      source = source.split(",");
    }
  }
  if (!Array.isArray(source)) return [];
  return source
    .map((p) => String(p || "").trim())
    .filter((p, idx, arr) => p && arr.indexOf(p) === idx && RECEPCION_KEYS.has(p));
}

export function getPermisosRecepcionista(usuario) {
  if (!usuario || usuario.rol !== "recepcionista") return [];
  const list = normalizePermisos(usuario.permisos);
  // Compatibilidad: recepcionistas antiguos sin permisos mantienen solo accesos legacy.
  return list.length > 0 ? list : RECEPCION_PERMISOS_LEGACY;
}

export function hasPermiso(usuario, permiso) {
  if (!permiso) return true;
  if (!usuario) return false;
  if (usuario.rol === "administrador") return true;
  if (usuario.rol !== "recepcionista") return true;
  return getPermisosRecepcionista(usuario).includes(permiso);
}

// Anular cotizaciones y eliminar consumos cobrados: solo administrador, o recepcionista con el privilegio marcado.
export function puedeAnularEliminar(usuario) {
  if (!usuario) return false;
  if (usuario.rol === "administrador") return true;
  return usuario.rol === "recepcionista" && getPermisosRecepcionista(usuario).includes("anular_eliminar_atenciones");
}
