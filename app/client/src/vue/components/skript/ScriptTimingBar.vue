<template>
  <div class="script-timing-bar no-print" role="group" aria-label="Zeitmarken setzen">
    <div class="script-timing-bar_row">
      <AppIconButton variant="ghost" aria-label="Zum Anfang" title="Zum Anfang" @mousedown.prevent @click="seek(0)">
        <SkipBackIcon :size="18" />
      </AppIconButton>
      <AppIconButton variant="ghost" aria-label="10 Sekunden zurück" title="10 Sekunden zurück" @mousedown.prevent @click="seek(time - 10)">
        <RotateCcwIcon :size="18" />
      </AppIconButton>
      <AppIconButton
        variant="primary"
        :aria-label="playing ? 'Pausieren' : 'Abspielen'"
        :title="playing ? 'Pausieren' : 'Abspielen'"
        @mousedown.prevent
        @click="toggle"
      >
        <PauseIcon v-if="playing" :size="18" />
        <PlayIcon v-else :size="18" />
      </AppIconButton>
      <span class="script-timing-bar_time">{{ formatTimelineTime(Math.floor(time)) }} / {{ formatTimelineTime(duration) }}</span>
      <input
        class="script-timing-bar_seek"
        type="range"
        min="0"
        :max="duration"
        step="1"
        :value="Math.floor(time)"
        aria-label="Stelle im Ablauf"
        @input="seek(Number($event.target.value))"
      />
      <select v-if="timelines.length > 1" v-model.number="timelineId" class="script-timing-bar_select" aria-label="Zeitablauf">
        <option v-for="entry in timelines" :key="entry.ID" :value="entry.ID">{{ entry.Title }}</option>
      </select>
      <select v-if="runs > 1" v-model.number="run" class="script-timing-bar_select" aria-label="Durchlauf" title="Für welchen Durchlauf die Marken gelten">
        <option :value="0">Alle Durchläufe</option>
        <option v-for="number in runs" :key="number" :value="number">Durchlauf {{ number }}</option>
      </select>
      <!-- mousedown.prevent: der Cursor bleibt im Text, dort landet die Marke -->
      <AppButton variant="primary" size="small" title="Alt + M" @mousedown.prevent @click="mark">
        <TimerIcon :size="16" aria-hidden="true" /> Marke setzen
      </AppButton>
      <AppIconButton variant="ghost" aria-label="Takten beenden" title="Beenden" @click="$emit('close')">
        <XIcon :size="18" />
      </AppIconButton>
    </div>
    <p class="script-timing-bar_hint">
      Setz den Cursor an den Anfang eines Abschnitts oder wichtigen Satzes und drück <kbd>Alt</kbd> + <kbd>M</kbd>, sobald er dran ist.
      <template v-if="music.length">{{ musicText }}</template>
      <template v-else>Dieser Zeitablauf hat keine Musik — die Uhr läuft trotzdem.</template>
    </p>
  </div>
</template>

<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { PlayIcon, PauseIcon, SkipBackIcon, RotateCcwIcon, TimerIcon, XIcon } from '@lucide/vue'
import AppButton from '@components/ui/AppButton.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import { formatTimelineTime } from '@utils/timelineModel'
import { toast } from '@utils/toast'

/**
 * Mitklopf-Modus ("Takten") eines Skripts: die Uhr eines seiner Zeitabläufe
 * läuft samt dessen Musik (alle Stücke an ihren Stellen), und `mark` meldet die
 * aktuelle Zeit — die Seite setzt dort, wo der Cursor steht, eine Zeitmarke.
 * Gedacht für Abschnitte und wichtige Sätze, nicht für einzelne Wörter: darum
 * gibt es "10 Sekunden zurück" zum Nachhören, und der Cursor bleibt beim
 * Bedienen der Leiste im Text.
 */
const props = defineProps({
  // Zeitabläufe des Skripts: [{ ID, Title, Duration, Runs, Music: [{ id, start, length, title, url }] }]
  timelines: { type: Array, required: true },
})
const emit = defineEmits(['mark', 'close'])

const VOLUME_KEY = 'toteam_timeline_volume'
const DRIFT = 0.35

const timelineId = ref(props.timelines[0]?.ID ?? 0)
const run = ref(0)
const time = ref(0)
const playing = ref(false)

const timeline = computed(() => props.timelines.find(entry => entry.ID === timelineId.value) ?? props.timelines[0])
const duration = computed(() => timeline.value?.Duration ?? 300)
const runs = computed(() => timeline.value?.Runs ?? 0)
const music = computed(() => timeline.value?.Music ?? [])
const musicText = computed(() => {
  const now = music.value.filter(clip => clip.start <= time.value && time.value < clip.start + clip.length)
  return now.length ? `Es läuft: ${now.map(clip => clip.title || 'Musik').join(' + ')}` : 'Gerade keine Musik an dieser Stelle.'
})

const players = new Map()
let frame = 0
let startedAt = 0
let startedTime = 0

function volume() {
  const stored = parseFloat(localStorage.getItem(VOLUME_KEY) ?? '')
  return Number.isFinite(stored) ? Math.min(1, Math.max(0, stored)) : 0.8
}

function syncAudio() {
  const wanted = new Map(music.value
    .filter(clip => clip.start <= time.value && time.value < clip.start + clip.length)
    .map(clip => [clip.id, clip]))
  for (const [id, audio] of players) {
    if (wanted.has(id)) continue
    audio.pause()
    players.delete(id)
  }
  for (const [id, clip] of wanted) {
    let audio = players.get(id)
    if (!audio) {
      audio = new Audio(clip.url)
      audio.onerror = () => toast.error('Die Musik ließ sich nicht laden.', { text: 'Lade die Seite neu, dann klappt es wieder.', key: 'script-timing' })
      audio.volume = volume()
      players.set(id, audio)
    }
    const offset = time.value - clip.start
    if (Math.abs(audio.currentTime - offset) > DRIFT) audio.currentTime = offset
    if (playing.value && audio.paused) audio.play().catch(() => {})
    else if (!playing.value && !audio.paused) audio.pause()
  }
}

function tick() {
  time.value = Math.min(duration.value, startedTime + (performance.now() - startedAt) / 1000)
  if (time.value >= duration.value) {
    pause()
    return
  }
  syncAudio()
  frame = requestAnimationFrame(tick)
}

function play() {
  if (time.value >= duration.value) time.value = 0
  playing.value = true
  startedAt = performance.now()
  startedTime = time.value
  syncAudio()
  cancelAnimationFrame(frame)
  frame = requestAnimationFrame(tick)
}

function pause() {
  cancelAnimationFrame(frame)
  playing.value = false
  syncAudio()
}

function toggle() {
  if (playing.value) pause()
  else play()
}

function seek(seconds) {
  time.value = Math.min(duration.value, Math.max(0, seconds))
  startedAt = performance.now()
  startedTime = time.value
  syncAudio()
}

function mark() {
  emit('mark', { time: Math.floor(time.value), run: run.value })
}

function stop() {
  cancelAnimationFrame(frame)
  playing.value = false
  for (const audio of players.values()) audio.pause()
  players.clear()
}

// Anderer Zeitablauf: von vorn, und der Durchlauf muss dort existieren
watch(timelineId, () => {
  stop()
  time.value = 0
  if (run.value > runs.value) run.value = 0
})

function onKeydown(event) {
  if (event.altKey && !event.ctrlKey && !event.metaKey && event.code === 'KeyM') {
    event.preventDefault()
    mark()
  }
}

onMounted(() => window.addEventListener('keydown', onKeydown))
onBeforeUnmount(() => {
  window.removeEventListener('keydown', onKeydown)
  stop()
})
</script>
