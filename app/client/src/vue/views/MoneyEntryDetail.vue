<template>
  <div class="section section--MoneyAccountDetailPage">
    <div class="section_content">

      <AppState v-if="loading" kind="loading">Lade Buchung…</AppState>

      <AppState v-else-if="store.error" kind="error" @retry="reload">Fehler beim Laden: {{ store.error }}</AppState>

      <AppState v-else-if="!entry">Buchung nicht gefunden.</AppState>

      <div v-else class="money-detail">

        <!-- Header -->
        <div class="money-detail_header">
          <RouterLink :to="{ name: 'MoneyAccountDetail', params: { id: account.ID } }" class="money-detail_org">
            {{ account.Title }}
          </RouterLink>
          <div class="money-detail_header-actions">
            <AppIconButton
              variant="neutral"
              aria-label="Verlauf anzeigen"
              title="Verlauf anzeigen"
              @click="historyModal?.open()"
            >
              <HistoryIcon class="icon-mask" aria-hidden="true" />
            </AppIconButton>
            <AppIconButton
              v-if="canEditEntry"
              variant="primary"
              aria-label="Buchung bearbeiten"
              @click="entryModal?.open(entry)"
            >
              <PencilIcon aria-hidden="true" />
            </AppIconButton>
            <AppIconButton
              v-if="canDeleteEntry"
              variant="danger"
              aria-label="Buchung löschen"
              @click="remove"
            >
              <Trash2Icon aria-hidden="true" />
            </AppIconButton>
          </div>
        </div>

        <h2 class="hl2 money-detail_title">{{ entry.ChangeReason }}</h2>

        <p class="money-detail_balance" :class="{ 'money-detail_balance--negative': entry.ChangeType === 'Withdrawal' }">
          {{ sign }} {{ formatCurrency(entry.ChangeAmount) }}
        </p>

        <!-- Details -->
        <section class="money-section">
          <h3 class="hl3 money-section_title">Details</h3>
          <table class="money-entry-detail_table">
            <tbody>
              <tr>
                <th>Typ</th>
                <td>{{ entry.ChangeType === 'Deposit' ? 'Einnahme' : 'Ausgabe' }}</td>
              </tr>
              <tr>
                <th>Status</th>
                <td>{{ entry.Approved ? 'Freigegeben' : 'Ausstehend' }}</td>
              </tr>
              <tr>
                <th>Rechnungsdatum</th>
                <td>{{ formatDate(entry.ChangeDate) }}</td>
              </tr>
              <tr>
                <th>Erstellt am</th>
                <td>{{ formatDateTime(entry.Created) }}</td>
              </tr>
              <tr>
                <th>Erfasst von</th>
                <td>{{ entry.User?.Name ?? '—' }}</td>
              </tr>
              <tr v-if="entry.Budget">
                <th>Kategorie</th>
                <td>{{ entry.Budget.Title }}</td>
              </tr>
              <tr v-if="entry.ReceiptURL">
                <th>Beleg</th>
                <td>
                  <a
                    class="money-entry_receipt"
                    :href="entry.ReceiptURL"
                    :data-type="entry.ReceiptURL.toLowerCase().endsWith('.pdf') ? 'external' : 'image'"
                  >Beleg ansehen</a>
                </td>
              </tr>
            </tbody>
          </table>
          <div v-if="entry.Notes" class="money-entry-detail_notes">
            <p class="money-entry-detail_notes-label">Anmerkungen</p>
            <p class="money-entry-detail_notes-text"><AppLinkifiedText :text="entry.Notes" /></p>
          </div>
        </section>

        <!-- Begleichung -->
        <section v-if="entry.ChangeType === 'Withdrawal'" class="money-section">
          <h3 class="hl3 money-section_title">Begleichung</h3>
          <p class="money-entry-detail_settle-summary">
            {{ formatCurrency(entry.SettledAmount || 0) }} von {{ formatCurrency(entry.ChangeAmount) }} beglichen
          </p>
          <AppState v-if="!entry.Settlements?.length">Noch keine Zahlungen erfasst.</AppState>
          <ul v-else class="money-entry-detail_settle-list">
            <li v-for="s in entry.Settlements" :key="s.ID">
              {{ formatCurrency(s.Amount) }} ({{ s.PaymentMethod }}) am {{ formatDate(s.Date) }}<span v-if="s.User"> · {{ s.User.Name }}</span>
            </li>
          </ul>
        </section>

      </div>
    </div>

    <MoneyEntryModal
      v-if="account"
      ref="entryModal"
      :account-id="account.ID"
      :budgets="account.Budgets"
      :requires-receipt-deposit="account.RequiresReceiptDeposit"
      :requires-receipt-withdrawal="account.RequiresReceiptWithdrawal"
      :can-enter-deposit="account.Permissions.canEnterDeposit"
      :can-enter-withdrawal="account.Permissions.canEnterWithdrawal"
      @saved="onEntrySaved"
    />
    <HistoryModal
      v-if="entry"
      ref="historyModal"
      :endpoint="`/money/entryHistory/${entry.ID}`"
      created-label="hat die Buchung erfasst"
    />
  </div>
</template>

<script setup>
import { Trash2Icon, HistoryIcon, PencilIcon } from '@lucide/vue'
import { ref, computed, onMounted, onUnmounted, nextTick, watch } from 'vue'
import { toast } from '@utils/toast'
import { useRoute, useRouter } from 'vue-router'
import GLightbox from 'glightbox'
import { useMoneyStore } from '@stores/money'
import { useAuthStore } from '@stores/auth'
import { usePageHeaderStore } from '@stores/pageHeader'
import MoneyEntryModal from '@components/money/MoneyEntryModal.vue'
import AppLinkifiedText from '@components/ui/AppLinkifiedText.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import HistoryModal from '@components/history/HistoryModal.vue'
import { confirmDialog } from '@utils/confirm'
import { formatCurrency, formatDate, formatDateTime } from '@utils/format'
import AppState from '@components/ui/AppState.vue'


const route = useRoute()
const router = useRouter()
const store = useMoneyStore()
const authStore = useAuthStore()
const pageHeaderStore = usePageHeaderStore()

pageHeaderStore.setHeader('Buchung')

const historyModal = ref(null)

const loading = computed(() => store.loading)
const entry = computed(() => store.currentEntry?.entry ?? null)
const account = computed(() => store.currentEntry?.account ?? null)

const entryModal = ref(null)

const sign = computed(() => (entry.value?.ChangeType === 'Deposit' ? '+' : '-'))

// Deckt sich mit der Backend-Regel in entryUpdate/entry (MoneyApiController):
// Freigeber dürfen jede Buchung bearbeiten/löschen, alle anderen nur ihre eigenen,
// solange diese noch nicht freigegeben sind.
const canDeleteEntry = computed(() => {
  if (!account.value || !entry.value) return false
  if (account.value.Permissions.canApprove) return true
  return !entry.value.Approved && entry.value.User?.ID === authStore.user?.ID
})

const canEditEntry = computed(() => canDeleteEntry.value)

function onEntrySaved() {
  entryModal.value?.close()
  reload()
}

async function remove() {
  if (!await confirmDialog({ title: 'Diese Buchung wirklich löschen?', confirmLabel: 'Löschen', danger: true })) return
  const response = await store.removeEntry(entry.value.ID)
  if (!response?.success) {
    toast.error('Buchung konnte nicht gelöscht werden', { text: response?.error || undefined })
    return
  }
  router.push({ name: 'MoneyAccountDetail', params: { id: account.value.ID } })
}

watch(entry, val => {
  pageHeaderStore.setTitle(val?.ChangeReason ?? 'Buchung')
})

let lightbox = null

async function reload() {
  await store.fetchEntryDetail(route.params.id)
}

onMounted(() => {
  reload()
  lightbox = GLightbox({ selector: '.money-entry_receipt', touchNavigation: true })
})

onUnmounted(() => {
  lightbox?.destroy()
})

watch(() => route.params.id, id => { if (id) reload() })

// DOM erneut nach dem Beleg-Link scannen, sobald die Buchung geladen ist
watch(entry, () => {
  nextTick(() => lightbox?.reload())
})
</script>
