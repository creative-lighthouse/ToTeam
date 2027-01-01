<template>
  <!-- Sitzpläne & Tickets auf der Event-Seite (interner Bereich): die Sitzpläne des Events
       mit Vorschau (führen in den Editor) und die Vorstellungen mit ihrer Belegung -->
  <div class="org-event-tickets">
    <ul class="org-event-tickets_plans">
      <li v-for="plan in state.plans" :key="plan.ID">
        <router-link :to="plan.PageHash ? `/notes/${plan.PageHash}` : { name: 'SeatingPlan', params: { id: plan.ID } }" class="org-event-tickets_plan">
          <SeatingPreview :preview="plan.Preview" class="org-event-tickets_preview" />
          <span class="org-event-tickets_text">
            <span class="org-event-tickets_title">{{ plan.Title }}</span>
            <span class="org-event-tickets_meta">{{ plan.SeatCount === 1 ? '1 Platz' : `${plan.SeatCount} Plätze` }}</span>
          </span>
        </router-link>
      </li>
    </ul>

    <ul v-if="state.shows.length" class="org-event-tickets_shows">
      <li v-for="show in state.shows" :key="show.ID" class="org-event-tickets_show" :class="{ 'is-past': show.IsPast }">
        <span class="org-event-tickets_show-date">{{ show.DateLabel }}<template v-if="show.Title"> · {{ show.Title }}</template></span>
        <span class="org-event-tickets_bar" aria-hidden="true">
          <span :style="{ width: `${show.SeatCount ? Math.round(show.TakenCount / show.SeatCount * 100) : 0}%` }" />
        </span>
        <span class="org-event-tickets_show-count">{{ show.TakenCount }} / {{ show.SeatCount }}</span>
      </li>
    </ul>
    <p v-else class="org-event-tickets_hint">
      Noch keine Vorstellungen — erst damit können Gäste Plätze buchen.
    </p>

    <p v-if="state.shows.length && !state.IsPublic" class="org-event-tickets_hint">
      Das Event ist nicht öffentlich, deshalb kann noch niemand online buchen.
    </p>

    <AppButton
      v-if="state.CanManageBookings"
      variant="secondary"
      size="small"
      :to="{ name: 'EventBookings', params: { segment } }"
    >Vorstellungen & Buchungen</AppButton>
    <AppButton
      v-if="state.CanCheckIn && state.shows.length"
      variant="secondary"
      size="small"
      :to="{ name: 'EventCheckIn', params: { segment } }"
    >Einlasskontrolle</AppButton>
  </div>
</template>

<script setup>
import AppButton from '@components/ui/AppButton.vue'
import SeatingPreview from '@components/maps/SeatingPreview.vue'

defineProps({
  // URL-Segment (oder ID) des Events für die Verwaltungsseite
  segment: { type: [String, Number], required: true },
  // Stand aus GET /tickets/overview/{eventId}
  state: { type: Object, required: true },
})
</script>
