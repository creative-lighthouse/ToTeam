<template>
  <div v-if="users.length" class="text-presence" :aria-label="label">
    <span
      v-for="user in visible"
      :key="user.id"
      class="text-presence_avatar"
      :class="{ 'text-presence_avatar--editing': user.mode === 'edit' }"
      :style="{ '--PresenceColor': user.color }"
      :title="`${user.name}${user.mode === 'edit' ? ' (bearbeitet)' : ' (schaut zu)'}`"
    >
      <img v-if="user.avatar" :src="user.avatar" :alt="user.name" />
      <span v-else class="text-presence_initials">{{ initials(user.name) }}</span>
    </span>
    <span v-if="hidden.length" class="text-presence_more" :title="hidden.map(u => u.name).join(', ')">+{{ hidden.length }}</span>
  </div>
</template>

<script setup>
import { computed } from 'vue'

/**
 * Wer die Seite gerade außer mir offen hat (Echtzeit-Anwesenheit), als
 * überlappende Profilbilder wie in Google Docs/Figma. Ring in der Farbe der
 * Person = bearbeitet gerade (dieselbe Farbe wie ihr Cursor).
 */
const props = defineProps({
  users: { type: Array, default: () => [] },
  max: { type: Number, default: 4 },
})

const visible = computed(() => props.users.slice(0, props.max))
const hidden = computed(() => props.users.slice(props.max))
const label = computed(() => `Gerade auch hier: ${props.users.map(u => u.name).join(', ')}`)

function initials(name) {
  return (name || '?').split(/\s+/).filter(Boolean).slice(0, 2).map(p => p[0].toUpperCase()).join('')
}
</script>
