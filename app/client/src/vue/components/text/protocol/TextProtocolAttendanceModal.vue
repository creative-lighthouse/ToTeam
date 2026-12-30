<template>
  <AppModal ref="modal" class="text-protocol-attendance-modal" title="Anwesenheit" @close="close">
    <p class="text-protocol-attendance-modal_hint">
      {{ presentRows.length }} von {{ rows.length }} anwesend.
      <template v-if="canEdit">
        Nicht mit dem Kalender verknüpft — Änderungen hier gelten nur für dieses Protokoll.
      </template>
    </p>

    <section v-for="group in groups" :key="group.key" class="text-protocol-attendance-modal_group">
      <h3 class="text-protocol-attendance-modal_title">
        <component :is="group.icon" :size="16" /> {{ group.label }} ({{ group.rows.length }})
      </h3>
      <p v-if="!group.rows.length" class="text-protocol-attendance-modal_empty">Niemand.</p>
      <ul v-else class="text-protocol-attendance-modal_list">
        <li v-for="person in group.rows" :key="person.MemberID" class="text-protocol-attendance-modal_person">
          <img v-if="person.Avatar" :src="person.Avatar" alt="" class="text-protocol-attendance-modal_avatar" />
          <span class="text-protocol-attendance-modal_name">
            {{ person.Name }}
            <small v-if="person.IsGuest">Gast</small>
          </span>
          <span
            v-if="person.RsvpType"
            class="text-protocol-assign_rsvp"
            :class="`text-protocol-assign_rsvp--${person.RsvpType}`"
            title="Antwort auf den Termin beim Übernehmen"
          >{{ RSVP_LABELS[person.RsvpType] }}</span>
          <div v-if="canEdit" class="text-protocol-attendance-modal_switch" role="group" :aria-label="`Anwesenheit ${person.Name}`">
            <button
              type="button"
              :class="{ 'is-active': person.Present }"
              :aria-pressed="person.Present"
              :disabled="busy === person.MemberID"
              @click="set(person, true)"
            ><CheckIcon :size="14" /> Anwesend</button>
            <button
              type="button"
              :class="{ 'is-active': !person.Present }"
              :aria-pressed="!person.Present"
              :disabled="busy === person.MemberID"
              @click="set(person, false)"
            ><XIcon :size="14" /> Abwesend</button>
          </div>
        </li>
      </ul>
    </section>

    <p v-if="error" class="app-modal_error">{{ error }}</p>

    <template #actions>
      <AppButton v-if="canEdit && page.TypeData?.Protocol?.Appointment" variant="secondary" :disabled="syncing" @click="sync">
        <RefreshCwIcon :size="14" /> Aus Zusagen übernehmen
      </AppButton>
      <AppButton variant="primary" @click="close">Fertig</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import { CheckIcon, XIcon, UserCheckIcon, UserXIcon, RefreshCwIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import { useSkriptStore } from '@stores/skript'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import { confirmDialog } from '@utils/confirm'

/**
 * Anwesenheit eines Protokolls: anwesende und abwesende Personen, für Bearbeiter
 * mit Umschalter je Person. Vor dem ersten "Aus Zusagen übernehmen" stehen alle
 * Mitglieder der Organisation als abwesend in der Liste.
 */
const props = defineProps({
  page: { type: Object, required: true },
})

const RSVP_LABELS = { Accept: 'zugesagt', Maybe: 'vielleicht', Decline: 'abgesagt' }

const store = useTextStore()
const skriptStore = useSkriptStore()
const modal = ref(null)
const busy = ref(null)
const syncing = ref(false)
const error = ref(null)
const orgMembers = ref([])

const canEdit = computed(() => !!props.page.CanEdit)

const rows = computed(() => {
  const list = [...(props.page.TypeData?.Protocol?.Attendees || [])]
  if (canEdit.value) {
    const known = new Set(list.map(r => r.MemberID))
    for (const m of orgMembers.value) {
      if (!known.has(m.ID)) list.push({ MemberID: m.ID, Name: m.Name, Avatar: m.Avatar, Present: false, RsvpType: null })
    }
  }
  return list.sort((a, b) => a.Name.localeCompare(b.Name, 'de'))
})
const presentRows = computed(() => rows.value.filter(r => r.Present))

const groups = computed(() => [
  { key: 'present', label: 'Anwesend', icon: UserCheckIcon, rows: presentRows.value },
  { key: 'absent', label: 'Abwesend', icon: UserXIcon, rows: rows.value.filter(r => !r.Present) },
])

async function set(person, present) {
  if (person.Present === present) return
  busy.value = person.MemberID
  error.value = null
  try {
    const response = await store.setAttendee(props.page.ID, person.MemberID, present)
    if (!response?.success) error.value = response?.error || 'Speichern fehlgeschlagen.'
  } finally {
    busy.value = null
  }
}

async function sync() {
  if (props.page.TypeData?.Protocol?.Attendees?.length && !await confirmDialog({ title: 'Anwesenheit neu aus den Zusagen übernehmen?', text: 'Änderungen von Hand gehen dabei verloren.', confirmLabel: 'Übernehmen' })) return
  syncing.value = true
  error.value = null
  try {
    const response = await store.syncProtocol(props.page.ID)
    if (!response?.success) error.value = response?.error || 'Übernehmen fehlgeschlagen.'
  } finally {
    syncing.value = false
  }
}

async function open() {
  error.value = null
  modal.value?.open()
  if (canEdit.value && !orgMembers.value.length && props.page.Organization?.ID) {
    orgMembers.value = await skriptStore.fetchOrgMembers(props.page.Organization.ID)
  }
}

function close() {
  modal.value?.close()
}

defineExpose({ open, close })
</script>
