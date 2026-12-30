<template>
    <section class="section--OrganizationDetailPage">
        <AppState v-if="loading" kind="loading">Lade Organisation…</AppState>

        <AppState v-else-if="loadError" kind="error" @retry="reload">Fehler beim Laden: {{ loadError }}</AppState>

        <AppState v-else-if="notFound" class="org-detail-notfound">Organisation <strong>@{{ route.params.username }}</strong> nicht gefunden.</AppState>

        <template v-else-if="org">
            <div class="org-detail-hero">
                <div class="org-detail-hero_cover">
                <img v-if="org.CoverURL" :src="org.CoverURL" :alt="`${org.Title} Cover`" class="org-detail-hero_cover-img">
                <div v-else class="org-detail-hero_cover-placeholder" />
                </div>

                <div class="org-detail-hero_logo-wrap">
                <AppOrgLogo
                    :src="org.LogoURL"
                    :alt="`${org.Title} Logo`"
                    :name="org.Title"
                    class="org-detail-hero_logo"
                />
                </div>
            </div>

            <div class="section_content org-detail-content">
                <div class="org-detail-header">
                    <div>
                        <h1 class="hl1 org-detail-title">{{ org.Title }}</h1>
                        <p v-if="org.Username" class="org-detail-username">@{{ org.Username }}</p>
                    </div>

                    <div class="org-detail-header_actions">
                        <AppButton
                        v-if="org.MembershipStatus === 'invited' || (!org.MembershipStatus && org.JoinMode !== 'invite_only')"
                        variant="primary"
                        :disabled="joining"
                        @click="handleJoin"
                        >
                        {{ joining ? '…' : (org.MembershipStatus === 'invited' ? 'Einladung annehmen' : (org.JoinMode === 'open' ? 'Beitreten' : 'Bewerben')) }}
                        </AppButton>

                        <span v-else-if="org.MembershipStatus" class="org-detail-membership-badge" :class="`org-detail-membership-badge--${org.MembershipStatus}`">
                        {{ membershipLabel }}
                        </span>

                        <AppIconButton
                        v-if="org.CanManageMembers || org.CanManageRoles"
                        :to="orgPath(org, '/manage')"
                        variant="neutral"
                        aria-label="Organisation verwalten"
                        title="Organisation verwalten"
                        >
                        <SettingsIcon aria-hidden="true" />
                        </AppIconButton>

                        <!-- Selbst verlassen bzw. Bewerbung zurückziehen (fragt vorher nach) -->
                        <AppIconButton
                        v-if="org.MembershipStatus === 'member' || org.MembershipStatus === 'applicant'"
                        variant="danger"
                        :disabled="leaving"
                        :aria-label="leaveLabel"
                        :title="leaveLabel"
                        @click="handleLeave"
                        >
                        <LogOutIcon aria-hidden="true" />
                        </AppIconButton>
                    </div>
                </div>

                <p v-if="org.Description" class="org-detail-description"><AppLinkifiedText :text="org.Description" /></p>

                <section v-if="org.Members?.length" class="org-detail-members">
                    <h2 class="org-detail-members_title">Mitglieder ({{ org.MemberCount ?? org.Members.length }})</h2>
                    <div class="org-detail-members_grid">
                        <RouterLink
                        v-for="m in org.Members"
                        :key="m.MemberID"
                        :to="m.Username ? `/profile/${m.Username}` : '#'"
                        class="org-detail-member"
                        :class="{ 'org-detail-member--no-link': !m.Username }"
                        >
                            <AppAvatar :src="m.Avatar" :alt="m.Name" img-class="org-detail-member_avatar" />
                            <span class="org-detail-member_name">{{ m.Name }}</span>
                            <span class="org-detail-member_role">
                                <span v-if="m.Roles?.length">{{ m.Roles.map(r => r.Title).join(', ') }}</span>
                                <span v-else>Mitglied</span>
                            </span>
                        </RouterLink>
                    </div>
                </section>
            </div>
        </template>

        <OrgGuestClaimModal ref="guestClaimModal" />
    </section>
</template>

<script setup>
import { ref, computed, onMounted } from 'vue'
import { useRoute } from 'vue-router'
import { RouterLink } from 'vue-router'
import { usePageHeaderStore } from '@stores/pageHeader'
import { apiGet, apiPost } from '@utils/api'
import { useAuthStore } from '@stores/auth'
import { useOrganizationsStore } from '@stores/organizations'
import { LogOutIcon, SettingsIcon } from '@lucide/vue'
import { orgPath } from '@utils/orgLinks'
import { confirmDialog } from '@utils/confirm'
import { toast } from '@utils/toast'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import AppLinkifiedText from '@components/ui/AppLinkifiedText.vue'
import AppAvatar from '@components/ui/AppAvatar.vue'
import AppOrgLogo from '@components/ui/AppOrgLogo.vue'
import OrgGuestClaimModal from '@components/organizations/OrgGuestClaimModal.vue'
import AppState from '@components/ui/AppState.vue'

const route    = useRoute()
const loading  = ref(true)
const notFound = ref(false)
const loadError = ref(null)
const joining  = ref(false)
const org      = ref(null)

const leaveLabel = computed(() =>
  org.value?.MembershipStatus === 'applicant' ? 'Bewerbung zurückziehen' : 'Organisation verlassen'
)

const membershipLabel = computed(() => {
  const labels = { member: 'Mitglied', applicant: 'Bewerbung ausstehend' }
  return labels[org.value?.MembershipStatus] ?? ''
})

async function reload() {
  loading.value = true
  loadError.value = null
  notFound.value = false
  try {
    const data = await apiGet(`/organizations/detail?username=${encodeURIComponent(route.params.username)}`, false)
    if (data.organization) {
      org.value = data.organization
      usePageHeaderStore().setHeader(org.value.Title, org.value.Username ? `@${org.value.Username}` : '')
    } else {
      notFound.value = true
    }
  } catch (err) {
    loadError.value = err.message
  } finally {
    loading.value = false
  }
}

onMounted(() => {
  usePageHeaderStore().setHeader('Organisation', '')
  reload()
})

// ── Verlassen / Bewerbung zurückziehen ─────────────────────────────
const authStore = useAuthStore()
const orgsStore = useOrganizationsStore()
const leaving = ref(false)

async function handleLeave() {
  if (leaving.value || !org.value) return
  const isApplicant = org.value.MembershipStatus === 'applicant'
  const confirmed = await confirmDialog(isApplicant
    ? {
        title: 'Bewerbung zurückziehen?',
        text: `Deine Bewerbung bei „${org.value.Title}“ wird gelöscht. Du kannst dich später erneut bewerben.`,
        confirmLabel: 'Bewerbung zurückziehen',
        danger: true,
      }
    : {
        title: 'Organisation verlassen?',
        text: `Du verlässt „${org.value.Title}“ und verlierst sofort den Zugriff auf alle Inhalte der Organisation.\n\nUm wieder beizutreten, musst du dich erneut bewerben oder eingeladen werden.`,
        confirmLabel: 'Organisation verlassen',
        danger: true,
      })
  if (!confirmed) return

  leaving.value = true
  try {
    const response = await apiPost(`/organizations/leave/${org.value.ID}`, {})
    if (!response.success) {
      toast.error('Das hat nicht geklappt', { text: response.error })
      return
    }
    toast.success(isApplicant ? 'Bewerbung zurückgezogen' : `Du hast „${org.value.Title}“ verlassen`)
    if (!isApplicant) {
      org.value.MemberCount = Math.max(0, org.value.MemberCount - 1)
      // Totems, Berechtigungen und Organisationsliste passen nicht mehr
      await authStore.checkAuth()
      orgsStore.fetchOrganizations(true)
    }
    org.value.MembershipStatus = null
    org.value.Members = (org.value.Members ?? []).filter(m => m.MemberID !== authStore.user?.ID)
    org.value.CanManageMembers = false
    org.value.CanManageRoles = false
  } catch {
    toast.error('Das hat nicht geklappt')
  } finally {
    leaving.value = false
  }
}

const guestClaimModal = ref(null)

async function handleJoin() {
  if (joining.value || !org.value) return
  joining.value = true
  try {
    // "Bist du einer dieser Gäste?" — abgebrochen (undefined): nicht beitreten
    const claimGuestId = await guestClaimModal.value?.ask(org.value)
    if (claimGuestId === undefined) return
    const response = await apiPost(`/organizations/join/${org.value.ID}`, claimGuestId ? { ClaimGuestID: claimGuestId } : {})
    if (response.success) {
      org.value.MembershipStatus = response.data.MembershipStatus
      if (response.data.MembershipStatus === 'member') {
        org.value.MemberCount++
      }
    } else {
      toast.error('Beitreten fehlgeschlagen', { text: response.error })
    }
  } catch {
    toast.error('Beitreten fehlgeschlagen')
  } finally {
    joining.value = false
  }
}
</script>
