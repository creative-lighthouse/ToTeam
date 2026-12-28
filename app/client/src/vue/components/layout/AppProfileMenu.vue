<!--
  Profilmenü oben rechts in der Kopfzeile (AppHeader): Avatar-Schalter und ein
  Dropdown darunter mit Profil, Organisationen (samt offener Bewerbungen),
  Feedback, Einstellungen, Abmelden und der Versionsnummer (öffnet den Changelog). Das Dropdown hängt per Teleport an <body>,
  damit es über der App-Leiste unten liegt. Esc schließt und gibt den Fokus an den
  Schalter zurück, ↑/↓ wechseln zwischen den Einträgen, ein Seitenwechsel schließt.
-->
<template>
    <button
        ref="toggleEl"
        type="button"
        class="AppProfileMenu_toggle"
        :class="{ 'is-open': open }"
        :aria-label="toggleLabel"
        :aria-expanded="open"
        aria-controls="app-profile-menu"
        @click.stop="toggle"
    >
        <AppAvatar :src="authStore.user?.Avatar" :name="fullName" img-class="AppProfileMenu_avatar" />
        <span v-if="pendingApplicants" class="AppProfileMenu_dot" aria-hidden="true" />
    </button>

    <Teleport to="body">
        <div v-if="open" class="AppProfileMenu_backdrop" @click="close()" />
        <Transition name="profile-menu">
            <div
                v-if="open"
                id="app-profile-menu"
                ref="menuEl"
                class="AppProfileMenu"
                @keydown="onKeydown"
                @focusout="onFocusOut"
            >
                <router-link to="/profile" class="AppProfileMenu_profile" data-menu-item @click="close()">
                    <AppAvatar :src="authStore.user?.Avatar" :name="fullName" img-class="AppProfileMenu_profile-avatar" />
                    <span class="AppProfileMenu_profile-text">
                        <strong>{{ fullName }}</strong>
                        <small>Profil ansehen →</small>
                    </span>
                </router-link>

                <ul class="AppProfileMenu_list">
                    <li>
                        <router-link
                            to="/organizations"
                            class="AppProfileMenu_item"
                            :class="{ 'is-active': $route.name === 'Organizations' }"
                            data-menu-item
                            :aria-label="pendingApplicants ? `Organisationen, ${pendingApplicants === 1 ? '1 offene Bewerbung' : `${pendingApplicants} offene Bewerbungen`}` : undefined"
                            @click="close()"
                        >
                            <span class="AppProfileMenu_icon AppProfileMenu_icon--totem">
                                <img :src="organizationsTotem" alt="">
                            </span>
                            <span class="AppProfileMenu_label">Organisationen</span>
                            <span v-if="pendingApplicants" class="AppProfileMenu_badge" aria-hidden="true">{{ pendingApplicants > 9 ? '9+' : pendingApplicants }}</span>
                        </router-link>
                    </li>
                    <li>
                        <button type="button" class="AppProfileMenu_item" data-menu-item @click="openFeedback">
                            <span class="AppProfileMenu_icon"><BugIcon aria-hidden="true" /></span>
                            <span class="AppProfileMenu_label">Feedback an die Entwickler</span>
                        </button>
                    </li>
                    <li class="AppProfileMenu_row">
                        <button type="button" class="AppProfileMenu_item" data-menu-item @click="openSettings">
                            <span class="AppProfileMenu_icon"><SettingsIcon aria-hidden="true" /></span>
                            <span class="AppProfileMenu_label">Einstellungen</span>
                        </button>
                        <!-- Hell/Dunkel direkt umschalten, ohne die Einstellungen zu öffnen -->
                        <button
                            type="button"
                            role="switch"
                            class="AppProfileMenu_theme"
                            :class="{ 'is-dark': darkMode }"
                            :aria-checked="darkMode"
                            aria-label="Dark Mode"
                            :title="darkMode ? 'Hell anzeigen' : 'Dunkel anzeigen'"
                            data-menu-item
                            @click="darkMode = !darkMode"
                        >
                            <span class="AppProfileMenu_theme-thumb" aria-hidden="true">
                                <SunIcon class="AppProfileMenu_theme-sun" />
                                <MoonIcon class="AppProfileMenu_theme-moon" />
                            </span>
                        </button>
                    </li>
                    <li class="AppProfileMenu_separator" role="presentation" />
                    <li class="AppProfileMenu_footer">
                        <button type="button" class="AppProfileMenu_item AppProfileMenu_item--logout" data-menu-item @click="logout">
                            <span class="AppProfileMenu_icon"><LogOutIcon aria-hidden="true" /></span>
                            <span class="AppProfileMenu_label">Abmelden</span>
                        </button>
                        <button
                            type="button"
                            class="AppProfileMenu_version"
                            data-menu-item
                            :aria-label="`ToTeam Version ${APP_VERSION} – Neuigkeiten anzeigen`"
                            title="Neuigkeiten anzeigen"
                            @click="openChangelog"
                        >
                            ToTeam v{{ APP_VERSION }}
                        </button>
                    </li>
                </ul>
            </div>
        </Transition>
    </Teleport>

    <SettingsModal ref="settingsModal" />
    <FeedbackModal ref="feedbackModal" />
    <ChangelogModal ref="changelogModal" />
</template>

<script setup>
import { ref, computed, watch, nextTick, onMounted, onUnmounted } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { BugIcon, LogOutIcon, MoonIcon, SettingsIcon, SunIcon } from '@lucide/vue'
import { useAuthStore } from '@stores/auth'
import { useOrganizationsStore } from '@stores/organizations'
import AppAvatar from '@components/ui/AppAvatar.vue'
import SettingsModal from '@components/layout/SettingsModal.vue'
import FeedbackModal from '@components/layout/FeedbackModal.vue'
import ChangelogModal from '@components/layout/ChangelogModal.vue'
import { APP_VERSION } from '@utils/changelog'
import { useDarkMode } from '@utils/theme'
import organizationsTotem from '../../../../icons/totems/organizations_totem.png'

const router = useRouter()
const route = useRoute()
const authStore = useAuthStore()
const organizationsStore = useOrganizationsStore()

const open = ref(false)
const toggleEl = ref(null)
const menuEl = ref(null)
const settingsModal = ref(null)
const feedbackModal = ref(null)
const changelogModal = ref(null)
const darkMode = useDarkMode()

// Bewerbungen, die man annehmen darf (ORG_MANAGE_MEMBERS) — Zahl am Eintrag, Punkt am Avatar
const pendingApplicants = computed(() => organizationsStore.pendingApplicants)

const fullName = computed(() =>
    [authStore.user?.FirstName, authStore.user?.Surname].filter(Boolean).join(' ') || 'Profil'
)

const toggleLabel = computed(() => {
    const count = pendingApplicants.value
    if (!count) return 'Profilmenü'
    return `Profilmenü, ${count === 1 ? '1 offene Bewerbung' : `${count} offene Bewerbungen`}`
})

function items() {
    return [...(menuEl.value?.querySelectorAll('[data-menu-item]') ?? [])]
}

async function openMenu() {
    open.value = true
    await nextTick()
    items()[0]?.focus({ preventScroll: true })
}

function close({ restoreFocus = false } = {}) {
    if (!open.value) return
    open.value = false
    if (restoreFocus) toggleEl.value?.focus()
}

function toggle() {
    if (open.value) close()
    else openMenu()
}

function onKeydown(event) {
    const list = items()
    const index = list.indexOf(document.activeElement)
    const last = list.length - 1
    let target = null
    if (event.key === 'Escape') {
        event.preventDefault()
        close({ restoreFocus: true })
        return
    }
    if (event.key === 'ArrowDown') target = index >= last ? 0 : index + 1
    else if (event.key === 'ArrowUp') target = index <= 0 ? last : index - 1
    else if (event.key === 'Home') target = 0
    else if (event.key === 'End') target = last
    if (target === null) return
    event.preventDefault()
    list[target]?.focus()
}

// Tab aus dem Menü heraus schließt es (nicht aber ein Klick in ein geöffnetes Modal)
function onFocusOut(event) {
    const next = event.relatedTarget
    if (next && !menuEl.value?.contains(next) && next !== toggleEl.value) close()
}

// Esc auch dann, wenn der Fokus nicht im Menü liegt (z.B. nach einem Mausklick)
function onDocumentKeydown(event) {
    if (event.key === 'Escape' && open.value) close({ restoreFocus: true })
}

function openSettings() {
    close()
    settingsModal.value?.open()
}

function openChangelog() {
    close()
    changelogModal.value?.open()
}

function openFeedback() {
    close()
    feedbackModal.value?.open()
}

async function logout() {
    close()
    await authStore.logout()
    router.push({ name: 'Login' })
}

watch(() => route.fullPath, () => close())

onMounted(() => document.addEventListener('keydown', onDocumentKeydown))
onUnmounted(() => document.removeEventListener('keydown', onDocumentKeydown))
</script>
