import { nombreCompletoPaciente } from "../../utils/nombrePaciente";
import React, { useState, useRef, useEffect } from "react";
import { BASE_URL } from "../../config/config";
import Swal from "sweetalert2";
import { avisoCorto } from "../../utils/avisos";
import withReactContent from "sweetalert2-react-content";
import { authFetch } from "../../utils/apiClient";
import DatosBasicos from "./DatosBasicos.jsx";
import DatosEdad from "./DatosEdad.jsx";
import DatosAdicionales from "./DatosAdicionales.jsx";
import DatosContacto from "./DatosContacto.jsx";
import FotoPacienteCampo from "../paciente/FotoPacienteCampo.jsx";
import { quitarFotoPaciente, subirFotoPaciente } from "../../utils/fotoPaciente";
import { invalidarFotoPaciente } from "../../hooks/usePacienteFoto";

function normalizeSexoValue(value) {
  const token = String(value || "").trim().toUpperCase();
  if (token === "F" || token === "FEMENINO") return "F";
  if (token === "OTRO" || token === "O") return "Otro";
  if (token === "M" || token === "MASCULINO") return "M";
  return "";
}

function resolveSexoDefault(sexoDefault) {
  const normalized = normalizeSexoValue(sexoDefault);
  return normalized || "M";
}

function resolveInitialSexo(existingSexo, sexoDefault) {
  const normalizedExisting = normalizeSexoValue(existingSexo);
  if (normalizedExisting) return normalizedExisting;
  return resolveSexoDefault(sexoDefault);
}

function buildSexoOptions(sexoDefault) {
  const first = resolveSexoDefault(sexoDefault);
  const ordered = [first, "M", "F", "Otro"];
  const unique = [];
  ordered.forEach((value) => {
    if (!unique.includes(value)) unique.push(value);
  });
  return unique;
}

function normalizeReniecUserMessage(rawMessage) {
  const text = String(rawMessage || "").trim();
  if (!text) {
    return "No se pudo consultar RENIEC. Puedes reintentar o registrar manualmente.";
  }

  const lower = text.toLowerCase();
  const isTechnical =
    lower.includes("could not resolve host") ||
    lower.includes("getaddrinfo") ||
    lower.includes("dns") ||
    lower.includes("connection refused") ||
    lower.includes("failed to connect") ||
    lower.includes("timed out") ||
    lower.includes("ssl");

  if (isTechnical) {
    return "Servicio RENIEC temporalmente no disponible por red. Reintenta en unos minutos o registra manualmente.";
  }

  return text;
}

function PacienteListForm({ initialData = {}, onRegistroExitoso, guardarPaciente, postSaveBackTo = "", sexoDefault = "M" }) {
  const sexoOptions = buildSexoOptions(sexoDefault);
  const MySwal = withReactContent(Swal);
  const [form, setForm] = useState({
    id: initialData.id || undefined,
    dni: initialData.dni || "",
    tipo_documento: initialData.tipo_documento || "dni",
    nombre: initialData.nombre || "",
    apellido: initialData.apellido || "",
    historia_clinica: initialData.historia_clinica || "",
    fecha_nacimiento: initialData.fecha_nacimiento || "",
    edad: initialData.edad || "",
    edad_unidad: initialData.edad_unidad || "años",
    procedencia: initialData.procedencia || "",
    tipo_seguro: initialData.tipo_seguro || "",
    sexo: resolveInitialSexo(initialData.sexo, sexoDefault),
    direccion: initialData.direccion || "",
    telefono: initialData.telefono || "",
    email: initialData.email || "",
    grupo_sanguineo: initialData.grupo_sanguineo || "NO_ESPECIFICADO",
    factor_rh: initialData.factor_rh || "NO_ESPECIFICADO",
    acompanantes: Array.isArray(initialData.acompanantes)
      ? initialData.acompanantes.slice(0, 2).map((a) => ({
          nombre_completo: a?.nombre_completo || "",
          parentesco: a?.parentesco || "",
          telefono: a?.telefono || "",
        }))
      : [],
  });

  useEffect(() => {
    setForm({
      id: initialData.id || undefined,
      dni: initialData.dni || "",
      tipo_documento: initialData.tipo_documento || "dni",
      nombre: initialData.nombre || "",
      apellido: initialData.apellido || "",
      historia_clinica: initialData.historia_clinica || "",
      fecha_nacimiento: initialData.fecha_nacimiento || "",
      edad: initialData.edad || "",
      edad_unidad: initialData.edad_unidad || "años",
      procedencia: initialData.procedencia || "",
      tipo_seguro: initialData.tipo_seguro || "",
      sexo: resolveInitialSexo(initialData.sexo, sexoDefault),
      direccion: initialData.direccion || "",
      telefono: initialData.telefono || "",
      email: initialData.email || "",
      grupo_sanguineo: initialData.grupo_sanguineo || "NO_ESPECIFICADO",
      factor_rh: initialData.factor_rh || "NO_ESPECIFICADO",
      acompanantes: Array.isArray(initialData.acompanantes)
        ? initialData.acompanantes.slice(0, 2).map((a) => ({
            nombre_completo: a?.nombre_completo || "",
            parentesco: a?.parentesco || "",
            telefono: a?.telefono || "",
          }))
        : [],
    });
  }, [initialData, sexoDefault]);
  const [error, setError] = useState("");
  const [dniLookup, setDniLookup] = useState({
    status: "idle", // idle | checking | duplicate | external | not_found | timeout | error
    message: "",
    paciente: null,
    sugerencia: null,
  });
  const dniLookupTimerRef = useRef(null);
  const dniLookupAbortRef = useRef(null);
  const nombreApellidoTouchedRef = useRef({ nombre: false, apellido: false });
  const lastDniSearchedRef = useRef("");

  useEffect(() => {
    if (form.edad_unidad === "años" && form.edad && Number(form.edad) > 150) {
      setError("La edad no puede superar los 150 años.");
    } else {
      setError("");
    }
  }, [form.edad, form.edad_unidad]);
  const [loading, setLoading] = useState(false);
  // Foto del paciente: se sube al guardar (hace falta su id) y solo con la autorización marcada.
  const [foto, setFoto] = useState({ archivo: null, autoriza: false, quitar: false });

  useEffect(() => {
    nombreApellidoTouchedRef.current = { nombre: false, apellido: false };
    lastDniSearchedRef.current = "";
    setDniLookup({ status: "idle", message: "", paciente: null, sugerencia: null });
  }, [initialData]);

  const aplicarSugerenciaReniec = (sugerencia) => {
    if (!sugerencia) return;
    const nom = String(sugerencia?.nombre || sugerencia?.nombres || "").trim();
    const ape = String(sugerencia?.apellido || "").trim() ||
      [sugerencia?.apellido_paterno, sugerencia?.apellido_materno].filter(Boolean).join(" ").trim();

    setForm((prev) => ({
      ...prev,
      nombre: nom || prev.nombre,
      apellido: ape || prev.apellido,
    }));
  };

  const handleCargarPacienteLocal = (p) => {
    if (!p) return;
    setForm((prev) => ({
      ...prev,
      id: p.id,
      dni: p.dni || prev.dni,
      nombre: p.nombre || prev.nombre,
      apellido: p.apellido || prev.apellido,
      historia_clinica: p.historia_clinica || prev.historia_clinica,
      fecha_nacimiento: p.fecha_nacimiento || prev.fecha_nacimiento,
      edad: p.edad || prev.edad,
      edad_unidad: p.edad_unidad || prev.edad_unidad || "años",
      procedencia: p.procedencia || prev.procedencia,
      tipo_seguro: p.tipo_seguro || prev.tipo_seguro,
      sexo: resolveInitialSexo(p.sexo, sexoDefault),
      direccion: p.direccion || prev.direccion,
      telefono: p.telefono || prev.telefono,
      email: p.email || prev.email,
      grupo_sanguineo: p.grupo_sanguineo || prev.grupo_sanguineo || "NO_ESPECIFICADO",
      factor_rh: p.factor_rh || prev.factor_rh || "NO_ESPECIFICADO",
      acompanantes: Array.isArray(p.acompanantes)
        ? p.acompanantes.slice(0, 2).map((a) => ({
            nombre_completo: a?.nombre_completo || "",
            parentesco: a?.parentesco || "",
            telefono: a?.telefono || "",
          }))
        : prev.acompanantes,
    }));
    setDniLookup({
      status: "idle",
      message: `Ficha cargada: ${nombreCompletoPaciente(p)} (HC: ${p.historia_clinica || "-"})`,
      paciente: p,
      sugerencia: null,
    });
  };

  const ejecutarBusquedaDni = async (dniParam, esManual = false) => {
    const tipoDocumento = String(form.tipo_documento || "").toLowerCase();
    if (tipoDocumento !== "dni") {
      if (esManual) {
        Swal.fire({
          icon: "info",
          title: "Tipo de documento",
          text: "La búsqueda en RENIEC solo aplica cuando el tipo de documento es DNI.",
        });
      }
      return;
    }

    const dniConsultado = String(dniParam ?? form.dni ?? "").replace(/\D/g, "").slice(0, 8);
    if (dniConsultado.length !== 8) {
      if (esManual) {
        Swal.fire({
          icon: "warning",
          title: "DNI incompleto",
          text: "Ingresa los 8 dígitos del DNI para consultar en RENIEC.",
        });
      } else {
        setDniLookup({ status: "idle", message: "", paciente: null, sugerencia: null });
      }
      return;
    }

    clearTimeout(dniLookupTimerRef.current);
    dniLookupAbortRef.current?.abort();

    const controller = new AbortController();
    dniLookupAbortRef.current = controller;
    lastDniSearchedRef.current = dniConsultado;

    setDniLookup({
      status: "checking",
      message: "Consultando RENIEC...",
      paciente: null,
      sugerencia: null,
    });

    const slowTimer = setTimeout(() => {
      setDniLookup((prev) => {
        if (prev.status === "checking") {
          return {
            ...prev,
            message: "Consultando RENIEC (red lenta, esperando respuesta...)",
          };
        }
        return prev;
      });
    }, 2200);

    try {
      const res = await authFetch("api_pacientes_buscar.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        signal: controller.signal,
        body: JSON.stringify({ tipo: "dni", valor: dniConsultado }),
      });
      clearTimeout(slowTimer);

      const data = await res.json().catch(() => null);

      if (!data) {
        setDniLookup({
          status: "error",
          message: "No se pudo conectar con el servidor para verificar el DNI.",
          paciente: null,
          sugerencia: null,
        });
        return;
      }

      // Caso 1: Paciente existe en base de datos local
      if (data.success && Array.isArray(data.pacientes) && data.pacientes.length > 0) {
        const encontrado = data.pacientes[0];
        const mismoPaciente = Number(form?.id || 0) > 0 && Number(encontrado?.id || 0) === Number(form.id);

        if (mismoPaciente) {
          setDniLookup({ status: "idle", message: "", paciente: null, sugerencia: null });
        } else {
          setDniLookup({
            status: "duplicate",
            message: `Este DNI ya existe en el sistema: ${nombreCompletoPaciente(encontrado)} (HC: ${encontrado.historia_clinica || "-"})`,
            paciente: encontrado,
            sugerencia: null,
          });
        }
        return;
      }

      // Caso 2: Datos encontrados en RENIEC (consulta externa)
      const sugerenciaExterna = (data?.fuente === "externa" && data?.sugerencia_externa)
        ? data.sugerencia_externa
        : null;

      if (sugerenciaExterna) {
        const nom = String(sugerenciaExterna?.nombre || sugerenciaExterna?.nombres || "").trim();
        const ape = String(sugerenciaExterna?.apellido || "").trim() ||
          [sugerenciaExterna?.apellido_paterno, sugerenciaExterna?.apellido_materno].filter(Boolean).join(" ").trim();
        const origenEtiqueta = data?.sugerencia_externa_stale ? "RENIEC (cache):" : "RENIEC:";

        setDniLookup({
          status: "external",
          message: `${origenEtiqueta} ${nom} ${ape}`.trim(),
          paciente: null,
          sugerencia: sugerenciaExterna,
        });

        setForm((prev) => {
          if (String(prev.tipo_documento || "").toLowerCase() !== "dni") return prev;
          if (String(prev.dni || "").replace(/\D/g, "") !== dniConsultado) return prev;

          const next = { ...prev };
          const shouldFillNombre = esManual || !nombreApellidoTouchedRef.current.nombre || !String(prev.nombre || "").trim();
          const shouldFillApellido = esManual || !nombreApellidoTouchedRef.current.apellido || !String(prev.apellido || "").trim();

          if (shouldFillNombre && nom) {
            next.nombre = nom;
          }
          if (shouldFillApellido && ape) {
            next.apellido = ape;
          }
          return next;
        });
        return;
      }

      // Caso 3: Red lenta o timeout de RENIEC
      if (data?.red_lenta || data?.timeout) {
        setDniLookup({
          status: "timeout",
          message: "Tiempo de espera agotado al consultar RENIEC (red lenta). Puedes reintentar.",
          paciente: null,
          sugerencia: null,
        });
        return;
      }

      // Caso 4: DNI no encontrado en RENIEC
      if (data?.not_found) {
        setDniLookup({
          status: "not_found",
          message: "DNI no encontrado en RENIEC. Completa los datos manualmente.",
          paciente: null,
          sugerencia: null,
        });
        return;
      }

      // Caso 5: Error o servicio externo no disponible
      const detalle = String(data?.detalle_externo || data?.error || "").trim();
      const detalleVisible = normalizeReniecUserMessage(detalle);
      setDniLookup({
        status: "error",
        message: detalleVisible ? `Aviso: ${detalleVisible}` : "No se pudo consultar RENIEC. Puedes reintentar o registrar manualmente.",
        paciente: null,
        sugerencia: null,
      });
    } catch (err) {
      clearTimeout(slowTimer);
      if (err?.name === "AbortError") return;
      setDniLookup({
        status: "error",
        message: "Error de red al consultar RENIEC. Verifica tu conexión y reintenta.",
        paciente: null,
        sugerencia: null,
      });
    }
  };

  const handleBuscarReniecManual = () => {
    ejecutarBusquedaDni(form.dni, true);
  };

  useEffect(() => {
    const tipoDocumento = String(form.tipo_documento || "").toLowerCase();
    const dni = String(form.dni || "").replace(/\D/g, "").slice(0, 8);

    clearTimeout(dniLookupTimerRef.current);

    if (tipoDocumento !== "dni" || dni.length !== 8) {
      if (dni.length < 8 && dniLookup.status !== "idle") {
        setDniLookup({ status: "idle", message: "", paciente: null, sugerencia: null });
      }
      return;
    }

    if (lastDniSearchedRef.current === dni && (dniLookup.status === "external" || dniLookup.status === "duplicate")) {
      return;
    }

    dniLookupTimerRef.current = setTimeout(() => {
      ejecutarBusquedaDni(dni, false);
    }, 450);

    return () => {
      clearTimeout(dniLookupTimerRef.current);
      dniLookupAbortRef.current?.abort();
    };
  // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [form.dni, form.tipo_documento, form.id]);

  const guardarPacienteFallback = async (pacientePayload) => {
    try {
      const res = await authFetch("api_pacientes.php", {
        method: "POST",
        headers: { "Content-Type": "application/json" },
        body: JSON.stringify(pacientePayload),
      });
      const data = await res.json().catch(() => null);
      if (!res.ok || !data?.success || !data?.paciente) {
        return { success: false, error: data?.error || "Error al guardar paciente" };
      }
      return { success: true, paciente: data.paciente };
    } catch {
      return { success: false, error: "Error de conexión con el servidor" };
    }
  };

  const handleChange = (e) => {
    const { name, value } = e.target;
    if (name === "nombre" || name === "apellido") {
      nombreApellidoTouchedRef.current[name] = true;
    }
    if (name === "tipo_documento") {
      setForm({
        ...form,
        tipo_documento: value,
        dni: value === "sin_documento" ? "" : form.dni,
      });
      setDniLookup({ status: "idle", message: "", paciente: null, sugerencia: null });
      return;
    }
    if (name === "dni") {
      if (form.tipo_documento === "sin_documento") {
        return;
      }
      if (form.tipo_documento === "dni") {
        const sanitized = value.replace(/\D/g, "").slice(0, 8);
        if (sanitized !== form.dni) {
          nombreApellidoTouchedRef.current = { nombre: false, apellido: false };
        }
        setForm((prev) => ({ ...prev, dni: sanitized }));
        return;
      }
      if (form.tipo_documento === "carnet_extranjeria") {
        setForm((prev) => ({ ...prev, dni: value.replace(/\D/g, "").slice(0, 12) }));
        return;
      }
    }
    if (name === "fecha_nacimiento" && value) {
      const hoy = new Date();
      const fechaNac = new Date(value);
      let edad = "";
      let unidad = "años";
      const diffMs = hoy - fechaNac;
      const diffDias = Math.floor(diffMs / (1000 * 60 * 60 * 24));
      if (diffDias < 0) {
        edad = "";
      } else if (diffDias < 31) {
        edad = diffDias;
        unidad = "días";
      } else if (diffDias < 365) {
        const diffMeses =
          (hoy.getFullYear() - fechaNac.getFullYear()) * 12 +
          hoy.getMonth() -
          fechaNac.getMonth();
        edad = diffMeses;
        unidad = "meses";
      } else {
        let diffAnios = hoy.getFullYear() - fechaNac.getFullYear();
        const m = hoy.getMonth() - fechaNac.getMonth();
        if (m < 0 || (m === 0 && hoy.getDate() < fechaNac.getDate())) {
          diffAnios--;
        }
        edad = diffAnios;
        unidad = "años";
      }
      setForm({
        ...form,
        fecha_nacimiento: value,
        edad: edad,
        edad_unidad: unidad,
      });
    } else {
      setForm({ ...form, [name]: value });
    }
  };

  const handleAcompananteChange = (index, field, value) => {
    setForm((prev) => {
      const next = Array.isArray(prev.acompanantes) ? [...prev.acompanantes] : [];
      while (next.length <= index) {
        next.push({ nombre_completo: "", parentesco: "", telefono: "" });
      }
      next[index] = {
        ...next[index],
        [field]: value,
      };
      return { ...prev, acompanantes: next.slice(0, 2) };
    });
  };

  const handleAgregarAcompanante = () => {
    setForm((prev) => {
      const current = Array.isArray(prev.acompanantes) ? prev.acompanantes : [];
      if (current.length >= 2) return prev;
      return {
        ...prev,
        acompanantes: [...current, { nombre_completo: "", parentesco: "", telefono: "" }],
      };
    });
  };

  const handleQuitarAcompanante = (index) => {
    setForm((prev) => {
      const current = Array.isArray(prev.acompanantes) ? prev.acompanantes : [];
      return {
        ...prev,
        acompanantes: current.filter((_, i) => i !== index),
      };
    });
  };

  // "Guardar y cotizar": guarda y abre de inmediato la Mesa de atención con este paciente.
  const cotizarTrasGuardarRef = useRef(false);

  const handleSubmit = async (e) => {
    e.preventDefault();
    const cotizarTrasGuardar = cotizarTrasGuardarRef.current;
    cotizarTrasGuardarRef.current = false;
    setLoading(true);
    setError("");
    try {
      let formToSend = { ...form };
      const camposMayuscula = [
        "nombre",
        "apellido",
        "historia_clinica",
        "procedencia",
        "direccion",
        "tipo_seguro",
      ];
      camposMayuscula.forEach((campo) => {
        if (formToSend[campo]) {
          formToSend[campo] = formToSend[campo].toUpperCase();
        }
      });
      if (formToSend.email) {
        formToSend.email = formToSend.email.trim();
      }
      formToSend.acompanantes = (Array.isArray(formToSend.acompanantes) ? formToSend.acompanantes : [])
        .slice(0, 2)
        .map((a) => ({
          nombre_completo: (a?.nombre_completo || "").toUpperCase().trim(),
          parentesco: (a?.parentesco || "").toUpperCase().trim(),
          telefono: (a?.telefono || "").trim(),
        }))
        .filter((a) => a.nombre_completo || a.parentesco || a.telefono);
      if (formToSend.tipo_documento === "dni") {
        if (!/^\d{8}$/.test(formToSend.dni)) {
          setError("El DNI debe tener exactamente 8 dígitos.");
          return;
        }

        if (dniLookup.status === "duplicate") {
          const p = dniLookup.paciente;
          const nombreDup = nombreCompletoPaciente(p);
          const hcDup = String(p?.historia_clinica || "").trim();
          setError("El DNI ingresado ya está registrado en el sistema.");
          Swal.fire({
            icon: "warning",
            title: "DNI ya registrado",
            html: `<div style='font-size:1.05em'><b>${nombreDup || "Paciente existente"}</b>${hcDup ? `<br>HC: ${hcDup}` : ""}</div>`,
            confirmButtonText: "Aceptar",
          });
          return;
        }
      } else if (formToSend.tipo_documento === "carnet_extranjeria") {
        if (!/^\d{6,12}$/.test(formToSend.dni)) {
          setError("El Carnet de extranjería debe tener entre 6 y 12 dígitos.");
          return;
        }
      } else if (formToSend.tipo_documento === "sin_documento") {
        formToSend.dni = (99990000 + Math.floor(Math.random() * 100)).toString();
      }

      if (formToSend.tipo_documento === "dni" && formToSend.dni) {
        try {
          const resDni = await authFetch(`api_pacientes.php?busqueda=${formToSend.dni}&limit=1`);
          const dataDni = await resDni.json();
          if (dataDni.success && Array.isArray(dataDni.pacientes) && dataDni.pacientes.length > 0) {
            const pacienteEncontrado = dataDni.pacientes[0];
            if (!form.id || pacienteEncontrado.id !== form.id) {
              Swal.fire({
                icon: "warning",
                title: "DNI ya registrado",
                html: `<div style='font-size:1.1em'><b>El DNI ingresado ya está registrado en el sistema.</b><br>Verifique los datos o busque el paciente existente.</div>`,
                confirmButtonText: "Aceptar",
                showClass: { popup: 'animate__animated animate__fadeInDown' },
                hideClass: { popup: 'animate__animated animate__fadeOutUp' }
              });
              return;
            }
          }
        } catch {
          // Error al consultar DNI, ignorado intencionalmente
        }
      }

      const guardar = typeof guardarPaciente === "function" ? guardarPaciente : guardarPacienteFallback;
      const result = await guardar(formToSend);

      if (result.success && result.paciente?.id) {
        const pid = Number(result.paciente.id);
        try {
          if (foto.archivo && foto.autoriza) {
            await subirFotoPaciente(authFetch, pid, foto.archivo);
            invalidarFotoPaciente(pid);
          } else if (foto.archivo && !foto.autoriza) {
            await Swal.fire("La foto no se guardó", "Falta marcar que el paciente autoriza la foto. El paciente sí quedó guardado; puedes agregarla editándolo.", "info");
          } else if (foto.quitar) {
            await quitarFotoPaciente(authFetch, pid);
            invalidarFotoPaciente(pid);
          }
        } catch (errFoto) {
          await Swal.fire("El paciente se guardó, pero la foto no", errFoto?.message || "No se pudo guardar la foto. Intenta de nuevo editando al paciente.", "warning");
        }
      }

      if (result.success && cotizarTrasGuardar && Number(result.paciente?.id || 0) > 0) {
        avisoCorto(Swal, form.id ? "Paciente actualizado" : "Paciente registrado");
        if (typeof onRegistroExitoso === "function") {
          onRegistroExitoso(result.paciente, { redirectTo: `/seleccionar-servicio?paciente_id=${Number(result.paciente.id)}` });
        }
      } else if (result.success) {
        const canBackToAtenciones = Boolean(form.id) && String(postSaveBackTo || "").startsWith("/");
        const successResult = await Swal.fire({
          icon: "success",
          title: form.id ? "Paciente actualizado" : "Paciente registrado",
          html: `<b>Historia Clínica:</b> ${result.paciente?.historia_clinica || '-'}`,
          confirmButtonText: canBackToAtenciones ? "Quedar en Pacientes" : "Aceptar",
          showDenyButton: canBackToAtenciones,
          denyButtonText: "Volver a Atenciones incompletas",
        });

        if (typeof onRegistroExitoso === "function") {
          onRegistroExitoso(result.paciente, {
            redirectTo: canBackToAtenciones && successResult.isDenied
              ? String(postSaveBackTo || "")
              : "",
          });
        }
      } else {
        setError(result.error || "Error al guardar paciente");
        Swal.fire({
          icon: "error",
          title: form.id ? "Error al actualizar paciente" : "Error al registrar paciente",
          html: `<div style='font-size:1.1em'>${result.error || (form.id ? "Error al actualizar paciente" : "Error al registrar paciente")}</div>`,
          confirmButtonText: "Aceptar",
          showClass: { popup: 'animate__animated animate__fadeInDown' },
          hideClass: { popup: 'animate__animated animate__fadeOutUp' }
        });
      }
    } catch (err) {
      const message = err?.message || "Error inesperado al registrar paciente";
      setError(message);
      Swal.fire({
        icon: "error",
        title: form.id ? "Error al actualizar paciente" : "Error al registrar paciente",
        html: `<div style='font-size:1.1em'>${message}</div>`,
        confirmButtonText: "Aceptar",
        showClass: { popup: 'animate__animated animate__fadeInDown' },
        hideClass: { popup: 'animate__animated animate__fadeOutUp' }
      });
    } finally {
      setLoading(false);
    }
  };

  const submitBtnRef = useRef(null);

  const handleKeyDown = (e) => {
    if (e.key === "Enter") {
      if (e.target?.name === "dni" && String(form.tipo_documento || "").toLowerCase() === "dni") {
        e.preventDefault();
        handleBuscarReniecManual();
        return;
      }
      if (document.activeElement !== submitBtnRef.current) {
        e.preventDefault();
      }
    }
  };

  return (
    <div className="w-full h-full px-2 sm:px-0">
      <h2
        className="text-2xl font-extrabold mb-6 flex items-center gap-3 justify-center bg-gradient-to-r from-purple-700 via-pink-500 to-blue-500 text-white rounded-xl shadow-lg py-4 px-6 animate__animated animate__fadeInDown"
        style={{ boxShadow: '0 4px 16px rgba(80,0,120,0.12)' }}
      >
        <svg
          className="w-8 h-8 text-white drop-shadow"
          fill="none"
          stroke="currentColor"
          viewBox="0 0 24 24"
        >
          <path
            strokeLinecap="round"
            strokeLinejoin="round"
            strokeWidth={2}
            d="M12 2a10 10 0 100 20 10 10 0 000-20zm0 7v4m0 4h.01"
          />
        </svg>
        {form.id ? "Editar Paciente" : "Registrar Nuevo Paciente"}
      </h2>
      {error && (
        <div className="mb-3 p-2 bg-red-100 text-red-700 rounded text-center font-semibold">
          {error}
        </div>
      )}
      <form
        onSubmit={handleSubmit}
        onKeyDown={handleKeyDown}
        className="flex flex-col space-y-4 bg-blue-50 p-4 rounded border border-blue-200 h-full w-full overflow-y-auto"
        style={{ minHeight: '60vh', maxHeight: '70vh' }}
      >
        <DatosBasicos
          form={form}
          handleChange={handleChange}
          dniLookup={dniLookup}
          sexoOptions={sexoOptions}
          onBuscarReniec={handleBuscarReniecManual}
          onAplicarSugerencia={aplicarSugerenciaReniec}
          onCargarPacienteLocal={handleCargarPacienteLocal}
        />
        <DatosEdad form={form} handleChange={handleChange} />
        <DatosAdicionales
          form={form}
          handleChange={handleChange}
          handleAcompananteChange={handleAcompananteChange}
          handleAgregarAcompanante={handleAgregarAcompanante}
          handleQuitarAcompanante={handleQuitarAcompanante}
        />
        <DatosContacto form={form} handleChange={handleChange} />
        <FotoPacienteCampo pacienteId={Number(form.id || 0)} nombre={form.nombre} apellido={form.apellido} valor={foto} onChange={setFoto} />
        <div className="fixed left-0 right-0 bottom-0 z-10 bg-blue-50 p-4 border-t border-blue-200 w-full sm:static sm:w-auto sm:p-0 sm:border-0">
          <button
            type="submit"
            ref={submitBtnRef}
            onClick={() => { cotizarTrasGuardarRef.current = false; }}
            className="w-full bg-purple-800 hover:bg-purple-900 text-white rounded-lg px-4 py-3 font-bold text-lg transition-colors disabled:opacity-50 disabled:cursor-not-allowed shadow-lg"
            disabled={loading || dniLookup.status === "checking"}
          >
            {loading ? (
              <div className="flex items-center justify-center gap-2">
                <svg
                  className="animate-spin h-5 w-5"
                  fill="none"
                  viewBox="0 0 24 24"
                >
                  <circle
                    className="opacity-25"
                    cx="12"
                    cy="12"
                    r="10"
                    stroke="currentColor"
                    strokeWidth="4"
                  ></circle>
                  <path
                    className="opacity-75"
                    fill="currentColor"
                    d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"
                  ></path>
                </svg>
                {form.id ? "Actualizando..." : "Registrando..."}
              </div>
            ) : form.id ? (
              "Actualizar Paciente"
            ) : dniLookup.status === "checking" ? (
              "Verificando DNI..."
            ) : (
              "Registrar Paciente"
            )}
          </button>
          <button
            type="submit"
            onClick={() => { cotizarTrasGuardarRef.current = true; }}
            className="mt-2 w-full rounded-lg border-2 border-purple-800 bg-white px-4 py-3 text-lg font-bold text-purple-800 transition-colors hover:bg-purple-50 disabled:cursor-not-allowed disabled:opacity-50"
            disabled={loading || dniLookup.status === "checking"}
          >
            {form.id ? "Guardar y cotizar" : "Registrar y cotizar"}
          </button>
        </div>
      </form>
    </div>
  );
}

export default PacienteListForm;
