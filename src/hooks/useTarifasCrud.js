import { authFetch } from "../utils/apiClient";
import Swal from "sweetalert2";

export function useTarifasCrud(cargarTarifas, setNuevaTarifa, setTarifaEditando, setMostrarModal) {
  // Guardar tarifa (crear/editar)
  const guardarTarifa = async (nuevaTarifa, tarifaEditando) => {
    if (!nuevaTarifa.descripcion.trim()) {
      Swal.fire("Error", "La descripción es obligatoria", "error");
      return;
    }
    if (!nuevaTarifa.precio_particular || parseFloat(nuevaTarifa.precio_particular) <= 0) {
      Swal.fire("Error", "El precio particular debe ser mayor a 0", "error");
      return;
    }
    try {
      const method = tarifaEditando ? "PUT" : "POST";
      const data = tarifaEditando
        ? { ...nuevaTarifa, id: tarifaEditando.id, servicio_tipo: nuevaTarifa.servicio_tipo || tarifaEditando.servicio_tipo }
        : nuevaTarifa;
      // Normalizar: evitar enviar cadenas vacías para porcentajes (backend interpreta '' -> 0)
      const payload = { ...data };
      if (payload.porcentaje_medico === "" || payload.porcentaje_medico === null) payload.porcentaje_medico = null;
      if (payload.porcentaje_clinica === "" || payload.porcentaje_clinica === null) payload.porcentaje_clinica = null;

      const response = await authFetch("api_tarifas.php", {
        method,
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(payload),
      });
      const result = await response.json();
      if (result.success) {
        Swal.fire({
          title: "¡Éxito!",
          text: tarifaEditando ? "Tarifa actualizada correctamente" : "Tarifa creada correctamente",
          icon: "success",
          confirmButtonText: "OK",
        });
        setMostrarModal(false);
        setTarifaEditando(null);
        setNuevaTarifa({
          servicio_tipo: "consulta",
          medico_id: "general",
          descripcion: "",
          precio_particular: "",
          precio_seguro: "",
          precio_convenio: "",
          activo: 1,
          porcentaje_medico: "",
          porcentaje_clinica: "",
          monto_medico: "",
          monto_clinica: "",
        });
        cargarTarifas();
      } else {
        Swal.fire("Error", result.error || "Error al guardar la tarifa", "error");
      }
    } catch {
      Swal.fire("Error", "Error de conexión", "error");
    }
  };

  // Eliminar tarifa
  const eliminarTarifa = async (id, descripcion) => {
    const result = await Swal.fire({
      title: "¿Estás seguro?",
      text: `¿Deseas eliminar la tarifa "${descripcion}"?`,
      icon: "warning",
      showCancelButton: true,
      confirmButtonText: "Sí, eliminar",
      cancelButtonText: "Cancelar",
      confirmButtonColor: "#d33",
    });
    if (result.isConfirmed) {
      try {
        const desactivar = async (confirmarPendientes) => {
          const response = await authFetch("api_tarifas.php", {
            method: "DELETE",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({ id, confirmar_pendientes: confirmarPendientes }),
          });
          return response.json();
        };

        let data = await desactivar(false);

        // Cotizaciones pendientes que usan la tarifa: se pide una confirmación explícita.
        if (!data.success && data.codigo === "cotizaciones_pendientes") {
          const seguir = await Swal.fire({
            title: "La tarifa está en cotizaciones pendientes",
            text: data.error,
            icon: "warning",
            showCancelButton: true,
            confirmButtonText: "Eliminar igualmente",
            cancelButtonText: "Cancelar",
            confirmButtonColor: "#d33",
          });
          if (!seguir.isConfirmed) return;
          data = await desactivar(true);
        }

        if (data.success) {
          Swal.fire("¡Eliminado!", "La tarifa ha sido eliminada", "success");
          cargarTarifas();
        } else if (data.codigo === "tarifa_en_uso") {
          Swal.fire("No se puede eliminar: la tarifa está en uso", data.error, "warning");
        } else {
          Swal.fire("Error", data.error || "Error al eliminar la tarifa", "error");
        }
      } catch {
        Swal.fire("Error", "Error de conexión", "error");
      }
    }
  };

  // Cambiar estado de tarifa
  const cambiarEstado = async (id, nuevoEstado) => {
    try {
      const response = await authFetch("api_tarifas.php", {
        method: "PUT",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ id, activo: nuevoEstado }),
      });
      const data = await response.json();
      if (data.success) {
        cargarTarifas();
      } else {
        Swal.fire("Error", data.error || "Error al cambiar estado", "error");
      }
    } catch {
      Swal.fire("Error", "Error de conexión", "error");
    }
  };

  return { guardarTarifa, eliminarTarifa, cambiarEstado };
}
