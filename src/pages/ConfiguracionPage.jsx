import { useState, useEffect } from 'react';
import Swal from 'sweetalert2';
import { BASE_URL } from '../config/config.js';
import AvatarColorConfig from '../components/admin/AvatarColorConfig.jsx';
import { authFetch } from '../utils/apiClient';
import useModulos from '../hooks/useModulos';
import { normalizarOrdenNombre } from '../utils/nombrePaciente';
import ConfiguracionCobroCard from '../components/configuracion/ConfiguracionCobroCard.jsx';
import ConfiguracionFlujoCard from '../components/configuracion/ConfiguracionFlujoCard.jsx';
import ConfiguracionHorarioCard from '../components/configuracion/ConfiguracionHorarioCard.jsx';

const LOGO_SIZE_OPTIONS = [
  { value: '', label: 'Predeterminado' },
  { value: 'sm', label: 'Pequeño' },
  { value: 'md', label: 'Mediano' },
  { value: 'lg', label: 'Grande' },
  { value: 'xl', label: 'Extra grande' },
  { value: 'xxl', label: 'Extra extra grande (XXL)' },
];

const LOGO_SHAPE_OPTIONS = [
  { value: 'auto', label: 'Automático (detectar forma)' },
  { value: 'round', label: 'Circular' },
  { value: 'wide', label: 'Horizontal / ovalado' },
];

const BRAND_FONT_SIZE_OPTIONS = new Set(['', '1.25rem', '1.5rem', '1.875rem', '2.25rem', '3rem']);

function isValidHexColor(value) {
  return /^#[0-9A-Fa-f]{6}$/.test(String(value || '').trim());
}

function normalizePacienteSexoDefault(value) {
  const token = String(value || '').trim().toUpperCase();
  if (token === 'F' || token === 'FEMENINO') return 'F';
  if (token === 'OTRO' || token === 'O') return 'Otro';
  return 'M';
}

function normalizeBooleanTinyInt(value) {
  if (typeof value === 'boolean') return value ? 1 : 0;
  if (typeof value === 'number') return value > 0 ? 1 : 0;
  const token = String(value || '').trim().toLowerCase();
  return ['1', 'true', 'si', 'sí', 'yes', 'on'].includes(token) ? 1 : 0;
}

function normalizeSlotMinutes(value) {
  const n = Number(value || 30);
  if (!Number.isFinite(n) || n <= 0) return 30;
  return Math.max(5, Math.min(120, Math.round(n)));
}

function normalizeAgendaProgramacionModo(value) {
  const mode = String(value || '').trim().toLowerCase();
  return ['strict', 'mixed', 'free'].includes(mode) ? mode : 'mixed';
}

function waitMs(ms) {
  return new Promise((resolve) => window.setTimeout(resolve, ms));
}

async function requestConfigJson(path, timeoutMs = 7000) {
  const controller = new AbortController();
  const timeoutId = window.setTimeout(() => controller.abort(), timeoutMs);
  try {
    const response = await authFetch(path, {
      method: 'GET',
      headers: { 'Content-Type': 'application/json' },
      cache: 'no-store',
      signal: controller.signal,
    });

    const status = Number(response?.status || 0);
    const contentType = String(response?.headers?.get?.('content-type') || '').toLowerCase();
    const looksJson = contentType.includes('application/json') || contentType.includes('+json');

    if (!looksJson) {
      return {
        ok: false,
        status,
        payload: null,
        error: `Respuesta no JSON del servidor (HTTP ${status || 'desconocido'})`,
      };
    }

    const payload = await response.json().catch(() => null);
    return {
      ok: response.ok && Boolean(payload),
      status,
      payload,
      error: String(payload?.error || payload?.message || '').trim(),
    };
  } catch (error) {
    return {
      ok: false,
      status: 0,
      payload: null,
      error: error?.name === 'AbortError'
        ? 'Tiempo de espera agotado al cargar configuración'
        : String(error?.message || 'Error de conexión'),
    };
  } finally {
    window.clearTimeout(timeoutId);
  }
}


function ConfiguracionPage() {
  const normalizeLogoForSave = (value) => {
    let raw = String(value || '').trim();
    if (!raw) return '';
    raw = raw.replace(/\\/g, '/');
    const uploadsMatch = raw.match(/(?:^|\/)(uploads\/[^?#\s]+)$/i);
    if (uploadsMatch && uploadsMatch[1]) {
      return uploadsMatch[1].replace(/^\/+/, '');
    }
    raw = raw.replace(/^\.\//, '').replace(/^\/+/, '');
    return raw;
  };

  const resolveLogoPreviewUrl = (value) => {
    const raw = String(value || '').trim();
    if (!raw) return '';
    if (/^(https?:\/\/|data:|blob:)/i.test(raw)) return raw;
    const base = String(BASE_URL || '').replace(/\/+$/, '');
    return `${base}/${raw.replace(/^\/+/, '')}`;
  };

  const [configuracion, setConfiguracion] = useState({
    nombre_clinica: '',
    direccion: '',
    telefono: '',
    email: '',
    horario_atencion: '',
    logo_url: '',
    website: '',
    ruc: '',
    especialidades: '',
    mision: '',
    vision: '',
    valores: '',
    director_general: '',
    jefe_enfermeria: '',
    contacto_emergencias: '',
    celular: '',
    google_maps_embed: '',
    slogan: '',
    slogan_color: '#3A4FA3',
    nombre_color: '',
    nombre_font_size: '',
    logo_size_sistema: '',
    logo_size_publico: '',
    logo_shape_sistema: 'auto',
    caratula_fondo_url: '',
    hc_template_mode: 'auto',
    hc_template_single_id: '',
    paciente_sexo_default: 'M',
    orden_nombre_paciente: 'nombre_apellido',
    agenda_inteligente_cotizacion_v1: 0,
    duracion_slot_min: 30,
    agenda_programacion_modo: 'mixed',
  });

  const [loading, setLoading] = useState(false);
  const [cargandoDatos, setCargandoDatos] = useState(true);
  const [uploadingLogo, setUploadingLogo] = useState(false);
  const [logoPreview, setLogoPreview] = useState('');
  const [uploadingLogoOcupacional, setUploadingLogoOcupacional] = useState(false);
  const [logoOcupacionalPreview, setLogoOcupacionalPreview] = useState('');
  const { tiene } = useModulos();
  const [caratulaPreview, setCaratulaPreview] = useState('');

  // Cargar configuración al montar el componente
  useEffect(() => {
    cargarConfiguracion();
  }, []);

  const cargarConfiguracion = async () => {
    try {
      setCargandoDatos(true);

      let result = await requestConfigJson('api_get_configuracion.php', 7000);
      let usedLiteFallback = false;

      if (!result.ok && result.status !== 401) {
        await waitMs(180);
        const liteResult = await requestConfigJson('api_get_configuracion.php?lite=1', 4500);
        if (liteResult.ok && liteResult.payload?.success) {
          result = liteResult;
          usedLiteFallback = true;
        }
      }

      if (result.status === 401) {
        const authErr = String(result?.payload?.error || result?.error || 'No está autenticado como administrador');
        throw new Error('🔒 Acceso denegado: ' + authErr);
      }

      if (!(result.ok && result.payload?.success)) {
        throw new Error(result.error || 'Error al cargar la configuración');
      }

      const incoming = { ...(result.payload?.data || {}) };
      const incomingSingleId = String(incoming.hc_template_single_id || '').trim();
      const incomingMode = String(incoming.hc_template_mode || 'auto').trim().toLowerCase();
      // Legacy fix: if old config stored "default" as single template, switch to automatic mode.
      if (incomingMode === 'single' && incomingSingleId === 'default') {
        incoming.hc_template_mode = 'auto';
        incoming.hc_template_single_id = '';
      }
      incoming.paciente_sexo_default = normalizePacienteSexoDefault(incoming.paciente_sexo_default || 'M');
      incoming.agenda_inteligente_cotizacion_v1 = normalizeBooleanTinyInt(incoming.agenda_inteligente_cotizacion_v1);
      incoming.duracion_slot_min = normalizeSlotMinutes(incoming.duracion_slot_min);
      // Con el modo "orden de llegada" el servidor entrega 'free' para las pantallas de cotización; aquí se edita el valor real.
      incoming.agenda_programacion_modo = normalizeAgendaProgramacionModo(incoming.agenda_programacion_modo_real ?? incoming.agenda_programacion_modo);
      setConfiguracion(prev => ({ ...prev, ...incoming }));
      // mostrar preview si hay logo
      if (result.payload?.data?.logo_url) setLogoPreview(result.payload.data.logo_url);
      if (result.payload?.data?.logo_ocupacional_url) setLogoOcupacionalPreview(result.payload.data.logo_ocupacional_url);
      if (result.payload?.data?.caratula_fondo_url) setCaratulaPreview(result.payload.data.caratula_fondo_url);

      if (usedLiteFallback) {
        Swal.fire({
          title: 'Modo contingencia',
          text: 'Se cargó configuración básica por inestabilidad temporal del servidor. Reintenta en unos segundos para editar todos los campos.',
          icon: 'info',
          confirmButtonText: 'OK'
        });
      }
    } catch (error) {
      // Eliminado log de error al cargar configuración
      // Si es error de autenticación, mostrar mensaje específico
      if (error.message.includes('🔒 Acceso denegado')) {
        Swal.fire({
          title: '🔒 Acceso Denegado',
          text: 'Necesita estar autenticado como administrador para ver la configuración.',
          icon: 'warning',
          confirmButtonText: 'Ir a Login',
          showCancelButton: true,
          cancelButtonText: 'Cancelar'
        }).then((result) => {
          if (result.isConfirmed) {
            window.location.href = BASE_URL;
          }
        });
      } else {
        Swal.fire({
          title: 'Error',
          text: 'No se pudo cargar la configuración: ' + error.message,
          icon: 'error',
          confirmButtonText: 'OK'
        });
      }
    } finally {
      setCargandoDatos(false);
    }
  };

  const manejarCambio = (campo, valor) => {
    setConfiguracion(prev => ({
      ...prev,
      [campo]: valor
    }));
  };

  const subirArchivoLogo = async (file) => {
    const form = new FormData();
    form.append('logo', file);
    const resp = await authFetch('api_upload_logo.php', {
      method: 'POST',
      body: form
    });
    const j = await resp.json();
    if (!(resp.ok && j.success && j.path)) {
      throw new Error(j.error || 'Error subiendo archivo');
    }
    return String(j.path);
  };

  const subirArchivoLogoOcupacional = async (file) => {
    const form = new FormData();
    form.append('logo_ocupacional', file);
    const resp = await authFetch('api_upload_logo_ocupacional.php', {
      method: 'POST',
      body: form
    });
    const result = await resp.json();
    if (!(resp.ok && result.success && result.path)) {
      throw new Error(result.error || 'Error subiendo logo ocupacional');
    }
    return String(result.path);
  };

  const subirArchivoCaratula = async (file) => {
    const form = new FormData();
    form.append('caratula', file);
    const resp = await authFetch('api_upload_caratula.php', {
      method: 'POST',
      body: form
    });
    const j = await resp.json();
    if (!(resp.ok && j.success && j.path)) {
      throw new Error(j.error || 'Error subiendo plantilla de carátula');
    }
    return String(j.path);
  };

  const guardarConfiguracion = async () => {
    // Validar campos requeridos
    if (!configuracion.nombre_clinica || !configuracion.direccion || 
        !configuracion.telefono || !configuracion.email) {
      Swal.fire({
        title: 'Error',
        text: 'Por favor, complete todos los campos obligatorios.',
        icon: 'error',
        confirmButtonText: 'OK'
      });
      return;
    }

    // Validar formato de email
    const emailRegex = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    if (!emailRegex.test(configuracion.email)) {
      Swal.fire({
        title: 'Error',
        text: 'Por favor, ingrese un email válido.',
        icon: 'error',
        confirmButtonText: 'OK'
      });
      return;
    }

    if (configuracion.nombre_color && !isValidHexColor(configuracion.nombre_color)) {
      Swal.fire({
        title: 'Error',
        text: 'El color del nombre debe estar en formato hexadecimal, por ejemplo #E85D8E.',
        icon: 'error',
        confirmButtonText: 'OK'
      });
      return;
    }

    if (configuracion.slogan_color && !isValidHexColor(configuracion.slogan_color)) {
      Swal.fire({
        title: 'Error',
        text: 'El color del eslogan debe estar en formato hexadecimal, por ejemplo #3A4FA3.',
        icon: 'error',
        confirmButtonText: 'OK'
      });
      return;
    }

    if (!BRAND_FONT_SIZE_OPTIONS.has(String(configuracion.nombre_font_size || ''))) {
      Swal.fire({
        title: 'Error',
        text: 'El tamaño del nombre no es válido. Selecciona una opción de la lista.',
        icon: 'error',
        confirmButtonText: 'OK'
      });
      return;
    }

    setLoading(true);
    
    try {
      let logoUrlFinal = normalizeLogoForSave(configuracion.logo_url);
      let logoOcupacionalUrlFinal = normalizeLogoForSave(configuracion.logo_ocupacional_url);

      if (configuracion._logo_file) {
        setUploadingLogo(true);
        const uploadedPath = await subirArchivoLogo(configuracion._logo_file);
        logoUrlFinal = normalizeLogoForSave(uploadedPath);
      }

      if (configuracion._logo_ocupacional_file) {
        setUploadingLogoOcupacional(true);
        const uploadedOcup = await subirArchivoLogoOcupacional(configuracion._logo_ocupacional_file);
        logoOcupacionalUrlFinal = normalizeLogoForSave(uploadedOcup);
      }

      const { _logo_file, _caratula_file, _logo_ocupacional_file, ...restConfig } = configuracion;
      const payload = {
        ...restConfig,
        logo_url: logoUrlFinal,
      };
      // Solo se envía si la clínica tiene la columna (llega en la configuración); si no, se omite y nada cambia.
      if (Object.prototype.hasOwnProperty.call(configuracion, 'logo_ocupacional_url')) {
        payload.logo_ocupacional_url = logoOcupacionalUrlFinal;
      }

      if (_caratula_file) {
        const uploadedCaratula = await subirArchivoCaratula(_caratula_file);
        payload.caratula_fondo_url = normalizeLogoForSave(uploadedCaratula);
      }

      const response = await authFetch('api_configuracion.php', {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json',
        },
        body: JSON.stringify(payload)
      });

      if (response.ok) {
        const result = await response.json();
        if (result.success) {
          Swal.fire({
            title: '¡Configuración guardada!',
            text: result.message || 'Los cambios se han aplicado exitosamente.',
            icon: 'success',
            confirmButtonText: 'OK'
          });
          // actualizar preview si guardamos una ruta relativa
          if (payload.logo_url) {
            setLogoPreview(payload.logo_url);
            setConfiguracion(prev => ({ ...prev, logo_url: payload.logo_url, _logo_file: null }));
          }
          if (payload.caratula_fondo_url) {
            setCaratulaPreview(payload.caratula_fondo_url);
            setConfiguracion(prev => ({ ...prev, caratula_fondo_url: payload.caratula_fondo_url, _caratula_file: null }));
          }
          if (payload.logo_ocupacional_url) {
            setLogoOcupacionalPreview(payload.logo_ocupacional_url);
            setConfiguracion(prev => ({ ...prev, logo_ocupacional_url: payload.logo_ocupacional_url, _logo_ocupacional_file: null }));
          }
              window.dispatchEvent(new CustomEvent('clinica-config-updated', {
                detail: {
                  logo_url: payload.logo_url || '',
                  nombre_clinica: payload.nombre_clinica || '',
                  logo_size_sistema: payload.logo_size_sistema || '',
                  logo_size_publico: payload.logo_size_publico || '',
                  logo_shape_sistema: payload.logo_shape_sistema || 'auto',
                  hc_template_mode: payload.hc_template_mode || 'auto',
                  hc_template_single_id: payload.hc_template_single_id || '',
                  paciente_sexo_default: normalizePacienteSexoDefault(payload.paciente_sexo_default || 'M'),
                  orden_nombre_paciente: normalizarOrdenNombre(payload.orden_nombre_paciente),
                  agenda_inteligente_cotizacion_v1: normalizeBooleanTinyInt(payload.agenda_inteligente_cotizacion_v1),
                  duracion_slot_min: normalizeSlotMinutes(payload.duracion_slot_min),
                  agenda_programacion_modo: normalizeAgendaProgramacionModo(payload.agenda_programacion_modo),
                  updated_at: Date.now()
                }
              }));
        } else {
          throw new Error(result.error || 'Error al guardar la configuración');
        }
      } else if (response.status === 401) {
        // Error de autenticación específico
        await response.json(); // Consumir la respuesta
        Swal.fire({
          title: '🔒 Acceso Denegado',
          text: 'Necesita estar autenticado como administrador para modificar la configuración.',
          icon: 'warning',
          confirmButtonText: 'Ir a Login',
          showCancelButton: true,
          cancelButtonText: 'Cancelar'
        }).then((result) => {
          if (result.isConfirmed) {
            window.location.href = BASE_URL;
          }
        });
        return; // Salir sin mostrar el error genérico
      } else {
        const errorText = await response.text();
        console.error('❌ Error del servidor:', errorText);
        throw new Error(`Error del servidor: ${response.status} - ${errorText}`);
      }
    } catch (error) {
      console.error('🚨 Error al guardar configuración:', error);
      Swal.fire({
        title: 'Error',
        text: 'No se pudo guardar la configuración: ' + error.message,
        icon: 'error',
        confirmButtonText: 'OK'
      });
    } finally {
      setUploadingLogo(false);
      setUploadingLogoOcupacional(false);
      setLoading(false);
    }
  };

  const handleFileChange = (e) => {
    const f = e.target.files && e.target.files[0];
    if (!f) return;
    // Preview local
    const url = URL.createObjectURL(f);
    setLogoPreview(url);
    // Store file temporarily on the input (we will upload on demand)
    setConfiguracion(prev => ({ ...prev, _logo_file: f }));
  };

  const uploadLogo = async () => {
    const file = configuracion._logo_file;
    if (!file) {
      Swal.fire({ title: 'Info', text: 'Seleccione un archivo primero.', icon: 'info' });
      return;
    }
    setUploadingLogo(true);
    try {
      const uploadedPath = await subirArchivoLogo(file);
      if (uploadedPath) {
        // Guardar la ruta en el state para cuando pulse "Guardar Configuración"
        setConfiguracion(prev => ({ ...prev, logo_url: uploadedPath, _logo_file: null }));
        // Si la ruta es relativa, convertir a URL pública para preview en dev
        setLogoPreview(uploadedPath);
            window.dispatchEvent(new CustomEvent('clinica-config-updated', {
              detail: {
                logo_url: uploadedPath,
                nombre_clinica: configuracion.nombre_clinica || '',
                logo_size_sistema: configuracion.logo_size_sistema || '',
                logo_size_publico: configuracion.logo_size_publico || '',
                logo_shape_sistema: configuracion.logo_shape_sistema || 'auto',
                hc_template_mode: configuracion.hc_template_mode || 'auto',
                hc_template_single_id: configuracion.hc_template_single_id || '',
                paciente_sexo_default: normalizePacienteSexoDefault(configuracion.paciente_sexo_default || 'M'),
                orden_nombre_paciente: normalizarOrdenNombre(configuracion.orden_nombre_paciente),
                agenda_inteligente_cotizacion_v1: normalizeBooleanTinyInt(configuracion.agenda_inteligente_cotizacion_v1),
                duracion_slot_min: normalizeSlotMinutes(configuracion.duracion_slot_min),
                agenda_programacion_modo: normalizeAgendaProgramacionModo(configuracion.agenda_programacion_modo),
                updated_at: Date.now()
              }
            }));
        Swal.fire({ title: 'Listo', text: 'Logo subido correctamente.', icon: 'success' });
      }
    } catch (err) {
      console.error('Error upload logo', err);
      Swal.fire({ title: 'Error', text: 'No se pudo subir el logo: ' + err.message, icon: 'error' });
    } finally {
      setUploadingLogo(false);
    }
  };

  const clearLogo = () => {
    setConfiguracion(prev => ({ ...prev, logo_url: '' }));
    setLogoPreview('');
    window.dispatchEvent(new CustomEvent('clinica-config-updated', {
      detail: {
        logo_url: '',
        nombre_clinica: configuracion.nombre_clinica || '',
        logo_size_sistema: configuracion.logo_size_sistema || '',
        logo_size_publico: configuracion.logo_size_publico || '',
        logo_shape_sistema: configuracion.logo_shape_sistema || 'auto',
        hc_template_mode: configuracion.hc_template_mode || 'auto',
        hc_template_single_id: configuracion.hc_template_single_id || '',
        paciente_sexo_default: normalizePacienteSexoDefault(configuracion.paciente_sexo_default || 'M'),
        orden_nombre_paciente: normalizarOrdenNombre(configuracion.orden_nombre_paciente),
        agenda_inteligente_cotizacion_v1: normalizeBooleanTinyInt(configuracion.agenda_inteligente_cotizacion_v1),
        duracion_slot_min: normalizeSlotMinutes(configuracion.duracion_slot_min),
        agenda_programacion_modo: normalizeAgendaProgramacionModo(configuracion.agenda_programacion_modo),
        updated_at: Date.now()
      }
    }));
  };

  const clearLogoOcupacional = () => {
    setConfiguracion(prev => ({ ...prev, logo_ocupacional_url: '', _logo_ocupacional_file: null }));
    setLogoOcupacionalPreview('');
  };

  const handleLogoOcupacionalFileChange = (e) => {
    const file = e.target.files && e.target.files[0];
    if (!file) return;
    if (!['image/png', 'image/jpeg'].includes(file.type)) {
      Swal.fire({ title: 'Formato no válido', text: 'Use una imagen PNG o JPG.', icon: 'warning' });
      e.target.value = '';
      return;
    }
    const previewUrl = URL.createObjectURL(file);
    const image = new Image();
    image.onload = () => {
      const ratio = image.naturalWidth / image.naturalHeight;
      if (image.naturalWidth < 600 || image.naturalHeight < 120 || ratio < 2.5 || ratio > 6.5) {
        URL.revokeObjectURL(previewUrl);
        e.target.value = '';
        Swal.fire({
          title: 'Dimensiones no válidas',
          text: 'El logo debe ser horizontal, medir al menos 600 x 120 px y tener proporción entre 2.5:1 y 6.5:1.',
          icon: 'warning'
        });
        return;
      }
      setLogoOcupacionalPreview(previewUrl);
      setConfiguracion(prev => ({ ...prev, _logo_ocupacional_file: file }));
    };
    image.onerror = () => {
      URL.revokeObjectURL(previewUrl);
      e.target.value = '';
      Swal.fire({ title: 'Imagen no válida', text: 'No se pudo leer la imagen seleccionada.', icon: 'warning' });
    };
    image.src = previewUrl;
  };

  const handleCaratulaFileChange = (e) => {
    const f = e.target.files && e.target.files[0];
    if (!f) return;
    const url = URL.createObjectURL(f);
    setCaratulaPreview(url);
    setConfiguracion(prev => ({ ...prev, _caratula_file: f }));
  };

  const clearCaratula = () => {
    setConfiguracion(prev => ({ ...prev, caratula_fondo_url: '', _caratula_file: null }));
    setCaratulaPreview('');
  };

  const themedPageBg = {
    background: 'linear-gradient(to bottom right, var(--color-primary-light, #eff6ff), #ffffff, color-mix(in srgb, var(--color-accent, #eef2ff) 26%, white))',
  };
  const themedTitleStyle = {
    color: 'var(--color-primary-dark, #1d4ed8)',
  };
  const themedSpinnerStyle = {
    borderColor: 'var(--color-primary, #2563eb)',
    borderTopColor: 'transparent',
  };
  const primaryButtonStyle = {
    background: 'linear-gradient(to right, var(--color-primary, #2563eb), var(--color-secondary, #4f46e5))',
  };
  const secondaryButtonStyle = {
    background: 'linear-gradient(to right, var(--color-secondary, #4f46e5), var(--color-accent, #7c3aed))',
  };
  const themedInfoPanelStyle = {
    background: 'color-mix(in srgb, var(--color-primary-light, #dbeafe) 42%, white)',
    borderColor: 'color-mix(in srgb, var(--color-accent, #a78bfa) 35%, white)',
  };
  const themedInfoTitleStyle = {
    color: 'var(--color-primary-dark, #1d4ed8)',
  };

  return (
    <div className="container mx-auto p-6 config-theme-page" style={themedPageBg}>
      <style>{`
        .config-theme-page input:focus,
        .config-theme-page select:focus,
        .config-theme-page textarea:focus {
          border-color: var(--color-primary, #2563eb) !important;
          box-shadow: 0 0 0 2px color-mix(in srgb, var(--color-primary-light, #dbeafe) 75%, white) !important;
        }
      `}</style>
      <h1 className="text-3xl font-bold mb-6" style={themedTitleStyle}>⚙️ Configuración del Sistema</h1>
      
      {cargandoDatos ? (
        <div className="bg-white rounded-lg shadow-lg p-6 text-center">
          <div className="animate-spin rounded-full h-12 w-12 border-b-2 mx-auto mb-4" style={themedSpinnerStyle}></div>
          <p className="text-gray-600">Cargando configuración...</p>
        </div>
      ) : (
        <>
        <ConfiguracionFlujoCard />
        <ConfiguracionHorarioCard />
        <ConfiguracionCobroCard />
        <div className="bg-white rounded-lg shadow-lg p-6">
          <h2 className="text-xl font-semibold mb-4 text-gray-800">Información de la Clínica</h2>
          
          <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Nombre de la Clínica *
              </label>
              <input
                type="text"
                value={configuracion.nombre_clinica}
                onChange={(e) => manejarCambio('nombre_clinica', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                required
              />
              <div className="mt-2 flex items-center gap-3">
                <div className="flex items-center gap-2">
                  <label className="text-xs text-gray-500">Color:</label>
                  <input
                    type="color"
                    value={configuracion.nombre_color || '#E85D8E'}
                    onChange={(e) => manejarCambio('nombre_color', e.target.value)}
                    className="h-8 w-10 rounded border border-gray-300 cursor-pointer"
                  />
                  <input
                    type="text"
                    value={configuracion.nombre_color || ''}
                    onChange={(e) => manejarCambio('nombre_color', e.target.value)}
                    className="w-24 px-2 py-1 text-xs border border-gray-300 rounded-md font-mono"
                    placeholder="#E85D8E"
                  />
                </div>
                <div className="flex items-center gap-2">
                  <label className="text-xs text-gray-500">Tamaño:</label>
                  <select
                    value={configuracion.nombre_font_size || ''}
                    onChange={(e) => manejarCambio('nombre_font_size', e.target.value)}
                    className="px-2 py-1 text-xs border border-gray-300 rounded-md"
                  >
                    <option value="">Por defecto</option>
                    <option value="1.25rem">Pequeño</option>
                    <option value="1.5rem">Mediano</option>
                    <option value="1.875rem">Grande</option>
                    <option value="2.25rem">Extra Grande</option>
                    <option value="3rem">Muy Grande</option>
                  </select>
                </div>
              </div>
              {configuracion.nombre_clinica && (
                <p className="mt-1 text-xs font-semibold" style={{ color: configuracion.nombre_color || '#E85D8E', fontSize: configuracion.nombre_font_size || '1.125rem' }}>
                  Vista previa: {configuracion.nombre_clinica}
                </p>
              )}
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Teléfono *
              </label>
              <input
                type="tel"
                value={configuracion.telefono}
                onChange={(e) => manejarCambio('telefono', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                required
              />
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Sexo por defecto en pacientes
              </label>
              <select
                value={normalizePacienteSexoDefault(configuracion.paciente_sexo_default)}
                onChange={(e) => manejarCambio('paciente_sexo_default', normalizePacienteSexoDefault(e.target.value))}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
              >
                <option value="M">Masculino</option>
                <option value="F">Femenino</option>
                <option value="Otro">Otro</option>
              </select>
              <p className="mt-1 text-xs text-gray-500">
                Solo aplica al valor inicial al registrar pacientes nuevos en esta clínica.
              </p>
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Orden del nombre del paciente
              </label>
              <select
                value={normalizarOrdenNombre(configuracion.orden_nombre_paciente)}
                onChange={(e) => manejarCambio('orden_nombre_paciente', normalizarOrdenNombre(e.target.value))}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
              >
                <option value="nombre_apellido">Nombre y apellido (JUAN PÉREZ)</option>
                <option value="apellido_nombre">Apellido y nombre (PÉREZ JUAN)</option>
              </select>
              <p className="mt-1 text-xs text-gray-500">
                Define cómo se muestra, imprime y ordena el nombre del paciente en esta clínica.
              </p>
            </div>

            <div className="md:col-span-2">
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Agenda inteligente en cotización
              </label>
              <label className="flex items-start gap-3 p-3 border border-gray-200 rounded-md bg-blue-50">
                <input
                  type="checkbox"
                  checked={normalizeBooleanTinyInt(configuracion.agenda_inteligente_cotizacion_v1) === 1}
                  onChange={(e) => manejarCambio('agenda_inteligente_cotizacion_v1', e.target.checked ? 1 : 0)}
                  className="mt-1 h-4 w-4"
                />
                <span className="text-sm text-gray-700">
                  Detectar cruces de horario antes de guardar una cotización y sugerir horas libres del médico para resolverlos en el momento.
                </span>
              </label>
              <p className="mt-1 text-xs text-gray-500">
                Recomendado activarlo primero en pruebas y luego en producción.
              </p>
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Duración base por turno (minutos)
              </label>
              <input
                type="number"
                min={5}
                max={120}
                step={5}
                value={normalizeSlotMinutes(configuracion.duracion_slot_min)}
                onChange={(e) => manejarCambio('duracion_slot_min', normalizeSlotMinutes(e.target.value))}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
              <p className="mt-1 text-xs text-gray-500">
                Se usa para sugerencias automáticas de horarios. Por ahora aplica globalmente. De 5 a 120 minutos.
              </p>
              <p className="mt-1 text-xs text-indigo-700">
                ¿Atiendes por llegada y sin turnos? Activa «Atención por orden de llegada» (arriba) en lugar de bajar la duración.
              </p>
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Modo de programación de agenda
              </label>
              <select
                value={normalizeAgendaProgramacionModo(configuracion.agenda_programacion_modo)}
                onChange={(e) => manejarCambio('agenda_programacion_modo', normalizeAgendaProgramacionModo(e.target.value))}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
              >
                <option value="strict">Estricto (solo horario regular)</option>
                <option value="mixed">Mixto (recomendado)</option>
                <option value="free">Libre (sin horario médico)</option>
              </select>
              <p className="mt-1 text-xs text-gray-500">
                Estricto: fuerza horas regulares. Mixto: guía por horas libres pero permite manual/fuera de horario. Libre: permite programación manual sin depender de agenda del médico.
              </p>
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Eslogan (opcional)
              </label>
              <input
                type="text"
                value={configuracion.slogan || ''}
                onChange={(e) => manejarCambio('slogan', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="Salud Integral Femenina"
              />
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Color del Eslogan
              </label>
              <div className="flex items-center gap-3">
                <input
                  type="color"
                  value={configuracion.slogan_color || '#3A4FA3'}
                  onChange={(e) => manejarCambio('slogan_color', e.target.value)}
                  className="h-10 w-14 rounded border border-gray-300 cursor-pointer"
                />
                <input
                  type="text"
                  value={configuracion.slogan_color || '#3A4FA3'}
                  onChange={(e) => manejarCambio('slogan_color', e.target.value)}
                  className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500 font-mono text-sm"
                  placeholder="#3A4FA3"
                />
              </div>
              {configuracion.slogan && (
                <p className="mt-2 text-sm font-medium" style={{ color: configuracion.slogan_color || '#3A4FA3' }}>
                  Vista previa: {configuracion.slogan}
                </p>
              )}
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Email *
              </label>
              <input
                type="email"
                value={configuracion.email}
                onChange={(e) => manejarCambio('email', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                required
              />
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                RUC (opcional)
              </label>
              <input
                type="text"
                value={configuracion.ruc || ''}
                onChange={(e) => manejarCambio('ruc', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
              />
            </div>

            <div className="md:col-span-2">
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Dirección *
              </label>
              <input
                type="text"
                value={configuracion.direccion}
                onChange={(e) => manejarCambio('direccion', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                required
              />
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Director General
              </label>
              <input
                type="text"
                value={configuracion.director_general || ''}
                onChange={(e) => manejarCambio('director_general', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="Dr. Juan Pérez"
              />
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Jefe de Enfermería
              </label>
              <input
                type="text"
                value={configuracion.jefe_enfermeria || ''}
                onChange={(e) => manejarCambio('jefe_enfermeria', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="Enf. María González"
              />
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                URL del Logo (opcional) / Subir logo
              </label>
              <input
                type="url"
                value={configuracion.logo_url || ''}
                onChange={(e) => manejarCambio('logo_url', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500 mb-2"
                placeholder="https://ejemplo.com/logo.png"
              />
              <div className="flex items-center gap-2">
                <input type="file" accept="image/png,image/jpeg,image/svg+xml,.svg" onChange={handleFileChange} className="text-sm" />
                <button
                  type="button"
                  onClick={uploadLogo}
                  disabled={uploadingLogo}
                  className="text-white px-3 py-1 rounded-md disabled:bg-gray-300 text-sm"
                  style={secondaryButtonStyle}
                >
                  {uploadingLogo ? 'Subiendo...' : 'Subir Logo'}
                </button>
                <button
                  type="button"
                  onClick={clearLogo}
                  className="bg-red-100 text-red-700 px-3 py-1 rounded-md hover:bg-red-200 text-sm"
                >
                  Eliminar
                </button>
              </div>
              {logoPreview ? (
                <div className="mt-3">
                  <div className="text-xs text-gray-600 mb-1">Vista previa:</div>
                  <img
                    src={resolveLogoPreviewUrl(logoPreview)}
                    alt="Logo preview"
                    style={{ maxHeight: 96 }}
                  />
                </div>
              ) : null}
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Plantilla de carátula de pacientes (PNG)
              </label>
              <div className="flex items-center gap-2">
                <input type="file" accept="image/png,.png" onChange={handleCaratulaFileChange} className="text-sm" />
                <button
                  type="button"
                  onClick={clearCaratula}
                  className="bg-red-100 text-red-700 px-3 py-1 rounded-md hover:bg-red-200 text-sm"
                >
                  Eliminar
                </button>
              </div>
              <p className="mt-1 text-xs text-gray-500">Esta imagen se usará como fondo al descargar la carátula del paciente.</p>
              {caratulaPreview ? (
                <div className="mt-3">
                  <div className="text-xs text-gray-600 mb-1">Vista previa carátula:</div>
                  <img
                    src={resolveLogoPreviewUrl(caratulaPreview)}
                    alt="Caratula preview"
                    style={{ maxHeight: 120 }}
                  />
                </div>
              ) : null}
            </div>

            {tiene('ocupacional') && (
            <div className="md:col-span-2 rounded-md border border-cyan-200 bg-cyan-50/40 p-4">
              <label className="block text-sm font-semibold text-gray-800 mb-2">
                Logo horizontal para certificados ocupacionales
              </label>
              <div className="flex flex-wrap items-center gap-2">
                <input
                  type="file"
                  accept="image/png,image/jpeg,.png,.jpg,.jpeg"
                  onChange={handleLogoOcupacionalFileChange}
                  className="min-w-0 text-sm"
                />
                <button
                  type="button"
                  onClick={clearLogoOcupacional}
                  className="bg-red-100 text-red-700 px-3 py-1 rounded-md hover:bg-red-200 text-sm"
                >
                  Eliminar
                </button>
              </div>
              <p className="mt-2 text-xs text-gray-600">
                PNG o JPG horizontal. Mínimo 600 x 120 px, proporción entre 2.5:1 y 6.5:1, máximo 5 MB. Se usa en certificados y PDFs ocupacionales; no cambia el logo del sistema.
              </p>
              {logoOcupacionalPreview ? (
                <div className="mt-3 max-w-2xl rounded border border-gray-200 bg-white p-3">
                  <div className="mb-2 text-xs font-medium text-gray-600">Vista previa de cabecera documental:</div>
                  <img
                    src={resolveLogoPreviewUrl(logoOcupacionalPreview)}
                    alt="Logo horizontal para documentos ocupacionales"
                    className="h-auto max-h-32 w-full object-contain"
                  />
                </div>
              ) : (
                <p className="mt-3 text-xs text-amber-700">Sin logo ocupacional: los documentos usarán el logo general como respaldo.</p>
              )}
              {uploadingLogoOcupacional ? <p className="mt-2 text-xs font-medium text-cyan-700">Subiendo logo ocupacional...</p> : null}
            </div>
            )}

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Tamaño del logo en el sistema
              </label>
              <select
                value={configuracion.logo_size_sistema || ''}
                onChange={(e) => manejarCambio('logo_size_sistema', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
              >
                {LOGO_SIZE_OPTIONS.map((option) => (
                  <option key={option.value || 'default-system'} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
              <p className="mt-1 text-xs text-gray-500">
                Se aplica al logo del sidebar y la navbar del sistema.
              </p>
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Forma del logo en el sistema
              </label>
              <select
                value={configuracion.logo_shape_sistema || 'auto'}
                onChange={(e) => manejarCambio('logo_shape_sistema', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
              >
                {LOGO_SHAPE_OPTIONS.map((option) => (
                  <option key={option.value} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
              <p className="mt-1 text-xs text-gray-500">
                Útil si el logo trae mucho fondo transparente y la detección automática no acierta.
              </p>
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Tamaño del logo en la página pública
              </label>
              <select
                value={configuracion.logo_size_publico || ''}
                onChange={(e) => manejarCambio('logo_size_publico', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
              >
                {LOGO_SIZE_OPTIONS.map((option) => (
                  <option key={option.value || 'default-public'} value={option.value}>
                    {option.label}
                  </option>
                ))}
              </select>
              <p className="mt-1 text-xs text-gray-500">
                Se aplica al branding visible en la web pública.
              </p>
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Sitio Web (opcional)
              </label>
              <input
                type="url"
                value={configuracion.website || ''}
                onChange={(e) => manejarCambio('website', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="https://www.ejemplo.com"
              />
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Contacto de Emergencias
              </label>
              <input
                type="tel"
                value={configuracion.contacto_emergencias || ''}
                onChange={(e) => manejarCambio('contacto_emergencias', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="Emergencias 24h: +51 987-654-321"
              />
            </div>

            <div>
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Celular / WhatsApp
              </label>
              <input
                type="tel"
                value={configuracion.celular || ''}
                onChange={(e) => manejarCambio('celular', e.target.value)}
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="51980948458"
              />
              <p className="text-xs text-gray-500 mt-1">
                Ingresa con código de país sin + ni espacios: <strong>51980948458</strong> (Perú). Sin este formato, WhatsApp no abrirá correctamente en móviles.
              </p>
            </div>

            <div className="md:col-span-2">
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Código de Google Maps (iframe embed)
              </label>
              <textarea
                value={configuracion.google_maps_embed || ''}
                onChange={(e) => manejarCambio('google_maps_embed', e.target.value)}
                rows="3"
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500 font-mono text-xs"
                placeholder='https://www.google.com/maps/embed?pb=!1m18!1m12...'
              />
              <p className="text-xs text-gray-500 mt-1">Pega aquí la URL del iframe de Google Maps. Ve a Google Maps → Compartir → Incorporar un mapa → copia solo la URL del src.</p>
            </div>

            <div className="md:col-span-2">
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Especialidades
              </label>
              <textarea
                value={configuracion.especialidades || ''}
                onChange={(e) => manejarCambio('especialidades', e.target.value)}
                rows="2"
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="Medicina General, Pediatría, Ginecología, Traumatología..."
              />
            </div>

            <div className="md:col-span-2">
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Horario de Atención
              </label>
              <textarea
                value={configuracion.horario_atencion || ''}
                onChange={(e) => manejarCambio('horario_atencion', e.target.value)}
                rows="3"
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="Lunes a Viernes: 7:00 AM - 8:00 PM..."
              />
            </div>

            <div className="md:col-span-2">
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Misión Institucional
              </label>
              <textarea
                value={configuracion.mision || ''}
                onChange={(e) => manejarCambio('mision', e.target.value)}
                rows="3"
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="Brindar servicios de salud de calidad..."
              />
            </div>

            <div className="md:col-span-2">
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Visión Institucional
              </label>
              <textarea
                value={configuracion.vision || ''}
                onChange={(e) => manejarCambio('vision', e.target.value)}
                rows="3"
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="Ser el centro de salud de referencia..."
              />
            </div>

            <div className="md:col-span-2">
              <label className="block text-sm font-medium text-gray-700 mb-2">
                Valores Institucionales
              </label>
              <textarea
                value={configuracion.valores || ''}
                onChange={(e) => manejarCambio('valores', e.target.value)}
                rows="3"
                className="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500"
                placeholder="Compromiso, Excelencia, Humanización, Integridad..."
              />
            </div>
          </div>

          <div className="mt-8 pt-6 border-t">
            <div className="flex justify-between items-center">
              <p className="text-sm text-gray-500">* Campos obligatorios</p>
              <button
                onClick={guardarConfiguracion}
                disabled={loading}
                className="text-white px-6 py-3 rounded-lg disabled:bg-gray-400 font-medium transition-colors"
                style={primaryButtonStyle}
              >
                {loading ? (
                  <div className="flex items-center">
                    <div className="animate-spin rounded-full h-4 w-4 border-b-2 border-white mr-2"></div>
                    Guardando...
                  </div>
                ) : (
                  '💾 Guardar Configuración'
                )}
              </button>
            </div>
          </div>
        </div>
        </>
      )}

      {/* Sección de Avatar y Colores */}
      <AvatarColorConfig />

      <div className="mt-6 border rounded-lg p-4" style={themedInfoPanelStyle}>
        <h3 className="text-lg font-semibold mb-2" style={themedInfoTitleStyle}>ℹ️ Información del Sistema</h3>
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4 text-sm">
          <div>
            <strong>Versión:</strong> 1.0.0
          </div>
          <div>
            <strong>Base de datos:</strong> MySQL
          </div>
          <div>
            <strong>Servidor web:</strong> Apache (Laragon)
          </div>
          <div>
            <strong>Framework:</strong> React + Vite
          </div>
        </div>
      </div>
    </div>
  );
}

export default ConfiguracionPage;