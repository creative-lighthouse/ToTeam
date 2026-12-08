<template>
  <AppModal ref="modal" class="text-page-create-modal" title="Neue Seite" @close="close">
    <form id="text-page-create-form" class="modalform" @submit.prevent="submit">
      <div class="field">
        <label>Seitentyp</label>
        <div class="text-page-create-modal_types">
          <button
            v-for="type in store.types"
            :key="type.Key"
            type="button"
            class="text-page-create-modal_type"
            :class="{ 'text-page-create-modal_type--active': form.Type === type.Key }"
            :aria-pressed="form.Type === type.Key"
            @click="form.Type = type.Key"
          >
            <span class="text-page-create-modal_type-icon">{{ type.Icon }}</span>
            {{ type.Label }}
          </button>
        </div>
      </div>

      <label class="field">
        Titel *
        <input v-model="form.Title" type="text" placeholder="z.B. Technik-Handbuch" required autofocus maxlength="255" />
      </label>

      <label class="field">
        Liegt unter
        <select v-model.number="form.ParentID">
          <option :value="0">— oberste Ebene —</option>
          <option v-for="option in parentOptions" :key="option.ID" :value="option.ID">{{ option.label }}</option>
        </select>
      </label>

      <div v-if="error" class="app-modal_error">{{ error }}</div>
    </form>

    <template #actions>
      <AppButton variant="secondary" :disabled="saving" @click="close">Abbrechen</AppButton>
      <AppButton type="submit" form="text-page-create-form" variant="primary" :disabled="saving || !form.Title.trim()">
        {{ saving ? 'Anlegen…' : 'Anlegen' }}
      </AppButton>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, reactive, computed } from 'vue'
import { useTextStore } from '@stores/text'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'

const emit = defineEmits(['created'])
const store = useTextStore()

const modal = ref(null)
const saving = ref(false)
const error = ref(null)
const form = reactive({ Title: '', Type: 'document', ParentID: 0 })

// Baum als eingerückte Liste
const parentOptions = computed(() => {
  const options = []
  const walk = (parentId, depth) => {
    for (const page of store.childrenOf(parentId)) {
      options.push({ ID: page.ID, label: `${' '.repeat(depth)}${page.Icon || '📄'} ${page.Title}` })
      walk(page.ID, depth + 1)
    }
  }
  walk(0, 0)
  return options
})

function open({ parentId = 0, type = 'document' } = {}) {
  Object.assign(form, { Title: '', Type: type, ParentID: parentId || 0 })
  error.value = null
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

async function submit() {
  saving.value = true
  error.value = null
  try {
    const response = await store.createPage({ ...form, Title: form.Title.trim() })
    if (!response.success) {
      error.value = response.error || 'Seite konnte nicht angelegt werden.'
      return
    }
    close()
    emit('created', response.data.page)
  } finally {
    saving.value = false
  }
}

defineExpose({ open, close })
</script>
