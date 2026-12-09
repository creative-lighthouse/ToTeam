<template>
  <AppModal
    ref="modal"
    class="ticket-booking-detail-modal"
    :title="booking ? `Buchung ${booking.Code}` : 'Buchung'"
    :menu="menu"
    @close="close"
  >
    <template v-if="booking">
      <div class="ticket-booking-detail-modal_head">
        <span class="ticket-booking-detail-modal_badge" :class="`ticket-booking-detail-modal_badge--${badge.key}`">{{ badge.label }}</span>
        <span class="ticket-booking-detail-modal_meta">
          {{ booking.Source === 'manual' ? `Von Hand eingetragen${booking.CreatedByName ? ` von ${booking.CreatedByName}` : ''}` : 'Online gebucht' }}
          · {{ formatDateTime(booking.Created) }}
        </span>
        <AppIconButton
          v-if="!editing && !cancelled"
          class="ticket-booking-detail-modal_edit"
          variant="primary"
          aria-label="Bearbeiten"
          title="Bearbeiten"
          @click="startEdit"
        >
          <span class="icon-mask" :style="iconStyle(actionEdit)" aria-hidden="true" />
        </AppIconButton>
      </div>

      <form v-if="editing" id="ticket-booking-edit-form" class="modalform" @submit.prevent="save">
        <label class="field field--3">Name <input v-model.trim="form.name" type="text" maxlength="255" /></label>
        <label class="field field--3">E-Mail <input v-model.trim="form.email" type="email" maxlength="255" /></label>
        <label class="field">Interne Notiz <textarea v-model="form.note" rows="2" maxlength="2000" /></label>
      </form>
      <dl v-else class="ticket-booking-detail-modal_facts">
        <div><dt>Name</dt><dd>{{ booking.Name || '—' }}</dd></div>
        <div><dt>E-Mail</dt><dd><a v-if="booking.Email" :href="`mailto:${booking.Email}`">{{ booking.Email }}</a><template v-else>—</template></dd></div>
        <div v-if="booking.Note"><dt>Notiz</dt><dd class="ticket-booking-detail-modal_note">{{ booking.Note }}</dd></div>
        <div>
          <dt>{{ booking.Seats.length === 1 ? 'Platz' : `${booking.Seats.length} Plätze` }}</dt>
          <dd>
            <TicketPriceGroups v-if="booking.PriceGroups" :groups="booking.PriceGroups" />
            <template v-else>{{ (booking.SeatGroups ?? booking.Seats).join(' · ') }}</template>
          </dd>
        </div>
        <div v-if="booking.EmailSentAt"><dt>Ticket verschickt</dt><dd>{{ formatDateTime(booking.EmailSentAt) }}</dd></div>
        <div v-if="cancelled"><dt>Storniert</dt><dd>{{ formatDateTime(booking.CancelledAt) }}</dd></div>
      </dl>

      <label v-if="!cancelled && booking.Email && !editing" class="ticket-booking-detail-modal_notify">
        <input v-model="notify" type="checkbox" /> Beim Stornieren per E-Mail benachrichtigen
      </label>
      <p v-if="message" class="ticket-booking-detail-modal_message" role="status">{{ message }}</p>
      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </template>

    <template #actions>
      <template v-if="editing">
        <AppButton variant="secondary" :disabled="busy" @click="editing = false">Abbrechen</AppButton>
        <AppButton type="submit" form="ticket-booking-edit-form" variant="primary" :disabled="busy">Speichern</AppButton>
      </template>
      <template v-else-if="booking && !cancelled">
        <AppIconButton variant="danger" aria-label="Buchung stornieren" title="Buchung stornieren" :disabled="busy" @click="cancelBooking">
          <span class="icon-mask" :style="iconStyle(actionTrash)" aria-hidden="true" />
        </AppIconButton>
        <AppButton v-if="booking.Email" variant="secondary" :disabled="busy" @click="resend">Ticket erneut senden</AppButton>
        <AppButton variant="primary" @click="close">Fertig</AppButton>
      </template>
      <AppButton v-else variant="primary" @click="close">Schließen</AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, computed } from 'vue'
import { useTicketsStore } from '@stores/tickets'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import TicketPriceGroups from '@components/tickets/TicketPriceGroups.vue'
import actionEdit from '../../../../icons/actions/action_edit.svg'
import actionTrash from '../../../../icons/actions/action_trash.svg'

// changed: neuer Stand der Verwaltung (bookings/…), close: Dialog zu (Hervorhebung aufheben)
const emit = defineEmits(['changed', 'close'])
const store = useTicketsStore()
const iconStyle = icon => ({ maskImage: `url("${icon}")`, WebkitMaskImage: `url("${icon}")` })

const modal = ref(null)
const booking = ref(null)
const editing = ref(false)
const form = ref({})
const notify = ref(true)
const busy = ref(false)
const error = ref(null)
const message = ref('')

const cancelled = computed(() => booking.value?.Status === 'cancelled')
const badge = computed(() => {
  if (cancelled.value) return { key: 'cancelled', label: 'Storniert' }
  return booking.value?.Source === 'manual' ? { key: 'manual', label: 'Blockiert' } : { key: 'confirmed', label: 'Gebucht' }
})

const menu = computed(() => booking.value ? [
  { label: 'Ticket-Link kopieren', onClick: copyLink },
  { label: 'Ticket öffnen', onClick: () => window.open(booking.value.TicketURL, '_blank', 'noopener') },
] : [])

function formatDateTime(iso) {
  if (!iso) return ''
  return new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso))
}

function open(entry) {
  booking.value = entry
  editing.value = false
  notify.value = true
  error.value = null
  message.value = ''
  modal.value?.open()
}

/** Nach einem neuen Stand der Verwaltung die angezeigte Buchung auffrischen */
function refresh(state) {
  if (!booking.value) return
  booking.value = state.bookings.find(entry => entry.ID === booking.value.ID) ?? booking.value
}

function close() {
  modal.value?.close()
  emit('close')
}

function startEdit() {
  form.value = { name: booking.value.Name ?? '', email: booking.value.Email ?? '', note: booking.value.Note ?? '' }
  editing.value = true
}

async function run(action) {
  busy.value = true
  error.value = null
  message.value = ''
  try {
    const state = await action()
    refresh(state)
    emit('changed', state)
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}

async function save() {
  await run(() => store.updateBooking(booking.value.ID, form.value))
  if (!error.value) editing.value = false
}

async function cancelBooking() {
  const seats = booking.value.Seats.length === 1 ? 'Der Platz wird' : `Die ${booking.value.Seats.length} Plätze werden`
  if (!confirm(`Buchung ${booking.value.Code} stornieren? ${seats} sofort wieder frei.`)) return
  await run(() => store.cancelBooking(booking.value.ID, notify.value && !!booking.value.Email))
}

async function resend() {
  await run(() => store.resendBooking(booking.value.ID, booking.value.Email))
}

async function copyLink() {
  try {
    await navigator.clipboard.writeText(booking.value.TicketURL)
    message.value = 'Link kopiert.'
  } catch {
    window.prompt('Ticket-Link:', booking.value.TicketURL)
  }
}

defineExpose({ open, close, refresh })
</script>
