import { AppearanceSettingsControls } from '../appearance/AppearanceSettings'
import { usePlatformAuth } from './PlatformAuthProvider'

/** Personal settings only; platform admins never call tenant preference APIs. */
export function PlatformAppearanceSettings({ menuZIndex }: { menuZIndex?: number }) {
  const { saveAppearance } = usePlatformAuth()
  return <AppearanceSettingsControls savePreferences={saveAppearance} menuZIndex={menuZIndex} showSaveStatus />
}
