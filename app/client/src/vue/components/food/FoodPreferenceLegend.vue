<template>
  <!-- Legende für Essenspräferenz-Icons und Allergie-Labels -->
  <ul v-if="preferences || allergies" class="food-preference-legend" aria-label="Legende Essenspräferenz und Allergien">
    <template v-if="preferences">
      <li><component :is="FOOD_PREFERENCE_ICONS.Vegan.icon" :class="statusIconClass(FOOD_PREFERENCE_ICONS.Vegan)" aria-hidden="true" /> Vegan</li>
      <li><component :is="FOOD_PREFERENCE_ICONS.Vegetarian.icon" :class="statusIconClass(FOOD_PREFERENCE_ICONS.Vegetarian)" aria-hidden="true" /> Vegetarisch</li>
    </template>
    <li v-if="allergies"><span class="allergy-pill" aria-hidden="true">XXX</span> Allergie</li>
  </ul>
</template>

<script setup>
import { FOOD_PREFERENCE_ICONS, statusIconClass } from '@utils/statusIcons'

defineProps({
  preferences: { type: Boolean, default: false },
  allergies: { type: Boolean, default: false },
})
</script>
