<template>
  <!-- Toasts unten rechts (stores/toasts.js): gestapelt, der neueste unten -->
  <TransitionGroup
    tag="div"
    name="app-toast"
    class="app-toasts"
    :class="{ 'is-guest': !authStore.isAuthenticated }"
    role="region"
    aria-label="Meldungen"
  >
    <div
      v-for="item in store.toasts"
      :key="item.id"
      class="app-toast"
      :class="`app-toast--${item.kind}`"
      :role="item.kind === 'error' ? 'alert' : 'status'"
      @mouseenter="store.pause(item.id)"
      @mouseleave="store.resume(item.id)"
    >
      <component :is="icons[item.kind]" class="app-toast_icon" aria-hidden="true" />
      <div class="app-toast_text">
        <strong>{{ item.title }}</strong>
        <span v-if="item.text">{{ item.text }}</span>
      </div>
      <button
        v-if="item.action"
        type="button"
        class="app-toast_action"
        @click="runAction(item)"
      >{{ item.action.label }}</button>
      <button type="button" class="app-toast_close" aria-label="Meldung schließen" @click="store.dismiss(item.id)">
        <XIcon aria-hidden="true" />
      </button>
    </div>
  </TransitionGroup>
</template>

<script setup>
import { CircleCheckIcon, InfoIcon, TriangleAlertIcon, CircleXIcon, XIcon } from '@lucide/vue'
import { useToastStore } from '@stores/toasts'
import { useAuthStore } from '@stores/auth'

const store = useToastStore()
const authStore = useAuthStore()

const icons = {
  success: CircleCheckIcon,
  info: InfoIcon,
  warning: TriangleAlertIcon,
  error: CircleXIcon,
}

function runAction(item) {
  store.dismiss(item.id)
  item.action.onClick?.()
}
</script>
