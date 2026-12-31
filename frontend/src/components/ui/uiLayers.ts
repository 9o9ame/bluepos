/**
 * BluePOS overlay stacking contract.
 *
 * Keep dropdowns above the surface that owns them. New modal/dropdown code
 * should use these constants instead of inventing page-specific z-index values.
 */
export const UI_LAYER = {
  dropdown: 2000,
  modal: 4000,
  modalDropdown: 4200,
  nestedModal: 5000,
  nestedDropdown: 5250,
  deepModal: 5400,
  deepDropdown: 5550,
  thirdModal: 5700,
  thirdDropdown: 5850,
  feedback: 6000,
} as const

export function dropdownAboveModal(zIndex: number): number {
  const layers = [
    [UI_LAYER.modal, UI_LAYER.modalDropdown],
    [UI_LAYER.nestedModal, UI_LAYER.nestedDropdown],
    [UI_LAYER.deepModal, UI_LAYER.deepDropdown],
    [UI_LAYER.thirdModal, UI_LAYER.thirdDropdown],
  ]
  return layers.find(([modal])=>modal===zIndex)?.[1] ?? zIndex + (UI_LAYER.modalDropdown - UI_LAYER.modal)
}
