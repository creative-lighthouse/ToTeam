<template>
  <div class="text-org-switcher" @keydown.esc="open && (open = false, button?.focus())">
    <button
      ref="button"
      type="button"
      class="text-org-switcher_current"
      :aria-expanded="open"
      aria-haspopup="listbox"
      :disabled="store.organizations.length < 2"
      @click="open = !open"
    >
      <AppOrgLogo :src="store.organization?.LogoURL" :name="store.organization?.Title" :alt="store.organization?.Title" :size="22" radius="5" />
      <span class="text-org-switcher_title">{{ store.organization?.Title || 'Notizen' }}</span>
      <ChevronsUpDownIcon v-if="store.organizations.length > 1" :size="14" class="text-org-switcher_chevron" />
    </button>

    <ul v-if="open" class="text-org-switcher_list" role="listbox">
      <li v-for="org in store.organizations" :key="org.ID">
        <button
          type="button"
          role="option"
          class="text-org-switcher_option"
          :aria-selected="org.ID === store.organizationId"
          @click="choose(org.ID)"
        >
          <AppOrgLogo :src="org.LogoURL" :name="org.Title" :alt="org.Title" :size="20" radius="4" />
          <span class="text-org-switcher_title">{{ org.Title }}</span>
          <CheckIcon v-if="org.ID === store.organizationId" :size="14" />
        </button>
      </li>
    </ul>
  </div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue'
import { ChevronsUpDownIcon, CheckIcon } from '@lucide/vue'
import { useTextStore } from '@stores/text'
import AppOrgLogo from '@components/ui/AppOrgLogo.vue'

// Organisationswechsel oben in der Seitenleiste (Logo + Name, wie in Notion)
const emit = defineEmits(['change'])
const store = useTextStore()
const open = ref(false)
const button = ref(null)

function choose(id) {
  open.value = false
  if (id !== store.organizationId) emit('change', id)
}

function onDocumentClick(event) {
  if (open.value && !event.target.closest('.text-org-switcher')) open.value = false
}

onMounted(() => document.addEventListener('click', onDocumentClick))
onBeforeUnmount(() => document.removeEventListener('click', onDocumentClick))
</script>
