import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import ts from 'typescript'

const source = await readFile(new URL('../src/components/ui/popupGeometry.ts', import.meta.url), 'utf8')
const { outputText } = ts.transpileModule(source, { compilerOptions: { module: ts.ModuleKind.ESNext } })
const { popupGeometry } = await import('data:text/javascript;base64,' + Buffer.from(outputText).toString('base64'))

function assertInside(pos, viewport) {
  assert.ok(pos.left >= 8)
  assert.ok(pos.left + pos.width <= viewport.width - 8)
  const top = pos.openUp ? pos.top - pos.maxHeight : pos.top
  const bottom = pos.openUp ? pos.top : pos.top + pos.maxHeight
  assert.ok(top >= 8)
  assert.ok(bottom <= viewport.height - 8)
}

test('desktop table dropdown preserves requested minimum width', () => {
  const viewport = { width: 1366, height: 768 }
  const pos = popupGeometry({ left: 650, width: 200, top: 160, bottom: 190 }, viewport, 820, 260)
  assert.equal(pos.width, 820)
  assert.equal(pos.maxHeight, 260)
  assertInside(pos, viewport)
})

test('table dropdown never extends beyond a narrow viewport', () => {
  const viewport = { width: 320, height: 640 }
  const pos = popupGeometry({ left: 270, width: 160, top: 130, bottom: 160 }, viewport, 720, 260)
  assert.equal(pos.width, 304)
  assertInside(pos, viewport)
})

test('auto opens toward the usable side even if neither side fits the full menu', () => {
  const viewport = { width: 375, height: 360 }
  const pos = popupGeometry({ left: 40, width: 120, top: 90, bottom: 120 }, viewport, 120, 260)
  assert.equal(pos.openUp, false)
  assertInside(pos, viewport)
})

test('short viewport never forces the old 120px menu minimum', () => {
  const viewport = { width: 360, height: 180 }
  const pos = popupGeometry({ left: 20, width: 120, top: 70, bottom: 110 }, viewport, 120, 260)
  assert.ok(pos.maxHeight < 120)
  assertInside(pos, viewport)
})

test('explicit placement flips if it would clip the popup', () => {
  const viewport = { width: 375, height: 600 }
  const pos = popupGeometry({ left: 20, width: 100, top: 560, bottom: 590 }, viewport, 100, 260, 'down')
  assert.equal(pos.openUp, true)
  assertInside(pos, viewport)
})

const layerSource = await readFile(new URL('../src/components/ui/uiLayers.ts', import.meta.url), 'utf8')
const layerJS = ts.transpileModule(layerSource, { compilerOptions: { module: ts.ModuleKind.ESNext } }).outputText
const { UI_LAYER, dropdownAboveModal } = await import('data:text/javascript;base64,' + Buffer.from(layerJS).toString('base64'))
test('modal-owned dropdown renders above its dialog but below the next nested dialog', () => {
  assert.equal(dropdownAboveModal(UI_LAYER.modal), UI_LAYER.modalDropdown)
  assert.ok(UI_LAYER.modal < UI_LAYER.modalDropdown && UI_LAYER.modalDropdown < UI_LAYER.nestedModal)
  assert.equal(dropdownAboveModal(UI_LAYER.nestedModal), UI_LAYER.nestedDropdown)
  assert.ok(UI_LAYER.nestedModal < UI_LAYER.nestedDropdown && UI_LAYER.nestedDropdown < UI_LAYER.deepModal)
  assert.equal(dropdownAboveModal(UI_LAYER.deepModal), UI_LAYER.deepDropdown)
  assert.equal(dropdownAboveModal(UI_LAYER.thirdModal), UI_LAYER.thirdDropdown)
})
