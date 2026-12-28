import { authFetch } from "./apiClient";

/**
 * Datos que necesitan las hojas impresas de una consulta (paciente con la edad de ese día, médico con firma y configuración
 * de la clínica) para imprimir fuera de la Historia Clínica, por ejemplo desde la pantalla de solicitud de laboratorio.
 */
export async function cargarContextoImpresionConsulta(consultaId) {
  const [cfgRes, conRes] = await Promise.all([
    authFetch("api_get_configuracion.php", { cache: "no-store" }).then((r) => r.json()).catch(() => null),
    authFetch(`api_consultas.php?consulta_id=${Number(consultaId)}&vista=hc_fast`, { cache: "no-store" }).then((r) => r.json()).catch(() => null),
  ]);
  const consulta = Array.isArray(conRes?.consultas) ? conRes.consultas[0] : null;
  if (!consulta) throw new Error("No se pudo cargar la consulta para imprimir.");

  let paciente = null;
  const pacienteId = Number(consulta.paciente_id || 0);
  if (pacienteId > 0) {
    const pRes = await authFetch(`api_pacientes.php?id=${pacienteId}`, { cache: "no-store" }).then((r) => r.json()).catch(() => null);
    paciente = pRes?.success && pRes.paciente ? pRes.paciente : null;
  }
  if (!paciente) throw new Error("No se pudo cargar el paciente para imprimir.");

  const edadValor = Number(consulta.edad_snapshot_valor);
  const edadUnidad = String(consulta.edad_snapshot_unidad || "").trim();
  if (Number.isFinite(edadValor) && edadValor >= 0 && edadUnidad !== "") {
    paciente = {
      ...paciente,
      edad: Math.floor(edadValor),
      edad_unidad: edadUnidad,
      edad_es_estimada: Number(consulta.edad_snapshot_es_estimada || 0),
      edad_referencia_fecha: String(consulta.edad_snapshot_fecha_calculo || "").trim() || null,
      edad_fuente: "consulta_snapshot",
    };
  }

  const medicoInfo = {
    id: consulta.medico_id || null,
    nombre: consulta.medico_nombre || "",
    apellido: consulta.medico_apellido || "",
    especialidad: consulta.medico_especialidad || "",
    tipo_profesional: consulta.medico_tipo_profesional || "medico",
    abreviatura_profesional: consulta.medico_abreviatura_profesional || "Dr(a).",
    colegio_sigla: consulta.medico_colegio_sigla || "CMP",
    nro_colegiatura: consulta.medico_nro_colegiatura || consulta.medico_cmp || "",
    cmp: consulta.medico_cmp || "",
    rne: consulta.medico_rne || "",
    firma: consulta.medico_firma || null,
  };

  return {
    paciente,
    medicoInfo,
    firmaMedico: medicoInfo.firma,
    configuracionClinica: cfgRes?.success && cfgRes.data ? cfgRes.data : null,
  };
}
