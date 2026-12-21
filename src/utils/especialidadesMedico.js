// Especialidades de un médico en la pantalla (lógica pura, con pruebas en tests/js/especialidades_medico.test.mjs).
// Un médico tiene una lista de especialidades; una es la principal y cada una lleva su propio R.N.E.
// La principal se sigue enviando también como "especialidad" y "rne" para lo que todavía lee esos campos.

export const MAX_ESPECIALIDADES = 10;

const espacios = (s) => String(s ?? "").replace(/\s+/g, " ").trim();

/** Clave para comparar: minúsculas, sin tildes ni espacios dobles ("GINECOLOGÍA" = "ginecologia"). */
export function claveEspecialidad(nombre) {
  return espacios(nombre).toLowerCase().normalize("NFD").replace(/[̀-ͯ]/g, "");
}

export function filaVacia(esPrincipal = false) {
  return { especialidad: "", rne: "", es_principal: esPrincipal };
}

/** Lista de la pantalla a partir del médico que devuelve el servidor (o, si es antiguo, de "especialidad" y "rne"). */
export function itemsDesdeMedico(medico) {
  const lista = Array.isArray(medico?.especialidades) ? medico.especialidades : [];
  const items = lista
    .filter((e) => espacios(e?.especialidad) !== "")
    .map((e) => ({ especialidad: espacios(e.especialidad), rne: String(e.rne ?? "").trim(), es_principal: Boolean(e.es_principal) }));
  if (items.length === 0) {
    const nombre = espacios(medico?.especialidad);
    return [{ especialidad: nombre, rne: String(medico?.rne ?? "").trim(), es_principal: true }];
  }
  return asegurarPrincipal(items);
}

/** Deja exactamente una principal: la primera marcada, o la primera de la lista. */
export function asegurarPrincipal(items) {
  const lista = Array.isArray(items) ? items.map((i) => ({ ...i })) : [];
  if (lista.length === 0) return lista;
  let idx = lista.findIndex((i) => i.es_principal);
  if (idx < 0) idx = 0;
  return lista.map((i, n) => ({ ...i, es_principal: n === idx }));
}

export function marcarPrincipal(items, indice) {
  return items.map((i, n) => ({ ...i, es_principal: n === indice }));
}

export function agregarFila(items) {
  if (items.length >= MAX_ESPECIALIDADES) return items;
  return [...items, filaVacia(items.length === 0)];
}

/** Quita una fila; si era la principal, la primera que quede pasa a serlo. Siempre queda al menos una fila. */
export function quitarFila(items, indice) {
  if (items.length <= 1) return items;
  return asegurarPrincipal(items.filter((_, n) => n !== indice));
}

export function cambiarFila(items, indice, cambios) {
  return items.map((i, n) => (n === indice ? { ...i, ...cambios } : i));
}

/** Mensaje de error de la lista (o "" si está bien). Las filas totalmente vacías se ignoran, como hace el servidor. */
export function validarEspecialidades(items) {
  const llenas = (Array.isArray(items) ? items : []).filter((i) => espacios(i?.especialidad) !== "");
  if (llenas.length === 0) return "Indica al menos una especialidad";
  const vistas = new Set();
  for (const i of llenas) {
    const k = claveEspecialidad(i.especialidad);
    if (vistas.has(k)) return `La especialidad "${espacios(i.especialidad)}" está repetida`;
    vistas.add(k);
    const rne = String(i.rne ?? "").trim();
    if (rne !== "" && !/^[A-Za-z0-9]{1,20}$/.test(rne)) return `R.N.E. inválido en "${espacios(i.especialidad)}": solo letras y números, máximo 20`;
  }
  return "";
}

/** Principal de la lista (nombre y R.N.E.), con la que se rellenan "especialidad" y "rne" para lo antiguo. */
export function principalDe(items) {
  const llenas = (Array.isArray(items) ? items : []).filter((i) => espacios(i?.especialidad) !== "");
  const p = llenas.find((i) => i.es_principal) || llenas[0];
  return p ? { especialidad: espacios(p.especialidad), rne: String(p.rne ?? "").trim() } : { especialidad: "", rne: "" };
}

/** Lo que se envía al servidor: la lista limpia más "especialidad" y "rne" de la principal. */
export function datosParaGuardar(items) {
  const llenas = asegurarPrincipal(
    (Array.isArray(items) ? items : [])
      .filter((i) => espacios(i?.especialidad) !== "")
      .map((i) => ({ especialidad: espacios(i.especialidad), rne: String(i.rne ?? "").trim().toUpperCase(), es_principal: Boolean(i.es_principal) }))
  );
  const p = principalDe(llenas);
  return { especialidades: llenas, especialidad: p.especialidad, rne: p.rne };
}

/** Texto para buscar: todas las especialidades del médico juntas. */
export function textoBusquedaEspecialidades(medico) {
  const lista = Array.isArray(medico?.especialidades) && medico.especialidades.length ? medico.especialidades.map((e) => e.especialidad) : [medico?.especialidad];
  return lista.map((e) => String(e ?? "")).join(" ").toLowerCase();
}

/** Para mostrar en la tabla: principal primero. */
export function especialidadesParaMostrar(medico) {
  const items = itemsDesdeMedico(medico).filter((i) => i.especialidad !== "");
  return [...items].sort((a, b) => Number(b.es_principal) - Number(a.es_principal));
}
