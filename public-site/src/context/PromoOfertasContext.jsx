import { useCallback, useEffect, useMemo, useRef, useState } from 'react'
import { getOfertasConHora } from '../api/publicApi.js'
import {
  fechaLocalISO,
  intervaloActualizacionMs,
  ofertaMasProxima,
  offsetServidor,
} from '../utils/promoOfertas.js'
import { buildScopedStorageKey } from '../utils/storageScope.js'
import { PromoOfertasContext } from './promoOfertasContexto.js'

const CLAVE_CIERRE = buildScopedStorageKey('public_promo_ofertas_cerrada')

function leerCierre() {
  try {
    return localStorage.getItem(CLAVE_CIERRE) === fechaLocalISO()
  } catch {
    return false
  }
}

/**
 * Promociones con fecha de fin: reloj basado en la hora del servidor, la oferta que termina primero y el cierre de la franja
 * (queda cerrada hasta el día siguiente). Se consulta una sola vez; al llegar a cero o al volver a la pestaña se actualiza.
 */
export function PromoOfertasProvider({ children }) {
  const [datos, setDatos] = useState({ ofertas: [], offsetMs: 0 })
  const [ahoraMs, setAhoraMs] = useState(() => Date.now())
  const [cerrada, setCerrada] = useState(leerCierre)
  const cargandoRef = useRef(false)

  const cargar = useCallback(async () => {
    if (cargandoRef.current) return
    cargandoRef.current = true
    try {
      const { ofertas, ahora } = await getOfertasConHora()
      setDatos({ ofertas, offsetMs: offsetServidor(ahora) })
      setAhoraMs(Date.now() + offsetServidor(ahora))
    } catch {
      // Sin conexión con el API: no se muestra la franja.
    } finally {
      cargandoRef.current = false
    }
  }, [])

  useEffect(() => {
    cargar()
    const alVolver = () => {
      if (document.visibilityState === 'visible') cargar()
    }
    document.addEventListener('visibilitychange', alVolver)
    return () => document.removeEventListener('visibilitychange', alVolver)
  }, [cargar])

  const proxima = useMemo(() => ofertaMasProxima(datos.ofertas, ahoraMs), [datos.ofertas, ahoraMs])
  const restante = proxima?.restanteSeg ?? null
  const intervalo = restante === null ? null : intervaloActualizacionMs(restante)

  // Reloj: por segundo solo en el último día, y detenido con la pestaña oculta.
  useEffect(() => {
    if (intervalo === null) return undefined
    const id = window.setInterval(() => {
      if (document.visibilityState === 'hidden') return
      setAhoraMs(Date.now() + datos.offsetMs)
    }, intervalo)
    return () => window.clearInterval(id)
  }, [intervalo, datos.offsetMs])

  // Cuando una oferta termina, se vuelve a pedir la lista (la vencida sale y el contador pasa a la siguiente).
  const ultimaFinRef = useRef(null)
  useEffect(() => {
    const fin = proxima?.oferta?.fin_en ?? null
    if (ultimaFinRef.current && ultimaFinRef.current !== fin) cargar()
    ultimaFinRef.current = fin
  }, [proxima, cargar])

  const cerrar = useCallback(() => {
    try {
      localStorage.setItem(CLAVE_CIERRE, fechaLocalISO())
    } catch {
      // Sin almacenamiento: se cierra solo durante esta visita.
    }
    setCerrada(true)
  }, [])

  const valor = useMemo(
    () => ({ ahoraMs, proxima, visible: Boolean(proxima) && !cerrada, cerrar }),
    [ahoraMs, proxima, cerrada, cerrar]
  )

  return <PromoOfertasContext.Provider value={valor}>{children}</PromoOfertasContext.Provider>
}
