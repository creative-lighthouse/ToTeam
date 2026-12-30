<template>
  <div :class="['participant', `participant--status-${participation.Type}`, { 'participant--has-note': !!participation.Notes }]">
    <div class="participant-avatar">
        <AppAvatar
            :src="participation.ProfileImageURL"
            :alt="participation.MemberName"
            img-class="participant-avatar_img"
            placeholder-class="participant-avatar_initials"
        />
    </div>
    <span class="participant-name" :data-me="participation.IsCurrentUser ? 'true' : null">
        {{ participation.MemberName }}
        <span v-if="participation.IsGuest" class="participant-guest" title="Gast ohne eigenen Account">Gast</span>
    </span>
    <div class="participant-timeandride">
        <!-- Icon + Zahl allein wären für Screenreader nur "2" — daher als Text beschrieben -->
        <span
            v-if="rideIcon"
            class="participant-ride"
            :class="{ 'participant-ride--needed': participation.RideType === 'Need' }"
            :title="rideTitle"
            role="img"
            :aria-label="rideSeats !== null ? `${rideTitle}, ${rideSeats} freie Plätze` : rideTitle"
        >
            <component :is="rideIcon" class="participant-ride_icon" aria-hidden="true" />
            <span v-if="rideSeats !== null" class="participant-ride_seats" aria-hidden="true">{{ rideSeats }}</span>
        </span>
        <span class="participant-status" v-if="participation.Type !== 'Decline' && participation.CustomTimeframe && participation.TimeStart && participation.TimeEnd">
            {{ formatTime(participation.TimeStart) }} – {{ formatTime(participation.TimeEnd) }}
        </span>
        <component
          :is="foodPreferenceIcon.icon"
          v-if="foodPreferenceIcon"
          :class="['participant-food-preference', ...statusIconClass(foodPreferenceIcon)]"
          role="img"
          :aria-label="foodPreferenceIcon.label"
          :title="foodPreferenceIcon.label"
        />
        <span
          v-for="allergy in participation.Allergies || []"
          :key="allergy"
          class="allergy-pill"
        >{{ allergy }}</span>
        <component
          :is="statusIcon.icon"
          v-if="statusIcon"
          :class="['participant-status-icon', ...statusIconClass(statusIcon)]"
          role="img"
          :aria-label="statusIcon.label"
          :title="statusIcon.label"
        />
    </div>
    <p
      v-if="participation.Notes"
      class="participant-note"
      :class="{ 'participant-note--expanded': noteExpanded }"
      @click="$emit('toggle-note')"
    ><AppLinkifiedText :text="participation.Notes" /></p>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import AppAvatar from '@components/ui/AppAvatar.vue'
import AppLinkifiedText from '@components/ui/AppLinkifiedText.vue'
import { CarIcon, HandIcon } from '@lucide/vue'
import { PARTICIPATION_ICONS, FOOD_PREFERENCE_ICONS, statusIconClass } from '@utils/statusIcons'
import { formatTime } from '@utils/format'

const props = defineProps({
  participation: {
    type: Object,
    required: true
  },
  noteExpanded: {
    type: Boolean,
    default: false
  }
})

defineEmits(['toggle-note'])

// Status zusätzlich als Icon — nicht nur über die Randfarbe (Farbenblindheit)
const statusIcon = computed(() => (props.participation.Type === 'None' ? null : PARTICIPATION_ICONS[props.participation.Type] ?? null))

const foodPreferenceIcon = computed(() => FOOD_PREFERENCE_ICONS[props.participation.FoodPreference] ?? null)

const rideIcon = computed(() => {
  if (props.participation.Type === 'Decline') return null
  if (props.participation.RideType === 'Offer') return CarIcon
  if (props.participation.RideType === 'Need') return HandIcon
  return null
})

const rideSeats = computed(() => {
  return props.participation.RideType === 'Offer' ? (props.participation.RideSeats ?? 0) : null
})

const rideTitle = computed(() => {
  if (props.participation.RideType === 'Offer') return 'Fährt selbst'
  if (props.participation.RideType === 'Need') return 'Braucht eine Mitfahrgelegenheit'
  return ''
})
</script>
