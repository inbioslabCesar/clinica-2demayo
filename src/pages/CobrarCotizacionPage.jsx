import { nombreCompletoPaciente } from "../utils/nombrePaciente";
import { puedeAnularEliminar } from "../config/recepcionPermisos";
import React, { useEffect, useMemo, useRef, useState } from "react";
import { useLocation, useNavigate, useParams } from "react-router-dom";
import Swal from "sweetalert2";
import CobroModuloFinal from "../components/cobro/CobroModuloFinal";
import Spinner from "../components/comunes/Spinner";
import { authFetch } from "../utils/apiClient";

const serviceKeyMap = {
  paquete: "paquete",
  perfil: "perfil",
  laboratorio: "laboratorio",
  rayosx: "rayosx",
  rayos_x: "rayosx",
  rx: "rayosx",
  ecografia: "ecografia",
  operacion: "operacion",
  operaciones: "operacion",
  procedimiento: "procedimiento",
  procedimientos: "procedimiento",
  farmacia: "farmacia",
  consulta: "consulta",
};

function normalizarServicioKey(value) {
  const base = String(value || "").toLowerCase();
  return serviceKeyMap[base] || "procedimiento";
}

function parseSnapshotJson(raw) {
  if (raw && typeof raw === "object" && !Array.isArray(raw)) return raw;
  const txt = String(raw || "").trim();
  if (!txt) return null;
  try {
    const parsed = JSON.parse(txt);
    return parsed && typeof parsed === "object" && !Array.isArray(parsed) ? parsed : null;
  } catch {
    return null;
  }
}

function buildTipoLabelCotizacion(cot) {
  const tiposRaw = String(cot?.servicios_tipos || "").trim();
  const tiposArr = tiposRaw
    ? tiposRaw.split(",").map((t) => t.trim()).filter((t) => t && !["paquete", "perfil"].includes(t.toLowerCase()))
    : Array.from(new Set((cot?.detalles || []).map((d) => String(d?.servicio_tipo || "").trim()).filter((t) => t && !["paquete", "perfil"].includes(t.toLowerCase()))));
  const labelMap = { laboratorio: "Laboratorio", rayosx: "Rayos X", rayos_x: "Rayos X", rx: "Rayos X", ecografia: "Ecografía", farmacia: "Farmacia", consulta: "Consulta", procedimiento: "Procedimiento", operacion: "Operación", operaciones: "Operación", cirugia: "Cirugía", cirugia_mayor: "Cirugía mayor" };
  return tiposArr.length > 0
    ? tiposArr.map((t) => labelMap[t.toLowerCase()] || (t.charAt(0).toUpperCase() + t.slice(1))).join(" + ")
    : "Servicio";
}

function esCotizacionCobrable(cot) {
  const estado = String(cot?.estado || "").trim().toLowerCase();
  const informativa = estado === "informativo"
    || String(cot?.observaciones || "").includes("[COTIZACION_INFORMATIVA]");
  const saldo = Number(cot?.saldo_pendiente_operativo ?? cot?.saldo_pendiente
    ?? Math.max(0, Number(cot?.total || 0) - Number(cot?.total_pagado || 0)));
  return !informativa && !["anulada", "anulado", "pagado"].includes(estado)
    && Number.isFinite(saldo) && saldo > 0;
}

function buildPaqueteLabelCotizacion(cot) {
  const detalles = Array.isArray(cot?.detalles) ? cot.detalles : [];
  const nombres = [];
  const seen = new Set();

  for (const d of detalles) {
    const snap = parseSnapshotJson(d?.snapshot_json);
    const nombre = String(
      d?.paquete_nombre
      || snap?.paquete_nombre
      || d?.paquete_codigo
      || snap?.paquete_codigo
      || ""
    ).trim();
    if (!nombre) continue;
    const key = nombre.toLowerCase();
    if (seen.has(key)) continue;
    seen.add(key);
    nombres.push(nombre);
  }

  if (nombres.length === 0) return "";
  if (nombres.length === 1) return nombres[0];
  return `${nombres[0]} +${nombres.length - 1} más`;
}

function parseMontoInput(value) {
  const normalized = String(value ?? "").replace(",", ".").trim();
  const num = Number(normalized);
  return Number.isFinite(num) ? num : 0;
}

function clampMonto(value, min = 0, max = Number.POSITIVE_INFINITY) {
  return Math.min(max, Math.max(min, Number(value || 0)));
}

function contieneTexto(value, needle) {
  const texto = String(value || "")
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase();
  const aguja = String(needle || "")
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase();
  return texto.includes(aguja);
}

function calcularSaldoComercialCambioPaquete({ totalCadena, pagosCadena, detallesCadena }) {
  const pagos = Array.isArray(pagosCadena) ? pagosCadena : [];
  if (!(Number(totalCadena) > 0) || pagos.length === 0) {
    return null;
  }

  const ajustes = pagos.filter((pago) => {
    const tipo = String(pago?.tipo_movimiento || "").toLowerCase();
    if (tipo !== "devolucion") return false;
    const descripcion = String(pago?.descripcion || "");
    return (
      contieneTexto(descripcion, "conversion a paquete")
      || contieneTexto(descripcion, "conversión a paquete")
    );
  });
  if (ajustes.length === 0) {
    return null;
  }

  const ajustesTs = ajustes
    .map((pago) => new Date(pago?.created_at || 0).getTime())
    .filter((ts) => Number.isFinite(ts) && ts > 0)
    .sort((a, b) => a - b);
  if (ajustesTs.length === 0) {
    return null;
  }
  const tsAjuste = ajustesTs[0];

  const netoPorRango = (includeTs) => {
    return Number(
      pagos.reduce((acc, pago) => {
        const ts = new Date(pago?.created_at || 0).getTime();
        if (!Number.isFinite(ts) || !includeTs(ts)) return acc;
        const tipo = String(pago?.tipo_movimiento || "abono").toLowerCase();
        const monto = Number(pago?.monto || 0);
        if (!Number.isFinite(monto) || monto <= 0) return acc;
        return tipo === "devolucion" ? (acc - monto) : (acc + monto);
      }, 0).toFixed(2)
    );
  };

  const detalles = Array.isArray(detallesCadena) ? detallesCadena : [];
  const totalPaqueteDetectado = detalles
    .filter((d) => esDetallePaquete(d))
    .reduce((acc, d) => acc + Math.max(0, Number(d?.subtotal || 0)), 0);
  const totalPaquete = Math.max(
    0,
    Number(totalPaqueteDetectado > 0 ? totalPaqueteDetectado : totalCadena || 0)
  );
  const abonadoPrevio = Math.max(0, netoPorRango((ts) => ts < tsAjuste));
  const porCobrarUpgrade = Math.max(0, Number((totalPaquete - abonadoPrevio).toFixed(2)));
  const netoPosterior = Math.max(0, netoPorRango((ts) => ts >= tsAjuste));
  const abonoUpgrade = Math.min(porCobrarUpgrade, netoPosterior);
  const saldoComercial = Math.max(0, Number((porCobrarUpgrade - abonoUpgrade).toFixed(2)));

  const devolucionAjusteCambio = Number(
    ajustes.reduce((acc, pago) => acc + Math.max(0, Number(pago?.monto || 0)), 0).toFixed(2)
  );
  return {
    saldoComercial: Number(saldoComercial.toFixed(2)),
    ajusteDetectado: devolucionAjusteCambio,
  };
}

function esDetallePaquete(detalle) {
  const snap = parseSnapshotJson(detalle?.snapshot_json);
  const paqueteTipo = String(detalle?.paquete_tipo || snap?.paquete_tipo || "").trim().toLowerCase();
  const paqueteId = Number(detalle?.paquete_id || snap?.paquete_id || 0);
  const paqueteCodigo = String(detalle?.paquete_codigo || snap?.paquete_codigo || "").trim();
  const paqueteNombre = String(detalle?.paquete_nombre || snap?.paquete_nombre || "").trim();
  return paqueteTipo === "paquete"
    || paqueteTipo === "perfil"
    || paqueteId > 0
    || paqueteCodigo !== ""
    || paqueteNombre !== "";
}

export default function CobrarCotizacionPage({ usuario = null }) {
  const navigate = useNavigate();
  const location = useLocation();
  const { cotizacionId } = useParams();

  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");
  const [cotizacion, setCotizacion] = useState(null);
  const [cotizacionesSeleccionadas, setCotizacionesSeleccionadas] = useState([]);
  const [paciente, setPaciente] = useState(null);
  const [pagos, setPagos] = useState([]);
  const [montoAbonoInput, setMontoAbonoInput] = useState("");
  const [modoCobro, setModoCobro] = useState("completo");
  const [usarDistribucionPorAtencion, setUsarDistribucionPorAtencion] = useState(false);
  const [abonoPorAtencion, setAbonoPorAtencion] = useState({});
  const blockedNoticeShownRef = useRef(false);
  const modoCobroAutoKeyRef = useRef('');
  const criterioImputacion = "fifo";
  const [selectedIds, setSelectedIds] = useState(() => new Set());
  const cotizacionIds = useMemo(() => {
    const params = new URLSearchParams(location.search);
    const idsParam = String(params.get("ids") || "").trim();
    const ids = [];
    if (Number(cotizacionId) > 0) {
      ids.push(Number(cotizacionId));
    }
    if (idsParam) {
      ids.push(...idsParam.split(",").map((value) => Number(String(value).trim())));
    }
    return Array.from(new Set(ids.filter((value) => Number.isFinite(value) && value > 0)));
  }, [cotizacionId, location.search]);
  const esCobroUnificado = cotizacionIds.length > 1;
  const themePrimarySoft = {
    backgroundColor: "var(--color-primary-light)",
    borderColor: "var(--color-primary-light)",
    color: "var(--color-primary-dark)",
  };

  useEffect(() => {
    let mounted = true;

    const cargar = async () => {
      setLoading(true);
      setError("");
      try {
        const cacheBuster = Date.now();
        const cargas = await Promise.all(
          cotizacionIds.map(async (id) => {
            const dataCot = await authFetch(`api_cotizaciones.php?cotizacion_id=${Number(id)}&include_cadena=1&_t=${cacheBuster}`, {
                cache: "no-store",
              }).then((res) => res.json());

            if (!dataCot?.success || !dataCot?.cotizacion) {
              throw new Error(dataCot?.error || `No se pudo cargar la atención #${id}`);
            }

            const cotRaw = dataCot.cotizacion;
            const cadenaIds = Array.from(
              new Set(
                (Array.isArray(cotRaw?.cotizacion_cadena_ids) ? cotRaw.cotizacion_cadena_ids : [id])
                  .map((value) => Number(value))
                  .filter((value) => Number.isFinite(value) && value > 0)
              )
            );

            const pagosCadenaResp = await Promise.all(
              cadenaIds.map(async (cid) => {
                const dataPagos = await authFetch(`api_cotizaciones.php?accion=pagos&cotizacion_id=${Number(cid)}&_t=${cacheBuster}`, {
                  cache: "no-store",
                }).then((res) => res.json());
                return {
                  cotizacionId: cid,
                  pagos: dataPagos?.success && Array.isArray(dataPagos?.pagos) ? dataPagos.pagos : [],
                };
              })
            );

            const pagosPorCotizacion = {};
            pagosCadenaResp.forEach((item) => {
              pagosPorCotizacion[String(item.cotizacionId)] = item.pagos;
            });

            const pagosCadena = pagosCadenaResp.flatMap((item) => item.pagos || []);
            const totalCadena = Number(
              cotRaw?.total_cadena
              || (Array.isArray(cotRaw?.cotizaciones_cadena)
                ? cotRaw.cotizaciones_cadena.reduce((acc, c) => acc + Number(c?.total || 0), 0)
                : Number(cotRaw?.total || 0))
            );
            const lecturaComercialCambio = calcularSaldoComercialCambioPaquete({
              totalCadena,
              pagosCadena,
              detallesCadena: Array.isArray(cotRaw?.detalles_cadena) ? cotRaw.detalles_cadena : (Array.isArray(cotRaw?.detalles) ? cotRaw.detalles : []),
            });
            const detallesCotizacionActual = Array.isArray(cotRaw?.detalles) ? cotRaw.detalles : [];
            const cotizacionTienePaquete = detallesCotizacionActual.some((detalle) => esDetallePaquete(detalle));

            const esAdenda = Number(cotRaw?.es_adenda || 0) === 1 || Number(cotRaw?.cotizacion_padre_id || 0) > 0;
            const importeUnico = detallesCotizacionActual.some(
              (d) => parseSnapshotJson(d?.snapshot_json)?.paquete_modelo_comercial === "importe_unico"
            );
            const saldoTecnico = Number(cotRaw?.saldo_pendiente);
            const saldoComercial = Number(lecturaComercialCambio?.saldoComercial);
            const ajusteDetectado = Number(lecturaComercialCambio?.ajusteDetectado || 0);
            const saldoOperativoPorAjuste = Number.isFinite(saldoTecnico)
              ? Math.max(0, Number((saldoTecnico - ajusteDetectado).toFixed(2)))
              : saldoTecnico;
            const usarSaldoOperativoAjuste = !importeUnico && esAdenda && cotizacionTienePaquete && ajusteDetectado > 0;
            const usarSaldoComercial = !importeUnico && esAdenda
              && cotizacionTienePaquete
              && Number.isFinite(saldoComercial)
              && saldoComercial >= 0;
            const saldoOperativoFinal = (usarSaldoComercial && usarSaldoOperativoAjuste)
              ? Math.max(0, Number(saldoComercial))
              : (usarSaldoComercial
                  ? saldoComercial
                  : (usarSaldoOperativoAjuste ? saldoOperativoPorAjuste : saldoTecnico));
            const lecturaComercialActiva = usarSaldoComercial || usarSaldoOperativoAjuste;

            const cotizacionAjustada = {
              ...cotRaw,
              saldo_pendiente_operativo: saldoOperativoFinal,
              saldo_comercial_cambio_paquete: lecturaComercialActiva ? saldoOperativoFinal : null,
              ajuste_cambio_paquete_detectado: ajusteDetectado,
              lectura_comercial_cambio_paquete: lecturaComercialActiva ? 1 : 0,
              pagos: Array.isArray(pagosPorCotizacion[String(Number(cotRaw?.id || id))])
                ? pagosPorCotizacion[String(Number(cotRaw?.id || id))]
                : [],
            };

            return {
              cotizacion: cotizacionAjustada,
              pagos: cotizacionAjustada.pagos,
            };
          })
        );

        if (!mounted) return;

        const cotizacionesCargadas = cargas.map((item) => item.cotizacion);
        const pacientesIds = Array.from(new Set(cotizacionesCargadas.map((item) => Number(item?.paciente_id || 0)).filter((id) => id > 0)));
        if (pacientesIds.length > 1) {
          throw new Error("Las atenciones seleccionadas pertenecen a pacientes distintos.");
        }

        const cotBase = cotizacionesCargadas[0] || null;
        const nombreTemporal = String(cotBase?.nombre || "").trim();
        const apellidoTemporal = String(cotBase?.apellido || "").trim();
        const nombreCompletoTemporal = `${nombreTemporal} ${apellidoTemporal}`.trim();
        const pacienteCotizacion = {
          id: Number(cotBase?.paciente_id || 0) || null,
          nombre: nombreCompletoTemporal || "Particular",
          apellido: "",
          dni: String(cotBase?.dni || "").trim(),
          historia_clinica: String(cotBase?.historia_clinica || "").trim(),
          telefono: String(cotBase?.telefono || "").trim(),
          tipo_seguro: String(cotBase?.tipo_seguro || "").trim(),
        };

        const total = cotizacionesCargadas.reduce((acc, item) => acc + Number(item?.total || 0), 0);
        const totalPagado = cotizacionesCargadas.reduce((acc, item) => acc + Number(item?.total_pagado || 0), 0);
        const saldoPendiente = cotizacionesCargadas.reduce((acc, item) => {
          const saldo = Number(item?.saldo_pendiente_operativo ?? item?.saldo_pendiente);
          if (Number.isFinite(saldo)) {
            return acc + Math.max(0, saldo);
          }
          return acc + Math.max(0, Number(item?.total || 0) - Number(item?.total_pagado || 0));
        }, 0);
        const cotizacionMaster = cotBase
          ? {
              ...cotBase,
              id: Number(cotBase.id || cotizacionIds[0] || 0),
              ids: cotizacionIds,
              es_unificado: cotizacionIds.length > 1,
              total,
              total_pagado: totalPagado,
              saldo_pendiente_operativo: saldoPendiente,
              saldo_pendiente: saldoPendiente,
              estado: saldoPendiente <= 0 ? "pagado" : (totalPagado > 0 ? "parcial" : "pendiente"),
            }
          : null;

        const pagosFinal = cargas
          .flatMap(({ cotizacion: cot, pagos: pagosCot }) => (Array.isArray(pagosCot) ? pagosCot : []).map((pago) => ({
            ...pago,
            cotizacion_id: Number(cot?.id || 0),
          })))
          .sort((a, b) => String(b?.created_at || "").localeCompare(String(a?.created_at || "")));

        setCotizacionesSeleccionadas(cotizacionesCargadas);
        setSelectedIds(new Set(cotizacionesCargadas.filter(esCotizacionCobrable).map((c) => String(c.id))));
        setCotizacion(cotizacionMaster);
        setPaciente(pacienteCotizacion);
        setPagos(pagosFinal);
      } catch (err) {
        if (!mounted) return;
        setError(err?.message || "Error al cargar datos de cobro");
      } finally {
        if (mounted) setLoading(false);
      }
    };

    cargar();
    return () => {
      mounted = false;
    };
  }, [cotizacionIds]);

  const cotizacionesActivas = useMemo(() => {
    return cotizacionesSeleccionadas.filter((c) => esCotizacionCobrable(c) && selectedIds.has(String(c.id)));
  }, [cotizacionesSeleccionadas, selectedIds]);

  const hayLecturaComercialActiva = useMemo(() => {
    return cotizacionesActivas.some((cot) => Number(cot?.lectura_comercial_cambio_paquete || 0) === 1);
  }, [cotizacionesActivas]);

  const saldoBaseActivo = useMemo(() => {
    return cotizacionesActivas.reduce((acc, c) => {
      const s = Number(c?.saldo_pendiente_operativo ?? c?.saldo_pendiente);
      return acc + (Number.isFinite(s) ? Math.max(0, s) : Math.max(0, Number(c?.total || 0) - Number(c?.total_pagado || 0)));
    }, 0);
  }, [cotizacionesActivas]);

  const cotizacionMetaMap = useMemo(() => {
    const out = {};
    for (const cot of cotizacionesSeleccionadas) {
      const id = Number(cot?.id || 0);
      if (id <= 0) continue;
      out[String(id)] = {
        tipoLabel: buildTipoLabelCotizacion(cot),
        paqueteLabel: buildPaqueteLabelCotizacion(cot),
      };
    }
    return out;
  }, [cotizacionesSeleccionadas]);

  const cotizacionesActivasResumen = useMemo(() => {
    return cotizacionesActivas.map((cot) => {
      const id = Number(cot?.id || 0);
      const saldo = Math.max(0, Number(cot?.saldo_pendiente_operativo ?? cot?.saldo_pendiente ?? cot?.total ?? 0));
      const meta = cotizacionMetaMap[String(id)] || {};
      return {
        id,
        saldo,
        tipoLabel: String(meta?.tipoLabel || buildTipoLabelCotizacion(cot)),
        paqueteLabel: String(meta?.paqueteLabel || buildPaqueteLabelCotizacion(cot)),
      };
    }).filter((row) => row.id > 0);
  }, [cotizacionesActivas, cotizacionMetaMap]);

  useEffect(() => {
    const permitida = esCobroUnificado && modoCobro === "parcial";
    if (!permitida && usarDistribucionPorAtencion) {
      setUsarDistribucionPorAtencion(false);
    }
    if (!permitida) return;

    setAbonoPorAtencion((prev) => {
      const next = {};
      for (const row of cotizacionesActivasResumen) {
        const key = String(row.id);
        const raw = parseMontoInput(prev[key]);
        const capped = clampMonto(raw, 0, Number(row.saldo || 0));
        next[key] = capped.toFixed(2);
      }
      return next;
    });
  }, [cotizacionesActivasResumen, esCobroUnificado, modoCobro, usarDistribucionPorAtencion]);

  const totalDistribucionAtencion = useMemo(() => {
    if (!(esCobroUnificado && modoCobro === "parcial" && usarDistribucionPorAtencion)) return 0;
    return cotizacionesActivasResumen.reduce((acc, row) => {
      const key = String(row.id);
      const monto = clampMonto(parseMontoInput(abonoPorAtencion[key]), 0, Number(row.saldo || 0));
      return acc + monto;
    }, 0);
  }, [abonoPorAtencion, cotizacionesActivasResumen, esCobroUnificado, modoCobro, usarDistribucionPorAtencion]);

  useEffect(() => {
    if (!(esCobroUnificado && modoCobro === "parcial" && usarDistribucionPorAtencion)) return;
    setMontoAbonoInput(Number(totalDistribucionAtencion || 0).toFixed(2));
  }, [esCobroUnificado, modoCobro, usarDistribucionPorAtencion, totalDistribucionAtencion]);

  const detallesCotizacionActivos = useMemo(() => {
    return cotizacionesActivas.flatMap((cot) => {
      const detalles = Array.isArray(cot?.detalles) ? cot.detalles : [];
      const detallesNormalizados = detalles
        .filter((d) => {
          const estadoItem = String(d?.estado_item || "activo").toLowerCase();
          const esExterno = Number(d?.es_externo || 0) === 1;
          const incluirEnCobro = d?.incluir_en_cobro === undefined
            ? !esExterno
            : Number(d?.incluir_en_cobro || 0) === 1;
          return estadoItem !== "eliminado" && Number(d?.cantidad || 0) > 0 && incluirEnCobro;
        })
        .map((d) => ({
          cotizacion_detalle_id: Number(d.id) || null,
          detalle_id: Number(d.id) || null,
          servicio_tipo: normalizarServicioKey(d.servicio_tipo),
          servicio_id: Number(d.servicio_id) || null,
          tarifa_id: Number(d.servicio_id) || null,
          descripcion: d.descripcion || "Servicio",
          cantidad: Number(d.cantidad) || 1,
          precio_unitario: Number(d.precio_unitario) || 0,
          subtotal: Number(d.subtotal) || (Number(d.precio_unitario) || 0) * (Number(d.cantidad) || 1),
          cotizacion_id: Number(d.cotizacion_id || cot?.id || 0),
          consulta_id: Number(d.consulta_id) || null,
          derivado: Boolean(d.derivado),
          tipo_derivacion: d.tipo_derivacion || "",
          valor_derivacion: Number(d.valor_derivacion || 0),
          laboratorio_referencia: d.laboratorio_referencia || "",
          medico_id: d.medico_id || null,
          medico_nombre_completo: d.medico_nombre_completo || undefined,
          medico_nombre: d.medico_nombre || undefined,
          medico_apellido: d.medico_apellido || undefined,
          medico_especialidad: d.especialidad || d.medico_especialidad || undefined,
          fecha_programada: d.fecha_programada || undefined,
          hora_programada: d.hora_programada || undefined,
          es_externo: Number(d.es_externo || 0) === 1,
          incluir_en_cobro: d.incluir_en_cobro === undefined ? 1 : Number(d.incluir_en_cobro || 0),
          snapshot_json: d.snapshot_json || null,
          paquete_tipo: d.paquete_tipo || null,
          paquete_id: Number(d.paquete_id || 0) || null,
          paquete_codigo: d.paquete_codigo || null,
          paquete_nombre: d.paquete_nombre || null,
        }));

      const usaLecturaComercial = Number(cot?.lectura_comercial_cambio_paquete || 0) === 1;
      if (!usaLecturaComercial) {
        return detallesNormalizados;
      }

      const detallesPaquete = detallesNormalizados.filter((d) => esDetallePaquete(d));
      if (detallesPaquete.length === 0) {
        return detallesNormalizados;
      }

      const detallesNoPaquete = detallesNormalizados.filter((d) => !esDetallePaquete(d));
      const subtotalNoPaquete = detallesNoPaquete.reduce((acc, d) => acc + Math.max(0, Number(d?.subtotal || 0)), 0);
      const saldoOperativoCot = Math.max(0, Number(cot?.saldo_pendiente_operativo ?? cot?.saldo_pendiente ?? 0));
      const montoComercialPaquete = Math.max(0, Number((saldoOperativoCot - subtotalNoPaquete).toFixed(2)));

      if (montoComercialPaquete <= 0) {
        return detallesNoPaquete;
      }

      const detalleBasePaquete = detallesPaquete[0];
      const cantidadBase = Math.max(1, Number(detalleBasePaquete?.cantidad || 1));
      const paqueteLabel = String(buildPaqueteLabelCotizacion(cot) || "Paquete").trim();
      const detallePaqueteComercial = {
        ...detalleBasePaquete,
        descripcion: `Diferencia pendiente del paquete (${paqueteLabel})`,
        cantidad: 1,
        precio_unitario: Number((montoComercialPaquete / 1).toFixed(2)),
        subtotal: Number(montoComercialPaquete.toFixed(2)),
        _lectura_comercial_paquete: 1,
        solo_cobro_diferencia: 1,
        _cantidad_original_paquete: cantidadBase,
      };

      return [detallePaqueteComercial, ...detallesNoPaquete];
    });
  }, [cotizacionesActivas]);

  const totalDetallesActivos = useMemo(() => {
    return detallesCotizacionActivos.reduce((acc, d) => acc + Number(d.subtotal || 0), 0);
  }, [detallesCotizacionActivos]);

  const saldoPendiente = useMemo(() => {
    if (hayLecturaComercialActiva && Number(totalDetallesActivos || 0) > 0) {
      return Math.max(0, Number(totalDetallesActivos || 0));
    }
    // Para cobro unificado, usar el saldo filtrado de las cotizaciones activas seleccionadas
    if (esCobroUnificado && saldoBaseActivo > 0) return saldoBaseActivo;
    const estadoCot = String(cotizacion?.estado || "").toLowerCase();
    const saldo = Number(cotizacion?.saldo_pendiente_operativo ?? cotizacion?.saldo_pendiente);
    if (Number.isFinite(saldo)) {
      const saldoNormalizado = Math.max(0, saldo);
      if (saldoNormalizado > 0) return saldoNormalizado;

      // Compatibilidad: recuperar cotizaciones antiguas o inconsistentes
      // que quedaron en pendiente/parcial con saldo en cero.
      if (saldoNormalizado === 0 && ["pendiente", "parcial"].includes(estadoCot)) {
        const totalCotizacion = Number(cotizacion?.total);
        const totalPagado = Number(cotizacion?.total_pagado);
        if (Number.isFinite(totalCotizacion) && totalCotizacion > 0) {
          const saldoEstimado = Number.isFinite(totalPagado)
            ? Math.max(0, totalCotizacion - totalPagado)
            : Math.max(0, totalCotizacion);
          if (saldoEstimado > 0) return saldoEstimado;
        }
        if (totalDetallesActivos > 0) return Math.max(0, totalDetallesActivos);
      }

      return 0;
    }

    const totalCotizacion = Number(cotizacion?.total);
    const totalPagado = Number(cotizacion?.total_pagado);
    if (Number.isFinite(totalCotizacion) && Number.isFinite(totalPagado)) {
      return Math.max(0, totalCotizacion - totalPagado);
    }

    return Math.max(0, totalDetallesActivos);
  }, [cotizacion?.saldo_pendiente_operativo, cotizacion?.saldo_pendiente, cotizacion?.estado, cotizacion?.total, cotizacion?.total_pagado, totalDetallesActivos, esCobroUnificado, saldoBaseActivo, hayLecturaComercialActiva]);

  const usaLecturaComercialCambioPaquete = useMemo(() => {
    return cotizacionesActivas.some((cot) => Number(cot?.lectura_comercial_cambio_paquete || 0) === 1);
  }, [cotizacionesActivas]);

  useEffect(() => {
    if (!Number.isFinite(Number(saldoPendiente)) || Number(saldoPendiente) <= 0) {
      setMontoAbonoInput("");
      return;
    }
    setMontoAbonoInput((prev) => {
      const prevNum = Number(prev);
      if (Number.isFinite(prevNum) && prevNum > 0) {
        const capped = Math.min(prevNum, Number(saldoPendiente));
        return capped.toFixed(2);
      }
      return Number(saldoPendiente).toFixed(2);
    });
  }, [saldoPendiente, cotizacion?.id]);

  useEffect(() => {
    const key = cotizacionIds.slice().sort((a, b) => a - b).join(",");
    if (!key || key === modoCobroAutoKeyRef.current) return;

    const haySaldo = Number(saldoPendiente || 0) > 0;
    const hayAbonosPrevios = esCobroUnificado
      ? cotizacionesActivas.some((c) => Number(c?.total_pagado || 0) > 0)
      : Number(cotizacion?.total_pagado || 0) > 0;

    if (haySaldo && hayAbonosPrevios) {
      setModoCobro("parcial");
    } else {
      setModoCobro("completo");
    }
    modoCobroAutoKeyRef.current = key;
  }, [cotizacionIds, esCobroUnificado, cotizacionesActivas, cotizacion?.total_pagado, saldoPendiente]);

  const montoObjetivoCobro = useMemo(() => {
    const saldo = Math.max(0, Number(saldoPendiente || 0));
    if (modoCobro !== "parcial") return saldo;
    if (esCobroUnificado && usarDistribucionPorAtencion) {
      return Math.min(Number(totalDistribucionAtencion || 0), saldo);
    }
    const monto = parseMontoInput(montoAbonoInput);
    if (!Number.isFinite(monto) || monto <= 0) return saldo;
    return Math.min(monto, saldo);
  }, [montoAbonoInput, saldoPendiente, modoCobro, esCobroUnificado, usarDistribucionPorAtencion, totalDistribucionAtencion]);

  const detallesCobro = useMemo(() => {
    if (!detallesCotizacionActivos.length) return [];

    const totalBase = Number(totalDetallesActivos || 0);
    const saldoObjetivo = Math.max(0, Number(montoObjetivoCobro || 0));

    if (!Number.isFinite(totalBase) || totalBase <= 0) {
      return detallesCotizacionActivos;
    }

    const recortarDetallesPorObjetivo = (detallesBase, objetivo) => {
      const recortados = [];
      let restante = Number(Math.max(0, objetivo).toFixed(2));
      for (const item of detallesBase) {
        if (restante <= 0) break;
        const subtotalItem = Math.max(0, Number(item.subtotal || 0));
        const montoAplicado = Math.min(subtotalItem, restante);
        if (montoAplicado <= 0) continue;
        const cantidadBase = Math.max(1, Number(item.cantidad || 1));
        const precioAplicado = Number((montoAplicado / cantidadBase).toFixed(2));
        recortados.push({
          ...item,
          precio_unitario: precioAplicado,
          subtotal: Number(montoAplicado.toFixed(2)),
        });
        restante = Number((restante - montoAplicado).toFixed(2));
      }
      return recortados;
    };

    const ordenarDetallesComerciales = (detallesBase) => {
      const adicionales = [];
      const paquete = [];
      for (const item of detallesBase) {
        const esLineaPaquete = Number(item?._lectura_comercial_paquete || 0) === 1 || esDetallePaquete(item);
        if (esLineaPaquete) {
          paquete.push(item);
        } else {
          adicionales.push(item);
        }
      }
      return [...adicionales, ...paquete];
    };

    const construirPendientesPorCotizacion = (detallesBase, pagadoInicial, objetivo) => {
      const source = criterioImputacion === "lifo"
        ? [...detallesBase].reverse()
        : detallesBase;
      const pendientes = [];
      let pagadoRestante = Math.max(0, Number(pagadoInicial || 0));

      for (const item of source) {
        const subtotalItem = Math.max(0, Number(item.subtotal || 0));
        const pagadoEnItem = Math.min(subtotalItem, pagadoRestante);
        const pendienteItem = Number((subtotalItem - pagadoEnItem).toFixed(2));
        pagadoRestante = Number((pagadoRestante - pagadoEnItem).toFixed(2));

        if (pendienteItem > 0) {
          const cantidadOriginal = Math.max(1, Number(item.cantidad || 1));
          const precioPendiente = Number((pendienteItem / cantidadOriginal).toFixed(2));
          pendientes.push({
            ...item,
            precio_unitario: precioPendiente,
            subtotal: pendienteItem,
          });
        }
      }

      if (!pendientes.length && objetivo > 0) {
        const primero = source[0];
        return [{
          ...primero,
          cantidad: 1,
          precio_unitario: objetivo,
          subtotal: objetivo,
        }];
      }

      return recortarDetallesPorObjetivo(pendientes, objetivo);
    };

    if (esCobroUnificado && modoCobro === "parcial" && usarDistribucionPorAtencion) {
      const byCot = new Map();
      for (const d of detallesCotizacionActivos) {
        const cid = Number(d?.cotizacion_id || 0);
        if (cid <= 0) continue;
        if (!byCot.has(cid)) byCot.set(cid, []);
        byCot.get(cid).push(d);
      }

      const out = [];
      for (const row of cotizacionesActivasResumen) {
        const cid = Number(row.id || 0);
        if (cid <= 0) continue;
        const detallesCot = byCot.get(cid) || [];
        if (!detallesCot.length) continue;
        const objetivoCot = clampMonto(parseMontoInput(abonoPorAtencion[String(cid)]), 0, Number(row.saldo || 0));
        if (objetivoCot <= 0) continue;
        const cotRow = cotizacionesActivas.find((c) => Number(c?.id || 0) === cid) || null;
        const usaLecturaComercialCot = Number(cotRow?.lectura_comercial_cambio_paquete || 0) === 1;
        if (usaLecturaComercialCot) {
          const detallesComerciales = ordenarDetallesComerciales(detallesCot);
          out.push(...recortarDetallesPorObjetivo(detallesComerciales, objetivoCot));
          continue;
        }
        const pagadoCot = Number(cotRow?.total_pagado || 0);
        out.push(...construirPendientesPorCotizacion(detallesCot, pagadoCot, objetivoCot));
      }
      return out;
    }

    if (modoCobro === "parcial" && hayLecturaComercialActiva) {
      const byCot = new Map();
      for (const d of detallesCotizacionActivos) {
        const cid = Number(d?.cotizacion_id || 0);
        if (cid <= 0) continue;
        if (!byCot.has(cid)) byCot.set(cid, []);
        byCot.get(cid).push(d);
      }

      const out = [];
      let restanteGlobal = Number(saldoObjetivo.toFixed(2));
      for (const row of cotizacionesActivasResumen) {
        if (restanteGlobal <= 0) break;
        const cid = Number(row.id || 0);
        if (cid <= 0) continue;
        const detallesCot = byCot.get(cid) || [];
        if (!detallesCot.length) continue;
        const cupoCot = Math.min(Number(row.saldo || 0), restanteGlobal);
        if (cupoCot <= 0) continue;

        const cotRow = cotizacionesActivas.find((c) => Number(c?.id || 0) === cid) || null;
        const usaLecturaComercialCot = Number(cotRow?.lectura_comercial_cambio_paquete || 0) === 1;
        if (usaLecturaComercialCot) {
          const detallesComerciales = ordenarDetallesComerciales(detallesCot);
          out.push(...recortarDetallesPorObjetivo(detallesComerciales, cupoCot));
        } else {
          const pagadoCot = Number(cotRow?.total_pagado || 0);
          out.push(...construirPendientesPorCotizacion(detallesCot, pagadoCot, cupoCot));
        }
        restanteGlobal = Number((restanteGlobal - cupoCot).toFixed(2));
      }
      return out;
    }

    // Si el saldo cubre todo, cobrar todos los ítems tal cual.
    if (saldoObjetivo >= totalBase) {
      return detallesCotizacionActivos;
    }

    // Reparte el pago histórico por orden de detalle (FIFO/LIFO configurable):
    // evita prorrateos artificiales como 8.33/1.67 cuando el pendiente real
    // corresponde a un ítem específico.
    return construirPendientesPorCotizacion(
      detallesCotizacionActivos,
      Number(cotizacion?.total_pagado || 0),
      saldoObjetivo
    );
  }, [
    detallesCotizacionActivos,
    totalDetallesActivos,
    montoObjetivoCobro,
    cotizacion?.total_pagado,
    criterioImputacion,
    esCobroUnificado,
    modoCobro,
    hayLecturaComercialActiva,
    usarDistribucionPorAtencion,
    abonoPorAtencion,
    cotizacionesActivasResumen,
    cotizacionesActivas,
  ]);

  const totalCobro = useMemo(() => {
    return detallesCobro.reduce((acc, d) => acc + Number(d.subtotal || 0), 0);
  }, [detallesCobro]);

  const estado = String(cotizacion?.estado || "").toLowerCase();
  const pacienteRegistroIncompleto = String(paciente?.tipo_seguro || "").trim().toUpperCase() === "PENDIENTE_COMPLETAR";
  const esCotizacionInformativa = useMemo(() => {
    const tieneMarcador = (value) => String(value || "").toUpperCase().includes("[COTIZACION_INFORMATIVA]");
    if (estado === "informativo") return true;
    if (tieneMarcador(cotizacion?.observaciones)) return true;
    return cotizacionesSeleccionadas.some((c) => {
      const est = String(c?.estado || "").toLowerCase();
      return est === "informativo" || tieneMarcador(c?.observaciones);
    });
  }, [estado, cotizacion?.observaciones, cotizacionesSeleccionadas]);
  const esEstadoBloqueado = estado === "anulada" || estado === "pagado" || esCotizacionInformativa;

  const servicioPago = useMemo(() => {
    const tipos = Array.from(new Set(detallesCobro.map((detalle) => normalizarServicioKey(detalle?.servicio_tipo || "")).filter(Boolean)));
    // Tras un abono parcial solo queda pendiente la linea "paquete"; ese tipo no es un servicio de cobro por si solo.
    const key = tipos.length === 1 && !["paquete", "perfil"].includes(tipos[0]) ? tipos[0] : "mixto";
    const activeIdList = Array.from(new Set(
      detallesCobro.map((detalle) => Number(detalle?.cotizacion_id || 0)).filter((id) => id > 0)
    ));
    const isMulti = activeIdList.length > 1;
    return {
      key,
      label: isMulti
        ? `Cobro unificado de atenciones ${activeIdList.map((id) => `#${id}`).join(", ")}`
        : `Cobro de cotización #${activeIdList[0] || cotizacion?.id || ""}`.trim(),
      cotizacion_id: Number(activeIdList[0] || cotizacion?.id || 0),
      cotizacion_ids: activeIdList,
      referencia_origen: String(cotizacion?.referencia_origen || "").trim(),
      cotizacion_meta_map: cotizacionMetaMap,
    };
  }, [cotizacion?.id, cotizacion?.referencia_origen, detallesCobro, cotizacionMetaMap]);

  const recargarCotizacion = async () => {
    try {
      const cacheBuster = Date.now();
      const res = await authFetch(
        `api_cotizaciones.php?cotizacion_id=${Number(cotizacion?.id)}&_t=${cacheBuster}`,
        {
          cache: "no-store",
        }
      );
      const data = await res.json();
      if (data?.success && data?.cotizacion) {
        setCotizacion(data.cotizacion);
      }
    } catch (err) {
      console.error("Error recargando cotización:", err);
    }
  };

  const manejarCobroCompleto = async (_cobroId, _servicio, _cobroResumen) => {
    try {
      // El backend ya sincroniza la cotización en CobroModule::procesarCobro()
      // Recargar desde servidor para mostrar estado actualizado
      await recargarCotizacion();

      // Si la cotización incluye una consulta médica, crear el registro en la tabla
      // de consultas para que aparezca en el panel del médico.
      const tieneConsulta = detallesCotizacionActivos.some(
        (d) => d.servicio_tipo === "consulta" && d.medico_id
      );
      if (tieneConsulta) {
        try {
          await authFetch("api_cotizaciones.php", {
            method: "POST",
            headers: { "Content-Type": "application/json" },
            body: JSON.stringify({
              accion: "crear_consulta_desde_cotizacion",
              cotizacion_id: Number(cotizacion?.id),
            }),
          });
        } catch {
          // La creación de consulta es best-effort; no bloquear el flujo.
        }
      }

      // Con Enter se pasa al siguiente paciente; el otro botón (o Esc) deja al usuario en Atenciones como siempre.
      const siguiente = await Swal.fire({
        icon: "success",
        title: "Cobro aplicado",
        text: "La atención quedó actualizada.",
        showDenyButton: true,
        confirmButtonText: "Siguiente paciente",
        denyButtonText: "Ver en Atenciones",
        focusConfirm: true,
        allowOutsideClick: false,
        // Evita que un doble Enter (el del cobro) elija "Siguiente paciente" sin haber visto la ventana.
        didOpen: () => {
          Swal.disableButtons();
          window.setTimeout(() => Swal.enableButtons(), 600);
        },
      });
      navigate(siguiente.isConfirmed ? "/pacientes" : "/cotizaciones");
    } catch (err) {
      await Swal.fire("Cobro registrado con observación", err?.message || "No se pudo actualizar la cotización automáticamente.", "warning");
      navigate("/cotizaciones");
    }
  };

  useEffect(() => {
    if (loading || !cotizacion?.id || !esEstadoBloqueado || blockedNoticeShownRef.current) return;
    blockedNoticeShownRef.current = true;

    const redirigirConAviso = async () => {
      if (estado === "pagado") {
        await Swal.fire({
          icon: "info",
          title: "Atención sin saldo pendiente",
          text: "Esta cotización ya está pagada y no requiere cobro. Te llevaremos al listado de atenciones.",
          confirmButtonText: "Ir a Atenciones",
        });
        navigate("/cotizaciones", { replace: true });
        return;
      }

      if (esCotizacionInformativa) {
        await Swal.fire({
          icon: "info",
          title: "Atención informativa",
          text: "Esta cotización es solo informativa y no admite cobro. Te llevaremos al detalle para emitir el ticket.",
          confirmButtonText: "Ir al detalle",
        });
        navigate(`/cotizaciones/${Number(cotizacion?.id || cotizacionIds[0] || 0)}/detalle`, { replace: true });
        return;
      }

      await Swal.fire({
        icon: "warning",
        title: "Atención anulada",
        text: "Esta cotización está anulada y no permite registrar cobros.",
        confirmButtonText: "Ir a Atenciones",
      });
      navigate("/cotizaciones", { replace: true });
    };

    redirigirConAviso();
  }, [loading, cotizacion?.id, esEstadoBloqueado, estado, esCotizacionInformativa, navigate, cotizacionIds]);

  // Al cancelar el cobro la atención ya está registrada (queda pendiente, y la de farmacia reserva stock).
  // Si no tiene pagos y el usuario puede anular, se pregunta si quiere anularla; el servidor vuelve a validar el permiso.
  const cancelarCobro = async () => {
    const sinPagos = Number(cotizacion?.total_pagado || 0) <= 0;
    const unaSola = cotizacionIds.length <= 1;
    const puedeOfrecer = sinPagos && unaSola && !usaLecturaComercialCambioPaquete && puedeAnularEliminar(usuario) && Number(cotizacion?.id) > 0;
    if (!puedeOfrecer) {
      navigate("/cotizaciones");
      return;
    }
    const decision = await Swal.fire({
      icon: "question",
      title: "¿Qué hacemos con esta atención?",
      html: `La atención <b>#${Number(cotizacion.id)}</b> ya está registrada y sin pagos.<br/>Si la dejas pendiente, queda en Atenciones (y reserva el stock de farmacia).`,
      showDenyButton: true,
      showCancelButton: true,
      confirmButtonText: "Dejar pendiente",
      denyButtonText: "Anular atención",
      cancelButtonText: "Seguir cobrando",
      focusConfirm: true,
      allowOutsideClick: false,
    });
    if (decision.isDismissed) return; // sigue en el cobro
    if (decision.isConfirmed) {
      navigate("/cotizaciones");
      return;
    }
    const { value: motivo } = await Swal.fire({
      title: `Anular atención #${Number(cotizacion.id)}`,
      input: "text",
      inputLabel: "Motivo de anulación",
      inputValue: "Cobro cancelado por recepción",
      showCancelButton: true,
      confirmButtonText: "Anular",
      cancelButtonText: "Volver",
      inputValidator: (value) => {
        if (!value || !value.trim()) return "Motivo obligatorio";
        if (value.trim().length < 4) return "Mínimo 4 caracteres";
        return undefined;
      },
    });
    if (!motivo) return;
    try {
      const res = await authFetch("api_cotizaciones.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify({ accion: "anular", cotizacion_id: Number(cotizacion.id), motivo: motivo.trim() }),
      });
      const data = await res.json();
      if (!data?.success) throw new Error(data?.error || "No se pudo anular");
      await Swal.fire({ icon: "success", title: "Atención anulada", timer: 1500, showConfirmButton: false });
      navigate("/cotizaciones");
    } catch (err) {
      await Swal.fire("No se pudo anular", err?.message || "Intenta desde Atenciones.", "error");
    }
  };

  if (loading) return <Spinner />;

  if (error) {
    return (
      <div className="max-w-4xl mx-auto p-6">
        <button
          onClick={() => navigate("/cotizaciones")}
          className="mb-4 bg-gray-200 text-gray-700 px-4 py-2 rounded hover:bg-gray-300"
        >
          Volver
        </button>
        <div className="bg-red-50 border border-red-200 text-red-700 rounded p-4">{error}</div>
      </div>
    );
  }

  if (esEstadoBloqueado) {
    return (
      <div className="max-w-4xl mx-auto p-6">
        <div className={`rounded-xl border p-5 ${estado === "pagado" ? "bg-emerald-50 border-emerald-200 text-emerald-800" : (esCotizacionInformativa ? "bg-slate-50 border-slate-200 text-slate-800" : "bg-amber-50 border-amber-200 text-amber-800")}`}>
          <h2 className="text-lg font-semibold mb-2">
            {estado === "pagado"
              ? (esCobroUnificado ? "Atenciones ya pagadas" : "Atención ya pagada")
              : (esCotizacionInformativa
                ? (esCobroUnificado ? "Atención informativa dentro del grupo" : "Atención informativa")
                : (esCobroUnificado ? "Atención no cobrable dentro del grupo" : "Atención anulada"))}
          </h2>
          <p className="text-sm leading-relaxed">
            {estado === "pagado"
              ? (esCobroUnificado
                ? "El grupo seleccionado ya no tiene saldo por cobrar. Puedes revisar el detalle individual de las atenciones para ver los importes y movimientos registrados."
                : "Esta atención ya no tiene saldo por cobrar. Puedes revisar su detalle para ver los importes y movimientos registrados.")
              : (esCotizacionInformativa
                ? (esCobroUnificado
                  ? "Una de las atenciones del grupo contiene únicamente ítems informativos/no cobrables. Puedes abrir su detalle para emitir ticket."
                  : "Esta atención contiene únicamente ítems informativos/no cobrables y no admite cobro. Emite el ticket desde su detalle.")
                : (esCobroUnificado
                  ? "Una de las atenciones del grupo quedó fuera de estado cobrable. Refresca el listado antes de volver a intentar un cobro unificado."
                  : "Esta atención fue anulada y por seguridad no admite cobros desde esta pantalla."))}
          </p>
          <div className="mt-4 flex flex-wrap gap-2">
            {(estado === "pagado" || esCotizacionInformativa) && (
              <button
                onClick={() => navigate(`/cotizaciones/${Number(cotizacion?.id || 0)}/detalle`)}
                className="bg-emerald-600 text-white px-4 py-2 rounded hover:bg-emerald-700"
              >
                {esCotizacionInformativa ? "Ver detalle y emitir ticket" : "Ver detalle de atención"}
              </button>
            )}
            <button
              onClick={() => navigate("/cotizaciones")}
              className="bg-gray-200 text-gray-700 px-4 py-2 rounded hover:bg-gray-300"
            >
              Ir a Atenciones
            </button>
          </div>
        </div>
      </div>
    );
  }

  if (!paciente || !detallesCobro.length) {
    return (
      <div className="max-w-4xl mx-auto p-6">
        <button
          onClick={() => navigate("/cotizaciones")}
          className="mb-4 bg-gray-200 text-gray-700 px-4 py-2 rounded hover:bg-gray-300"
        >
          Volver
        </button>
        <div className="bg-amber-50 border border-amber-200 text-amber-700 rounded p-4">
          No hay detalles válidos para procesar {esCobroUnificado ? "este cobro unificado" : "el cobro de esta cotización"}.
        </div>
      </div>
    );
  }

  return (
    <div className="max-w-6xl mx-auto p-4 md:p-6">
      <button
        onClick={() => navigate("/cotizaciones")}
        className="mb-4 bg-gray-200 text-gray-700 px-4 py-2 rounded hover:bg-gray-300"
      >
        Volver a Atenciones
      </button>

      <div className="rounded p-4 mb-4 text-sm border" style={themePrimarySoft}>
        <div className="mb-2 flex flex-wrap items-center gap-2">
          <span className="text-xs font-semibold text-gray-700">Modo de cobro:</span>
          <span
            className={`inline-flex items-center rounded-full px-2.5 py-1 text-xs font-semibold ${
              esCobroUnificado
                ? "bg-indigo-100 text-indigo-800 border border-indigo-200"
                : "bg-emerald-100 text-emerald-800 border border-emerald-200"
            }`}
          >
            {esCobroUnificado ? "Cobro unificado" : "Cobro individual"}
          </span>
          <span className="text-xs text-gray-600">
            {esCobroUnificado
              ? `${cotizacionIds.length} atenciones incluidas en este ticket`
              : "1 atención en este ticket"}
          </span>
        </div>
        <div><b>{esCobroUnificado ? "Atenciones" : "Atención"}:</b> {cotizacionIds.map((id) => `#${id}`).join(", ")}</div>
        <div><b>Paciente:</b> {nombreCompletoPaciente(paciente)}</div>
        <div>
          <b>{usaLecturaComercialCambioPaquete ? "Saldo por diferencia de cambio a paquete:" : "Saldo actual:"}</b> S/ {Number(saldoPendiente).toFixed(2)}
        </div>
        {usaLecturaComercialCambioPaquete && (
          <div className="mt-2 rounded border border-emerald-300 bg-emerald-50 px-3 py-2 text-emerald-800">
            Monto sugerido para cobrar en recepción: solo la diferencia pendiente del paquete.
          </div>
        )}
        {pacienteRegistroIncompleto && (
          <div className="mt-2 rounded border border-amber-300 bg-amber-50 px-3 py-2 text-amber-800">
            Paciente con registro mínimo pendiente de completar. El cobro puede continuar, pero recepción debe completar la ficha luego.
          </div>
        )}
        <div className="mt-2 text-xs text-gray-700">
          El sistema aplica el pago automáticamente de forma secuencial sobre los servicios pendientes{esCobroUnificado ? " del grupo seleccionado" : ""}.
        </div>

        {esCobroUnificado && (
          <div className="mt-3 border-t border-current/20 pt-3">
            <div className="text-xs font-semibold mb-2">Selecciona los servicios a cobrar en este ticket:</div>
            <div className="flex flex-col gap-1">
              {cotizacionesSeleccionadas.map((cot) => {
                const isSelected = selectedIds.has(String(cot.id));
                const saldoCot = Math.max(0, Number(cot?.saldo_pendiente_operativo ?? cot?.saldo_pendiente ?? cot?.total ?? 0));
                const tipoLabel = buildTipoLabelCotizacion(cot);
                const paqueteLabel = buildPaqueteLabelCotizacion(cot);
                const isLast = isSelected && selectedIds.size === 1;
                const cobrable = esCotizacionCobrable(cot);
                return (
                  <label
                    key={cot.id}
                    className={`flex items-center justify-between rounded px-3 py-2 border cursor-pointer transition-opacity ${
                      isSelected ? "bg-white border-gray-300" : "bg-gray-100 border-gray-200 opacity-50"
                    }`}
                  >
                    <div className="flex items-center gap-2">
                      <input
                        type="checkbox"
                        checked={isSelected}
                        disabled={!cobrable || isLast}
                        title={!cobrable ? "Atención sin saldo cobrable; se muestra solo como referencia" : (isLast ? "Debe quedar al menos una atención seleccionada" : "")}
                        onChange={() => {
                          if (!cobrable) return;
                          setSelectedIds((prev) => {
                            if (prev.size === 1 && prev.has(String(cot.id))) return prev;
                            const next = new Set(prev);
                            if (next.has(String(cot.id))) next.delete(String(cot.id));
                            else next.add(String(cot.id));
                            return next;
                          });
                        }}
                        className="w-4 h-4 cursor-pointer"
                      />
                      <span className="font-medium">#{cot.id}</span>
                      <span className="text-gray-600">{tipoLabel}{!cobrable ? " · No cobrable / sin saldo" : ""}</span>
                      {paqueteLabel ? (
                        <span className="text-xs rounded bg-indigo-50 border border-indigo-200 px-2 py-0.5 text-indigo-700">
                          {paqueteLabel}
                        </span>
                      ) : null}
                    </div>
                    <span className={`font-semibold tabular-nums ${
                      isSelected ? "text-gray-800" : "text-gray-400 line-through"
                    }`}>
                      S/ {saldoCot.toFixed(2)}
                    </span>
                  </label>
                );
              })}
            </div>
            {selectedIds.size < cotizacionesSeleccionadas.filter(esCotizacionCobrable).length && (
              <div className="mt-2 text-xs text-amber-800 bg-amber-50 border border-amber-200 rounded px-2 py-1">
                {cotizacionesSeleccionadas.filter(esCotizacionCobrable).length - selectedIds.size} atención(es) pendiente(s) excluida(s) de este cobro.
              </div>
            )}

            {esCobroUnificado && modoCobro === "parcial" && (
              <div className="mt-3 border-t border-current/20 pt-3">
                <label className="inline-flex items-center gap-2 text-xs font-semibold text-indigo-800">
                  <input
                    type="checkbox"
                    checked={usarDistribucionPorAtencion}
                    onChange={(e) => {
                      const checked = Boolean(e.target.checked);
                      setUsarDistribucionPorAtencion(checked);
                      if (checked) {
                        setAbonoPorAtencion((prev) => {
                          const next = {};
                          for (const row of cotizacionesActivasResumen) {
                            const key = String(row.id);
                            const existente = clampMonto(parseMontoInput(prev[key]), 0, Number(row.saldo || 0));
                            next[key] = existente > 0 ? existente.toFixed(2) : "0.00";
                          }
                          return next;
                        });
                      }
                    }}
                  />
                  Distribuir abono por atención (Recomendado para recepción)
                </label>

                {usarDistribucionPorAtencion && (
                  <div className="mt-2 rounded border border-indigo-200 bg-white p-2.5">
                    <div className="mb-2 flex flex-wrap items-center justify-between gap-2 text-xs">
                      <span className="text-gray-700">Define cuánto cobrar hoy en cada atención.</span>
                      <button
                        type="button"
                        className="rounded border border-indigo-300 px-2 py-1 text-indigo-700 hover:bg-indigo-50"
                        onClick={() => {
                          setAbonoPorAtencion(() => {
                            const next = {};
                            const totalSaldo = cotizacionesActivasResumen.reduce((acc, row) => acc + Number(row.saldo || 0), 0);
                            const objetivo = clampMonto(parseMontoInput(montoAbonoInput), 0, totalSaldo);
                            let restante = Number(objetivo.toFixed(2));
                            for (const row of cotizacionesActivasResumen) {
                              const aplicar = Math.min(Number(row.saldo || 0), restante);
                              next[String(row.id)] = Number(aplicar).toFixed(2);
                              restante = Number((restante - aplicar).toFixed(2));
                            }
                            return next;
                          });
                        }}
                      >
                        Auto distribuir según monto ingresado
                      </button>
                    </div>

                    <div className="grid gap-2">
                      {cotizacionesActivasResumen.map((row) => {
                        const key = String(row.id);
                        const saldoCot = Number(row.saldo || 0);
                        const value = String(abonoPorAtencion[key] ?? "0.00");
                        return (
                          <div key={key} className="grid grid-cols-1 md:grid-cols-[1fr_140px] gap-2 items-center">
                            <div className="text-xs">
                              <div className="font-semibold text-slate-700">Atención #{row.id}</div>
                              <div className="text-slate-500">{row.tipoLabel}{row.paqueteLabel ? ` · ${row.paqueteLabel}` : ""}</div>
                              <div className="text-slate-600">Saldo: S/ {saldoCot.toFixed(2)}</div>
                            </div>
                            <input
                              type="number"
                              min="0"
                              step="0.01"
                              max={saldoCot}
                              value={value}
                              onChange={(e) => {
                                const raw = e.target.value;
                                const monto = clampMonto(parseMontoInput(raw), 0, saldoCot);
                                setAbonoPorAtencion((prev) => ({
                                  ...prev,
                                  [key]: raw === "" ? "" : monto.toFixed(2),
                                }));
                              }}
                              className="rounded border border-indigo-200 px-2 py-1.5 text-sm"
                            />
                          </div>
                        );
                      })}
                    </div>

                    <div className="mt-2 text-xs text-indigo-900 bg-indigo-50 border border-indigo-200 rounded px-2 py-1">
                      Total a cobrar hoy por distribución: <b>S/ {Number(totalDistribucionAtencion || 0).toFixed(2)}</b> de S/ {Number(saldoPendiente || 0).toFixed(2)}.
                    </div>
                  </div>
                )}
              </div>
            )}
          </div>
        )}
      </div>

      <div className="bg-white border rounded-xl p-4 mb-4">
        <h3 className="font-semibold text-gray-800 mb-2">Historial de pagos por fecha</h3>
        {pagos.length === 0 ? (
          <p className="text-sm text-gray-500">Aún no hay pagos registrados para {esCobroUnificado ? "las atenciones seleccionadas" : "esta atención"}.</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="min-w-full text-sm">
              <thead>
                <tr className="border-b text-gray-600">
                  {esCobroUnificado && <th className="text-left py-2 pr-4">Atención</th>}
                  <th className="text-left py-2 pr-4">Fecha</th>
                  <th className="text-left py-2 pr-4">Tipo</th>
                  <th className="text-left py-2 pr-4">Monto</th>
                  <th className="text-left py-2 pr-4">Metodo de pago</th>
                  <th className="text-left py-2 pr-4">Saldo</th>
                  <th className="text-left py-2 pr-4">Usuario</th>
                  <th className="text-left py-2">Detalle</th>
                </tr>
              </thead>
              <tbody>
                {pagos.map((pago) => {
                  const tipo = String(pago?.tipo_movimiento || "abono").toLowerCase();
                  const esDescuento = tipo === "devolucion";
                  const esCobroAnulado = String(pago?.cobro_estado || "").toLowerCase() === "anulado";
                  const fecha = pago?.created_at ? new Date(pago.created_at).toLocaleString("es-PE") : "-";
                  const metodoPago = String(pago?.metodo_pago || "").trim();
                  return (
                    <tr key={pago.id} className="border-b last:border-0 align-top">
                      {esCobroUnificado && <td className="py-2 pr-4 whitespace-nowrap">#{Number(pago?.cotizacion_id || 0)}</td>}
                      <td className="py-2 pr-4 whitespace-nowrap">{fecha}</td>
                      <td className="py-2 pr-4">
                        {esDescuento ? "Descuento" : "Abono"}
                        {esCobroAnulado && (
                          <span className="ml-2 inline-flex items-center rounded px-1.5 py-0.5 text-[10px] font-semibold border border-red-200 bg-red-50 text-red-700">
                            Cobro anulado
                          </span>
                        )}
                      </td>
                      <td className={`py-2 pr-4 font-semibold ${esDescuento ? "text-amber-700" : "text-emerald-700"}`}>
                        {esDescuento ? "-" : "+"} S/ {Number(pago?.monto || 0).toFixed(2)}
                      </td>
                      <td className="py-2 pr-4 whitespace-nowrap">{metodoPago || "-"}</td>
                      <td className="py-2 pr-4 whitespace-nowrap">
                        S/ {Number(pago?.saldo_anterior || 0).toFixed(2)} {"->"} S/ {Number(pago?.saldo_nuevo || 0).toFixed(2)}
                      </td>
                      <td className="py-2 pr-4">{pago?.usuario_nombre || `Usuario #${pago?.usuario_id || "-"}`}</td>
                      <td className="py-2 text-gray-600">{pago?.descripcion || "-"}</td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </div>

      <CobroModuloFinal
        key={[...selectedIds].sort().join(",")}
        paciente={paciente}
        servicio={servicioPago}
        detalles={detallesCobro}
        detallesSeleccionados={modoCobro === "parcial" ? detallesCotizacionActivos : detallesCobro}
        total={totalCobro}
        modoCobro={modoCobro}
        onModoCobroChange={setModoCobro}
        montoAbonoInput={montoAbonoInput}
        saldoPendiente={saldoPendiente}
        montoObjetivoCobro={montoObjetivoCobro}
        onMontoAbonoChange={setMontoAbonoInput}
        onSetCobrarTodo={() => setMontoAbonoInput(Number(saldoPendiente).toFixed(2))}
        onSetCobrarMitad={() => setMontoAbonoInput((Math.max(0, Number(saldoPendiente || 0)) / 2).toFixed(2))}
        onCobroCompleto={manejarCobroCompleto}
        labelCancelar={usaLecturaComercialCambioPaquete ? "Cancelar (queda pendiente solo la diferencia)" : "Cancelar"}
        onCancelar={cancelarCobro}
      />
    </div>
  );
}
