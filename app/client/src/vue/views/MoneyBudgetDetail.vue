<template>
  <div class="section section--MoneyAccountDetailPage">
    <div class="section_content">

      <AppState v-if="loading" kind="loading">Lade Budget…</AppState>

      <AppState v-else-if="store.error" kind="error" @retry="reload">Fehler beim Laden: {{ store.error }}</AppState>

      <AppState v-else-if="!budget">Budget nicht gefunden.</AppState>

      <div v-else class="money-detail">

        <!-- Header -->
        <div class="money-detail_header">
          <RouterLink :to="{ name: 'MoneyAccountDetail', params: { id: account.ID } }" class="money-detail_org">
            {{ account.Title }}
          </RouterLink>
          <div class="money-detail_header-actions">
            <AppIconButton
              v-if="account.Permissions.canManageBudgets"
              variant="primary"
              aria-label="Budget bearbeiten"
              @click="budgetModal?.open(budget)"
            >
              <PencilIcon aria-hidden="true" />
            </AppIconButton>
            <AppIconButton
              v-if="account.Permissions.canManageBudgets"
              variant="danger"
              aria-label="Budget löschen"
              @click="removeBudget"
            >
              <Trash2Icon aria-hidden="true" />
            </AppIconButton>
          </div>
        </div>

        <h2 class="hl2 money-detail_title">{{ budget.Title }}</h2>

        <p class="money-detail_balance">
          {{ formatCurrency(budget.Spent) }}<span v-if="budget.HasBudget"> / {{ formatCurrency(budget.Budget) }}</span>
        </p>

        <MoneyBudgetProgress :budget="budget" />

        <!-- Buchungen -->
        <section class="money-section">
          <div class="money-section_heading-row">
            <h3 class="hl3 money-section_title">Buchungen ({{ entries.length }})</h3>
            <AppButton v-if="canEnterEntry" class="app-create-button" size="default" variant="primary" aria-label="Buchung erfassen" title="Buchung erfassen" @click="openEntryModal(null)">+ Neu</AppButton>
          </div>

          <AppState v-if="entries.length === 0">Noch keine Buchungen für dieses Budget erfasst.</AppState>

          <div v-else class="money-entry-list">
            <div
              v-for="entry in entries"
              :key="entry.ID"
              class="money-entry"
              role="button"
              tabindex="0"
              @click="openEntryDetail(entry)"
              @keydown.enter.space.prevent="openEntryDetail(entry)"
            >
              <MoneyEntryRow :entry="entry" :can-settle="account.Permissions.canApprove" @settle="openSettleModal" />
            </div>
          </div>
        </section>

      </div>
    </div>

    <AppFab v-if="canEnterEntry" label="Buchung erfassen" @click="openEntryModal(null)" />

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
    <MoneyBudgetModal
      v-if="account"
      ref="budgetModal"
      :account-id="account.ID"
      @saved="onBudgetSaved"
    />
    <MoneySettleModal
      v-if="account"
      ref="settleModal"
      :can-settle="account.Permissions.canApprove"
      @saved="onSettleSaved"
    />
  </div>
</template>

<script setup>
import { Trash2Icon, PencilIcon } from '@lucide/vue'
import { ref, computed, onMounted, onUnmounted, nextTick, watch } from 'vue'
import { toast } from '@utils/toast'
import { useRoute, useRouter } from 'vue-router'
import GLightbox from 'glightbox'
import { useMoneyStore } from '@stores/money'
import { usePageHeaderStore } from '@stores/pageHeader'
import MoneyEntryModal from '@components/money/MoneyEntryModal.vue'
import MoneyBudgetModal from '@components/money/MoneyBudgetModal.vue'
import MoneyEntryRow from '@components/money/MoneyEntryRow.vue'
import MoneyBudgetProgress from '@components/money/MoneyBudgetProgress.vue'
import MoneySettleModal from '@components/money/MoneySettleModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import AppFab from '@components/ui/AppFab.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import { confirmDialog } from '@utils/confirm'
import { formatCurrency } from '@utils/format'
import AppState from '@components/ui/AppState.vue'


const route = useRoute()
const router = useRouter()
const store = useMoneyStore()
const pageHeaderStore = usePageHeaderStore()

pageHeaderStore.setHeader('Budget')

const loading = computed(() => store.loading)
const budget = computed(() => store.currentBudget?.budget ?? null)
const account = computed(() => store.currentBudget?.account ?? null)
const entries = computed(() => store.currentBudget?.entries ?? [])

const entryModal = ref(null)
const budgetModal = ref(null)
const settleModal = ref(null)

const canEnterEntry = computed(() =>
  !!(account.value?.Permissions.canEnterDeposit || account.value?.Permissions.canEnterWithdrawal)
)

function openEntryModal(entry) {
  entryModal.value?.open(entry, entry ? null : budget.value?.ID ?? null)
}

function onEntrySaved() {
  entryModal.value?.close()
  reload()
}

function openSettleModal(entry) {
  settleModal.value?.open(entry)
}

function onSettleSaved() {
  settleModal.value?.close()
  reload()
}

function openEntryDetail(entry) {
  router.push({ name: 'MoneyEntryDetail', params: { id: entry.ID } })
}

async function removeBudget() {
  if (!budget.value) return
  if (!await confirmDialog({ title: `Budget „${budget.value.Title}“ wirklich löschen?`, text: `Buchungen bleiben erhalten, verlieren aber die Budget-Zuordnung.`, confirmLabel: 'Löschen', danger: true })) return

  const response = await store.removeBudget(budget.value.ID)
  if (response.success) {
    router.push({ name: 'MoneyAccountDetail', params: { id: account.value.ID } })
  } else {
    toast.error('Budget konnte nicht gelöscht werden', { text: response.error || undefined })
  }
}

function onBudgetSaved(savedBudget) {
  budgetModal.value?.close()
  if (!savedBudget) {
    // Budget wurde gelöscht – zurück zur Kasse
    router.push({ name: 'MoneyAccountDetail', params: { id: account.value.ID } })
    return
  }
  reload()
}

async function reload() {
  await store.fetchBudgetEntries(route.params.id)
}

watch(budget, val => {
  pageHeaderStore.setTitle(val?.Title ?? 'Budget')
})

let lightbox = null

onMounted(() => {
  reload()
  lightbox = GLightbox({ selector: '.money-entry_receipt', touchNavigation: true })
})

onUnmounted(() => {
  lightbox?.destroy()
})

watch(() => route.params.id, id => { if (id) reload() })

// Re-scan the DOM for receipt links whenever the entry list changes
watch(entries, () => {
  nextTick(() => lightbox?.reload())
}, { deep: true })
</script>
