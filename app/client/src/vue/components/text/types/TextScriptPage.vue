<template>
  <div class="text-script-page" :class="{ 'text-script-page--no-timecodes': !showTimecodes || mode === 'learn' }">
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

    <!-- Zeitmarken: ein-/ausblenden, von Hand einfügen, im Takt setzen -->
    <div v-if="mode !== 'roles' && mode !== 'learn' && (mode === 'edit' || hasTimecodes)" class="script-timing no-print">
      <button
        type="button"
        class="script-timing_toggle"
        role="switch"
        :aria-checked="showTimecodes"
        @click="showTimecodes = !showTimecodes"
      >
        <component :is="showTimecodes ? EyeIcon : EyeOffIcon" :size="15" aria-hidden="true" />
        Zeitmarken
      </button>
      <template v-if="canEditNow">
        <AppButton size="small" variant="secondary" title="Oder im Text [1:30] tippen" @mousedown.prevent @click="insertTimecode">
          <TimerIcon :size="15" aria-hidden="true" /> Zeitmarke
        </AppButton>
        <AppButton
          v-if="timelines.length"
          size="small"
          :variant="timing ? 'primary' : 'secondary'"
          title="Zeitmarken setzen, während die Musik des Zeitablaufs läuft"
          @click="timing = !timing"
        >
          <PlayIcon :size="15" aria-hidden="true" /> Takten
        </AppButton>
      </template>
    </div>

    <ScriptRolesView v-if="mode === 'roles'" :script="page" />

    <div v-show="mode !== 'roles'" class="skript-detail_layout">
      <ScriptTocSidebar class="skript-detail_toc no-print" :entries="tocEntries" />
      <div class="skript-detail_main" @click="onEditorClick">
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

    <ScriptTimingBar v-if="timing && canEditNow" :timelines="timelines" @mark="setMark" @close="timing = false" />

    <ScriptRoleInfoModal ref="roleInfoModal" />
    <ScriptTimecodeModal ref="timecodeModal" :runs="maxRuns" @save="saveTimecode" @remove="removeTimecode" />
  </div>
</template>

<script setup>
import { ChartGanttIcon, EyeIcon, EyeOffIcon, TimerIcon, PlayIcon } from '@lucide/vue'
import { ref, reactive, computed, provide, watch, onMounted } from 'vue'
import AppButton from '@components/ui/AppButton.vue'
import ScriptTimingBar from '@components/skript/ScriptTimingBar.vue'
import ScriptTimecodeModal from '@components/skript/ScriptTimecodeModal.vue'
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
 *
 * Zeitmarken (`timecode`, klein und blass im Text): der Text ab einer Marke gilt
 * im Rollen-Player des Zeitablaufs zu ihrer Zeit. Eingefügt per Knopf, durch
 * Tippen von `[1:30]` oder im Takt (ScriptTimingBar: die Uhr des Zeitablaufs
 * läuft mit Musik, Alt+M setzt die Marke am Cursor); ein Klick auf eine Marke
 * ändert sie. Ausblenden merkt sich das Gerät, im Lernmodus und Druck sind sie weg.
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

// ── Zeitmarken ────────────────────────────────────────────────────────
const TIMECODES_KEY = 'toteam_script_timecodes'
const showTimecodes = ref(localStorage.getItem(TIMECODES_KEY) !== '0')
watch(showTimecodes, value => localStorage.setItem(TIMECODES_KEY, value ? '1' : '0'))
const timing = ref(false)
const timecodeModal = ref(null)
const hasTimecodes = ref(false)
const canEditNow = computed(() => !!props.page.CanEdit && props.mode === 'edit')
// Zeitabläufe, denen dieses Skript zugeordnet ist (mit Dauer, Durchläufen und Musik)
const timelines = computed(() => props.page.TypeData?.Timelines ?? [])
const maxRuns = computed(() => Math.max(0, ...timelines.value.map(entry => entry.Runs ?? 0)))

function tiptap() {
  return editor.value?.editor ?? null
}

/** Marke am Cursor einfügen (aus dem Takten oder dem Dialog) */
function insertAt(attrs) {
  showTimecodes.value = true
  tiptap()?.chain().focus().insertContent({ type: 'timecode', attrs }).run()
}

function setMark({ time, run }) {
  insertAt({ time, run })
}

function insertTimecode() {
  timecodeModal.value?.open({ run: 0 }, null)
}

/** Klick auf eine Marke im Bearbeiten-Modus: Zeit und Durchlauf ändern */
function onEditorClick(event) {
  const element = event.target.closest?.('.text-timecode')
  const view = tiptap()?.view
  if (!element || !view || !canEditNow.value) return
  let pos = view.posAtDOM(element, 0)
  if (view.state.doc.nodeAt(pos)?.type.name !== 'timecode') pos -= 1
  const node = pos >= 0 ? view.state.doc.nodeAt(pos) : null
  if (node?.type.name !== 'timecode') return
  timecodeModal.value?.open({ time: node.attrs.time, run: node.attrs.run }, pos)
}

function saveTimecode(attrs, pos) {
  const view = tiptap()?.view
  if (pos === null) {
    insertAt(attrs)
    return
  }
  if (view?.state.doc.nodeAt(pos)?.type.name !== 'timecode') return
  view.dispatch(view.state.tr.setNodeMarkup(pos, null, attrs))
}

function removeTimecode(pos) {
  const view = tiptap()?.view
  if (pos === null || view?.state.doc.nodeAt(pos)?.type.name !== 'timecode') return
  view.dispatch(view.state.tr.delete(pos, pos + 1))
}

function refreshToc(tiptap) {
  tocEntries.value = tiptap ? scriptTocEntries(tiptap.state.doc) : []
  let found = false
  tiptap?.state.doc.descendants((node) => {
    if (node.type.name === 'timecode') found = true
    return !found
  })
  hasTimecodes.value = found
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
