<template>
  <!-- Preisklasse anlegen/bearbeiten: Bezeichnung, optionaler Preis, Farbe (Rand der Plätze) -->
  <AppModal
    ref="modal"
    class="ticket-price-class-modal"
    :title="priceClass ? 'Preisklasse bearbeiten' : 'Neue Preisklasse'"
    :menu="priceClass ? [{ label: 'Preisklasse löschen', onClick: remove, danger: true }] : []"
    @close="close"
  >
    <form id="ticket-price-class-form" class="modalform" @submit.prevent="submit">
      <label class="field field--4">
        Bezeichnung *
        <input v-model.trim="form.title" type="text" maxlength="100" required placeholder="z.B. Parkett, Loge, Ermäßigt" />
      </label>
      <label class="field field--2">
        Preis (€)
        <input v-model="form.price" type="text" inputmode="decimal" placeholder="optional" />
      </label>

      <fieldset class="field ticket-price-class-modal_colors">
        <legend>Farbe (Rand der Plätze im Sitzplan)</legend>
        <div class="ticket-price-class-modal_swatches">
          <label
            v-for="color in PRICE_CLASS_COLORS"
            :key="color.key"
            class="ticket-price-class-modal_color"
            :title="color.label"
          >
            <input v-model="form.color" type="radio" name="price-class-color" :value="color.key" :aria-label="color.label" />
            <span class="price-class-dot" :class="`has-class-${color.key}`" aria-hidden="true" />
          </label>
        </div>
      </fieldset>

      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </form>

    <template #actions>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton type="submit" form="ticket-price-class-form" variant="primary" :disabled="saving || !form.title">
        {{ saving ? 'Speichern…' : 'Speichern' }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref } from 'vue'
import { useTicketsStore } from '@stores/tickets'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import { PRICE_CLASS_COLORS } from '@utils/priceClasses'
import { confirmDialog } from '@utils/confirm'

const props = defineProps({
  eventId: { type: Number, required: true },
})

// saved/deleted liefern die aktuelle Liste ({ priceClasses, … }); deleted zusätzlich die id
const emit = defineEmits(['saved', 'deleted'])
const store = useTicketsStore()

const modal = ref(null)
const priceClass = ref(null)
const form = ref({})
const saving = ref(false)
const error = ref(null)

function open(existing = null, usedColors = []) {
  priceClass.value = existing
  error.value = null
  const freeColor = PRICE_CLASS_COLORS.find(color => !usedColors.includes(color.key))?.key ?? 'blue'
  form.value = {
    title: existing?.Title ?? '',
    price: existing?.Price !== null && existing?.Price !== undefined ? String(existing.Price).replace('.', ',') : '',
    color: existing?.Color ?? freeColor,
  }
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

async function submit() {
  saving.value = true
  error.value = null
  try {
    const result = await store.savePriceClass(props.eventId, priceClass.value?.ID ?? null, {
      title: form.value.title,
      price: form.value.price.trim() === '' ? null : form.value.price.trim(),
      color: form.value.color,
    })
    emit('saved', result)
    close()
  } catch (e) {
    error.value = e.message
  } finally {
    saving.value = false
  }
}

async function remove() {
  if (!await confirmDialog({ title: `Preisklasse „${priceClass.value.Title}“ löschen?`, text: `Die Plätze verlieren ihre Klasse, schon gebuchte Tickets bleiben, wie sie sind.`, confirmLabel: 'Löschen', danger: true })) return
  try {
    const result = await store.deletePriceClass(priceClass.value.ID)
    emit('deleted', { ...result, id: priceClass.value.ID })
    close()
  } catch (e) {
    error.value = e.message
  }
}

defineExpose({ open, close })
</script>
