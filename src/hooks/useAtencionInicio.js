import { useCallback, useEffect, useRef } from 'react';
import { authFetch } from '../utils/apiClient';
import { consultaAdmiteRegistroAtencion, esEdicionClinica } from '../utils/atencionInicio';

const REINTENTO_MS = 10000;

/**
 * Registra en el servidor cuando el medico abre la HC (respaldo) y cuando empieza a escribir (hora oficial).
 * El servidor pone la hora y decide si corresponde; aqui solo se evita repetir llamadas.
 * Devuelve onEdicion, para engancharlo a los eventos input/change/click del formulario de la HC.
 */
export default function useAtencionInicio({ consultaId, consulta, setConsulta, habilitado, listo }) {
  const enviadoRef = useRef({ apertura: false, edicion: false });
  const ultimoIntentoRef = useRef({ apertura: 0, edicion: 0 });
  const consultaRef = useRef(consulta);
  consultaRef.current = consulta;

  useEffect(() => {
    enviadoRef.current = { apertura: false, edicion: false };
    ultimoIntentoRef.current = { apertura: 0, edicion: 0 };
  }, [consultaId]);

  const enviar = useCallback(async (momento) => {
    enviadoRef.current[momento] = true;
    ultimoIntentoRef.current[momento] = Date.now();
    try {
      const res = await authFetch('api_hc_atencion_inicio.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ consulta_id: Number(consultaId), momento }),
      });
      const data = await res.json();
      if (!data?.success) {
        enviadoRef.current[momento] = false;
        return;
      }
      setConsulta((actual) => (actual
        ? { ...actual, atencion_apertura_en: data.apertura_en ?? actual.atencion_apertura_en, atencion_inicio_en: data.inicio_en ?? actual.atencion_inicio_en }
        : actual));
    } catch {
      // Sin red: se reintenta con el siguiente evento, sin bloquear el trabajo clinico.
      enviadoRef.current[momento] = false;
    }
  }, [consultaId, setConsulta]);

  const aplica = useCallback((c) => (
    habilitado && Number(consultaId) > 0 && c && String(c.id) === String(consultaId) && consultaAdmiteRegistroAtencion(c)
  ), [habilitado, consultaId]);

  useEffect(() => {
    if (!listo || !aplica(consulta) || consulta.atencion_apertura_en || enviadoRef.current.apertura) return;
    enviar('apertura');
  }, [listo, consulta, aplica, enviar]);

  const onEdicion = useCallback((evento) => {
    const actual = consultaRef.current;
    if (!aplica(actual) || actual.atencion_inicio_en || enviadoRef.current.edicion) return;
    if (Date.now() - ultimoIntentoRef.current.edicion < REINTENTO_MS) return;
    if (!esEdicionClinica(evento)) return;
    enviar('edicion');
  }, [aplica, enviar]);

  return { onEdicion };
}
