<template>
  <AppModal ref="modal" class="timeline-script-modal" title="Skript zuordnen" @close="done">
    <div class="modalform">
      <p class="timeline-script-modal_hint">
        Die Rollen des Skripts sind die Charaktere dieses Zeitablaufs: neue Rollen kommen dazu, umbenannte
        heißen mit. Eigene Charaktere bleiben, wie sie sind. Zur Auswahl stehen die Skripte aus demselben
        Notizbuch.
      </p>

      <AppState v-if="!scripts.length" kind="empty">
        In diesem Notizbuch liegt kein Skript.
      </AppState>
      <div v-else class="field">
        <label for="timeline-script">Skript</label>
        <select id="timeline-script" v-model="selected" @change="saver.schedule()">
          <option :value="0">Kein Skript</option>
          <option v-for="script in scripts" :key="script.ID" :value="script.ID">{{ script.Title }}</option>
        </select>
      </div>

      <p v-if="selected && adopted" class="timeline-script-modal_hint">
        Gleichnamige Charaktere übernehmen ihre Rolle, statt doppelt zu erscheinen.
      </p>
    </div>

    <template #actions>
      <AppSaveState :state="saver.state.value" :error="saver.error.value" />
      <AppButton variant="primary" @click="done">Fertig</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import AppState from '@components/ui/AppState.vue'
import AppSaveState from '@components/ui/AppSaveState.vue'
import { useTextStore } from '@stores/text'
import { useDirectSave } from '@utils/useDirectSave'

/**
 * Welches Skript zu diesem Zeitablauf gehört. Die Zuordnung hängt an der Seite
 * (nicht am Inhalt) und wird direkt gespeichert; die Antwort bringt die
 * abgeglichenen Charaktere mit (TimelineType::applyBody()).
 */
const props = defineProps({
  page: { type: Object, required: true },
})

const store = useTextStore()
const modal = ref(null)
const selected = ref(0)

const scripts = computed(() => props.page.TypeData?.Scripts ?? [])
const characters = computed(() => props.page.Content?.characters ?? [])
const adopted = computed(() => characters.value.some(character => !character.roleId))

const saver = useDirectSave(async () => {
  const response = await store.saveTimelineScript(props.page.ID, selected.value)
  if (!response.success) throw new Error(response.error || 'Speichern fehlgeschlagen.')
})

function open() {
  saver.reset()
  selected.value = props.page.TypeData?.Script?.ID ?? 0
  modal.value?.open()
}

async function done() {
  if (await saver.flush()) modal.value?.close()
}

defineExpose({ open })
</script>
