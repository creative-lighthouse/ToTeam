<template>
  <aside class="text-side-panel text-versions-panel no-print" aria-label="Versionen">
    <header class="text-side-panel_head">
      <HistoryIcon :size="16" />
      <h2>Versionen<span v-if="state.list.length"> ({{ state.list.length }})</span></h2>
      <button type="button" class="text-side-panel_close" aria-label="Versionen schließen" title="Versionen schließen" @click="$emit('close')">
        <XIcon :size="16" />
      </button>
    </header>

    <div class="text-side-panel_body">
      <p v-if="state.loading && !state.list.length" class="text-versions-panel_empty">Lade…</p>
      <p v-else-if="!timeline.length" class="text-versions-panel_empty">Noch keine Versionen.</p>

      <ol class="text-versions-panel_list">
        <li v-for="entry in timeline" :key="entry.key">
          <!-- Verlaufseintrag (Sperre, Termin, Sichtbarkeit …): nur Info, keine Vorschau -->
          <div v-if="entry.activity" class="text-versions-panel_activity">
            <component :is="ACTIVITY_ICONS[entry.activity.Action] || HistoryIcon" :size="14" class="text-versions-panel_activity-icon" />
            <span class="text-versions-panel_activity-text">
              <span><strong>{{ entry.activity.Member?.Name || 'Jemand' }}</strong> {{ entry.activity.Label }}</span>
              <span v-if="entry.activity.Detail" class="text-versions-panel_activity-detail">{{ entry.activity.Detail }}</span>
              <time :datetime="entry.activity.Time">{{ formatDate(entry.activity.Time) }}</time>
            </span>
          </div>
          <button
            v-else
            type="button"
            class="text-versions-panel_item"
            :class="{ 'is-active': state.selectedId === entry.version.ID }"
            :aria-current="state.selectedId === entry.version.ID ? 'true' : undefined"
            @click="$emit('select', entry.version.ID)"
          >
            <span class="text-versions-panel_line">
              <strong>{{ formatDate(entry.version.LastEdited) }}</strong>
              <span v-if="entry.index === 0" class="text-versions-panel_badge">Aktuell</span>
            </span>
            <span class="text-versions-panel_line text-versions-panel_author">
              <AppAvatar
                v-if="entry.version.Author"
                :src="entry.version.Author.Avatar"
                :alt="entry.version.Author.Name"
                :name="entry.version.Author.Name"
                img-class="text-comments-panel_avatar"
              />
              {{ entry.version.Author?.Name || 'Übernommen' }}
            </span>
            <span v-if="titleChanged(entry.index)" class="text-versions-panel_renamed">Titel: {{ entry.version.Title }}</span>
          </button>
        </li>
      </ol>
    </div>

    <footer v-if="state.selectedId" class="text-versions-panel_foot">
      <AppToggle v-model="state.highlight" label="Änderungen hervorheben" field-class="text-versions-panel_toggle" />
      <p class="text-versions-panel_summary">{{ summary }}</p>
      <AppButton
        v-if="state.canRestore && state.selectedId !== state.list[0]?.ID"
        size="small"
        :disabled="state.restoring"
        @click="$emit('restore')"
      >{{ state.restoring ? 'Wird wiederhergestellt…' : 'Diese Version wiederherstellen' }}</AppButton>
    </footer>
  </aside>
</template>

<script setup>
import { computed } from 'vue'
import {
  HistoryIcon, XIcon, LockIcon, LockOpenIcon, ClockIcon, CalendarPlusIcon, CalendarXIcon, CalendarDaysIcon,
  UserCheckIcon, LinkIcon, UnlinkIcon, EyeIcon, RefreshCwIcon, FolderInputIcon, Trash2Icon, ArchiveRestoreIcon, RotateCcwIcon, ArchiveIcon, BookOpenIcon } from '@lucide/vue'
import AppAvatar from '@components/ui/AppAvatar.vue'
import AppButton from '@components/ui/AppButton.vue'
import AppToggle from '@components/ui/AppToggle.vue'

/**
 * Versionsleiste einer Text-Seite: Liste der Versionen (neueste oben). Die
 * gewählte Version zeigt TextPageView im Hauptbereich, mit den Änderungen
 * gegenüber der Version davor. `state` kommt aus TextPageView:
 * { list, activities, loading, canRestore, selectedId, highlight, restoring, counts }.
 * Verlaufseinträge (Sperren, Termin, Sichtbarkeit …) stehen nach Zeit zwischen den Versionen.
 */
const props = defineProps({
  state: { type: Object, required: true },
})
defineEmits(['select', 'close', 'restore'])

const ACTIVITY_ICONS = {
  lock: LockIcon,
  lock_scheduled: ClockIcon,
  lock_changed: LockIcon,
  unlock: LockOpenIcon,
  appointment_link: CalendarPlusIcon,
  appointment_unlink: CalendarXIcon,
  protocol_date: CalendarDaysIcon,
  attendance_sync: UserCheckIcon,
  attendance: UserCheckIcon,
  event_link: LinkIcon,
  event_unlink: UnlinkIcon,
  events: LinkIcon,
  visibility: EyeIcon,
  convert: RefreshCwIcon,
  move: FolderInputIcon,
  trash: Trash2Icon,
  untrash: ArchiveRestoreIcon,
  restore_version: RotateCcwIcon,
  close: ArchiveIcon,
  reopen: BookOpenIcon,
}

const parseTime = value => new Date(String(value).replace(' ', 'T')).getTime()

// Versionen und Verlaufseinträge nach Zeit gemischt (neueste oben)
const timeline = computed(() => [
  ...props.state.list.map((version, index) => ({ key: `v${version.ID}`, version, index, time: parseTime(version.LastEdited) })),
  ...(props.state.activities || []).map(activity => ({ key: `a${activity.ID}`, activity, time: parseTime(activity.Time) })),
].sort((a, b) => b.time - a.time))

const dateFormat = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
const formatDate = value => (value ? dateFormat.format(new Date(String(value).replace(' ', 'T'))) : '')

// Titel anders als in der Version davor (die Liste ist neueste zuerst)
const titleChanged = index => {
  const older = props.state.list[index + 1]
  return older && older.Title !== props.state.list[index].Title
}

const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`

const summary = computed(() => {
  const counts = props.state.counts
  const index = props.state.list.findIndex(v => v.ID === props.state.selectedId)
  if (index === props.state.list.length - 1) return 'Erste Version — nichts zum Vergleichen.'
  if (!counts) return 'Vergleiche mit der Version davor…'
  if (counts.cells !== undefined) {
    return counts.cells ? `${plural(counts.cells, 'Zelle', 'Zellen')} geändert gegenüber der Version davor.` : 'Keine Inhalte geändert gegenüber der Version davor.'
  }
  if (!counts.inserted && !counts.deleted) return 'Kein Text geändert gegenüber der Version davor (evtl. nur Formatierung).'
  const parts = []
  if (counts.inserted) parts.push(`${plural(counts.inserted, 'Wort', 'Wörter')} hinzugefügt`)
  if (counts.deleted) parts.push(`${plural(counts.deleted, 'Wort', 'Wörter')} entfernt`)
  return `${parts.join(', ')} gegenüber der Version davor.`
})
</script>
