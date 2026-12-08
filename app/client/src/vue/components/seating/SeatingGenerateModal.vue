<template>
  <!--
    Sitze in einem Rutsch anlegen oder nummerieren:
    - block:  aus dem gewählten Sitz Reihen × Plätze erzeugen
    - table:  Stühle rund um den gewählten Tisch stellen
    - number: ausgewählte Sitze der Reihe nach nummerieren
    Meldet nur die Einstellungen (`apply`); erzeugt wird in views/SeatingPlan.vue.
  -->
  <AppModal ref="modal" class="seating-generate-modal" :title="TITLES[mode]" @close="close">
    <form id="seating-generate-form" class="modalform" @submit.prevent="submit">
      <template v-if="mode === 'block'">
        <label class="field field--3">
          Reihen
          <input v-model.number="form.rows" type="number" min="1" max="60" required />
        </label>
        <label class="field field--3">
          Plätze pro Reihe
          <input v-model.number="form.perRow" type="number" min="1" max="100" required />
        </label>
        <label class="field field--3">
          Erste Reihe
          <input v-model="form.startRow" type="text" maxlength="40" placeholder="z.B. A oder 1" />
        </label>
        <label class="field field--3">
          Erste Platznummer
          <input v-model.number="form.startNumber" type="number" min="0" max="9999" />
        </label>
        <label class="field field--3">
          Abstand zwischen Plätzen (px)
          <input v-model.number="form.gapX" type="number" min="0" max="400" step="5" />
        </label>
        <label class="field field--3">
          Abstand zwischen Reihen (px)
          <input v-model.number="form.gapY" type="number" min="0" max="400" step="5" />
        </label>
        <label class="field seating-generate-modal_check">
          <input v-model="form.rightToLeft" type="checkbox" />
          Von rechts nach links nummerieren (aus Sicht der Bühne)
        </label>
        <p class="seating-generate-modal_hint">
          Der gewählte Sitz wird zum ersten Platz der ersten Reihe. Weitere Reihen entstehen hinter ihm
          (auf der Seite der Lehne), die Reihen werden fortlaufend benannt (A, B, C … bzw. 1, 2, 3 …).
          Insgesamt {{ total }} {{ total === 1 ? 'Platz' : 'Plätze' }}.
        </p>
      </template>

      <template v-else-if="mode === 'table'">
        <label class="field field--3">
          Anzahl Stühle
          <input v-model.number="form.count" type="number" min="1" max="40" required />
        </label>
        <label class="field field--3">
          Form
          <select v-model="form.shape">
            <option value="square">Eckig</option>
            <option value="round">Rund</option>
          </select>
        </label>
        <label class="field field--3">
          Abstand zum Tisch (px)
          <input v-model.number="form.gap" type="number" min="0" max="200" step="2" />
        </label>
        <label class="field field--3">
          Reihe / Gruppe
          <input v-model="form.row" type="text" maxlength="40" placeholder="z.B. Tisch 4" />
        </label>
        <label class="field seating-generate-modal_check">
          <input v-model="form.replace" type="checkbox" />
          Vorhandene Stühle direkt am Tisch vorher entfernen
        </label>
      </template>

      <template v-else>
        <label class="field field--3">
          Reihe
          <input v-model="form.row" type="text" maxlength="40" placeholder="leer lassen = unverändert" />
        </label>
        <label class="field field--3">
          Erste Platznummer
          <input v-model.number="form.startNumber" type="number" min="0" max="9999" />
        </label>
        <label class="field seating-generate-modal_check">
          <input v-model="form.rightToLeft" type="checkbox" />
          Von rechts nach links (aus Sicht der Bühne)
        </label>
      </template>
    </form>

    <template #actions>
      <AppButton variant="secondary" @click="close">Abbrechen</AppButton>
      <AppButton type="submit" form="seating-generate-form" variant="primary">{{ ACTIONS[mode] }}</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'

const emit = defineEmits(['apply'])

const TITLES = { block: 'Sitzblock erzeugen', table: 'Stühle rund um den Tisch', number: 'Sitze nummerieren' }
const ACTIONS = { block: 'Erzeugen', table: 'Stühle stellen', number: 'Nummerieren' }

const modal = ref(null)
const mode = ref('block')
const form = ref({})

const total = computed(() => Math.max(0, (form.value.rows || 0) * (form.value.perRow || 0)))

/** @param {'block'|'table'|'number'} nextMode  @param {object} preset Vorbelegung aus dem gewählten Element */
function open(nextMode, preset = {}) {
  mode.value = nextMode
  form.value = {
    rows: 3,
    perRow: 10,
    startRow: preset.row || 'A',
    startNumber: 1,
    gapX: 10,
    gapY: 30,
    rightToLeft: false,
    count: preset.shape === 'rect' ? 6 : 8,
    shape: 'square',
    gap: 8,
    row: preset.row ?? '',
    replace: true,
  }
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

function submit() {
  emit('apply', { mode: mode.value, ...form.value })
  close()
}

defineExpose({ open, close })
</script>
