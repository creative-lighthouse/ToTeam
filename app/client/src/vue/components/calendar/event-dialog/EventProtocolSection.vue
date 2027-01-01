<template>
  <!-- Protokolle des Termins (Notizen-Totem): öffnen oder neu anlegen -->
  <div v-if="visible" class="protocol-section">
    <div class="section-feature-header">
      <h3 class="event-protocol_title">Protokoll</h3>
      <AppIconButton
        v-if="organizations.length"
        ref="addButton"
        variant="primary"
        aria-label="Protokoll hinzufügen"
        title="Protokoll hinzufügen"
        :disabled="creating"
        @click="add"
      >
        <PlusIcon :size="18" />
      </AppIconButton>
    </div>

    <ul v-if="protocols.length" class="protocol-list">
      <li v-for="protocol in protocols" :key="protocol.ID">
        <router-link :to="`/notes/${protocol.Hash}`" class="protocol-list_item">
          <NotebookPenIcon :size="16" />
          <span class="protocol-list_title">{{ protocol.Title }}</span>
          <span v-if="protocol.PresentCount" class="protocol-list_meta">{{ protocol.PresentCount }} anwesend</span>
        </router-link>
      </li>
    </ul>
    <p v-else class="event-section-empty">Noch kein Protokoll.</p>

    <ContextMenu ref="orgMenu" />
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { PlusIcon, NotebookPenIcon } from '@lucide/vue'
import { useAuthStore } from '@stores/auth'
import { useTextStore } from '@stores/text'
import AppIconButton from '@components/ui/AppIconButton.vue'
import ContextMenu from '@components/ui/ContextMenu.vue'
import { toast } from '@utils/toast'

const props = defineProps({
  event: { type: Object, required: true },
})

const authStore = useAuthStore()
const textStore = useTextStore()
const router = useRouter()

const protocols = ref([])
const organizations = ref([])
const loaded = ref(false)
const creating = ref(false)
const addButton = ref(null)
const orgMenu = ref(null)

// Nur mit Notizen-Totem und eingeschaltetem "Protokoll" am Termin (wie Mahlzeiten/Tagesordnung);
// ohne Protokoll und ohne Recht zum Anlegen bleibt der Abschnitt ebenfalls weg
const enabled = computed(() => authStore.hasTotem('notes') && props.event.EnableProtocol !== false)
const visible = computed(() => enabled.value && loaded.value && (protocols.value.length || organizations.value.length))

async function load() {
  try {
    const response = await textStore.fetchAppointmentProtocols(props.event.ID)
    protocols.value = response.protocols || []
    organizations.value = response.organizations || []
  } catch {
    protocols.value = []
    organizations.value = []
  } finally {
    loaded.value = true
  }
}

async function create(organizationId) {
  creating.value = true
  try {
    const response = await textStore.createAppointmentProtocol(props.event.ID, organizationId)
    if (!response?.success) {
      toast.error('Fehler', { text: (response?.error || 'Protokoll konnte nicht angelegt werden.') })
      return
    }
    router.push({ path: `/notes/${response.data.page.Hash}`, query: { edit: '1' } })
  } finally {
    creating.value = false
  }
}

// Bei mehreren Organisationen am Termin zuerst wählen, in welcher das Protokoll liegt
function add(event) {
  if (organizations.value.length === 1) {
    create(organizations.value[0].ID)
    return
  }
  orgMenu.value?.open({ anchor: event.currentTarget }, organizations.value.map(org => ({
    label: `Protokoll in „${org.Title}“`,
    onClick: () => create(org.ID),
  })))
}

onMounted(() => {
  if (enabled.value) load()
})
</script>
