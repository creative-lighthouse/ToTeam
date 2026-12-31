<template>
  <div class="script-roles-view">
    <form class="script-roles-view_new" @submit.prevent="addRole">
      <input
        v-model="newRoleTitle"
        type="text"
        class="input"
        placeholder="Neue Rolle, z.B. Hamlet"
      />
      <input
        v-model="newRoleDescription"
        type="text"
        class="input"
        placeholder="Kurze Beschreibung (optional)"
      />
      <AppButton type="submit" variant="primary" size="small" :disabled="!newRoleTitle.trim() || saving">
        + Hinzufügen
      </AppButton>
    </form>

    <div v-if="error" class="script-roles-view_error">{{ error }}</div>

    <div v-if="!roles.length" class="script-roles-view_empty">
      Dieses Skript hat noch keine Rollen.
    </div>

    <div v-else class="script-roles-view_list">
      <AppDisclosure v-for="role in roles" :key="role.ID" class="script-roles-view_role">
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
import AppButton from '@components/ui/AppButton.vue'
import AppDisclosure from '@components/ui/AppDisclosure.vue'
import AppLinkifiedText from '@components/ui/AppLinkifiedText.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import ScriptRoleEditModal from '@components/skript/ScriptRoleEditModal.vue'
import ScriptRoleEventCasting from '@components/skript/ScriptRoleEventCasting.vue'
import { confirmDialog } from '@utils/confirm'


const props = defineProps({
  // Skript-Seite (Text-Totem); Rollen unter TypeData.Roles. Ein Zeitablauf gibt
  // hier das zugeordnete Skript samt dessen Rollen herein (TextTimelinePage).
  script: { type: Object, default: null },
})
// Rolle angelegt, geändert oder gelöscht — wer sonst davon abhängt, lädt nach
const emit = defineEmits(['changed'])

const roles = computed(() => props.script?.TypeData?.Roles || [])

// Besetzt wird nur über die Rollenverteilung der Events — hier zählen alle, die
// heute oder später für die Rolle eingeteilt sind
function castLabel(role) {
  const count = role.Members?.length || 0
  if (!count) return role.EventCasting?.length ? 'aktuell nicht besetzt' : 'nicht besetzt'
  return count === 1 ? `besetzt: ${role.Members[0].Name}` : `${count} Personen besetzt`
}
const store = useSkriptStore()

const saving = ref(false)
const error = ref(null)
const newRoleTitle = ref('')
const newRoleDescription = ref('')
const editModal = ref(null)

async function addRole() {
  if (!newRoleTitle.value.trim() || !props.script) return
  saving.value = true
  error.value = null
  try {
    const response = await store.createRole(props.script.ID, {
      Title: newRoleTitle.value.trim(),
      Description: newRoleDescription.value.trim(),
    })
    if (response.success) {
      newRoleTitle.value = ''
      newRoleDescription.value = ''
      emit('changed')
    } else {
      error.value = response.error || 'Fehler beim Anlegen der Rolle.'
    }
  } finally {
    saving.value = false
  }
}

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
