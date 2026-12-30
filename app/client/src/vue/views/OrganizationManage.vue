<template>
  <div class="section section--OrganizationManagePage">
    <div class="section_content">

      <AppState v-if="loading" kind="loading">Lade Organisation…</AppState>

      <AppState v-else-if="!org">Organisation nicht gefunden.</AppState>

      <template v-else-if="!org.CanManageRoles && !org.CanManageMembers">
        <AppState>Keine Berechtigung, diese Organisation zu verwalten.</AppState>
      </template>

      <template v-else>
        <div class="org-manage_header">
          <AppOrgLogo :src="org.LogoURL" :alt="org.Title" :size="56" class="org-manage_logo" />
          <div class="org-manage_header-text">
            <h2 class="hl2 org-manage_title">{{ org.Title }}</h2>
            <p class="org-manage_subtitle">Organisation verwalten</p>
          </div>
          <AppButton
            v-if="org.Permissions?.includes('ORG_MANAGE_SETTINGS')"
            variant="secondary"
            class="org-manage_logo-btn"
            @click="settingsModal?.open()"
          >
            <SettingsIcon :size="16" aria-hidden="true" /> Einstellungen
          </AppButton>
        </div>

        <!-- Rollen & Berechtigungen -->
        <section v-if="org.CanManageRoles" class="org-manage_section">
          <div class="org-manage_section-heading">
            <h3 class="hl3">Rollen &amp; Berechtigungen</h3>
            <AppButton variant="primary" aria-label="Rolle anlegen" @click="openCreateRole">+ Neu</AppButton>
          </div>

          <AppState v-if="orgRolesStore.loading" kind="loading">Lade Rollen…</AppState>

          <div v-else class="org-manage_roles">
            <div v-for="role in orgRolesStore.roles" :key="role.ID" class="org-manage_role-card">
              <div class="org-manage_role-info">
                <span class="org-manage_role-title">{{ role.Title }}</span>
                <span class="org-manage_role-meta">
                  {{ role.Permissions.length }} Berechtigung{{ role.Permissions.length !== 1 ? 'en' : '' }}
                  · {{ role.MemberCount }} {{ role.MemberCount === 1 ? 'Person' : 'Personen' }}
                </span>
              </div>
              <div class="org-manage_role-actions">
                <AppIconButton variant="primary" :aria-label="`Rolle „${role.Title}“ bearbeiten`" @click="openEditRole(role)">
                  <PencilIcon aria-hidden="true" />
                </AppIconButton>
                <AppIconButton variant="danger" :aria-label="`Rolle „${role.Title}“ löschen`" @click="removeRole(role)">
                  <Trash2Icon aria-hidden="true" />
                </AppIconButton>
              </div>
            </div>
          </div>
        </section>

        <!-- Mitglieder -->
        <section v-if="org.CanManageMembers || org.CanManageRoles" class="org-manage_section">
          <div class="org-manage_section-heading">
            <h3 class="hl3">Mitglieder</h3>
            <div v-if="org.CanManageMembers" class="org-manage_heading-actions">
              <AppButton
                variant="primary"
                aria-haspopup="menu"
                aria-label="Neues Mitglied: Person einladen oder Gast anlegen"
                @click="openMemberCreateMenu"
              >+ Neu</AppButton>
              <ContextMenu ref="memberCreateMenu" />
            </div>
          </div>

          <div class="org-manage_members">
            <div v-for="m in org.Members" :key="m.MembershipID" class="org-manage_member">
              <AppAvatar :src="m.Avatar" alt="" img-class="org-manage_member-avatar" />
              <div class="org-manage_member-info">
                <span class="org-manage_member-name">
                  {{ m.Name }}
                  <span v-if="m.IsGuest" class="org-manage_guest-chip" title="Gast ohne eigenen Account">Gast</span>
                </span>
                <span class="org-manage_member-roles">
                  <span v-for="r in m.Roles" :key="r.ID" class="org-manage_role-chip">{{ r.Title }}</span>
                  <span v-if="!m.Roles.length" class="org-manage_role-chip org-manage_role-chip--empty">Keine Rolle</span>
                </span>
              </div>
              <div class="org-manage_member-actions">
                <AppIconButton
                  v-if="m.IsGuest && org.CanManageMembers"
                  variant="neutral"
                  :aria-label="`Gast ${m.Name} bearbeiten`"
                  title="Name, Essensvorliebe und Allergien bearbeiten"
                  @click="guestModal?.open(m)"
                >
                  <UserCogIcon class="icon-mask" aria-hidden="true" />
                </AppIconButton>
                <AppIconButton variant="primary" :aria-label="`Rollen von ${m.Name} zuweisen`" @click="openMemberRoles(m)">
                  <PencilIcon aria-hidden="true" />
                </AppIconButton>
                <AppIconButton
                  v-if="canRemove(m)"
                  variant="danger"
                  :aria-label="`${m.Name} aus der Organisation entfernen`"
                  title="Aus der Organisation entfernen"
                  :disabled="removingId === m.MembershipID"
                  @click="removeMember(m)"
                >
                  <Trash2Icon aria-hidden="true" />
                </AppIconButton>
              </div>
            </div>
          </div>

          <!-- Gast-Übernahmen: beim Beitritt "Ich bin Gast X" angegeben — Admin bestätigt -->
          <template v-if="org.CanManageMembers && org.GuestClaims?.length">
            <h4 class="org-manage_subheading">Gast-Übernahmen</h4>
            <div class="org-manage_members">
              <div v-for="claim in org.GuestClaims" :key="claim.MembershipID" class="org-manage_member org-manage_member--claim">
                <AppAvatar :src="claim.Avatar" alt="" img-class="org-manage_member-avatar" />
                <div class="org-manage_member-info">
                  <span class="org-manage_member-name">{{ claim.Name }}</span>
                  <span class="org-manage_member-meta">
                    <template v-if="claim.Username">@{{ claim.Username }} · </template>möchte den Gast <strong>{{ claim.Guest.Name }}</strong> übernehmen<template v-if="claim.IsApplicant"> (Bewerbung wird dabei angenommen)</template>
                  </span>
                </div>
                <div class="org-manage_member-actions">
                  <AppButton size="small" variant="secondary" :disabled="claimBusyId === claim.MembershipID" @click="resolveClaim(claim, false)">Ablehnen</AppButton>
                  <AppButton size="small" variant="primary" :disabled="claimBusyId === claim.MembershipID" @click="resolveClaim(claim, true)">Übernehmen</AppButton>
                </div>
              </div>
            </div>
          </template>

          <!-- Offene Einladungen: warten auf Annahme durch die Person (Dashboard) -->
          <template v-if="org.CanManageMembers && org.Invitations?.length">
            <h4 class="org-manage_subheading">Offene Einladungen</h4>
            <div class="org-manage_members">
              <div v-for="inv in org.Invitations" :key="inv.MembershipID" class="org-manage_member org-manage_member--invited">
                <AppAvatar :src="inv.Avatar" alt="" img-class="org-manage_member-avatar" />
                <div class="org-manage_member-info">
                  <span class="org-manage_member-name">{{ inv.Name }}</span>
                  <span class="org-manage_member-meta">
                    <template v-if="inv.Username">@{{ inv.Username }} · </template>eingeladen<template v-if="inv.InvitedBy"> von {{ inv.InvitedBy }}</template>
                  </span>
                </div>
                <AppButton size="small" variant="secondary" :disabled="cancellingId === inv.MembershipID" @click="cancelInvitation(inv)">
                  Zurückziehen
                </AppButton>
              </div>
            </div>
          </template>
        </section>
      </template>
    </div>

    <OrgMemberInviteModal v-if="org" ref="inviteModal" :organization-id="org.ID" @invited="onInvited" />
    <OrgGuestEditModal v-if="org" ref="guestModal" :organization-id="org.ID" :allergy-options="org.AllergyOptions ?? []" @saved="onGuestSaved" />

    <OrgRolesEditModal v-if="org" ref="roleModal" :organization-id="org.ID" />
    <OrgMemberRolesModal
      v-if="org"
      ref="memberRolesModal"
      :membership-id="editingMember?.MembershipID ?? 0"
      :member-name="editingMember?.Name ?? ''"
      :current-role-ids="editingMember?.Roles?.map(r => r.ID) ?? []"
      :available-roles="orgRolesStore.roles.map(r => ({ ID: r.ID, Title: r.Title }))"
      @saved="onMemberRolesSaved"
    />
    <OrgSettingsModal
      v-if="org"
      ref="settingsModal"
      :organization="org"
      @logo-saved="onLogoSaved"
      @cover-saved="url => { if (org) org.CoverURL = url }"
      @saved="onSettingsSaved"
    />
  </div>
</template>

<script setup>
import { ref, onMounted } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { orgPath } from '@utils/orgLinks'
import { usePageHeaderStore } from '@stores/pageHeader'
import { useOrgRolesStore } from '@stores/orgRoles'
import { apiGet, apiPost } from '@utils/api'
import OrgRolesEditModal from '@components/organizations/OrgRolesEditModal.vue'
import OrgMemberRolesModal from '@components/organizations/OrgMemberRolesModal.vue'
import OrgMemberInviteModal from '@components/organizations/OrgMemberInviteModal.vue'
import OrgGuestEditModal from '@components/organizations/OrgGuestEditModal.vue'
import { useOrganizationsStore } from '@stores/organizations'
import { useAuthStore } from '@stores/auth'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import AppAvatar from '@components/ui/AppAvatar.vue'
import AppOrgLogo from '@components/ui/AppOrgLogo.vue'
import OrgSettingsModal from '@components/organizations/OrgSettingsModal.vue'
import { SettingsIcon, Trash2Icon, UserCogIcon, PencilIcon } from '@lucide/vue'
import { toast } from '@utils/toast'
import { confirmDialog } from '@utils/confirm'
import AppState from '@components/ui/AppState.vue'
import ContextMenu from '@components/ui/ContextMenu.vue'

const route = useRoute()
const router = useRouter()
const orgRolesStore = useOrgRolesStore()

const org = ref(null)
const loading = ref(true)
const roleModal = ref(null)
const memberRolesModal = ref(null)
const editingMember = ref(null)

// ── Einstellungen (Logo, Totems, Speicher) ─────────
const settingsModal = ref(null)

function onLogoSaved(logoUrl) {
  if (org.value) org.value.LogoURL = logoUrl
}

// Bio/Benutzername übernehmen (neuer Benutzername = neue Adresse); Rollen neu laden,
// damit die Rollenverwaltung geänderte Totems ausgraut
function onSettingsSaved({ Username, Description } = {}) {
  if (org.value && Description !== undefined) org.value.Description = Description
  if (org.value && Username !== undefined && Username !== org.value.Username) {
    org.value.Username = Username
    router.replace(orgPath(org.value, '/manage'))
  }
  if (org.value?.CanManageRoles) orgRolesStore.fetchRoles(org.value.ID)
}

async function loadOrg() {
  loading.value = true
  try {
    const data = await apiGet(`/organizations/detail?username=${encodeURIComponent(route.params.username)}`, false)
    org.value = data.organization || null
    if (org.value) {
      usePageHeaderStore().setHeader('Organisation verwalten', org.value.Title)
      if (org.value.CanManageRoles) {
        await orgRolesStore.fetchRoles(org.value.ID)
      }
    }
  } finally {
    loading.value = false
  }
}

function openCreateRole() {
  roleModal.value?.open('new')
}

function openEditRole(role) {
  roleModal.value?.open(role.ID)
}

async function removeRole(role) {
  if (!await confirmDialog({ title: `Rolle „${role.Title}“ wirklich löschen?`, confirmLabel: 'Löschen', danger: true })) return
  const response = await orgRolesStore.deleteRole(role.ID)
  if (!response.success) {
    toast.error('Rolle konnte nicht gelöscht werden', { text: response.error || undefined })
  }
}

function openMemberRoles(member) {
  editingMember.value = member
  memberRolesModal.value?.open()
}

function onMemberRolesSaved(membership) {
  const member = org.value.Members.find(m => m.MembershipID === membership.ID)
  if (member) member.Roles = membership.Roles
}

// ── Einladungen ───────────────────────────────────
const organizationsStore = useOrganizationsStore()
const inviteModal = ref(null)
const cancellingId = ref(null)

// Nach dem Einladen neu laden — die Person steht dann unter "Offene Einladungen"
// (bzw. direkt bei den Mitgliedern, wenn sie sich schon beworben hatte)
async function onInvited() {
  await loadOrg()
  organizationsStore.fetchPendingCount()
}

async function onGuestSaved(message) {
  toast.success(message || 'Gast gespeichert')
  await loadOrg()
}

async function cancelInvitation(invitation) {
  if (!await confirmDialog({ title: `Einladung an ${invitation.Name} zurückziehen?`, confirmLabel: 'Zurückziehen', danger: true })) return
  cancellingId.value = invitation.MembershipID
  try {
    const response = await organizationsStore.cancelInvitation(invitation.MembershipID)
    if (!response.success) {
      toast.error('Einladung konnte nicht zurückgezogen werden', { text: response.error || undefined })
      return
    }
    org.value.Invitations = org.value.Invitations.filter(i => i.MembershipID !== invitation.MembershipID)
  } finally {
    cancellingId.value = null
  }
}

// ── Mitglieder entfernen ──────────────────────────
// Nicht sich selbst; Administratoren nur als Administrator (prüft auch der Server)
const authStore = useAuthStore()
const removingId = ref(null)

// ── Gäste ─────────────────────────────────────────
const guestModal = ref(null)
const memberCreateMenu = ref(null)

function openMemberCreateMenu(event) {
  memberCreateMenu.value?.open({ anchor: event.currentTarget }, [
    { label: 'Person einladen', onClick: () => inviteModal.value?.open() },
    { label: 'Gast anlegen', onClick: () => guestModal.value?.open() },
  ])
}
const claimBusyId = ref(null)

async function resolveClaim(claim, confirmClaim) {
  const ok = await confirmDialog(confirmClaim
    ? {
        title: `Gast „${claim.Guest.Name}“ an ${claim.Name} übergeben?`,
        text: `Alle Zusagen, Aufgaben und Daten des Gastes gehen auf ${claim.Name} über, der Gast wird gelöscht.`,
        confirmLabel: 'Übergeben',
      }
    : {
        title: `Übernahme von „${claim.Guest.Name}“ ablehnen?`,
        text: `${claim.Name} bleibt Mitglied, nur der Gast wird nicht übernommen.`,
        confirmLabel: 'Ablehnen',
        danger: true,
      })
  if (!ok) return
  claimBusyId.value = claim.MembershipID
  try {
    const response = await apiPost(`/organizations/${confirmClaim ? 'confirmGuestClaim' : 'rejectGuestClaim'}/${claim.MembershipID}`, {})
    if (!response.success) {
      toast.error('Das hat nicht geklappt', { text: response.error || undefined })
      return
    }
    toast.success(confirmClaim ? 'Übernahme bestätigt' : 'Übernahme abgelehnt', { text: response.message || undefined })
    await loadOrg()
    organizationsStore.fetchPendingCount()
  } finally {
    claimBusyId.value = null
  }
}

function canRemove(m) {
  if (!org.value?.CanManageMembers || m.MemberID === authStore.user?.ID) return false
  return !m.IsAdmin || !!org.value.Permissions?.includes('ORG_ADMIN')
}

async function removeMember(m) {
  const ok = await confirmDialog(m.IsGuest
    ? { title: `Gast ${m.Name} wirklich löschen?`, text: 'Seine Zu-/Absagen und Daten gehen dabei verloren.', confirmLabel: 'Löschen', danger: true }
    : {
        title: `${m.Name} aus „${org.value.Title}“ entfernen?`,
        text: 'Die Person verliert sofort den Zugriff auf alle Inhalte der Organisation. Sie kann später erneut eingeladen werden.',
        confirmLabel: 'Entfernen',
        danger: true,
      })
  if (!ok) return
  removingId.value = m.MembershipID
  try {
    const response = await apiPost(`/organizations/removeMember/${m.MembershipID}`, {})
    if (!response.success) {
      toast.error(m.IsGuest ? 'Gast konnte nicht gelöscht werden' : 'Mitglied konnte nicht entfernt werden', { text: response.error || undefined })
      return
    }
    org.value.Members = org.value.Members.filter(x => x.MembershipID !== m.MembershipID)
    toast.success(m.IsGuest ? 'Gast gelöscht' : 'Mitglied entfernt', { text: response.message || undefined })
    // Rollen zeigen die Zahl ihrer Mitglieder
    if (org.value.CanManageRoles) orgRolesStore.fetchRoles(org.value.ID)
  } finally {
    removingId.value = null
  }
}

onMounted(() => {
  usePageHeaderStore().setHeader('Organisation verwalten', '')
  loadOrg()
})
</script>
