<!--
  Organisationseinstellungen (Recht ORG_MANAGE_SETTINGS): Logo und Coverbild (Datei
  wählen oder per Drag & Drop, danach zuschneiden; beide sofort gespeichert), Bio, welche Totems die Organisation nutzt
  und der Bunny-Speicher für Fotos und Bilder. `saved` liefert { Username, Description }.

    <OrgSettingsModal ref="settingsModal" :organization="org" @logo-saved="…" @saved="…" />
    settingsModal.value.open()
-->
<template>
  <AppModal ref="modal" class="org-settings-modal" title="Organisationseinstellungen" @close="requestClose">
    <!-- Profil: Logo, Coverbild, Benutzername, Bio -->
    <section class="org-settings-modal_section">
      <h3 class="org-settings-modal_title">Profil</h3>
      <span class="org-settings-modal_subtitle">Logo</span>
      <div class="org-settings-modal_logo-row">
        <AppOrgLogo :src="logoUrl" :alt="organization.Title" :size="72" />
        <label
          class="org-settings-modal_dropzone"
          :class="{ 'is-dragging': dragging === 'logo' }"
          @dragenter.prevent="onDragEnter('logo')"
          @dragover.prevent
          @dragleave="onDragLeave('logo')"
          @drop.prevent="onDrop('logo', $event)"
        >
          <ImageUpIcon :size="22" aria-hidden="true" />
          <span>
            <strong>Bild hierher ziehen</strong> oder klicken, um eins auszuwählen
            <small>PNG oder JPEG, bis 25 MB — danach zuschneiden</small>
          </span>
          <input
            type="file"
            accept="image/jpeg,image/png"
            class="file-input-hidden"
            @change="onFileSelected('logo', $event)"
          >
        </label>
      </div>
      <p v-if="imageError.logo" class="app-modal_error">{{ imageError.logo }}</p>

      <span class="org-settings-modal_subtitle">Coverbild</span>
      <label
        class="org-settings-modal_cover"
        :class="{ 'is-dragging': dragging === 'cover', 'has-image': coverUrl }"
        @dragenter.prevent="onDragEnter('cover')"
        @dragover.prevent
        @dragleave="onDragLeave('cover')"
        @drop.prevent="onDrop('cover', $event)"
      >
        <img v-if="coverUrl" :src="coverUrl" alt="" class="org-settings-modal_cover-img">
        <span class="org-settings-modal_cover-hint">
          <ImageUpIcon :size="22" aria-hidden="true" />
          <strong>{{ coverUrl ? 'Coverbild ersetzen' : 'Bild hierher ziehen' }}</strong>
          <small>oder klicken · breites Format (4 : 1), Wichtiges in die Mitte</small>
        </span>
        <input
          type="file"
          accept="image/jpeg,image/png"
          class="file-input-hidden"
          @change="onFileSelected('cover', $event)"
        >
      </label>
      <div v-if="coverUrl" class="org-settings-modal_cover-actions">
        <AppButton variant="secondary" size="small" :disabled="removingCover" @click="removeCover">
          {{ removingCover ? 'Entferne…' : 'Coverbild entfernen' }}
        </AppButton>
      </div>
      <p v-if="imageError.cover" class="app-modal_error">{{ imageError.cover }}</p>

      <div class="modalform org-settings-modal_bio">
      <label class="field">
        Benutzername
        <span class="org-settings-modal_username">
          <span aria-hidden="true">@</span>
          <input
            :value="username"
            type="text"
            :disabled="loading"
            placeholder="z. B. mein-verein"
            autocomplete="off"
            @input="onUsernameInput"
          >
        </span>
        <small class="org-settings-modal_hint">
          Adresse der Organisationsseite (/organizations/{{ username || 'benutzername' }}). Ändert ihr ihn, funktionieren alte Links nicht mehr.
        </small>
      </label>
      <label class="field">
        <span class="org-settings-modal_bio-head">
          Bio
          <small :class="{ 'is-over': bio.length > BIO_MAX }">{{ bio.length }} / {{ BIO_MAX }}</small>
        </span>
        <textarea
          v-model="bio"
          rows="4"
          :disabled="loading"
          placeholder="Wer seid ihr, was macht ihr? Erscheint auf der Seite eurer Organisation."
        />
      </label>
      </div>
    </section>

    <!-- Totems -->
    <section class="org-settings-modal_section">
      <h3 class="org-settings-modal_title">Totems</h3>
      <p class="org-settings-modal_intro">
        Welche Bereiche eure Organisation nutzt. Ausgeschaltete Totems verschwinden für alle Mitglieder aus dem Menü; die zugehörigen Berechtigungen sind dann ohne Wirkung.
      </p>
      <p v-if="loading" class="org-settings-modal_intro">Lade Einstellungen…</p>
      <div v-else class="org-settings-modal_totems">
        <label v-for="totem in totems" :key="totem.key" class="org-settings-modal_totem">
          <span class="org-settings-modal_totem-text">
            <span class="org-settings-modal_totem-label">{{ totem.label }}</span>
            <small>{{ totem.description }}</small>
          </span>
          <span class="toggle-switch">
            <input v-model="form[totem.key]" type="checkbox" role="switch" class="toggle-switch_input">
            <span class="toggle-switch_track" />
          </span>
        </label>
      </div>
    </section>

    <!-- Speicher -->
    <section class="org-settings-modal_section org-settings-modal_storage">
      <div>
        <h3 class="org-settings-modal_title">Speicher</h3>
        <p class="org-settings-modal_intro">
          Fotos und Bilder auf Boards und Sitzplänen liegen im eigenen Bunny-Speicher der Organisation.
        </p>
      </div>
      <AppButton variant="secondary" @click="storageModal?.open(organization.ID)">Speicher einrichten</AppButton>
    </section>

    <div v-if="error" class="app-modal_error">{{ error }}</div>

    <template #actions>
      <AppButton variant="primary" :disabled="saving || loading || !dirty" @click="save">
        {{ saving ? 'Speichern…' : 'Speichern' }}
      </AppButton>
    </template>
  </AppModal>

  <ImageCropModal
    ref="coverCropModal"
    title="Coverbild zuschneiden"
    :upload-url="`/organizations/uploadCover/${organization.ID}`"
    response-field="CoverURL"
    shape="rect"
    :aspect-ratio="4"
    :output-size="1600"
    @saved="onCoverSaved"
  />
  <ImageCropModal
    ref="cropModal"
    title="Logo zuschneiden"
    :upload-url="`/organizations/uploadLogo/${organization.ID}`"
    response-field="LogoURL"
    shape="square"
    @saved="onLogoSaved"
  />
  <PhotoStorageSettingsModal
    ref="storageModal"
    :organizations="[{ ID: organization.ID, Title: organization.Title, CanManageStorage: true }]"
  />
</template>

<script setup>
import { ref, reactive, computed } from 'vue'
import { ImageUpIcon } from '@lucide/vue'
import { apiGet, apiPut, apiDelete } from '@utils/api'
import { confirmDialog } from '@utils/confirm'
import { toast } from '@utils/toast'
import { useAuthStore } from '@stores/auth'
import AppButton from '@components/ui/AppButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppOrgLogo from '@components/ui/AppOrgLogo.vue'
import ImageCropModal from '@components/ui/ImageCropModal.vue'
import PhotoStorageSettingsModal from '@components/photos/PhotoStorageSettingsModal.vue'

const props = defineProps({
  organization: { type: Object, required: true },
})
const emit = defineEmits(['saved', 'logo-saved', 'cover-saved'])

const authStore = useAuthStore()

const modal = ref(null)
const cropModal = ref(null)
const storageModal = ref(null)

const loading = ref(false)
const saving = ref(false)
const error = ref(null)
const totems = ref([])
const form = reactive({})
const logoUrl = ref(null)
const BIO_MAX = 1000
const bio = ref('')
const savedBio = ref('')
const username = ref('')
const savedUsername = ref('')

const totemsDirty = computed(() => totems.value.some(t => !!form[t.key] !== t.enabled))
const dirty = computed(() => totemsDirty.value
  || bio.value.trim() !== savedBio.value
  || username.value !== savedUsername.value)

// ── Öffnen / Schließen ─────────────────────────────

async function open() {
  error.value = null
  imageError.logo = imageError.cover = null
  logoUrl.value = props.organization.LogoURL
  coverUrl.value = props.organization.CoverURL || null
  setBio(props.organization.Description)
  setUsername(props.organization.Username)
  modal.value?.open()
  loading.value = true
  try {
    const data = await apiGet(`/organizations/settings/${props.organization.ID}`, false)
    setTotems(data.totems || [])
    setBio(data.Description)
    setUsername(data.Username)
    coverUrl.value = data.CoverURL || null
  } catch (err) {
    error.value = err.message || 'Einstellungen konnten nicht geladen werden.'
  } finally {
    loading.value = false
  }
}

function setTotems(list) {
  totems.value = list
  Object.keys(form).forEach(key => delete form[key])
  list.forEach(t => { form[t.key] = t.enabled })
}

function setBio(value) {
  bio.value = savedBio.value = value || ''
}

function setUsername(value) {
  username.value = savedUsername.value = value || ''
}

// Wie beim Anlegen: live zu einem gültigen Benutzernamen bereinigen
// (Backend-Regex ^[a-z0-9][a-z0-9._-]*$)
function onUsernameInput(event) {
  username.value = event.target.value
    .toLowerCase()
    .replace(/\s+/g, '_')
    .replace(/[^a-z0-9._-]/g, '')
    .replace(/^[^a-z0-9]+/, '')
  event.target.value = username.value
}

function close() {
  modal.value?.close()
}

async function requestClose() {
  if (saving.value) return
  if (dirty.value && !await confirmDialog({ title: 'Ungespeicherte Änderungen verwerfen?', text: 'Die Änderungen sind noch nicht gespeichert.', confirmLabel: 'Verwerfen', danger: true })) return
  close()
}

async function save() {
  if (bio.value.length > BIO_MAX) {
    error.value = `Die Bio darf höchstens ${BIO_MAX} Zeichen lang sein.`
    return
  }
  const totemsChanged = totemsDirty.value
  saving.value = true
  error.value = null
  try {
    const response = await apiPut(`/organizations/settings/${props.organization.ID}`, {
      Username: username.value,
      Description: bio.value.trim(),
      Totems: { ...form },
    })
    if (response?.success === false) throw new Error(response.error || 'Speichern fehlgeschlagen.')
    setTotems(response.totems || [])
    setBio(response.Description)
    setUsername(response.Username)
    toast.success('Einstellungen gespeichert')
    // Menü und Totem-Zugriff des eigenen Kontos sofort nachziehen
    if (totemsChanged) await authStore.refreshUser()
    emit('saved', { Username: savedUsername.value || null, Description: savedBio.value })
  } catch (err) {
    error.value = err.message || 'Speichern fehlgeschlagen.'
  } finally {
    saving.value = false
  }
}

// ── Logo & Coverbild (werden sofort gespeichert) ──
const coverCropModal = ref(null)
const coverUrl = ref(null)
const removingCover = ref(false)
const imageError = reactive({ logo: null, cover: null })
const dragging = ref(null) // 'logo' | 'cover' | null
const dragDepth = { logo: 0, cover: 0 }

function onDragEnter(kind) {
  dragDepth[kind] += 1
  dragging.value = kind
}

function onDragLeave(kind) {
  dragDepth[kind] = Math.max(0, dragDepth[kind] - 1)
  if (!dragDepth[kind] && dragging.value === kind) dragging.value = null
}

function onDrop(kind, event) {
  dragDepth[kind] = 0
  dragging.value = null
  pickFile(kind, event.dataTransfer?.files?.[0])
}

function onFileSelected(kind, event) {
  const file = event.target.files?.[0]
  event.target.value = ''
  pickFile(kind, file)
}

function pickFile(kind, file) {
  imageError[kind] = null
  if (!file) return
  if (!['image/jpeg', 'image/png'].includes(file.type)) {
    imageError[kind] = 'Nur PNG und JPEG sind erlaubt.'
    return
  }
  if (file.size > 25 * 1024 * 1024) {
    imageError[kind] = 'Das Bild darf maximal 25 MB groß sein.'
    return
  }
  ;(kind === 'cover' ? coverCropModal : cropModal).value?.open(file)
}

function onLogoSaved(url) {
  logoUrl.value = url
  toast.success('Logo gespeichert')
  emit('logo-saved', url)
}

function onCoverSaved(url) {
  coverUrl.value = url
  toast.success('Coverbild gespeichert')
  emit('cover-saved', url)
}

async function removeCover() {
  if (!await confirmDialog({
    title: 'Coverbild entfernen?',
    text: 'Die Organisationsseite zeigt danach wieder die farbige Fläche.',
    confirmLabel: 'Entfernen',
    danger: true,
  })) return
  removingCover.value = true
  imageError.cover = null
  try {
    const response = await apiDelete(`/organizations/uploadCover/${props.organization.ID}`)
    if (response?.success === false) throw new Error(response.error)
    coverUrl.value = null
    toast.success('Coverbild entfernt')
    emit('cover-saved', null)
  } catch (err) {
    imageError.cover = err.message || 'Das Coverbild konnte nicht entfernt werden.'
  } finally {
    removingCover.value = false
  }
}

defineExpose({ open, close })
</script>
