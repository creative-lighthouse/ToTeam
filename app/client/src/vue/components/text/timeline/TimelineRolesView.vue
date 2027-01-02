<template>
  <div class="script-roles-view timeline-roles-view">
    <div class="timeline-roles-view_script">
      <span v-if="script" class="timeline-roles-view_script-name">
        <DramaIcon :size="15" aria-hidden="true" />
        Rollen aus
        <router-link v-if="script.Hash" :to="{ name: 'NotesPage', params: { hash: script.Hash } }">{{ script.Title }}</router-link>
        <strong v-else>{{ script.Title }}</strong>
      </span>
      <span v-else class="timeline-roles-view_script-name">
        <DramaIcon :size="15" aria-hidden="true" />
        Eigene Charaktere — kein Skript zugeordnet
      </span>
      <AppButton v-if="editable" size="small" variant="secondary" @click="$emit('link-script')">
        {{ script ? 'Skript ändern' : 'Skript zuordnen' }}
      </AppButton>
    </div>

    <AppSearchBar
      v-model="search"
      class="app-search-bar--framed"
      :placeholder="script ? 'Rollen durchsuchen…' : 'Charaktere durchsuchen…'"
      :create-label="canAdd ? (script ? 'Rolle anlegen' : 'Charakter anlegen') : ''"
      @create="add"
    />

    <div v-if="error" class="script-roles-view_error">{{ error }}</div>

    <div v-if="!entries.length" class="script-roles-view_empty">
      {{ script ? `„${script.Title}“ hat noch keine Rollen.` : 'Dieser Zeitablauf hat noch keine Charaktere.' }}
    </div>
    <div v-else-if="!shownEntries.length" class="script-roles-view_empty">
      Nichts passt zu „{{ search.trim() }}“.
    </div>

    <div v-else class="script-roles-view_list">
      <AppDisclosure
        v-for="entry in shownEntries"
        :key="entry.character.id"
        class="script-roles-view_role"
        :class="`timeline-color--${entry.character.color}`"
      >
        <template #title>
          <span class="timeline-roles-view_dot" aria-hidden="true" />
          <span class="script-roles-view_role-title">{{ entry.character.title || 'Ohne Namen' }}</span>
        </template>
        <template #summary>
          <span v-if="entry.role?.Description" class="script-roles-view_role-description">{{ entry.role.Description }}</span>
          <span class="script-roles-view_role-count">{{ summary(entry) }}</span>
        </template>

        <div class="script-roles-view_role-body">
          <div v-if="canChange(entry)" class="script-roles-view_role-actions">
            <AppIconButton
              variant="primary"
              :aria-label="`${entry.character.title || 'Eintrag'} bearbeiten`"
              title="Bearbeiten"
              @click="edit(entry)"
            >
              <PencilIcon aria-hidden="true" />
            </AppIconButton>
            <!-- Rolle eines Skripts: der Stift ändert die Rolle dort — Farbe und Strich
                 ihres Verlaufs gehören zum Zeitablauf und haben ihren eigenen Knopf -->
            <AppIconButton
              v-if="entry.role && editable"
              variant="neutral"
              :aria-label="`Verlauf von ${entry.character.title || 'Eintrag'} gestalten`"
              title="Farbe und Strich des Verlaufs"
              @click="$emit('edit-character', entry.character)"
            >
              <PaletteIcon aria-hidden="true" />
            </AppIconButton>
            <AppIconButton
              variant="danger"
              :aria-label="`${entry.character.title || 'Eintrag'} löschen`"
              :title="entry.role ? 'Rolle löschen' : 'Charakter löschen'"
              @click="remove(entry)"
            >
              <Trash2Icon aria-hidden="true" />
            </AppIconButton>
          </div>

          <p class="script-roles-view_role-description-full">
            <AppLinkifiedText :text="entry.role ? (entry.role.Description || 'Keine Beschreibung.') : wayText(entry.character)" />
          </p>

          <p v-if="script && !entry.role" class="timeline-roles-view_own">
            Eigener Charakter — steht nicht im Skript.
          </p>

          <ScriptRoleEventCasting v-if="entry.role" :role="entry.role" />
        </div>
      </AppDisclosure>
    </div>

    <ScriptRoleEditModal ref="editModal" @saved="$emit('changed')" />
  </div>
</template>

<script setup>
import { ref, computed } from 'vue'
import { PencilIcon, Trash2Icon, DramaIcon, PaletteIcon } from '@lucide/vue'
import { useSkriptStore } from '@stores/skript'
import AppButton from '@components/ui/AppButton.vue'
import AppDisclosure from '@components/ui/AppDisclosure.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import AppLinkifiedText from '@components/ui/AppLinkifiedText.vue'
import AppSearchBar from '@components/ui/AppSearchBar.vue'
import ScriptRoleEditModal from '@components/skript/ScriptRoleEditModal.vue'
import ScriptRoleEventCasting from '@components/skript/ScriptRoleEventCasting.vue'
import { confirmDialog } from '@utils/confirm'
import { formatTimelineTime } from '@utils/timelineModel'
import { matchesRoleSearch } from '@utils/roleSearch'

/**
 * Die Rollen eines Zeitablaufs — das sind seine Charaktere. Gehört zur Seite
 * ein Skript, sind sie dessen Rollen: dann stehen hier Beschreibung und
 * Besetzung wie auf der Skript-Seite (dieselben Klassen und Bausteine, siehe
 * scss/components/skript/script-roles.scss), Anlegen und Löschen gehen ins
 * Skript. Ohne Skript ist es die Liste der eigenen Charaktere.
 */
const props = defineProps({
  // Zeitablauf-Seite (TypeData.Script, TypeData.Roles)
  page: { type: Object, required: true },
  // Charaktere und Ebenen des Ablaufs (aktueller Stand in der Komponente)
  characters: { type: Array, default: () => [] },
  layers: { type: Array, default: () => [] },
  editable: { type: Boolean, default: false },
})
const emit = defineEmits(['changed', 'link-script', 'add-character', 'edit-character', 'remove-character'])

const store = useSkriptStore()
const editModal = ref(null)
const error = ref(null)
const search = ref('')

const script = computed(() => props.page.TypeData?.Script ?? null)
const canManageRoles = computed(() => !!props.page.TypeData?.CanManageRoles)
const canAdd = computed(() => (script.value ? canManageRoles.value : props.editable))

/** Charakter samt Rolle des Skripts, sofern er eine ist */
const entries = computed(() => {
  const roles = Object.fromEntries((props.page.TypeData?.Roles ?? []).map(role => [role.ID, role]))
  return props.characters.map(character => ({ character, role: character.roleId ? roles[character.roleId] ?? null : null }))
})

// Suche über Name, Beschreibung und Besetzung
const shownEntries = computed(() => entries.value.filter(entry => matchesRoleSearch(search.value, entry.character.title, entry.role)))

function canChange(entry) {
  return entry.role ? canManageRoles.value : props.editable
}

// Besetzt wird nur über die Rollenverteilung der Events (wie in ScriptRolesView)
function castLabel(role) {
  const count = role.Members?.length || 0
  if (!count) return role.EventCasting?.length ? 'aktuell nicht besetzt' : 'nicht besetzt'
  return count === 1 ? `besetzt: ${role.Members[0].Name}` : `${count} Personen besetzt`
}

function summary(entry) {
  if (entry.role) return castLabel(entry.role)
  const count = entry.character.tracks?.length || 0
  return count ? (count === 1 ? '1 Verlauf' : `${count} Verläufe`) : 'Kein Verlauf'
}

/** Die Wege eines Charakters als Text, je Verlauf eine Zeile: "0:00 Eingang · 1:30 Labor" */
function wayText(character) {
  if (!character.tracks?.length) return 'Noch kein Verlauf eingetragen.'
  const layers = Object.fromEntries(props.layers.map(layer => [layer.id, layer.title]))
  return character.tracks
    .map(track => track.waypoints
      .map(waypoint => `${formatTimelineTime(waypoint.time)} ${layers[waypoint.layerId] || 'Ohne Namen'}${waypoint.area && waypoint.label ? ` (${waypoint.label})` : ''}`)
      .join(' · '))
    .join('\n')
}

/** „+ Neu“: mit Skript eine Rolle des Skripts, sonst ein eigener Charakter (Dialog der Seite) */
function add() {
  if (script.value) editModal.value?.openNew(script.value.ID)
  else emit('add-character')
}

function edit(entry) {
  if (entry.role) editModal.value?.open(entry.role)
  else emit('edit-character', entry.character)
}

async function remove(entry) {
  const name = entry.character.title || 'Ohne Namen'
  if (!entry.role) {
    emit('remove-character', entry.character)
    return
  }
  const ok = await confirmDialog({
    title: `Rolle „${name}“ wirklich löschen?`,
    text: 'Sie verschwindet aus dem Skript und aus diesem Zeitablauf.',
    confirmLabel: 'Löschen',
    danger: true,
  })
  if (!ok) return
  const response = await store.deleteRole(entry.role.ID)
  if (response.success) emit('changed')
  else error.value = response.error || 'Fehler beim Löschen der Rolle.'
}
</script>
