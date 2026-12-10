import { usePage } from '@inertiajs/vue3'
import { unitName } from '../../locale'

export function useEditorUnitName() {
  const page = usePage<{ editorUnitLabels?: Record<string, string> }>()
  return (code: string) => unitName(code, page.props.editorUnitLabels)
}
