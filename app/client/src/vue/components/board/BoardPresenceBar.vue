<template>
  <!--
    Wer sonst noch an diesem Board ist, oben rechts in der Board-Leiste, plus
    der Schalter für die fremden Zeiger. Ohne andere Anwesende bleibt die
    Leiste leer — dann gibt es auch nichts ein- oder auszublenden.
  -->
  <div v-if="people.length" class="board-presence">
    <ul class="board-presence_list">
      <li v-for="person in shown" :key="person.memberId" class="board-presence_person">
        <span class="board-presence_ring" :style="{ '--PresenceColor': presenceColor(person.memberId) }">
          <AppAvatar
            :src="person.avatarUrl"
            :alt="person.name"
            img-class="board-presence_avatar"
            :initials-length="1"
          />
        </span>
        <span class="sr-only">{{ person.name }} bearbeitet dieses Board</span>
      </li>
      <li v-if="overflow" class="board-presence_more" :title="overflowNames">+{{ overflow }}</li>
    </ul>

    <button
      type="button"
      class="board-presence_toggle"
      :class="{ 'is-off': !cursorsVisible }"
      :aria-pressed="cursorsVisible"
      :aria-label="cursorsVisible ? 'Zeiger der anderen ausblenden' : 'Zeiger der anderen einblenden'"
      :title="cursorsVisible ? 'Zeiger der anderen ausblenden' : 'Zeiger der anderen einblenden'"
      @click="$emit('toggle-cursors')"
    >
      <svg viewBox="0 0 20 20" aria-hidden="true">
        <path d="M1.5 10S4.5 4.5 10 4.5 18.5 10 18.5 10 15.5 15.5 10 15.5 1.5 10 1.5 10Z" />
        <circle cx="10" cy="10" r="2.6" />
        <path v-if="!cursorsVisible" d="M3.5 3.5 16.5 16.5" />
      </svg>
    </button>
  </div>
</template>

<script setup>
import { computed } from 'vue'
import AppAvatar from '@components/ui/AppAvatar.vue'
import { presenceColor } from '@utils/boardSync'

const MAX_AVATARS = 4

const props = defineProps({
  people: { type: Array, default: () => [] },
  cursorsVisible: { type: Boolean, default: true },
})

defineEmits(['toggle-cursors'])

const shown = computed(() => props.people.slice(0, MAX_AVATARS))
const overflow = computed(() => Math.max(props.people.length - MAX_AVATARS, 0))
const overflowNames = computed(() =>
  props.people.slice(MAX_AVATARS).map(person => person.name).join(', ')
)
</script>
