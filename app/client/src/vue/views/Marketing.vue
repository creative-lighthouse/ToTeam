<template>
  <div class="section section--MarketingPage">
    <div class="section_content">

      <div class="marketing-toolbar">
        <div class="marketing-toolbar_filters">
          <select v-model="yearFilter" class="input" aria-label="Nach Jahr filtern" @change="onYearChange">
            <option :value="null">Alle Jahre</option>
            <option v-for="year in store.years" :key="year" :value="year">{{ year }}</option>
          </select>

          <select v-if="store.organizations.length > 1" v-model="orgFilter" class="input" aria-label="Nach Organisation filtern" @change="onOrgChange">
            <option :value="null">Alle Organisationen</option>
            <option v-for="org in store.organizations" :key="org.ID" :value="org.ID">{{ org.Title }}</option>
          </select>

          <select v-if="store.sizes.length > 1" class="input" aria-label="Nach Plakat-Art filtern" :value="store.filterSize ?? ''" @change="onSizeChange($event.target.value)">
            <option value="">Alle Plakat-Arten</option>
            <option v-for="size in store.sizes" :key="size.ID" :value="size.ID">{{ size.Title }}</option>
          </select>
        </div>

        <div class="marketing-toolbar_actions">
          <AppIconButton
            variant="neutral"
            aria-label="Statistiken"
            title="Statistiken"
            @click="router.push({ name: 'MarketingStatistics' })"
          >
            <ChartBarIcon class="icon-mask" aria-hidden="true" />
          </AppIconButton>
          <AppIconButton
            variant="neutral"
            aria-label="Karte"
            title="Karte"
            @click="router.push({ name: 'MarketingMap' })"
          >
            <MapIcon class="icon-mask" aria-hidden="true" />
          </AppIconButton>
          <AppIconButton
            v-if="store.canManageSizes"
            variant="neutral"
            aria-label="Plakat-Größen verwalten"
            title="Plakat-Größen verwalten"
            @click="openSizeManager"
          >
            <TagsIcon class="icon-mask" aria-hidden="true" />
          </AppIconButton>
          <AppButton variant="primary" title="Neuer Eintrag" aria-label="Neuer Eintrag" @click="entryModal?.open()">
            + Neu
          </AppButton>
        </div>
      </div>

      <AppState v-if="store.loading" kind="loading">Lade Einträge…</AppState>

      <AppState v-else-if="store.error" kind="error" @retry="store.fetchDistributions(true)">Fehler beim Laden: {{ store.error }}</AppState>

      <AppState v-else-if="store.filteredDistributions.length === 0">Noch keine Verteil-Einträge vorhanden.</AppState>

      <div v-else class="marketing-list">
        <div v-for="entry in store.filteredDistributions" :key="entry.ID" class="marketing-list-row">
          <div class="marketing-list-row_avatar">
            <img
              v-if="entry.Member?.Avatar"
              :src="entry.Member.Avatar"
              :title="entry.Member.Name"
              :alt="entry.Member.Name"
              class="marketing-list-row_avatar-img"
            />
          </div>

          <span class="marketing-list-row_date">{{ formatDate(entry.DistributedAt, 'short') }}</span>
          <span class="marketing-list-row_quantity">{{ entry.Quantity }}×</span>
          <span
            v-if="entry.PosterSize"
            class="marketing-list-row_size"
            :style="{ backgroundColor: pastelColorForId(entry.PosterSize.ID), color: pastelTextColorForId(entry.PosterSize.ID) }"
          >{{ entry.PosterSize.Title }}</span>
          <span v-else class="marketing-list-row_size">–</span>
          <span class="marketing-list-row_location">{{ entry.Location || 'Erfasste Position' }}</span>

          <div class="marketing-list-row_map" :class="{ 'marketing-list-row_map--approx': entry.CoordinatesSource === 'Address' }">
            <AppIconButton
              v-if="entry.Latitude && entry.Longitude"
              variant="ghost"
              :aria-label="`${entry.Location || 'Erfasste Position'} auf Karte öffnen`"
              :title="entry.CoordinatesSource === 'Address' ? 'Auf Karte öffnen (aus dem Ort ermittelt, ungefähr)' : 'Auf Karte öffnen'"
              @click="openMap(entry)"
            >
              <MapPinIcon class="icon-mask" aria-hidden="true" />
            </AppIconButton>
          </div>

          <div class="marketing-list-row_actions">
            <AppIconButton
              v-if="entry.CanEdit"
              variant="primary"
              :aria-label="`${entry.Location || 'Erfasste Position'} bearbeiten`"
              title="Bearbeiten"
              @click="entryModal?.open(entry)"
            >
              <PencilIcon aria-hidden="true" />
            </AppIconButton>
            <AppIconButton
              v-if="entry.CanDelete"
              variant="danger"
              :aria-label="`${entry.Location || 'Erfasste Position'} löschen`"
              title="Löschen"
              @click="removeEntry(entry)"
            >
              <Trash2Icon aria-hidden="true" />
            </AppIconButton>
          </div>

          <p v-if="entry.Note" class="marketing-list-row_note">{{ entry.Note }}</p>
        </div>
      </div>

    </div>

    <MarketingEntryModal ref="entryModal" @manage-sizes="openSizeManager" />
    <MarketingSizeManagerModal
      ref="sizeManagerModal"
      :organizations="store.organizations"
    />
  </div>
</template>

<script setup>
import { PencilIcon, Trash2Icon, ChartBarIcon, MapIcon, MapPinIcon, TagsIcon } from '@lucide/vue'
import { ref, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useMarketingStore } from '@stores/marketing'
import { usePageHeaderStore } from '@stores/pageHeader'
import { pastelColorForId, pastelTextColorForId } from '@utils/colors'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import MarketingEntryModal from '@components/marketing/MarketingEntryModal.vue'
import MarketingSizeManagerModal from '@components/marketing/MarketingSizeManagerModal.vue'
import { confirmDialog } from '@utils/confirm'
import { formatDate } from '@utils/format'
import AppState from '@components/ui/AppState.vue'


const router = useRouter()
const store = useMarketingStore()
usePageHeaderStore().setHeader('Marketing', 'Plakat-Verteilung deiner Organisationen.')

const entryModal = ref(null)
const sizeManagerModal = ref(null)
const yearFilter = ref(null)
const orgFilter = ref(null)

function onYearChange() {
  store.setYearFilter(yearFilter.value)
  store.fetchDistributions(true)
}

function onOrgChange() {
  store.setOrganizationFilter(orgFilter.value)
  store.fetchDistributions(true)
}

// Rein clientseitiger Filter (kein Server-Roundtrip nötig, siehe Store)
function onSizeChange(value) {
  store.setSizeFilter(value ? parseInt(value) : null)
}

function openSizeManager() {
  sizeManagerModal.value?.open()
}

async function removeEntry(entry) {
  if (!await confirmDialog({ title: `Eintrag „${entry.Location || 'Erfasste Position'}“ wirklich löschen?`, confirmLabel: 'Löschen', danger: true })) return
  await store.deleteDistribution(entry.ID)
}

function openMap(entry) {
  window.open(`https://www.google.com/maps?q=${entry.Latitude},${entry.Longitude}`, '_blank', 'noopener')
}

onMounted(() => store.fetchDistributions())
</script>
