<!--
  Eingabedialog für utils/prompt.js (promptDialog). Wird einmal in App.vue
  eingebunden; der Fokus startet im Feld (Inhalt markiert), Enter übernimmt.
-->
<template>
  <AppModal
    ref="modal"
    class="app-prompt-modal"
    :title="request?.title || ''"
    @close="finish(null)"
  >
    <div ref="body" class="modalform">
      <AppTextField
        v-model="value"
        :label="request?.label || ''"
        :placeholder="request?.placeholder || undefined"
        :maxlength="request?.maxlength || null"
        :inputmode="request?.inputmode"
        :aria-describedby="request?.text ? hintId : undefined"
        autocomplete="off"
        @keydown.enter.prevent="finish(value)"
      />
      <p v-if="request?.text" :id="hintId" class="app-prompt-modal_text">{{ request.text }}</p>
    </div>

    <template #actions>
      <AppButton variant="secondary" @click="finish(null)">
        {{ request?.cancelLabel }}
      </AppButton>
      <AppButton variant="primary" @click="finish(value)">
        {{ request?.confirmLabel }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, shallowRef, watch, nextTick } from 'vue'
import { promptRequest } from '@utils/prompt'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import AppTextField from '@components/ui/AppTextField.vue'

const modal = ref(null)
const body = ref(null)
const value = ref('')
const hintId = `app-prompt-hint-${Math.random().toString(36).slice(2)}`
// Bleibt beim Schließen stehen, damit Titel und Feld während der Animation nicht verschwinden
const request = shallowRef(null)

watch(promptRequest, async next => {
  if (!next) return
  request.value = next
  value.value = String(next.value ?? '')
  modal.value?.open()
  await nextTick()
  const input = body.value?.querySelector('input')
  input?.focus()
  input?.select()
})

function finish(result) {
  const current = request.value
  if (!current || promptRequest.value !== current) return
  promptRequest.value = null
  modal.value?.close()
  current.resolve(result === null ? null : String(result))
}
</script>
