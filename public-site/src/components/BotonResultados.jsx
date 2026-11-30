import { accesoResultadosUrl } from '../utils/accesos.js'

function IconResultados(props) {
  return (
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" strokeLinecap="round" strokeLinejoin="round" aria-hidden {...props}>
      <path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z" />
      <path d="M14 3v5h5" />
      <path d="m9 15 2 2 4-4" />
    </svg>
  )
}

// Color propio (no el del tema de cada clínica) para que destaque sobre cualquier paleta.
const ESTILO_DESTACADO = {
  background: 'linear-gradient(to right, #fbbf24, #f59e0b)',
  color: '#1f2937',
}

/**
 * Acceso directo de los pacientes a "Mis resultados". No se muestra si la clínica no tiene el portal de pacientes activo.
 * textoDesde: breakpoint (sm, lg, xl) desde el cual se muestra el texto; antes solo el ícono (el nombre accesible se mantiene).
 */
const TEXTO_DESDE = { sm: 'hidden sm:inline', lg: 'hidden lg:inline', xl: 'hidden xl:inline' }

export default function BotonResultados({ sistemaUrl, portales, textoDesde, className = '', onNavigate }) {
  const href = accesoResultadosUrl(sistemaUrl, portales)
  if (!href) return null
  return (
    <a
      href={href}
      rel="noopener noreferrer"
      aria-label="Mis resultados"
      title="Mis resultados"
      onClick={onNavigate}
      className={`inline-flex items-center justify-center gap-2 whitespace-nowrap rounded-full font-bold shadow-md ring-1 ring-amber-600/30 hover:brightness-95 transition ${className}`}
      style={ESTILO_DESTACADO}
    >
      <IconResultados className="w-5 h-5 shrink-0" />
      <span className={TEXTO_DESDE[textoDesde] || ''}>Mis resultados</span>
    </a>
  )
}
