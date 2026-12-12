<template>
  <AppModal ref="modal" class="text-lock-modal" :title="hasLock ? 'Sperre ändern' : 'Seite sperren'" @close="close">
    <div class="modalform text-lock-modal_form">
      <p class="text-lock-modal_intro">
        Eine gesperrte Seite kann niemand bearbeiten — auch du nicht. Entsperren oder die Sperre ändern
        können danach nur die Person, die die Seite angelegt hat, und wer dazu berechtigt ist.
        Kommentieren geht weiterhin.
      </p>

      <fieldset class="field field--3 text-lock-modal_group">
        <legend>Sperren</legend>
        <label class="text-lock-modal_option">
          <input v-model="startMode" type="radio" value="now" />
          <span>{{ lockActive ? 'Ist gesperrt' : 'Sofort' }}</span>
        </label>
        <label class="text-lock-modal_option">
          <input v-model="startMode" type="radio" value="at" />
          <span>Zu einem Zeitpunkt</span>
        </label>
        <input v-if="startMode === 'at'" v-model="startAt" type="datetime-local" :min="minDate" aria-label="Sperren ab" />
      </fieldset>

      <fieldset class="field field--3 text-lock-modal_group">
        <legend>Entsperren</legend>
        <label class="text-lock-modal_option">
          <input v-model="endMode" type="radio" value="manual" />
          <span>Nur von Hand</span>
        </label>
        <label class="text-lock-modal_option">
          <input v-model="endMode" type="radio" value="at" />
          <span>Automatisch am</span>
        </label>
        <input
          v-if="endMode === 'at'"
          v-model="endAt"
          type="datetime-local"
          :min="startMode === 'at' && startAt ? startAt : minDate"
          aria-label="Entsperren am"
        />
      </fieldset>

      <p v-if="page?.Lock?.By" class="text-lock-modal_by">Zuletzt gesetzt von {{ page.Lock.By }}</p>
      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </div>

    <template #actions>
      <AppButton v-if="hasLock" variant="danger" :disabled="saving" @click="unlock">Sperre aufheben</AppButton>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton variant="primary" :disabled="saving || !valid" @click="save">
        {{ saving ? 'Speichern…' : hasLock ? 'Speichern' : 'Sperren' }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useTextStore } from '@stores/text'
import { toast } from '@utils/toast'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'

/**
 * Sperre einer Text-Seite setzen, ändern oder aufheben — sofort oder zu einem
 * Zeitpunkt, optional mit automatischem Entsperren (z. B. Drehbuch ab Drehbeginn).
 */
const store = useTextStore()
const modal = ref(null)
const page = ref(null)
const startMode = ref('now')
const startAt = ref('')
const endMode = ref('manual')
const endAt = ref('')
const saving = ref(false)
const error = ref(null)

const hasLock = computed(() => !!page.value?.Lock)
const lockActive = computed(() => !!page.value?.Lock?.Active)

const pad = n => String(n).padStart(2, '0')
/** Date → Wert für <input type="datetime-local"> (Ortszeit) */
function toLocalInput(date) {
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`
}
const minDate = computed(() => toLocalInput(new Date()))

const valid = computed(() => {
  if (startMode.value === 'at' && !startAt.value) return false
  if (endMode.value === 'at') {
    if (!endAt.value) return false
    const start = startMode.value === 'at' ? new Date(startAt.value) : new Date()
    if (new Date(endAt.value) <= start) return false
  }
  return true
})

function open(target) {
  page.value = target
  const lock = target.Lock
  startMode.value = lock && !lock.Active ? 'at' : 'now'
  startAt.value = lock && !lock.Active ? toLocalInput(new Date(lock.Start)) : ''
  endMode.value = lock?.End ? 'at' : 'manual'
  endAt.value = lock?.End ? toLocalInput(new Date(lock.End)) : ''
  error.value = null
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

async function save() {
  saving.value = true
  error.value = null
  try {
    const response = await store.lockPage(page.value.ID, {
      start: startMode.value === 'at' ? new Date(startAt.value).toISOString() : null,
      end: endMode.value === 'at' ? new Date(endAt.value).toISOString() : null,
    })
    if (!response.success) {
      error.value = response.error || 'Speichern fehlgeschlagen.'
      return
    }
    toast.success(response.data.page.Lock?.Active ? 'Seite gesperrt' : 'Sperre geplant')
    close()
  } finally {
    saving.value = false
  }
}

async function unlock() {
  saving.value = true
  error.value = null
  try {
    const response = await store.unlockPage(page.value.ID)
    if (!response.success) {
      error.value = response.error || 'Entsperren fehlgeschlagen.'
      return
    }
    toast.success('Sperre aufgehoben')
    close()
  } finally {
    saving.value = false
  }
}

defineExpose({ open })
</script>
