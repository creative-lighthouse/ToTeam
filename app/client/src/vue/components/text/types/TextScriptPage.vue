<template>
  <div class="text-script-page">
    <div class="text-script-page_toolbar no-print">
      <div class="skript-detail_modes" role="group" aria-label="Modus">
        <button
          v-for="m in modes"
          :key="m.key"
          type="button"
          class="skript-detail_mode-btn"
          :class="{ 'skript-detail_mode-btn--active': mode === m.key }"
          :aria-pressed="mode === m.key"
          @click="switchMode(m.key)"
        >{{ m.label }}</button>
      </div>

      <!-- Mobil: die Button-Leiste wird zu breit, daher ein Dropdown -->
      <select class="skript-detail_modes-select input" :value="mode" aria-label="Ansicht wechseln" @change="switchMode($event.target.value)">
        <option v-for="m in modes" :key="m.key" :value="m.key">{{ m.label }}</option>
      </select>

      <ScriptMemberPickerDropdown
        v-if="mode === 'focus' || mode === 'learn'"
        v-model="skriptStore.focusMemberId"
        :members="orgMembers"
        class="text-script-page_member"
      />
    </div>

    <p v-if="page.TypeData?.Events?.length" class="text-script-page_events no-print">
      Gespielt bei:
      <router-link v-for="event in page.TypeData.Events" :key="event.ID" :to="{ name: 'EventDetail', params: { segment: event.URLSegment } }">
        {{ event.Title }}
      </router-link>
    </p>

    <ScriptRolesView v-if="mode === 'roles'" :script="page" />

    <div v-show="mode !== 'roles'" class="skript-detail_layout">
      <ScriptTocSidebar class="skript-detail_toc no-print" :entries="tocEntries" />
      <div class="skript-detail_main">
        <TextEditor
          ref="editor"
          :key="page.ID"
          :page="page"
          :editable="mode === 'edit'"
          :toolbar="mode === 'edit'"
          script
          placeholder="Text des Skripts — Rolle links am Absatz wählen, „/“ für Befehle"
          @change="onChange"
          @ready="onReady"
        />
      </div>
    </div>

    <ScriptRoleInfoModal ref="roleInfoModal" />
  </div>
</template>

<script setup>
import { ref, reactive, computed, provide, watch, onMounted } from 'vue'
import { useSkriptStore } from '@stores/skript'
import TextEditor from '@components/text/TextEditor.vue'
import ScriptTocSidebar from '@components/skript/ScriptTocSidebar.vue'
import ScriptRolesView from '@components/skript/ScriptRolesView.vue'
import ScriptRoleInfoModal from '@components/skript/ScriptRoleInfoModal.vue'
import ScriptMemberPickerDropdown from '@components/skript/ScriptMemberPickerDropdown.vue'
import { scriptTocEntries } from '@utils/textEditor/scriptNodes'

/**
 * Seitentyp "Skript": derselbe Editor in allen Modi — Ansicht, Fokus und Lernen
 * sind nur nicht bearbeitbar. Rollen pro Absatz (`roleIds`), Regieanweisungen,
 * Zeilennummern und Fokus/Lernen rendert ScriptBlockView.
 */
const props = defineProps({
  page: { type: Object, required: true },
})
const emit = defineEmits(['change', 'before-mode-change'])

const skriptStore = useSkriptStore()
const editor = ref(null)
const roleInfoModal = ref(null)
const orgMembers = ref([])
const tocEntries = ref([])

const mode = computed(() => skriptStore.activeMode)

const modes = computed(() => [
  { key: 'view', label: 'Ansicht' },
  props.page.CanEdit && { key: 'edit', label: 'Bearbeiten' },
  { key: 'focus', label: 'Fokus' },
  { key: 'learn', label: 'Lernen' },
  props.page.TypeData?.CanManageRoles && { key: 'roles', label: 'Rollen' },
].filter(Boolean))

// Rollen-IDs der Person im Fokus: alle Rollen, für die sie heute oder später besetzt ist
const focusRoleIds = computed(() => {
  const memberId = skriptStore.focusMemberId
  if (!memberId) return new Set()
  return new Set((props.page.TypeData?.Roles || []).filter(r => r.MemberIDs?.includes(memberId)).map(r => r.ID))
})

provide('scriptContext', reactive({
  roles: computed(() => props.page.TypeData?.Roles || []),
  mode,
  focusRoleIds,
  openRoles: roles => roleInfoModal.value?.open(roles),
}))

async function switchMode(next) {
  if (mode.value === 'edit' && next !== 'edit') emit('before-mode-change')
  skriptStore.setMode(next)
}

function refreshToc(tiptap) {
  tocEntries.value = tiptap ? scriptTocEntries(tiptap.state.doc) : []
}

function onReady(tiptap) {
  refreshToc(tiptap)
}

function onChange(doc) {
  refreshToc(editor.value?.editor)
  emit('change', doc)
}

// Neue Seite oder andere Seite: mit der Ansicht beginnen, außer bei leeren Skripten zum Bearbeiten
watch(() => props.page.ID, () => {
  const empty = !props.page.Content?.content?.some(n => n.content?.length)
  skriptStore.setMode(empty && props.page.CanEdit ? 'edit' : 'view')
}, { immediate: true })

onMounted(async () => {
  if (props.page.Organization?.ID) {
    orgMembers.value = await skriptStore.fetchOrgMembers(props.page.Organization.ID)
  }
})

defineExpose({
  setContent: doc => {
    editor.value?.setContent(doc)
    refreshToc(editor.value?.editor)
  },
})
</script>
