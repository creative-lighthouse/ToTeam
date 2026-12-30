<template>
    <Transition name="pwa-banner">
        <div v-if="visible" class="pwa-banner" role="complementary" aria-label="App installieren">
            <div class="pwa-banner_content">
                <div class="pwa-banner_icon">
                    <SmartphoneIcon :size="28" aria-hidden="true" />
                </div>
                <div class="pwa-banner_text">
                    <strong class="pwa-banner_title">{{ title }}</strong>
                    <span v-if="mode === 'ios'" class="pwa-banner_subtitle pwa-banner_subtitle--ios">
                        Tippe auf
                        <ShareIcon class="pwa-banner_share-icon" :size="16" role="img" aria-label="Teilen" />
                        und dann <em>„Zum Home-Bildschirm"</em>
                    </span>
                    <span v-else class="pwa-banner_subtitle">{{ subtitle }}</span>
                </div>
            </div>
            <div class="pwa-banner_actions">
                <a v-if="mode === 'open'" :href="appUrl" target="_blank" rel="noopener" class="button pwa-banner_btn">Öffnen</a>
                <button v-else-if="mode === 'install'" class="button pwa-banner_btn" @click="install">Installieren</button>
                <AppIconButton variant="ghost" class="pwa-banner_close" aria-label="Schließen" @click="dismiss">&#x2715;</AppIconButton>
            </div>
        </div>
    </Transition>
</template>

<script setup>
import { SmartphoneIcon, ShareIcon } from '@lucide/vue'
import { ref, computed, onMounted, onBeforeUnmount } from 'vue'
import AppIconButton from '@components/ui/AppIconButton.vue'

const STORAGE_KEY = 'pwa_banner_dismissed_date'

const deferredPrompt = ref(null)
const mode = ref(null) // 'install' | 'open' | 'ios'
const visible = ref(false)

const appUrl = window.location.href

const isIos = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream

const title = computed(() => {
    if (mode.value === 'open') return 'Als App öffnen'
    return 'App installieren'
})

const subtitle = computed(() =>
    mode.value === 'open'
        ? 'ToTeam ist als App auf deinem Gerät verfügbar.'
        : 'Installiere ToTeam für schnelleren Zugriff.'
)

function isDismissedToday() {
    return localStorage.getItem(STORAGE_KEY) === new Date().toDateString()
}

function dismiss() {
    visible.value = false
    localStorage.setItem(STORAGE_KEY, new Date().toDateString())
}

async function install() {
    if (!deferredPrompt.value) return
    deferredPrompt.value.prompt()
    const { outcome } = await deferredPrompt.value.userChoice
    deferredPrompt.value = null
    if (outcome === 'accepted') {
        visible.value = false
    }
}

function handleBeforeInstallPrompt(e) {
    e.preventDefault()
    deferredPrompt.value = e
    if (!isDismissedToday()) {
        mode.value = 'install'
        visible.value = true
    }
}

onMounted(() => {
    // Already running as PWA → never show
    if (window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone) {
        return
    }

    if (isDismissedToday()) return

    if (isIos) {
        mode.value = 'ios'
        visible.value = true
        return
    }

    window.addEventListener('beforeinstallprompt', handleBeforeInstallPrompt)

    // If no install prompt fires within 1s, the app is likely already installed
    setTimeout(() => {
        if (!deferredPrompt.value && !visible.value) {
            mode.value = 'open'
            visible.value = true
        }
    }, 1000)
})

onBeforeUnmount(() => {
    window.removeEventListener('beforeinstallprompt', handleBeforeInstallPrompt)
})
</script>
