<!--
  Rollen & Berechtigungen einer Organisation in einem Modal bearbeiten:
  links (Desktop) bzw. oben als Dropdown (Handy) die Rollen, rechts die Rechte
  als Schalter mit Suche. Änderungen werden je Rolle als Entwurf gehalten — man
  kann zwischen den Rollen wechseln, ohne etwas zu verlieren, und speichert alle
  geänderten Rollen auf einmal.

    <OrgRolesEditModal ref="rolesModal" :organization-id="org.ID" />
    rolesModal.value.open(roleId)   // bestimmte Rolle
    rolesModal.value.open('new')    // gleich eine neue Rolle anlegen
-->
<template>
  <AppModal ref="modal" class="app-modal--wide org-roles-edit-modal" title="Rollen & Berechtigungen" @close="requestClose">
    <div class="org-roles-edit-modal_layout">

      <!-- Desktop: Rollenliste -->
      <nav class="org-roles-edit-modal_roles" aria-label="Rollen">
        <ul class="org-roles-edit-modal_role-list">
          <li v-for="draft in draftList" :key="draft.key">
            <button
              type="button"
              class="org-roles-edit-modal_role"
              :class="{ 'is-active': draft.key === selectedKey }"
              :aria-current="draft.key === selectedKey ? 'true' : undefined"
              @click="select(draft.key)"
            >
              <span class="org-roles-edit-modal_role-title">
                {{ draft.Title.trim() || 'Neue Rolle' }}
                <span v-if="isDirty(draft)" class="org-roles-edit-modal_dirty" title="Ungespeicherte Änderungen" />
              </span>
              <span class="org-roles-edit-modal_role-meta">{{ roleMeta(draft) }}</span>
            </button>
          </li>
        </ul>
        <AppButton variant="secondary" class="org-roles-edit-modal_add" @click="addRole">
          <PlusIcon :size="16" aria-hidden="true" /> Neue Rolle
        </AppButton>
      </nav>

      <!-- Rechte der gewählten Rolle -->
      <section v-if="current" class="org-roles-edit-modal_detail">
        <div class="org-roles-edit-modal_head modalform">
          <!-- Handy: Rolle per Dropdown wählen -->
          <div class="org-roles-edit-modal_picker">
            <label class="field">
              Rolle
              <select :value="selectedKey" @change="onPick($event.target.value)">
                <option v-for="draft in draftList" :key="draft.key" :value="draft.key">
                  {{ (draft.Title.trim() || 'Neue Rolle') + (isDirty(draft) ? ' •' : '') }}
                </option>
                <option value="__new">+ Neue Rolle</option>
              </select>
            </label>
          </div>

          <label class="field">
            Titel *
            <input
              ref="titleInput"
              v-model="current.Title"
              type="text"
              placeholder="z.B. Kassenwart"
              maxlength="100"
              required
            />
          </label>

          <AppSearchBar
            v-model="search"
            class="org-roles-edit-modal_search"
            placeholder="Berechtigung suchen…"
          />
        </div>

        <div class="org-roles-edit-modal_permissions">
          <!-- Administrator: übergreifend, steht über allen Kategorien -->
          <div v-if="orgRolesStore.admin" class="org-roles-edit-modal_admin" :class="{ 'is-on': isAdmin }">
            <div class="org-roles-edit-modal_permission">
              <span class="org-roles-edit-modal_permission-label">
                <label :for="adminInputId" class="org-roles-edit-modal_permission-name">{{ orgRolesStore.admin.label }}</label>
              </span>
              <span class="org-roles-edit-modal_controls">
                <PermissionHelpButton :code="ADMIN" />
                <span class="toggle-switch">
                  <input
                    :id="adminInputId"
                    type="checkbox"
                    role="switch"
                    class="toggle-switch_input"
                    :checked="isAdmin"
                    @change="setPermission(ADMIN, $event.target.checked)"
                  >
                  <label :for="adminInputId" class="toggle-switch_track" />
                </span>
              </span>
            </div>
          </div>

          <p v-if="isAdmin" class="org-roles-edit-modal_hint" role="status">
            Diese Rolle darf durch die Administrator-Berechtigung alles und sieht alle Totems. Die einzelnen Einstellungen spielen keine Rolle, solange sie aktiv ist.
          </p>

          <div class="org-roles-edit-modal_categories" :class="{ 'is-disabled': isAdmin }" :inert="isAdmin || undefined">
            <p v-if="!filteredCategories.length" class="org-roles-edit-modal_empty">
              Keine Berechtigung gefunden für „{{ search }}“.
            </p>

            <div
              v-for="cat in filteredCategories"
              :key="cat.name"
              class="org-roles-edit-modal_category"
              :class="{ 'is-org-off': cat.offTotem }"
            >
              <div class="org-roles-edit-modal_category-head">
                <h3 class="org-roles-edit-modal_category-title">{{ cat.name }}</h3>
                <button
                  v-if="!isAdmin && cat.toggleable.length > 1"
                  type="button"
                  class="org-roles-edit-modal_category-all"
                  @click="toggleCategory(cat)"
                >{{ cat.allOn ? 'Alle aus' : 'Alle an' }}</button>
              </div>
              <p v-if="cat.offTotem" class="org-roles-edit-modal_org-off">
                Das Totem „{{ cat.offTotem }}“ ist für die Organisation ausgeschaltet. Diese Berechtigungen wirken erst, wenn es in den Organisationseinstellungen wieder an ist.
              </p>

              <div
                v-for="perm in cat.permissions"
                :key="perm.code"
                class="org-roles-edit-modal_permission"
                :class="{ 'is-implied': locked(perm.code), 'is-org-off': orgOff(perm.code) }"
              >
                <span class="org-roles-edit-modal_permission-label">
                  <label :for="inputId(perm.code)" class="org-roles-edit-modal_permission-name">{{ perm.label }}</label>
                  <small v-if="impliedReason(perm.code)" class="org-roles-edit-modal_permission-note">
                    {{ impliedReason(perm.code) }}
                  </small>
                  <small v-else-if="isTotem(perm.code) && orgOff(perm.code)" class="org-roles-edit-modal_permission-note">
                    Für die Organisation ausgeschaltet
                  </small>
                </span>
                <span class="org-roles-edit-modal_controls">
                  <PermissionHelpButton :code="perm.code" />
                  <span class="toggle-switch">
                    <input
                      :id="inputId(perm.code)"
                      type="checkbox"
                      role="switch"
                      class="toggle-switch_input"
                      :checked="isOn(perm.code)"
                      :disabled="locked(perm.code)"
                      @change="setPermission(perm.code, $event.target.checked)"
                    >
                    <label :for="inputId(perm.code)" class="toggle-switch_track" />
                  </span>
                </span>
              </div>
            </div>
          </div>
        </div>
      </section>
    </div>

    <div v-if="error" class="app-modal_error">{{ error }}</div>

    <template #actions>
      <AppIconButton
        v-if="current && !current.isNew"
        variant="danger"
        class="org-roles-edit-modal_delete"
        :aria-label="`Rolle „${current.Title}“ löschen`"
        :disabled="saving"
        @click="removeCurrent"
      >
        <Trash2Icon aria-hidden="true" />
      </AppIconButton>
      <AppButton v-else-if="current?.isNew" variant="secondary" :disabled="saving" @click="discardCurrent">
        Verwerfen
      </AppButton>
      <AppButton variant="primary" :disabled="saving || !dirtyDrafts.length || hasEmptyTitle" @click="saveAll">
        {{ saveLabel }}
      </AppButton>
    </template>
  </AppModal>

  <!-- Erklärung einer Berechtigung (aus dem (?)) -->
  <AppModal ref="helpModal" class="org-permission-help-modal" :title="helpInfo?.label ?? ''" @close="helpModal?.close()">
    <template v-if="helpInfo">
      <p class="org-permission-help-modal_where">
        <MapPinIcon :size="15" aria-hidden="true" /> {{ helpInfo.where }}
      </p>
      <p class="org-permission-help-modal_text">{{ helpInfo.text }}</p>
    </template>
  </AppModal>
</template>

<script setup>
import { ref, reactive, computed, nextTick, onMounted, h } from 'vue'
import { PlusIcon, CircleHelpIcon, MapPinIcon, Trash2Icon } from '@lucide/vue'
import { useOrgRolesStore } from '@stores/orgRoles'
import { useAuthStore } from '@stores/auth'
import { toast } from '@utils/toast'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import AppModal from '@components/ui/AppModal.vue'
import AppSearchBar from '@components/ui/AppSearchBar.vue'
import { confirmDialog } from '@utils/confirm'

const props = defineProps({
  organizationId: { type: Number, required: true },
})

const ADMIN = 'ORG_ADMIN'
// Totems laufen als Pseudo-Codes durch dieselbe Liste wie die Rechte ("TOTEM:photos")
const TOTEM = 'TOTEM:'
const isTotem = code => code.startsWith(TOTEM)
const totemKey = code => code.slice(TOTEM.length)

const orgRolesStore = useOrgRolesStore()
const authStore = useAuthStore()

const modal = ref(null)
const titleInput = ref(null)
const drafts = reactive([])
const selectedKey = ref(null)
const search = ref('')
const saving = ref(false)
const error = ref(null)
let newCounter = 0

// ── Entwürfe ───────────────────────────────────────

function draftFromRole(role) {
  return {
    key: String(role.ID),
    ID: role.ID,
    isNew: false,
    Title: role.Title,
    Permissions: [...(role.Permissions || [])],
    HiddenTotems: [...(role.HiddenTotems || [])],
    MemberCount: role.MemberCount ?? 0,
    original: {
      Title: role.Title,
      Permissions: [...(role.Permissions || [])].sort(),
      HiddenTotems: [...(role.HiddenTotems || [])].sort(),
    },
  }
}

function newDraft() {
  newCounter += 1
  return {
    key: `new-${newCounter}`,
    ID: null,
    isNew: true,
    Title: '',
    Permissions: [],
    HiddenTotems: [],
    MemberCount: 0,
    original: null,
  }
}

const draftList = computed(() => drafts)
const current = computed(() => drafts.find(d => d.key === selectedKey.value) ?? null)

function isDirty(draft) {
  if (draft.isNew) return true
  if (draft.Title.trim() !== draft.original.Title) return true
  return !sameList(draft.Permissions, draft.original.Permissions)
    || !sameList(draft.HiddenTotems, draft.original.HiddenTotems)
}

function sameList(list, sortedOriginal) {
  const now = [...list].sort()
  return now.length === sortedOriginal.length && now.every((v, i) => v === sortedOriginal[i])
}

const dirtyDrafts = computed(() => drafts.filter(isDirty))
const hasEmptyTitle = computed(() => dirtyDrafts.value.some(d => !d.Title.trim()))

const saveLabel = computed(() => {
  if (saving.value) return 'Speichern…'
  const n = dirtyDrafts.value.length
  return n > 1 ? `${n} Rollen speichern` : 'Speichern'
})

function roleMeta(draft) {
  if (draft.isNew) return 'Noch nicht gespeichert'
  if (draft.Permissions.includes(ADMIN)) return 'Darf alles'
  const p = draft.Permissions.length
  const m = draft.MemberCount
  const t = draft.HiddenTotems.filter(key => orgRolesStore.totems.some(x => x.key === key)).length
  return `${p} ${p === 1 ? 'Recht' : 'Rechte'}${t ? ` · ${t} ${t === 1 ? 'Totem' : 'Totems'} aus` : ''} · ${m} ${m === 1 ? 'Person' : 'Personen'}`
}

// ── Auswahl ────────────────────────────────────────

function select(key) {
  selectedKey.value = key
  error.value = null
}

function addRole() {
  const draft = newDraft()
  drafts.push(draft)
  select(draft.key)
  search.value = ''
  nextTick(() => titleInput.value?.focus())
}

function onPick(value) {
  if (value === '__new') addRole()
  else select(value)
}

// ── Rechte ─────────────────────────────────────────

const isAdmin = computed(() => current.value?.Permissions.includes(ADMIN) ?? false)

// ── Beschreibungen (?) ─────────────────────────────

const uid = `org-roles-${Math.random().toString(36).slice(2)}`
const inputId = code => `${uid}-${code.replace(':', '-')}`
const adminInputId = inputId(ADMIN)
const helpModal = ref(null)
const helpCode = ref(null)

// { label, where, text } für Rechte und Totems
function info(code) {
  if (isTotem(code)) {
    const totem = orgRolesStore.totems.find(t => t.key === totemKey(code))
    return totem ? { label: `Totem „${totem.label}“`, where: 'Menü und Zugriff in der App', text: totem.description } : null
  }
  const d = orgRolesStore.descriptions[code]
  if (!d?.text) return null
  const label = code === ADMIN
    ? orgRolesStore.admin?.label
    : Object.values(orgRolesStore.categories).find(perms => code in perms)?.[code]
  return { label: label ?? code, where: d.where, text: d.text }
}
const describe = code => info(code)?.text ?? ''
const helpInfo = computed(() => (helpCode.value ? info(helpCode.value) : null))

function openHelp(code) {
  helpCode.value = code
  helpModal.value?.open()
}

// Kleines (?) neben dem Schalter: öffnet die Erklärung als eigenes Popup
const PermissionHelpButton = props => describe(props.code) ? h('button', {
  type: 'button',
  class: 'org-roles-edit-modal_help-btn',
  'aria-label': 'Was erlaubt das?',
  'aria-haspopup': 'dialog',
  onClick: () => openHelp(props.code),
}, [h(CircleHelpIcon, { size: 15, 'aria-hidden': 'true' })]) : null
PermissionHelpButton.props = ['code']

// Notizen-Totem: "bearbeiten" schließt "ansehen" ein (NOTES_X_EDIT → NOTES_X_VIEW)
function editCodeFor(code) {
  return code.startsWith('NOTES_') && code.endsWith('_VIEW') ? code.replace(/_VIEW$/, '_EDIT') : null
}

function impliedReason(code) {
  if (!current.value || code === ADMIN || isTotem(code)) return ''
  if (isAdmin.value) return ''
  const edit = editCodeFor(code)
  if (edit && current.value.Permissions.includes(edit)) return 'Im Bearbeiten-Recht enthalten'
  return ''
}

const implied = code => isAdmin.value || impliedReason(code) !== ''

// Gespeicherter Zustand ohne Einschlüsse: Recht gesetzt bzw. Totem nicht ausgeblendet
function rawOn(code) {
  if (!current.value) return false
  return isTotem(code)
    ? !current.value.HiddenTotems.includes(totemKey(code))
    : current.value.Permissions.includes(code)
}
const isOn = code => implied(code) || rawOn(code)

// Totem für die ganze Organisation aus: das Totem selbst und alle Rechte, die es brauchen
const totemInfo = key => orgRolesStore.totems.find(t => t.key === key)
const codeCategory = computed(() => {
  const map = {}
  for (const [name, perms] of Object.entries(orgRolesStore.categories)) {
    for (const code of Object.keys(perms)) map[code] = name
  }
  return map
})
function offTotemFor(code) {
  const key = isTotem(code) ? totemKey(code) : orgRolesStore.categoryTotems[codeCategory.value[code]]
  const totem = key ? totemInfo(key) : null
  return totem && totem.enabled === false ? totem : null
}
const orgOff = code => !!offTotemFor(code)
const locked = code => implied(code) || orgOff(code)

function setPermission(code, on) {
  if (isTotem(code)) {
    const hidden = current.value.HiddenTotems
    const key = totemKey(code)
    const isHidden = hidden.includes(key)
    if (on && isHidden) hidden.splice(hidden.indexOf(key), 1)
    if (!on && !isHidden) hidden.push(key)
    return
  }
  const perms = current.value.Permissions
  const has = perms.includes(code)
  if (on && !has) perms.push(code)
  if (!on && has) perms.splice(perms.indexOf(code), 1)
}

function toggleCategory(cat) {
  const on = !cat.allOn
  cat.toggleable.forEach(code => setPermission(code, on))
}

// Suche über Bezeichnung, Kategorie und Code; ohne Treffer fällt die Kategorie weg
const filteredCategories = computed(() => {
  const words = search.value.toLowerCase().split(/\s+/).filter(Boolean)
  const result = []
  // Totems zuerst, dann die Rechte-Kategorien
  const totems = Object.fromEntries(orgRolesStore.totems.map(t => [TOTEM + t.key, t.label]))
  const entries = [...(orgRolesStore.totems.length ? [['Totems', totems]] : []), ...Object.entries(orgRolesStore.categories)]
  for (const [name, perms] of entries) {
    const catMatch = words.length && words.every(w => name.toLowerCase().includes(w))
    const permissions = Object.entries(perms)
      .map(([code, label]) => ({ code, label }))
      .filter(({ code, label }) => {
        if (!words.length || catMatch) return true
        const hay = `${label} ${name} ${code} ${describe(code)}`.toLowerCase()
        return words.every(w => hay.includes(w))
      })
    if (!permissions.length) continue
    const toggleable = permissions.map(p => p.code).filter(code => code !== ADMIN && !locked(code))
    const off = name === 'Totems' ? null : totemInfo(orgRolesStore.categoryTotems[name])
    result.push({
      name,
      offTotem: off && off.enabled === false ? off.label : null,
      permissions,
      toggleable,
      allOn: toggleable.length > 0 && toggleable.every(rawOn),
    })
  }
  return result
})

// ── Öffnen / Schließen ─────────────────────────────

function open(roleId = null) {
  drafts.splice(0, drafts.length, ...orgRolesStore.roles.map(draftFromRole))
  search.value = ''
  error.value = null
  if (roleId === 'new' || !drafts.length) {
    addRole()
  } else {
    const wanted = drafts.find(d => d.ID === roleId)
    select((wanted ?? drafts[0]).key)
  }
  modal.value?.open()
}

function close() {
  modal.value?.close()
}

async function requestClose() {
  if (saving.value) return
  const n = dirtyDrafts.value.length
  if (n && !await confirmDialog({
    title: 'Ungespeicherte Änderungen verwerfen?',
    text: n === 1 ? 'Es gibt ungespeicherte Änderungen an einer Rolle.' : `Es gibt ungespeicherte Änderungen an ${n} Rollen.`,
    confirmLabel: 'Verwerfen',
    danger: true,
  })) {
    return
  }
  close()
}

function discardCurrent() {
  const idx = drafts.findIndex(d => d.key === selectedKey.value)
  if (idx === -1) return
  drafts.splice(idx, 1)
  if (drafts.length) select(drafts[Math.max(0, idx - 1)].key)
  else close()
}

// ── Speichern / Löschen ────────────────────────────

async function saveAll() {
  if (!dirtyDrafts.value.length || hasEmptyTitle.value) return
  saving.value = true
  error.value = null
  let saved = 0
  let created = 0

  for (const draft of dirtyDrafts.value) {
    const payload = { Title: draft.Title.trim(), Permissions: [...draft.Permissions], HiddenTotems: [...draft.HiddenTotems] }
    let response
    try {
      response = draft.isNew
        ? await orgRolesStore.createRole({ ...payload, OrganizationID: props.organizationId }, { silent: true })
        : await orgRolesStore.updateRole(draft.ID, payload, { silent: true })
    } catch (err) {
      response = { success: false, error: err.message }
    }

    if (!response?.success) {
      // Bei der fehlerhaften Rolle stehen bleiben, die übrigen Entwürfe bleiben erhalten
      select(draft.key)
      error.value = `${payload.Title}: ${response?.error || 'Fehler beim Speichern der Rolle.'}`
      break
    }

    const role = response.data.role
    if (draft.isNew) created += 1
    const wasSelected = selectedKey.value === draft.key
    Object.assign(draft, draftFromRole(role))
    if (wasSelected) selectedKey.value = draft.key
    saved += 1
  }

  saving.value = false
  if (saved) {
    // Eigene Rolle könnte betroffen sein: Menü/Totems sofort nachziehen
    authStore.refreshUser()
    toast.success(saved > 1 ? `${saved} Rollen gespeichert` : (created ? 'Rolle angelegt' : 'Rolle gespeichert'))
  }
}

async function removeCurrent() {
  const draft = current.value
  if (!draft || draft.isNew) return
  const people = draft.MemberCount
    ? ` ${draft.MemberCount} ${draft.MemberCount === 1 ? 'Person verliert' : 'Personen verlieren'} damit diese Rolle.`
    : ''
  if (!await confirmDialog({ title: `Rolle „${draft.original.Title}“ wirklich löschen?`, text: people.trim(), confirmLabel: 'Löschen', danger: true })) return

  saving.value = true
  error.value = null
  try {
    const response = await orgRolesStore.deleteRole(draft.ID)
    if (response.success) {
      discardCurrent()
    } else {
      error.value = response.error || 'Rolle konnte nicht gelöscht werden.'
    }
  } catch (err) {
    error.value = err.message || 'Rolle konnte nicht gelöscht werden.'
  } finally {
    saving.value = false
  }
}

onMounted(() => orgRolesStore.fetchCatalogue())

defineExpose({ open, close })
</script>
