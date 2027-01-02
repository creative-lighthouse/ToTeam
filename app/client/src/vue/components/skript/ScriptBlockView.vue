<template>
  <NodeViewWrapper
    class="script-block"
    :class="{
      'script-block--nested': !isTopLevel,
      'script-block--dimmed': dimmed,
      'script-block--highlighted': highlighted,
    }"
    :data-toc-index="isTopLevel && node.type.name === 'heading' ? topIndex : undefined"
  >
    <span v-if="isTopLevel && node.type.name !== 'heading'" class="script-block_gutter" contenteditable="false">
      <!-- Zeilennummer ganz links, davor die Rolle -->
      <span class="script-block_line">{{ lineNumber }}</span>
      <ScriptRoleDropdown
        v-if="editorCtx.editable"
        :roles="ctx.roles"
        :model-value="node.attrs.roleIds || []"
        :direction="!!node.attrs.isDirection"
        @update:model-value="onRolesChange"
        @update:direction="onDirectionChange"
      />
      <template v-else-if="!node.attrs.isDirection">
        <button
          v-if="assignedRoles.length"
          type="button"
          class="script-block_role-badge"
          :title="`${roleTitles} — Klicken für Details`"
          @click="ctx.openRoles?.(assignedRoles)"
        >{{ roleTitles }}</button>
        <span v-else class="script-block_role-badge script-block_role-badge--empty" />
      </template>
    </span>
    <NodeViewContent
      :as="contentTag"
      class="script-block_content"
      :class="{
        'script-block_content--direction': node.attrs.isDirection,
        'script-block_content--blurred': blurred && !revealed,
      }"
      :title="blurred ? (revealed ? 'Klicken zum Verbergen' : 'Klicken zum Aufdecken') : undefined"
      @click="blurred && (revealed = !revealed)"
    />
  </NodeViewWrapper>
</template>

<script setup>
import { computed, inject, reactive, ref, watch } from 'vue'
import { NodeViewWrapper, NodeViewContent, nodeViewProps } from '@tiptap/vue-3'
import ScriptRoleDropdown from '@components/skript/ScriptRoleDropdown.vue'
import { countsTowardsNumbering } from '@utils/textEditor/scriptNodes'

const props = defineProps(nodeViewProps)

// Von TextScriptPage.vue bereitgestellt: Rollen, Modus (view/edit/focus/learn),
// Rollen-IDs der Person im Fokus und ein Callback für das Rollen-Info-Fenster.
// docVersion zählt bei jeder Änderung hoch (Zeilennummern neu berechnen).
const ctx = inject('scriptContext', reactive({ roles: [], mode: 'view', focusRoleIds: new Set() }))
const docVersion = inject('textDocVersion', ref(0))
const editorCtx = inject('textEditorContext', reactive({ editable: false }))

const contentTag = computed(() => {
  if (props.node.type.name === 'heading') return `h${props.node.attrs.level}`
  if (props.node.type.name === 'bulletList') return 'ul'
  if (props.node.type.name === 'orderedList') return 'ol'
  return 'p'
})

// Absätze in Listeneinträgen gehören zum Listen-Block und bekommen keine eigene Nummer
const isTopLevel = computed(() => {
  docVersion.value // eslint-disable-line no-unused-expressions
  const pos = props.getPos()
  return typeof pos === 'number' && props.editor.state.doc.resolve(pos).depth === 0
})

const topIndex = computed(() => {
  docVersion.value // eslint-disable-line no-unused-expressions
  const pos = props.getPos()
  let result = null
  props.editor.state.doc.forEach((node, nodePos, index) => {
    if (nodePos === pos) result = index
  })
  return result
})

const lineNumber = computed(() => {
  docVersion.value // eslint-disable-line no-unused-expressions
  if (!isTopLevel.value || !countsTowardsNumbering(props.node)) return null
  const pos = props.getPos()
  let count = 0
  let result = null
  props.editor.state.doc.forEach((node, nodePos) => {
    if (!countsTowardsNumbering(node)) return
    count++
    if (nodePos === pos) result = count
  })
  return result
})

const assignedRoles = computed(() => (ctx.roles || []).filter(r => props.node.attrs.roleIds?.includes(r.ID)))
const roleTitles = computed(() => assignedRoles.value.map(r => r.Title).join(', '))

// Fokus/Lernen: Absätze der gewählten Person hervorheben, andere abblenden;
// beim Lernen ist der eigene Text verdeckt, bis man draufklickt.
const isOwn = computed(() => (props.node.attrs.roleIds || []).some(id => ctx.focusRoleIds?.has(id)))
const inFocusMode = computed(() => isTopLevel.value && (ctx.mode === 'focus' || ctx.mode === 'learn'))
const highlighted = computed(() => inFocusMode.value && isOwn.value)
const dimmed = computed(() => inFocusMode.value && (ctx.focusRoleIds?.size ?? 0) > 0 && !isOwn.value)
const blurred = computed(() => isTopLevel.value && ctx.mode === 'learn' && isOwn.value)

const revealed = ref(false)
watch(blurred, () => { revealed.value = false })

function onRolesChange(roleIds) {
  props.updateAttributes({ roleIds })
}

function onDirectionChange(isDirection) {
  props.updateAttributes(isDirection ? { isDirection, roleIds: [] } : { isDirection })
}
</script>
