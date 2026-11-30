import { createContext, useContext } from 'react'

export const PromoOfertasContext = createContext({ ahoraMs: Date.now(), proxima: null, visible: false, cerrar: () => {} })

export function usePromoOfertas() {
  return useContext(PromoOfertasContext)
}
