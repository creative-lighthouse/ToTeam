<template>
  <!--
    Plätze einer Buchung nach Preisklasse gruppiert: Buchungsseite (Auswahl), Ticket
    und Buchungsverwaltung. `groups` aus utils/priceClasses.js groupSeatsByClass()
    bzw. `PriceGroups` der API ({ Title, Color, Price, Count, SeatGroups }).
  -->
  <div class="ticket-price-groups">
    <section v-for="(group, index) in groups" :key="group.key ?? index" class="ticket-price-groups_group">
      <header class="ticket-price-groups_head">
        <span
          class="ticket-price-groups_dot"
          :class="group.Color ? `has-class-${group.Color}` : 'is-none'"
          aria-hidden="true"
        />
        <span class="ticket-price-groups_title">{{ group.Title ?? 'Weitere Plätze' }}</span>
        <span v-if="hasPrice(group)" class="ticket-price-groups_price">
          {{ group.Count > 1 ? `${group.Count} × ${formatCurrency(group.Price)} = ${formatCurrency(group.Price * group.Count)}` : formatCurrency(group.Price) }}
        </span>
      </header>
      <ul class="ticket-price-groups_seats">
        <li v-for="label in group.SeatGroups" :key="label">{{ label }}</li>
      </ul>
    </section>
    <p v-if="total !== null" class="ticket-price-groups_total">
      <span>Gesamt</span>
      <strong>{{ formatCurrency(total) }}</strong>
    </p>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import { totalOf } from '@utils/priceClasses'
import { formatCurrency } from '@utils/format'

const props = defineProps({
  groups: { type: Array, required: true },
})

const total = computed(() => totalOf(props.groups))

function hasPrice(group) {
  return group.Price !== null && group.Price !== undefined
}
</script>
