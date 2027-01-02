<template>
  <!--
    Erscheint, wenn jemand ein Bild aufs Board bringen will, die Organisation
    aber noch keinen Bunny-Speicher verknüpft hat. Wer die Organisation
    verwalten darf, richtet ihn direkt von hier aus ein (dasselbe Formular wie
    im Foto-Totem); alle anderen erfahren, an wen sie sich wenden können.
  -->
  <AppModal ref="modal" class="board-image-storage-modal" :title="title" @close="close">
    <div class="board-image-storage-modal_body">
      <p>
        ToTeam stellt über die normalen Funktionen hinaus keinen eigenen Speicherplatz bereit.
        {{ subject }} landen deshalb – genau wie die Fotos im Foto-Totem – im
        <strong>eigenen Bunny-Speicher eurer Organisation</strong>. Ihr behaltet so die Kontrolle
        über eure Dateien, und die Kosten richten sich nach dem, was ihr tatsächlich nutzt.
      </p>
      <p v-if="storage?.canManage">
        Für <strong>{{ storage.organizationTitle }}</strong> ist noch kein Bunny-Speicher verknüpft.
        Das Einrichten dauert ein paar Minuten und gilt danach für Boards, Notizen und Fotos.
      </p>
      <p v-else>
        Für <strong>{{ storage?.organizationTitle || 'diese Organisation' }}</strong> ist noch kein
        Bunny-Speicher verknüpft. Einrichten kann ihn, wer die Einstellungen der Organisation verwalten
        darf – sprich am besten eine Person aus der Organisationsleitung an.
      </p>
    </div>

    <template #actions>
      <AppButton variant="secondary" @click="close">{{ storage?.canManage ? 'Später' : 'Verstanden' }}</AppButton>
      <AppButton v-if="storage?.canManage" variant="primary" @click="setUp">Bunny jetzt einrichten</AppButton>
    </template>
  </AppModal>

  <PhotoStorageSettingsModal
    v-if="storage?.canManage"
    ref="settingsModal"
    :organizations="settingsOrgs"
    @saved="onSaved"
  />
</template>

<script setup>
import { ref, computed } from 'vue'
import AppModal from '@components/ui/AppModal.vue'
import AppButton from '@components/ui/AppButton.vue'
import PhotoStorageSettingsModal from '@components/photos/PhotoStorageSettingsModal.vue'

const props = defineProps({
  // imageStorage aus maps/view: { configured, canManage, organizationId, organizationTitle }
  storage: { type: Object, default: null },
  // Auch für Bilder in Text-Seiten genutzt
  title: { type: String, default: 'Bilder auf dem Board' },
  subject: { type: String, default: 'Bilder auf Boards' },
})

const emit = defineEmits(['configured'])

const modal = ref(null)
const settingsModal = ref(null)

const settingsOrgs = computed(() => (props.storage
  ? [{ ID: props.storage.organizationId, Title: props.storage.organizationTitle, CanManageStorage: true }]
  : []))

function open() {
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

/** Ohne Umweg: wer einrichten darf, bekommt gleich das Formular, alle anderen den Hinweis */
function openDirect() {
  if (props.storage?.canManage) settingsModal.value?.open(props.storage.organizationId)
  else open()
}

function setUp() {
  close()
  settingsModal.value?.open(props.storage.organizationId)
}

function onSaved({ configured }) {
  if (configured) emit('configured')
}

defineExpose({ open, openDirect, close })
</script>
