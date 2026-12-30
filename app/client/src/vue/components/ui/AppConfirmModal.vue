<!--
  Bestätigungsdialog für utils/confirm.js (confirmDialog). Wird einmal in App.vue
  eingebunden; Fokus startet auf "Abbrechen", damit Enter nichts Unbedachtes tut.
-->
<template>
  <AppModal
    ref="modal"
    class="app-confirm-modal"
    :class="{ 'app-confirm-modal--danger': request?.danger, 'app-confirm-modal--no-text': !paragraphs.length }"
    :title="request?.title || ''"
    @close="finish(false)"
  >
    <p v-for="(paragraph, i) in paragraphs" :key="i" class="app-confirm-modal_text">{{ paragraph }}</p>

    <template #actions>
      <AppButton ref="cancelButton" variant="secondary" @click="finish(false)">
        {{ request?.cancelLabel }}
      </AppButton>
      <AppButton :variant="request?.danger ? 'danger' : 'primary'" @click="finish(true)">
        {{ request?.confirmLabel }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, shallowRef, computed, watch, nextTick } from 'vue'
import { confirmRequest } from '@utils/confirm'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'

const modal = ref(null)
const cancelButton = ref(null)
// Der angezeigte Auftrag; bleibt beim Schließen stehen, damit der Text während der
// Schließ-Animation nicht verschwindet
const request = shallowRef(null)

const paragraphs = computed(() =>
  String(request.value?.text || '').split(/\n\s*\n/).map(p => p.trim()).filter(Boolean)
)

watch(confirmRequest, async next => {
  if (!next) return
  request.value = next
  modal.value?.open()
  await nextTick()
  const el = cancelButton.value?.$el ?? cancelButton.value
  el?.focus?.()
})

function finish(result) {
  const current = request.value
  if (!current || confirmRequest.value !== current) return
  confirmRequest.value = null
  modal.value?.close()
  current.resolve(result)
}
</script>
