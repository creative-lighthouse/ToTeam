<template>
    <span
    class="event-card_participation"
    :class="`participation--${participationType}`"
    >
        <component :is="entry.icon" :class="statusIconClass(entry)" role="img" :aria-label="entry.label" />
    </span>
</template>

<script setup>
    import { computed } from 'vue'
    import { PARTICIPATION_ICONS, statusIconClass } from '@utils/statusIcons'

    const props = defineProps({
        participationType: {
            type: String,
            required: true
        }
    })

    // participationType kommt kleingeschrieben (accept/maybe/decline/…)
    const KEYS = { accept: 'Accept', maybe: 'Maybe', decline: 'Decline' }
    const entry = computed(() => PARTICIPATION_ICONS[KEYS[props.participationType]] ?? PARTICIPATION_ICONS.None)
</script>
