import { Link } from 'react-router-dom'
import { usePromoOfertas } from '../context/promoOfertasContexto.js'
import { esUltimoDia, formatearRestante, formatearRestanteCorto } from '../utils/promoOfertas.js'

function IconFlecha(props) {
  return (
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden {...props}>
      <path d="M5 12h14" />
      <path d="m13 6 6 6-6 6" />
    </svg>
  )
}

function IconCerrar(props) {
  return (
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5" strokeLinecap="round" strokeLinejoin="round" aria-hidden {...props}>
      <path d="M18 6 6 18" />
      <path d="m6 6 12 12" />
    </svg>
  )
}

const FONDO_NORMAL = 'linear-gradient(to right, var(--color-primary-dark, #7e22ce), var(--color-secondary, #2563eb))'
const FONDO_URGENTE = 'linear-gradient(to right, #b91c1c, #ea580c)'

/**
 * Franja de promociones en lo alto del sitio: tiempo que falta para que termine la oferta más próxima.
 * Todo el aviso lleva a /ofertas. Se cierra hasta el día siguiente. Alto fijo (h-9): el diseño landing lo suma a su margen superior.
 */
export default function BarraOfertas() {
  const { proxima, visible, cerrar } = usePromoOfertas()
  if (!visible || !proxima) return null
  const urgente = esUltimoDia(proxima.restanteSeg)

  return (
    <div role="region" aria-label="Promociones" className="relative h-9 text-white" style={{ background: urgente ? FONDO_URGENTE : FONDO_NORMAL }}>
      <div className="mx-auto flex h-full max-w-6xl items-center justify-center px-10">
        <Link
          to="/ofertas"
          className="inline-flex max-w-full items-center gap-2 rounded-full bg-white/15 px-3 py-1 text-xs font-semibold transition hover:bg-white/25 sm:text-sm"
        >
          <span className="whitespace-nowrap font-bold">¡Ofertas!</span>
          <span className="hidden whitespace-nowrap sm:inline">Aprovecha nuestras promociones. Terminan en:</span>
          <span className="whitespace-nowrap sm:hidden">Terminan en</span>
          <span className="sr-only">{formatearRestanteCorto(proxima.restanteSeg)}</span>
          <span aria-hidden className="whitespace-nowrap tabular-nums">{formatearRestante(proxima.restanteSeg)}</span>
          <span aria-hidden className="inline-flex h-5 w-5 shrink-0 items-center justify-center rounded-full bg-white/90 text-slate-900">
            <IconFlecha className="h-3 w-3" />
          </span>
        </Link>
      </div>
      <button
        type="button"
        onClick={cerrar}
        aria-label="Cerrar aviso de ofertas"
        className="absolute right-2 top-1/2 flex h-6 w-6 -translate-y-1/2 items-center justify-center rounded-full text-white/80 hover:bg-white/20 hover:text-white"
      >
        <IconCerrar className="h-3.5 w-3.5" />
      </button>
    </div>
  )
}
