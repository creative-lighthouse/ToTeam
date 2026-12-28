<template>
    <!-- Steht im DOM nach dem Seiteninhalt (siehe App.vue), damit man per Tab zuerst im Inhalt landet -->
    <nav class="AppMenu" :class="uiStore.navStyle" aria-label="Hauptnavigation" @keydown.esc="onEscape" @keydown="onMenuKeydown" @focusout="onFocusOut">
        <!-- Primary Menu: Dashboard, die selbst gewählten Punkte, Mehr. Rechtsklick → "Appbar anpassen" -->
        <ul class="primary_menu" :class="{ 'primary_menu--dense': primaryItemsList.length > 4 }" @contextmenu.prevent="onContextMenu"
            @pointerdown="onLongPressStart"
            @pointermove="onLongPressMove"
            @pointerup="cancelLongPress"
            @pointercancel="cancelLongPress"
            @click.capture="onClickCapture"
        >
            <li v-for="item in primaryItemsList" :key="item.key" :class="`primary_menu_${item.key}`">
                <router-link
                    :to="item.to"
                    class="nav_link"
                    :class="{ 'nav_link--active': isActive(item) }"
                    :data-primary-item="item.key"
                    :tabindex="primaryTabindex(item.key)"
                    :aria-label="badgeLabel(item) || item.label"
                    @click="closeAllMenus"
                    @focus="onPrimaryFocus(item.key)"
                >
                    <div class="nav_icon">
                        <img
                            class="nav_image"
                            :class="{ 'nav_image--inactive': !isActive(item) }"
                            :src="isActive(item) ? item.icon : item.iconInactive"
                            alt=""
                        >
                        <span v-if="badgeCount(item)" class="nav_badge" aria-hidden="true">{{ formatBadge(badgeCount(item)) }}</span>
                    </div>
                    <span class="nav_title" aria-hidden="true">{{ item.shortLabel }}</span>
                </router-link>
            </li>

            <li>
                <button
                    ref="secondaryToggle"
                    type="button"
                    class="nav_link nav_toggle"
                    aria-label="Weitere Bereiche"
                    :aria-expanded="isSecondaryMenuOpen"
                    aria-controls="app-menu-secondary"
                    data-primary-item="more"
                    :tabindex="primaryTabindex('more')"
                    @click="toggleSecondaryMenu"
                    @focus="onPrimaryFocus('more')"
                >
                    <div class="nav_icon">
                        <div class="nav_button" :class="{ active: isSecondaryMenuOpen }" aria-hidden="true">
                            <span></span>
                            <span></span>
                            <span></span>
                        </div>
                    </div>
                    <span class="nav_title" aria-hidden="true">Mehr</span>
                </button>
            </li>
        </ul>

        <!-- Secondary Menu -->
        <!-- Geschlossen: inert, damit Tab und Screenreader die ausgeblendeten Links überspringen -->
        <div id="app-menu-secondary" ref="secondaryMenu" class="secondarynav" :inert="!isSecondaryMenuOpen">
            <ul class="secondary_menu">
                <li v-for="item in secondaryItemsList" :key="item.key">
                    <router-link data-secondary-item :to="item.to" class="nav_link" :class="{ 'nav_link--active': isActive(item) }" :aria-label="badgeLabel(item) || undefined" @click="closeAllMenus">
                        <div class="nav_icon">
                            <img :src="item.icon" alt="" class="nav_image">
                            <span v-if="badgeCount(item)" class="nav_badge" aria-hidden="true">{{ formatBadge(badgeCount(item)) }}</span>
                        </div>
                        <p class="nav_title">{{ item.label }} <span v-if="item.tag" class="nav_alpha">{{ item.tag }}</span></p>
                    </router-link>
                </li>
            </ul>
        </div>

    </nav>
    <AppBarCustomizeModal ref="customizeModal" />
</template>

<script setup>
import { ref, computed, watch, nextTick, onUnmounted } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@stores/auth'
import { useUiStore } from '@stores/ui'
import { useInventoryStore } from '@stores/inventory'
import { useMoneyStore } from '@stores/money'

import AppBarCustomizeModal from '@components/layout/AppBarCustomizeModal.vue'
import { APP_BAR_ITEMS, DASHBOARD_ITEM, pinnedAppBarItems } from '@utils/appBar'

const router = useRouter()
const authStore = useAuthStore()
const uiStore = useUiStore()
const inventoryStore = useInventoryStore()
const moneyStore = useMoneyStore()

// Offene Ausleih-Anträge, über die man entscheiden darf (der Server zählt nur die)
const pendingRentals = computed(() => (authStore.hasTotem('inventory') ? inventoryStore.pendingRentals : 0))

// Buchungen, die man noch genehmigen muss (MONEY_APPROVE_ENTRIES)
const pendingEntries = computed(() => (authStore.hasTotem('money') ? moneyStore.pendingEntries : 0))

function formatBadge(count) {
    return count > 9 ? '9+' : count
}

function badgeCount(item) {
    if (item.badge === 'rentals') return pendingRentals.value
    if (item.badge === 'entries') return pendingEntries.value
    return 0
}

function badgeLabel(item) {
    const n = badgeCount(item)
    if (!n) return null
    if (item.badge === 'rentals') return `${item.label}, ${n === 1 ? '1 offener Antrag' : `${n} offene Anträge`}`
    return `${item.label}, ${n === 1 ? '1 Buchung zu genehmigen' : `${n} Buchungen zu genehmigen`}`
}

// ── Belegung ────────────────────────────────────────────────────────────────
// Gewählte Punkte (pro Person, `AppBarItems`) in der Leiste, alle übrigen
// verfügbaren im Mehr-Menü
const pinnedItems = computed(() => pinnedAppBarItems(authStore.user?.AppBarItems, key => authStore.hasTotem(key)))
const primaryItemsList = computed(() => [DASHBOARD_ITEM, ...pinnedItems.value])
const secondaryItemsList = computed(() => {
    const pinned = new Set(pinnedItems.value.map(item => item.key))
    return APP_BAR_ITEMS.filter(item => !pinned.has(item.key) && authStore.hasTotem(item.totem))
})

function isActive(item) {
    return item.routes.includes(router.currentRoute.value.name)
}

const customizeModal = ref(null)
function openCustomize() {
    closeAllMenus()
    customizeModal.value?.open()
}
watch(() => uiStore.appBarCustomizeRequest, openCustomize)

// ── Langes Drücken (Touch) ──────────────────────────────────────────────────
// iOS kennt kein Kontextmenü-Ereignis bei langem Drücken, deshalb wird die
// Dauer selbst gemessen. Android schickt zusätzlich `contextmenu` — das wird
// dann ignoriert, und der Klick nach dem Loslassen navigiert nicht.
const LONG_PRESS_MS = 500
const LONG_PRESS_SLOP = 10 // px Bewegung, ab der es kein Drücken mehr ist
let longPressTimer = null
let longPressStart = null
let longPressFiredAt = 0

function onLongPressStart(event) {
    if (event.pointerType === 'mouse') return
    cancelLongPress()
    longPressStart = { x: event.clientX, y: event.clientY }
    longPressTimer = setTimeout(() => {
        longPressTimer = null
        longPressFiredAt = Date.now()
        navigator.vibrate?.(10)
        openCustomize()
    }, LONG_PRESS_MS)
}

function onLongPressMove(event) {
    if (!longPressTimer || !longPressStart) return
    if (Math.hypot(event.clientX - longPressStart.x, event.clientY - longPressStart.y) > LONG_PRESS_SLOP) cancelLongPress()
}

function cancelLongPress() {
    clearTimeout(longPressTimer)
    longPressTimer = null
    longPressStart = null
}

const justLongPressed = () => Date.now() - longPressFiredAt < 1000

function onContextMenu() {
    if (!justLongPressed()) openCustomize()
}

// Der Klick, der auf ein langes Drücken folgt, soll den Menüpunkt nicht öffnen
function onClickCapture(event) {
    if (!justLongPressed()) return
    event.preventDefault()
    event.stopPropagation()
    longPressFiredAt = 0
}

const isSecondaryMenuOpen = ref(false)
const secondaryToggle = ref(null)
const secondaryMenu = ref(null)

// ── Pfeiltasten-Navigation ──────────────────────────────────────────────────
// Die Hauptpunkte (ohne Profil) sind ein Tab-Stopp: links/rechts wechselt
// zwischen ihnen. Auf "Weitere Bereiche" klappt das Untermenü automatisch auf,
// hoch/runter führt hinein und wechselt dort zwischen den Einträgen.

const currentPrimary = ref(null)

function primaryItems() {
    return [...document.querySelectorAll('.AppMenu [data-primary-item]')]
}

function secondaryItems() {
    return [...(secondaryMenu.value?.querySelectorAll('[data-secondary-item]') ?? [])]
}

// Tab-Stopp: zuletzt fokussierter Hauptpunkt, sonst der zur aktuellen Seite, sonst Dashboard
function primaryTabindex(key) {
    const active = currentPrimary.value
        ?? primaryItemsList.value.find(isActive)?.key
        ?? 'dashboard'
    return key === active ? 0 : -1
}

let openedByArrow = false

function onPrimaryFocus(key) {
    currentPrimary.value = key
}

function focusPrimary(index) {
    const items = primaryItems()
    const target = items[(index + items.length) % items.length]
    if (!target) return
    const key = target.dataset.primaryItem
    currentPrimary.value = key
    target.focus()
    // "Weitere Bereiche" per Pfeiltaste erreicht: Untermenü aufklappen, Fokus bleibt auf dem Schalter
    if (key === 'more' && !isSecondaryMenuOpen.value) {
        openSecondaryMenu()
        openedByArrow = true
    } else if (key !== 'more' && isSecondaryMenuOpen.value) {
        closeSecondaryMenu()
    }
}

function onMenuKeydown(event) {
    if (!['ArrowLeft', 'ArrowRight', 'ArrowUp', 'ArrowDown', 'Home', 'End'].includes(event.key)) return
    const primary = primaryItems()
    const secondary = secondaryItems()
    const primaryIndex = primary.indexOf(event.target)
    const secondaryIndex = secondary.indexOf(event.target)

    if (primaryIndex !== -1) {
        const moreFocused = event.target.dataset.primaryItem === 'more'
        if (event.key === 'ArrowLeft') focusPrimary(primaryIndex - 1)
        else if (event.key === 'ArrowRight') focusPrimary(primaryIndex + 1)
        else if (event.key === 'Home') focusPrimary(0)
        else if (event.key === 'End') focusPrimary(primary.length - 1)
        else if (moreFocused && secondary.length) {
            // Hoch/runter auf "Weitere Bereiche": ins Untermenü (es liegt über der Leiste)
            if (!isSecondaryMenuOpen.value) openSecondaryMenu()
            nextTick(() => {
                const list = secondaryItems()
                ;(event.key === 'ArrowUp' ? list[list.length - 1] : list[0])?.focus()
            })
        } else {
            return
        }
        event.preventDefault()
        return
    }

    if (secondaryIndex !== -1) {
        const last = secondary.length - 1
        if (event.key === 'ArrowUp') secondary[secondaryIndex === 0 ? last : secondaryIndex - 1].focus()
        else if (event.key === 'ArrowDown') secondary[secondaryIndex === last ? 0 : secondaryIndex + 1].focus()
        else if (event.key === 'Home') secondary[0].focus()
        else if (event.key === 'End') secondary[last].focus()
        else {
            // Links/rechts im Untermenü: zurück in die Hauptleiste, von "Weitere Bereiche" aus weiter
            const moreIndex = primary.findIndex(el => el.dataset.primaryItem === 'more')
            focusPrimary(moreIndex + (event.key === 'ArrowLeft' ? -1 : 1))
        }
        event.preventDefault()
    }
}

// Verlässt der Tastatur-Fokus das Menü (Tab), klappt ein per Pfeiltaste geöffnetes Untermenü zu
function onFocusOut(event) {
    const next = event.relatedTarget
    if (!next || event.currentTarget.contains(next)) return
    if (openedByArrow && isSecondaryMenuOpen.value) closeSecondaryMenu()
}

// Beim Öffnen per Tastatur/Screenreader direkt in das Menü springen
async function focusFirstIn(menuEl) {
    await nextTick()
    menuEl?.querySelector('a[href], button')?.focus({ preventScroll: true })
}

// Esc schließt das Untermenü und bringt den Fokus zurück zu seinem Schalter
function onEscape() {
    if (isSecondaryMenuOpen.value) {
        closeSecondaryMenu()
        secondaryToggle.value?.focus()
    }
}

function toggleSecondaryMenu() {
    // Per Pfeiltaste schon aufgeklappt: Enter/Klick springt hinein statt zuzuklappen
    if (openedByArrow && isSecondaryMenuOpen.value) {
        openedByArrow = false
        focusFirstIn(secondaryMenu.value)
        return
    }
    // Toggle body class like the original JavaScript does
    document.body.classList.toggle('secnav--open');
    isSecondaryMenuOpen.value = document.body.classList.contains('secnav--open');
    openedByArrow = false;
    if (isSecondaryMenuOpen.value) focusFirstIn(secondaryMenu.value)
}

function openSecondaryMenu() {
    document.body.classList.add('secnav--open');
    isSecondaryMenuOpen.value = true;
}

function closeSecondaryMenu() {
    document.body.classList.remove('secnav--open');
    isSecondaryMenuOpen.value = false;
    openedByArrow = false;
}

function closeAllMenus() {
    closeSecondaryMenu()
}

onUnmounted(() => {
    cancelLongPress()
    // Body-Klasse beim Abbau entfernen
    closeSecondaryMenu()
})
</script>
