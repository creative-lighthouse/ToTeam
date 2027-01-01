<template>
  <div class="script-roles-view">
    <AppSearchBar
      v-model="search"
      class="app-search-bar--framed"
      placeholder="Rollen durchsuchen…"
      :create-label="canManageRoles ? 'Rolle anlegen' : ''"
      @create="editModal?.openNew(script.ID)"
    />

    <div v-if="error" class="script-roles-view_error">{{ error }}</div>

    <div v-if="!roles.length" class="script-roles-view_empty">
      Dieses Skript hat noch keine Rollen.
    </div>
    <div v-else-if="!shownRoles.length" class="script-roles-view_empty">
      Keine Rolle passt zu „{{ search.trim() }}“.
    </div>

    <div v-else class="script-roles-view_list">
      <AppDisclosure v-for="role in shownRoles" :key="role.ID" class="script-roles-view_role">
        <template #title><span class="script-roles-view_role-title">{{ role.Title }}</span></template>
        <template #summary>
          <span v-if="role.Description" class="script-roles-view_role-description">{{ role.Description }}</span>
          <span class="script-roles-view_role-count">{{ castLabel(role) }}</span>
        </template>

        <!-- Anzeigemodus: schneller Überblick, Bearbeitung erfolgt über den Edit-Button im Modal -->
        <div class="script-roles-view_role-body">
          <div class="script-roles-view_role-actions">
            <AppIconButton
              variant="primary"
              aria-label="Rolle bearbeiten"
              title="Bearbeiten"
              @click="editModal?.open(role)"
            >
              <PencilIcon aria-hidden="true" />
            </AppIconButton>
            <AppIconButton
              variant="danger"
              aria-label="Rolle löschen"
              title="Rolle löschen"
              @click="removeRole(role)"
            >
              <Trash2Icon aria-hidden="true" />
            </AppIconButton>
          </div>

          <p class="script-roles-view_role-description-full">
            <AppLinkifiedText :text="role.Description || 'Keine Beschreibung.'" />
          </p>

          <ScriptRoleEventCasting :role="role" />
        </div>
      </AppDisclosure>
    </div>

    <ScriptRoleEditModal ref="editModal" @saved="$emit('changed')" />
  </div>
</template>

<script setup>
import { PencilIcon, Trash2Icon } from '@lucide/vue'
import { ref, computed } from 'vue'
import { useSkriptStore } from '@stores/skript'
import AppSearchBar from '@components/ui/AppSearchBar.vue'
import AppDisclosure from '@components/ui/AppDisclosure.vue'
import AppLinkifiedText from '@components/ui/AppLinkifiedText.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import ScriptRoleEditModal from '@components/skript/ScriptRoleEditModal.vue'
import ScriptRoleEventCasting from '@components/skript/ScriptRoleEventCasting.vue'
import { confirmDialog } from '@utils/confirm'
import { matchesRoleSearch } from '@utils/roleSearch'


const props = defineProps({
  // Skript-Seite (Notizen-Totem); Rollen unter TypeData.Roles. Ein Zeitablauf gibt
  // hier das zugeordnete Skript samt dessen Rollen herein (TextTimelinePage).
  script: { type: Object, default: null },
})
// Rolle angelegt, geändert oder gelöscht — wer sonst davon abhängt, lädt nach
const emit = defineEmits(['changed'])

const roles = computed(() => props.script?.TypeData?.Roles || [])
const canManageRoles = computed(() => !!props.script?.TypeData?.CanManageRoles)

// Suche über Name, Beschreibung und Besetzung
const search = ref('')
const shownRoles = computed(() => roles.value.filter(role => matchesRoleSearch(search.value, role.Title, role)))

// Besetzt wird nur über die Rollenverteilung der Events — hier zählen alle, die
// heute oder später für die Rolle eingeteilt sind
function castLabel(role) {
  const count = role.Members?.length || 0
  if (!count) return role.EventCasting?.length ? 'aktuell nicht besetzt' : 'nicht besetzt'
  return count === 1 ? `besetzt: ${role.Members[0].Name}` : `${count} Personen besetzt`
}
const store = useSkriptStore()

const error = ref(null)
const editModal = ref(null)

async function removeRole(role) {
  if (!await confirmDialog({ title: `Rolle „${role.Title}“ wirklich löschen?`, confirmLabel: 'Löschen', danger: true })) return
  const response = await store.deleteRole(role.ID)
  if (response.success) {
    emit('changed')
  } else {
    error.value = response.error || 'Fehler beim Löschen der Rolle.'
  }
}
</script>
