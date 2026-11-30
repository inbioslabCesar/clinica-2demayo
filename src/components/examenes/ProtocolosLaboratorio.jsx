import { useCallback, useEffect, useMemo, useState } from "react";
import { authFetch } from "../../utils/apiClient";
import { ALCANCES, agruparProtocolos } from "../../utils/protocolosReceta";
import { aplicarProtocolo, idsDisponibles, mensajeAplicacion } from "../../utils/protocolosLaboratorio";

const MODAL_CERRADO = { abierto: false, modo: "nuevo", nombre: "", scope: "medico", protocolo: null };

function descripcionProtocolo(p) {
  const items = Array.isArray(p.items) ? p.items : [];
  const partes = [`${p.nombre} · ${items.length} examen(es)`, items.map((it) => it.nombre).join(", ")];
  if (p.creado_por_nombre) partes.push(`Creado por ${p.creado_por_nombre}`);
  if (p.actualizado_por_nombre) partes.push(`Última edición: ${p.actualizado_por_nombre}`);
  return partes.filter(Boolean).join(" · ");
}

// Dentro de un <form>: Enter en un campo de texto no debe enviar la solicitud de laboratorio.
const sinEnviarConEnter = (e) => {
  if (e.key === "Enter") e.preventDefault();
};

/**
 * Protocolos de laboratorio: aplicar (agrega a la selección), guardar la selección como protocolo, editar y eliminar.
 * Aplicar solo selecciona: la solicitud (orden y cotización) la sigue enviando el médico.
 * Mientras se edita un protocolo la selección es la del protocolo; onEditandoChange avisa para bloquear el envío.
 */
export default function ProtocolosLaboratorio({ consultaId, seleccion, setSeleccion, onEditandoChange }) {
  const seleccionArray = Array.isArray(seleccion) ? seleccion : [];
  const [protocolos, setProtocolos] = useState([]);
  const [disponible, setDisponible] = useState(true);
  const [contexto, setContexto] = useState({ especialidad: "", puede_gestionar: true });
  const [cargando, setCargando] = useState(false);
  const [filtro, setFiltro] = useState("");
  const [modal, setModal] = useState(MODAL_CERRADO);
  const [editando, setEditando] = useState(null);
  const [ocupadoId, setOcupadoId] = useState(0);
  const [guardando, setGuardando] = useState(false);
  const [error, setError] = useState("");
  const [aviso, setAviso] = useState("");

  const consulta = Number(consultaId || 0);

  const cargar = useCallback(async () => {
    if (consulta <= 0) {
      setProtocolos([]);
      return;
    }
    const res = await authFetch(`api_laboratorio_protocolos.php?consulta_id=${consulta}`, { cache: "no-store" });
    const data = await res.json();
    setDisponible(data?.disponible !== false);
    setProtocolos(Array.isArray(data?.data) ? data.data : []);
    if (data?.contexto) setContexto(data.contexto);
  }, [consulta]);

  useEffect(() => {
    let cancelado = false;
    setCargando(true);
    cargar()
      .catch(() => {
        if (!cancelado) setProtocolos([]);
      })
      .finally(() => {
        if (!cancelado) setCargando(false);
      });
    return () => {
      cancelado = true;
    };
  }, [cargar]);

  useEffect(() => {
    if (!aviso) return undefined;
    const t = window.setTimeout(() => setAviso(""), 6000);
    return () => window.clearTimeout(t);
  }, [aviso]);

  useEffect(() => {
    if (onEditandoChange) onEditandoChange(Boolean(editando));
  }, [editando, onEditandoChange]);

  const grupos = useMemo(() => agruparProtocolos(protocolos, filtro), [protocolos, filtro]);
  const puedeGestionar = contexto?.puede_gestionar !== false;

  const aplicar = (p) => {
    const r = aplicarProtocolo(seleccionArray, p);
    setSeleccion(r.seleccion);
    setAviso(mensajeAplicacion(p.nombre, r));
  };

  const iniciarEdicion = (p) => {
    if (seleccionArray.length > 0 && !window.confirm("La selección actual se reemplaza por la del protocolo mientras lo editas. Al terminar o cancelar se restaura tu selección. ¿Continuar?")) {
      return;
    }
    setEditando({ protocolo: p, seleccionPrevia: seleccionArray });
    setSeleccion(idsDisponibles(p));
    setError("");
  };

  const terminarEdicion = () => {
    if (editando) setSeleccion(editando.seleccionPrevia);
    setEditando(null);
  };

  const abrirModal = (modo, protocolo) => {
    setError("");
    if (modo === "actualizar") {
      setModal({ abierto: true, modo, nombre: protocolo.nombre, scope: protocolo.alcance || "medico", protocolo });
    } else {
      setModal({ abierto: true, modo, nombre: protocolo ? `${protocolo.nombre} (copia)` : "", scope: "medico", protocolo: protocolo || null });
    }
  };

  const confirmarModal = async () => {
    const nombre = modal.nombre.trim();
    if (!nombre) {
      setError("Escribe un nombre para el protocolo.");
      return;
    }
    if (seleccionArray.length === 0) {
      setError("No hay exámenes seleccionados.");
      return;
    }
    const actualizar = modal.modo === "actualizar" && modal.protocolo;
    const body = { action: actualizar ? "update" : "save", consulta_id: consulta, nombre, examenes: seleccionArray };
    if (actualizar) {
      body.id = modal.protocolo.id;
      if (modal.protocolo.puede_cambiar_alcance) body.scope = modal.scope;
    } else {
      body.scope = modal.scope;
    }

    setGuardando(true);
    setError("");
    try {
      const res = await authFetch("api_laboratorio_protocolos.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(body),
      });
      const data = await res.json();
      if (!data?.success) {
        setError(data?.error || "No se pudo guardar el protocolo");
        return;
      }
      setModal(MODAL_CERRADO);
      await cargar();
      if (editando) terminarEdicion();
      setAviso(`Protocolo «${nombre}» guardado.`);
    } catch {
      setError("No se pudo guardar el protocolo");
    } finally {
      setGuardando(false);
    }
  };

  const eliminar = async (p) => {
    if (!window.confirm(`¿Eliminar protocolo "${p.nombre}"? Dejará de estar disponible para quienes lo usan.`)) return;
    setOcupadoId(p.id);
    try {
      const res = await authFetch("api_laboratorio_protocolos.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ action: "delete", id: p.id, consulta_id: consulta }),
      });
      const data = await res.json();
      if (!data?.success) {
        window.alert(data?.error || "No se pudo eliminar el protocolo");
        return;
      }
      setProtocolos((prev) => prev.filter((x) => x.id !== p.id));
      if (editando?.protocolo?.id === p.id) terminarEdicion();
    } catch {
      window.alert("No se pudo eliminar el protocolo");
    } finally {
      setOcupadoId(0);
    }
  };

  if (!disponible) return null;

  const sinEspecialidad = !String(contexto?.especialidad || "").trim();
  const noDisponiblesEditando = editando
    ? editando.protocolo.items.filter((it) => it.disponible === false).length
    : 0;

  return (
    <div className="bg-white rounded-lg border border-emerald-100 p-4 shadow-sm">
      <div className="flex flex-wrap items-center justify-between gap-2 mb-2">
        <h4 className="font-semibold text-emerald-800">📦 Protocolos de laboratorio</h4>
        {puedeGestionar && !editando && (
          <button
            type="button"
            className="text-xs sm:text-sm bg-emerald-600 hover:bg-emerald-700 text-white px-3 py-1 rounded disabled:opacity-50"
            onClick={() => abrirModal("nuevo", null)}
            disabled={seleccionArray.length === 0}
          >
            Guardar selección actual como protocolo
          </button>
        )}
      </div>

      {aviso && <p className="mb-2 rounded border border-emerald-200 bg-emerald-50 px-2 py-1 text-xs text-emerald-800">{aviso}</p>}

      {editando && (
        <div className="mb-3 rounded border border-amber-300 bg-amber-50 p-2 text-xs text-amber-900">
          <p className="font-semibold">Editando protocolo «{editando.protocolo.nombre}»</p>
          <p className="mb-2">
            La selección de abajo es el protocolo: marca o desmarca exámenes y guarda. Tu selección anterior se restaura al terminar. Mientras editas no se puede enviar la solicitud.
            {editando.protocolo.alcance !== "medico" ? " Los cambios los verán todos los que usan este protocolo." : ""}
            {noDisponiblesEditando > 0 ? ` ${noDisponiblesEditando} examen(es) ya no están en el catálogo y se quitarán al guardar.` : ""}
          </p>
          <div className="flex flex-wrap gap-2">
            {editando.protocolo.puede_editar && (
              <button type="button" className="bg-amber-600 hover:bg-amber-700 text-white px-3 py-1 rounded disabled:opacity-50" disabled={seleccionArray.length === 0} onClick={() => abrirModal("actualizar", editando.protocolo)}>
                Guardar cambios
              </button>
            )}
            <button type="button" className="bg-white border border-amber-400 hover:bg-amber-100 px-3 py-1 rounded disabled:opacity-50" disabled={seleccionArray.length === 0} onClick={() => abrirModal("nuevo", editando.protocolo)}>
              Guardar como nuevo
            </button>
            <button type="button" className="bg-white border border-gray-300 hover:bg-gray-100 px-3 py-1 rounded" onClick={terminarEdicion}>
              Cancelar
            </button>
          </div>
        </div>
      )}

      {cargando && <p className="text-xs text-emerald-700">Cargando protocolos...</p>}
      {!cargando && protocolos.length === 0 && <p className="text-xs text-emerald-700">Sin protocolos aún. Selecciona exámenes y guárdalos como protocolo para reutilizarlos con un clic.</p>}

      {!cargando && protocolos.length > 6 && (
        <input
          type="search"
          className="mb-2 w-full sm:w-72 border rounded px-2 py-1 text-xs"
          placeholder="Buscar protocolo o examen"
          value={filtro}
          onChange={(e) => setFiltro(e.target.value)}
          onKeyDown={sinEnviarConEnter}
        />
      )}
      {!cargando && protocolos.length > 0 && grupos.length === 0 && <p className="text-xs text-emerald-700">Ningún protocolo coincide con la búsqueda.</p>}

      {!cargando && grupos.map((g) => (
        <div key={g.clave} className="mb-2">
          <p className="text-[11px] font-semibold uppercase tracking-wide text-emerald-700 mb-1">{g.titulo}</p>
          <div className="flex flex-wrap gap-2">
            {g.items.map((p) => (
              <div key={p.id} className="inline-flex items-center rounded border border-emerald-300 bg-white overflow-hidden">
                <button
                  type="button"
                  className="text-xs hover:bg-emerald-100 text-emerald-800 px-2 py-1 disabled:opacity-50"
                  onClick={() => aplicar(p)}
                  disabled={Boolean(editando)}
                  title={`Aplicar: ${descripcionProtocolo(p)}`}
                >
                  {p.nombre} <span className="text-emerald-600">({p.items.length})</span>
                </button>
                {p.puede_editar && (
                  <button
                    type="button"
                    className="text-xs px-2 py-1 border-l border-emerald-300 text-emerald-700 hover:bg-emerald-50 disabled:opacity-50"
                    onClick={() => iniciarEdicion(p)}
                    disabled={Boolean(editando)}
                    title={`Editar ${p.nombre}`}
                  >
                    ✎
                  </button>
                )}
                {p.puede_eliminar && (
                  <button
                    type="button"
                    className="text-xs px-2 py-1 border-l border-emerald-300 text-red-600 hover:bg-red-50 disabled:opacity-50"
                    onClick={() => eliminar(p)}
                    disabled={ocupadoId === p.id}
                    title={`Eliminar ${p.nombre}`}
                  >
                    {ocupadoId === p.id ? "..." : "X"}
                  </button>
                )}
              </div>
            ))}
          </div>
        </div>
      ))}

      {modal.abierto && (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" role="dialog" aria-modal="true">
          <div className="w-full max-w-md rounded-lg bg-white p-4 shadow-xl">
            <h5 className="mb-3 text-base font-semibold">
              {modal.modo === "actualizar" ? "Guardar cambios del protocolo" : "Guardar como protocolo"}
            </h5>
            <label className="mb-3 block text-sm">
              Nombre
              <input
                type="text"
                maxLength={150}
                className="mt-1 w-full rounded border px-2 py-1"
                value={modal.nombre}
                onChange={(e) => setModal((m) => ({ ...m, nombre: e.target.value }))}
                onKeyDown={(e) => {
                  if (e.key === "Enter") {
                    e.preventDefault();
                    confirmarModal();
                  }
                }}
                autoFocus
              />
            </label>
            <label className="mb-1 block text-sm">
              ¿Quién lo puede usar?
              <select
                className="mt-1 w-full rounded border px-2 py-1 disabled:bg-gray-100"
                value={modal.scope}
                disabled={modal.modo === "actualizar" && !modal.protocolo?.puede_cambiar_alcance}
                onChange={(e) => setModal((m) => ({ ...m, scope: e.target.value }))}
              >
                {Object.values(ALCANCES).map((a) => (
                  <option key={a.clave} value={a.clave} disabled={a.clave === "especialidad" && sinEspecialidad}>
                    {a.opcion}
                  </option>
                ))}
              </select>
            </label>
            {modal.scope !== "medico" && (
              <p className="mb-2 text-xs text-amber-700">Los demás médicos lo verán y podrán editarlo; solo el autor o el administrador lo elimina.</p>
            )}
            <p className="mb-3 text-xs text-gray-500">Se guardan {seleccionArray.length} examen(es) de la selección actual. No se guardan precios.</p>
            {error && <p className="mb-2 text-xs text-red-600">{error}</p>}
            <div className="flex justify-end gap-2">
              <button type="button" className="rounded border px-3 py-1 text-sm hover:bg-gray-100" onClick={() => setModal(MODAL_CERRADO)} disabled={guardando}>
                Cancelar
              </button>
              <button type="button" className="rounded bg-emerald-600 px-3 py-1 text-sm text-white hover:bg-emerald-700 disabled:opacity-50" onClick={confirmarModal} disabled={guardando}>
                {guardando ? "Guardando..." : "Guardar"}
              </button>
            </div>
          </div>
        </div>
      )}
      {!modal.abierto && error && <p className="mt-2 text-xs text-red-600">{error}</p>}
    </div>
  );
}
