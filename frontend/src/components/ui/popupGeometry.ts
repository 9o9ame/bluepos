/** Shared viewport geometry for portalled dropdowns. Keep the trigger widths
 * on desktop, but never impose a desktop minimum on a narrow viewport. */
export function popupGeometry(
  rect: Pick<DOMRect, 'left' | 'width' | 'top' | 'bottom'>,
  viewport: { width: number; height: number },
  desiredWidth: number,
  desiredHeight: number,
  placement: 'auto' | 'up' | 'down' = 'auto',
) {
  const margin = 8
  const gap = 4
  const width = Math.max(1, Math.min(desiredWidth, viewport.width - margin * 2))
  const aboveAnchor = Math.max(margin, Math.min(rect.top - gap, viewport.height - margin))
  const belowAnchor = Math.max(margin, Math.min(rect.bottom + gap, viewport.height - margin))
  const above = aboveAnchor - margin
  const below = viewport.height - margin - belowAnchor
  // Prefer the requested side when usable, otherwise choose the larger area.
  const preferredUp = placement === 'up' || (placement === 'auto' && below < desiredHeight && above > below)
  const openUp = preferredUp
    ? above >= Math.min(120, desiredHeight) || above >= below
    : !(below >= Math.min(120, desiredHeight) || below >= above)
  return {
    top: openUp ? aboveAnchor : belowAnchor,
    left: Math.max(margin, Math.min(rect.left, viewport.width - width - margin)),
    width,
    maxHeight: Math.max(1, Math.min(desiredHeight, openUp ? above : below)),
    openUp,
  }
}
