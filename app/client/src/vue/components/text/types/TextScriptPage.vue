<template>
  <div class="text-script-page">
    <div v-if="mode === 'focus' || mode === 'learn'" class="text-script-page_member no-print">
      <span>{{ mode === 'learn' ? 'Lernen als' : 'Fokus auf' }}</span>
      <ScriptMemberPickerDropdown v-model="skriptStore.focusMemberId" :members="orgMembers" />
    </div>

    <p v-if="page.TypeData?.Events?.length" class="text-script-page_events no-print">
      Gespielt bei:
      <router-link v-for="event in page.TypeData.Events" :key="event.ID" :to="{ name: 'EventDetail', params: { segment: event.URLSegment } }">
        {{ event.Title }}
      </router-link>
    </p>

    <!-- Zeitabläufe, deren Charaktere die Rollen dieses Skripts sind -->
    <p v-if="page.TypeData?.Timelines?.length" class="text-script-page_events text-script-page_timelines no-print">
      <ChartGanttIcon :size="15" aria-hidden="true" />
      {{ page.TypeData.Timelines.length === 1 ? 'Zeitablauf:' : 'Zeitabläufe:' }}
      <router-link v-for="timeline in page.TypeData.Timelines" :key="timeline.ID" :to="{ name: 'NotesPage', params: { hash: timeline.Hash } }">
        {{ timeline.Title }}
      </router-link>
    </p>

    <ScriptRolesView v-if="mode === 'roles'" :script="page" />

    <div v-show="mode !== 'roles'" class="skript-detail_layout">
      <ScriptTocSidebar class="skript-detail_toc no-print" :entries="tocEntries" />
      <div class="skript-detail_main">
        <TextEditor
          ref="editor"
          :key="`${page.ID}-${collab?.generation ?? 'rest'}`"
          :page="page"
          :collab="collab"
          :editable="page.CanEdit && mode === 'edit'"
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
import { ChartGanttIcon } from '@lucide/vue'
import { ref, reactive, computed, provide, onMounted } from 'vue'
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
  // view | edit | focus | learn | roles (Umschalter in TextPageView)
  mode: { type: String, default: 'view' },
  // Echtzeit: { ydoc, provider, user, generation } oder null
  collab: { type: Object, default: null },
})
const emit = defineEmits(['change'])

const skriptStore = useSkriptStore()
const editor = ref(null)
const roleInfoModal = ref(null)
const orgMembers = ref([])
const tocEntries = ref([])

const mode = computed(() => props.mode)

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
