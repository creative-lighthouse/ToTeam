<template>
  <!-- Pläne-Karte der Event-Seite: eigene und mitbenutzte Boards des Events. Jedes öffnet
       sich im Kontext des Events, dort werden auch die ausgeliehenen Objekte platziert -->
  <div class="org-event-site-plans">
    <ul class="org-event-site-plans_list">
      <li v-for="plan in state.plans" :key="plan.ID" class="org-event-site-plans_plan">
        <router-link
          :to="planLink(plan)"
          class="org-event-site-plans_link"
        >
          <span class="org-event-site-plans_thumb" aria-hidden="true">
            <PresentationIcon :size="22" />
          </span>
          <span class="org-event-site-plans_text">
            <span class="org-event-site-plans_title">{{ plan.Title }}</span>
            <span class="org-event-site-plans_meta">
              <template v-if="plan.Linked">Mitbenutzt · </template>{{ placedLabel(plan.PlacedCount) }}
            </span>
          </span>
        </router-link>
        <AppIconButton
          v-if="editable && plan.Linked"
          variant="ghost"
          :aria-label="`„${plan.Title}“ nicht mehr für dieses Event verwenden`"
          title="Nicht mehr für dieses Event verwenden"
          :disabled="busy"
          @click="unlink(plan)"
        >
          <UnlinkIcon :size="18" aria-hidden="true" />
        </AppIconButton>
        <AppIconButton
          v-else-if="editable"
          variant="ghost"
          :aria-label="`Plan „${plan.Title}“ löschen`"
          title="Plan löschen"
          :disabled="busy"
          @click="remove(plan)"
        >
          <Trash2Icon aria-hidden="true" />
        </AppIconButton>
      </li>
    </ul>

    <p v-if="error" class="org-event-site-plans_error">{{ error }}</p>
  </div>
</template>

<script setup>
import { ref } from 'vue'
import { useOrgEventsStore } from '@stores/orgEvents'
import AppIconButton from '@components/ui/AppIconButton.vue'
import { PresentationIcon, UnlinkIcon, Trash2Icon } from '@lucide/vue'
import { confirmDialog } from '@utils/confirm'


const props = defineProps({
  event: { type: Object, required: true },
  // Stand aus GET /maps/eventPlans/{id}: { plans, linkSources, items, CanManage, CanRequestRental }
  state: { type: Object, required: true },
  // Löschen nur im Bearbeiten-Modus
  editable: { type: Boolean, default: false },
})

// Neuer Gesamtstand nach jeder Änderung — die Event-Seite hält ihn
const emit = defineEmits(['update'])

const store = useOrgEventsStore()
const busy = ref(false)
const error = ref(null)

function placedLabel(count) {
  if (!count) return 'Noch keine Objekte platziert'
  return count === 1 ? '1 Objekt platziert' : `${count} Objekte platziert`
}

// Boards öffnen im Kontext dieses Events (Grundplan + Ebenen und Objekte des Events)
function planLink(plan) {
  if (!plan.PageHash) return { name: 'Board', params: { id: plan.ID }, query: { event: props.event.ID } }
  return `/notes/${plan.PageHash}?event=${props.event.ID}`
}

async function unlink(plan) {
  const hint = plan.PlacedCount ? ' Die Objekte darauf gelten danach als nicht platziert, ihre Notizen bleiben erhalten.' : ''
  if (!await confirmDialog({ title: `„${plan.Title}“ nicht mehr für dieses Event verwenden?`, text: `Der Plan selbst bleibt, die Ebenen des Events darin werden ausgeblendet.${hint}`, confirmLabel: 'Nicht mehr verwenden' })) return
  busy.value = true
  error.value = null
  try {
    emit('update', await store.unlinkEventPlan(props.event.ID, plan.ID))
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}

async function remove(plan) {
  const hint = plan.PlacedCount ? ' Die Objekte darauf gelten danach als nicht platziert, ihre Notizen bleiben erhalten.' : ''
  if (!await confirmDialog({ title: `Plan „${plan.Title}“ löschen?`, text: `Der Plan wird für dieses Event gelöscht.${hint}`, confirmLabel: 'Löschen', danger: true })) return
  busy.value = true
  error.value = null
  try {
    await store.deleteEventPlan(plan.ID)
    emit('update', await store.fetchEventPlans(props.event.ID))
  } catch (e) {
    error.value = e.message
  } finally {
    busy.value = false
  }
}
</script>
