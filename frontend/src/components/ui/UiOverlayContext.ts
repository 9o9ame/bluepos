import { createContext, useContext } from 'react'
import { UI_LAYER } from './uiLayers'

// A portal must paint above its owning modal, but below modal layers opened
// on top of it. React context follows portal content, unlike DOM ancestry.
export const UiOverlayContext = createContext(UI_LAYER.dropdown as number)

export function useDropdownLayer(requested?: number): number {
  const owner = useContext(UiOverlayContext)
  return Math.max(owner, requested ?? UI_LAYER.dropdown)
}
