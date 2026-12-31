import { useState, useEffect, useRef, useCallback } from 'react';
import axios from 'axios';
import Swal from 'sweetalert2';
import { BASE_URL } from '../config/config';
import { authFetch } from '../utils/apiClient';
import { quitarFotoMedico, subirFotoMedico } from '../utils/fotoMedico';
import { invalidarCacheMedicos } from './useMedicosPorId';
import { datosParaGuardar, filaVacia, itemsDesdeMedico, textoBusquedaEspecialidades, validarEspecialidades } from '../utils/especialidadesMedico';

const EMPTY_MEDICO_FORM = {
  nombre: '',
  apellido: '',
  especialidad: '',
  especialidades: [filaVacia(true)],
  tipo_profesional: 'medico',
  abreviatura_profesional: 'Dr(a).',
  colegio_sigla: 'CMP',
  nro_colegiatura: '',
  email: '',
  password: '',
  cmp: '',
  rne: '',
  firma: null,
  foto: '',
  fotoArchivo: null,
  fotoQuitar: false,
  modalidad_pago: 'acto',
  monto_hora: '',
  frecuencia_pago: 'mensual',
  permite_adelanto: false,
  tope_adelanto_periodo: '',
};

function waitMs(ms) {
  return new Promise((resolve) => window.setTimeout(resolve, ms));
}

const useMedicos = () => {
  const [medicos, setMedicos] = useState([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(null);
  const medicosRef = useRef([]);
  const retryTimerRef = useRef(null);

  const [showModal, setShowModal] = useState(false);
  const [form, setForm] = useState({ ...EMPTY_MEDICO_FORM });
  const [formError, setFormError] = useState('');
  const [saving, setSaving] = useState(false);

  const [editModal, setEditModal] = useState(false);
  const [editForm, setEditForm] = useState({ id: null, ...EMPTY_MEDICO_FORM });
  const [editError, setEditError] = useState('');
  const [editSaving, setEditSaving] = useState(false);

  const [catalogoEspecialidades, setCatalogoEspecialidades] = useState([]);

  const [busqueda, setBusqueda] = useState('');
  const [sortBy, setSortBy] = useState('id');
  const [sortDir, setSortDir] = useState('desc');
  const [rowsPerPage, setRowsPerPage] = useState(5);
  const [page, setPage] = useState(1);

  useEffect(() => {
    medicosRef.current = Array.isArray(medicos) ? medicos : [];
  }, [medicos]);

  const fetchMedicos = useCallback(async ({ showLoading = true } = {}) => {
    if (retryTimerRef.current) {
      clearTimeout(retryTimerRef.current);
      retryTimerRef.current = null;
    }
    if (showLoading) {
      setLoading(true);
    }
    try {
      let data = null;
      let lastError = null;

      for (let attempt = 1; attempt <= 3; attempt += 1) {
        try {
          const res = await axios.get(BASE_URL + 'api_medicos.php', {
            timeout: 10000,
            withCredentials: true,
          });
          data = res?.data || null;
          if (res?.status >= 500 && attempt < 3) {
            await waitMs(220 * attempt);
            continue;
          }
          break;
        } catch (errorFetch) {
          lastError = errorFetch;
          if (attempt >= 3) break;
          await waitMs(220 * attempt);
        }
      }

      if (!data || data.success === false) {
        throw lastError || new Error(String(data?.error || 'Error al cargar medicos'));
      }

      setMedicos(Array.isArray(data.medicos) ? data.medicos : []);
      setError(null);
    } catch {
      setError('Error al cargar medicos');
      if (medicosRef.current.length === 0) {
        retryTimerRef.current = setTimeout(() => {
          fetchMedicos({ showLoading: false });
        }, 1400);
      }
    } finally {
      setLoading(false);
    }
  }, []);

  const fetchCatalogoEspecialidades = useCallback(async () => {
    try {
      const res = await axios.get(BASE_URL + 'api_medico_especialidades.php', { params: { accion: 'catalogo' }, withCredentials: true });
      if (res.data?.success && Array.isArray(res.data.catalogo)) setCatalogoEspecialidades(res.data.catalogo);
    } catch {
      // Sin catálogo se puede escribir la especialidad igual.
    }
  }, []);

  useEffect(() => {
    fetchCatalogoEspecialidades();
  }, [fetchCatalogoEspecialidades]);

  useEffect(() => {
    fetchMedicos();
    return () => {
      if (retryTimerRef.current) {
        clearTimeout(retryTimerRef.current);
        retryTimerRef.current = null;
      }
    };
  }, [fetchMedicos]);

  // La foto se sube después de guardar el médico (hace falta su id). Si falla, el médico queda guardado y se avisa.
  const aplicarFoto = async (medicoId, archivo, quitar) => {
    if (!medicoId || (!archivo && !quitar)) return;
    try {
      if (archivo) await subirFotoMedico(authFetch, medicoId, archivo);
      else await quitarFotoMedico(authFetch, medicoId);
      invalidarCacheMedicos();
    } catch (err) {
      await Swal.fire('El médico se guardó, pero la foto no', err?.message || 'No se pudo guardar la foto. Intenta de nuevo editando al médico.', 'warning');
    }
  };

  const createMedico = async (medicoData) => {
    setSaving(true);
    setFormError('');

    try {
      // Normalizar montos a 2 decimales para evitar errores de precision
      const { fotoArchivo, fotoQuitar, foto: _foto, ...data } = medicoData;
      if (data.monto_hora) {
        data.monto_hora = Math.round(parseFloat(data.monto_hora) * 100) / 100;
      }
      if (data.tope_adelanto_periodo) {
        data.tope_adelanto_periodo = Math.round(parseFloat(data.tope_adelanto_periodo) * 100) / 100;
      }
      
      const errorEsp = validarEspecialidades(data.especialidades);
      if (errorEsp) {
        setFormError(errorEsp);
        return;
      }
      Object.assign(data, datosParaGuardar(data.especialidades));

      const res = await axios.post(BASE_URL + 'api_medicos.php', data);
      if (res.data.codigo === 'medico_existente') {
        // El médico ya está registrado: en lugar de duplicarlo se ofrece agregarle la especialidad.
        const existente = res.data.medico || {};
        const nombre = `${existente.nombre || ''} ${existente.apellido || ''}`.trim();
        const confirmar = await Swal.fire({
          title: 'Este médico ya está registrado',
          text: `${nombre || 'Ya existe un médico con ese CMP o email'}. ¿Quieres agregarle ${res.data.especialidades_nuevas?.length > 1 ? 'estas especialidades' : 'esta especialidad'} en lugar de crearlo otra vez?`,
          icon: 'question',
          showCancelButton: true,
          confirmButtonText: 'Sí, agregar especialidad',
          cancelButtonText: 'Cancelar',
        });
        if (!confirmar.isConfirmed) {
          setFormError(res.data.error || 'Este médico ya está registrado');
          return;
        }
        let fallo = '';
        for (const esp of res.data.especialidades_nuevas || []) {
          const r = await axios.post(BASE_URL + 'api_medico_especialidades.php', { accion: 'agregar_a_medico', medico_id: existente.id, especialidad: esp.especialidad, rne: esp.rne });
          if (!r.data?.success) { fallo = r.data?.error || 'No se pudo agregar la especialidad'; break; }
        }
        if (fallo) {
          setFormError(fallo);
          return;
        }
        await fetchMedicos();
        await fetchCatalogoEspecialidades();
        handleCloseModal();
        Swal.fire({ title: 'Listo', text: 'Se agregó la especialidad al médico existente', icon: 'success', timer: 2200, showConfirmButton: false });
        return;
      }
      if (res.data.success) {
        await aplicarFoto(res.data.id, fotoArchivo, false);
        await fetchMedicos();
        await fetchCatalogoEspecialidades();
        handleCloseModal();
        Swal.fire({
          title: 'Exito',
          text: 'Medico registrado correctamente',
          icon: 'success',
          timer: 2000,
          showConfirmButton: false,
        });
      } else {
        setFormError(res.data.error || 'Error al registrar medico');
      }
    } catch {
      setFormError('Error de conexion al registrar medico');
    } finally {
      setSaving(false);
    }
  };

  const updateMedico = async (medicoData) => {
    setEditSaving(true);
    setEditError('');

    try {
      // Normalizar montos a 2 decimales para evitar errores de precision
      const { fotoArchivo, fotoQuitar, foto: _foto, ...data } = medicoData;
      if (data.monto_hora) {
        data.monto_hora = Math.round(parseFloat(data.monto_hora) * 100) / 100;
      }
      if (data.tope_adelanto_periodo) {
        data.tope_adelanto_periodo = Math.round(parseFloat(data.tope_adelanto_periodo) * 100) / 100;
      }
      
      const errorEsp = validarEspecialidades(data.especialidades);
      if (errorEsp) {
        setEditError(errorEsp);
        return;
      }
      Object.assign(data, datosParaGuardar(data.especialidades));

      const res = await axios.put(BASE_URL + 'api_medicos.php', data);
      if (res.data.success) {
        await aplicarFoto(data.id, fotoArchivo, fotoQuitar);
        await fetchMedicos();
        await fetchCatalogoEspecialidades();
        handleEditClose();
        Swal.fire({
          title: 'Exito',
          text: 'Medico actualizado correctamente',
          icon: 'success',
          timer: 2000,
          showConfirmButton: false,
        });
      } else {
        setEditError(res.data.error || 'Error al actualizar medico');
      }
    } catch (error) {
      const serverError = error?.response?.data?.error || error?.response?.data?.message;
      setEditError(serverError || `No se pudo actualizar el médico${error?.response?.status ? ` (HTTP ${error.response.status})` : ''}`);
    } finally {
      setEditSaving(false);
    }
  };

  const deleteMedico = async (id) => {
    const result = await Swal.fire({
      title: 'Estas seguro?',
      text: 'Esta accion no se puede deshacer',
      icon: 'warning',
      showCancelButton: true,
      confirmButtonColor: '#d33',
      cancelButtonColor: '#3085d6',
      confirmButtonText: 'Si, eliminar',
      cancelButtonText: 'Cancelar',
    });

    if (!result.isConfirmed) return;

    try {
      const res = await axios.delete(BASE_URL + 'api_medicos.php', { data: { id } });
      if (res.data.success) {
        await fetchMedicos();
        Swal.fire({
          title: 'Eliminado',
          text: 'Medico eliminado correctamente',
          icon: 'success',
          timer: 2000,
          showConfirmButton: false,
        });
      } else {
        Swal.fire('Error', res.data.error || 'Error al eliminar medico', 'error');
      }
    } catch {
      Swal.fire('Error', 'Error de conexion al eliminar medico', 'error');
    }
  };

  const verDeudaMedico = async (medico) => {
    try {
      const medicoId = Number(medico?.id || 0);
      if (!medicoId) return;

      const res = await axios.get(`${BASE_URL}api_medico_cuenta_corriente.php?medico_id=${medicoId}`, {
        withCredentials: true,
      });

      if (!res.data?.success) {
        Swal.fire('Error', res.data?.error || 'No se pudo calcular la deuda del medico', 'error');
        return;
      }

      const r = res.data.resumen || {};
      const p = res.data.periodo_actual || {};
      const fmt = (n) => `S/ ${Number(n || 0).toFixed(2)}`;

      await Swal.fire({
        title: `Cuenta de ${medico.nombre} ${medico.apellido || ''}`,
        html: `
          <div style="text-align:left;line-height:1.65">
            <div><strong>Periodo actual:</strong> ${p.inicio || '-'} al ${p.fin || '-'}</div>
            <hr style="margin:10px 0;border-color:#eee" />
            <div><strong>Pendiente honorarios (total):</strong> ${fmt(r.pendiente_honorarios_total)}</div>
            <div><strong>Adelantos activos (total):</strong> ${fmt(r.adelantos_activos_total)}</div>
            <div><strong>Deuda neta (total):</strong> ${fmt(r.deuda_neta_total)}</div>
            <hr style="margin:10px 0;border-color:#eee" />
            <div><strong>Pendiente periodo:</strong> ${fmt(r.pendiente_honorarios_periodo)}</div>
            <div><strong>Adelantos periodo:</strong> ${fmt(r.adelantos_periodo)}</div>
            <div><strong>Deuda neta periodo:</strong> ${fmt(r.deuda_neta_periodo)}</div>
          </div>
        `,
        icon: 'info',
        confirmButtonText: 'Cerrar',
      });
    } catch {
      Swal.fire('Error', 'No se pudo consultar la cuenta corriente del medico', 'error');
    }
  };

  const handleOpenModal = () => {
    setShowModal(true);
    setForm({ ...EMPTY_MEDICO_FORM });
    setFormError('');
  };

  const handleCloseModal = () => {
    setShowModal(false);
    setForm({ ...EMPTY_MEDICO_FORM });
    setFormError('');
  };

  const handleInputChange = (e) => {
    const { name, value, type, checked } = e.target;
    setForm((prev) => ({
      ...prev,
      [name]: type === 'checkbox' ? checked : value,
    }));
  };

  const handleSubmit = async (e) => {
    e.preventDefault();
    await createMedico(form);
  };

  const handleEdit = (medico) => {
    setEditModal(true);
    setEditForm({
      id: medico.id,
      nombre: medico.nombre || '',
      apellido: medico.apellido || '',
      especialidad: medico.especialidad || '',
      especialidades: itemsDesdeMedico(medico),
      tipo_profesional: medico.tipo_profesional || 'medico',
      abreviatura_profesional: medico.abreviatura_profesional || 'Dr(a).',
      colegio_sigla: medico.colegio_sigla || 'CMP',
      nro_colegiatura: medico.nro_colegiatura || medico.cmp || '',
      email: medico.email || '',
      password: '',
      cmp: medico.cmp || '',
      rne: medico.rne || '',
      firma: medico.firma || null,
      foto: medico.foto || '',
      fotoArchivo: null,
      fotoQuitar: false,
      modalidad_pago: medico.modalidad_pago || 'acto',
      monto_hora: medico.monto_hora ?? '',
      frecuencia_pago: medico.frecuencia_pago || 'mensual',
      permite_adelanto: Number(medico.permite_adelanto || 0) === 1,
      tope_adelanto_periodo: medico.tope_adelanto_periodo ?? '',
    });
    setEditError('');
  };

  const handleEditClose = () => {
    setEditModal(false);
    setEditForm({ id: null, ...EMPTY_MEDICO_FORM });
    setEditError('');
  };

  const handleEditChange = (e) => {
    const { name, value, type, checked } = e.target;
    setEditForm((prev) => ({
      ...prev,
      [name]: type === 'checkbox' ? checked : value,
    }));
  };

  const handleEditSubmit = async (e) => {
    e.preventDefault();
    await updateMedico(editForm);
  };

  const handleSort = (col) => {
    if (sortBy === col) {
      setSortDir(sortDir === 'asc' ? 'desc' : 'asc');
    } else {
      setSortBy(col);
      setSortDir('asc');
    }
    setPage(1);
  };

  const medicosFiltrados = medicos.filter((medico) => {
    if (!busqueda) return true;
    const searchTerm = busqueda.toLowerCase();
    return (
      String(medico.nombre || '').toLowerCase().includes(searchTerm) ||
      String(medico.apellido || '').toLowerCase().includes(searchTerm) ||
      textoBusquedaEspecialidades(medico).includes(searchTerm) ||
      String(medico.email || '').toLowerCase().includes(searchTerm)
    );
  });

  const medicosOrdenados = [...medicosFiltrados].sort((a, b) => {
    let aVal = a[sortBy];
    let bVal = b[sortBy];

    if (sortBy === 'id') {
      aVal = Number(aVal || 0);
      bVal = Number(bVal || 0);
    } else if (typeof aVal === 'string') {
      aVal = aVal.toLowerCase();
      bVal = String(bVal || '').toLowerCase();
    }

    if (sortDir === 'asc') {
      return aVal < bVal ? -1 : aVal > bVal ? 1 : 0;
    }
    return aVal > bVal ? -1 : aVal < bVal ? 1 : 0;
  });

  const totalRows = medicosOrdenados.length;
  const totalPages = Math.ceil(totalRows / rowsPerPage);
  const startIdx = (page - 1) * rowsPerPage;
  const endIdx = startIdx + rowsPerPage;
  const paginatedMedicos = medicosOrdenados.slice(startIdx, endIdx);

  return {
    medicos: paginatedMedicos,
    allMedicos: medicosOrdenados,
    loading,
    error,

    showModal,
    form,
    formError,
    saving,

    editModal,
    editForm,
    editError,
    editSaving,

    busqueda,
    setBusqueda,
    sortBy,
    sortDir,
    rowsPerPage,
    setRowsPerPage,
    page,
    setPage,
    totalRows,
    totalPages,
    startIdx,
    endIdx,

    handleOpenModal,
    handleCloseModal,
    handleInputChange,
    handleSubmit,
    handleEdit,
    handleEditClose,
    handleEditChange,
    handleEditSubmit,
    handleSort,
    deleteMedico,
    verDeudaMedico,
    fetchMedicos,
    catalogoEspecialidades,
  };
};

export default useMedicos;
