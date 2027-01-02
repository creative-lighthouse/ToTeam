<template>
  <AppModal ref="modal" class="app-modal--wide timeline-show-player" title="Ganzer Ablauf" @close="close">
    <div v-if="opened" class="timeline-show-player_body">
      <div class="timeline-show-player_controls">
        <AppIconButton variant="ghost" aria-label="Zum Anfang" title="Zum Anfang" @click="seek(0)">
          <SkipBackIcon :size="18" />
        </AppIconButton>
        <AppIconButton variant="primary" :aria-label="playing ? 'Pausieren' : 'Abspielen'" :title="playing ? 'Pausieren' : 'Abspielen'" @click="toggle">
          <PauseIcon v-if="playing" :size="18" />
          <PlayIcon v-else :size="18" />
        </AppIconButton>
        <span class="timeline-role-player_time">
          {{ formatTimelineTime(Math.floor(time)) }} / {{ formatTimelineTime(timeline.duration) }}<template v-if="clock"> · {{ clock }} Uhr</template>
        </span>

        <!-- Durchlauf: welcher Verlauf jeder Rolle gezeigt wird (Rollen mit nur einem sind immer dabei) -->
        <span v-if="maxRuns > 1" class="timeline-show-player_runs" role="group" aria-label="Durchlauf">
          <AppIconButton variant="ghost" aria-label="Vorheriger Durchlauf" title="Vorheriger Durchlauf" :disabled="run <= 1" @click="run--">
            <ChevronLeftIcon :size="18" />
          </AppIconButton>
          <span>Durchlauf {{ run }} von {{ maxRuns }}</span>
          <AppIconButton variant="ghost" aria-label="Nächster Durchlauf" title="Nächster Durchlauf" :disabled="run >= maxRuns" @click="run++">
            <ChevronRightIcon :size="18" />
          </AppIconButton>
        </span>

        <select v-if="audioLayers.length" v-model="audioLayer" class="timeline-show-player_select" aria-label="Ton" title="Welche Musik zu hören ist">
          <option value="auto">Musik der aktuellen Stelle</option>
          <option value="">Musik aller Ebenen</option>
          <option value="-">Ohne Musik</option>
          <option v-for="layer in audioLayers" :key="layer.id" :value="layer.id">Musik: {{ layer.title || 'Ohne Namen' }}</option>
        </select>
        <label class="timeline-volume" title="Lautstärke">
          <component :is="volume > 0 ? Volume2Icon : VolumeXIcon" :size="16" aria-hidden="true" />
          <input
            :value="volume"
            type="range"
            min="0"
            max="1"
            step="0.05"
            aria-label="Lautstärke"
            @input="$emit('update:volume', Number($event.target.value))"
          />
        </label>
      </div>

      <!-- Das Skript in der Reihenfolge der Zeit: was gerade dran ist, ist hervorgehoben -->
      <div ref="list" class="timeline-show-player_script">
        <p v-if="!entries.length" class="timeline-show-player_empty">
          Noch nichts mit Zeit: Setz im Skript Zeitmarken in die Absätze der Rollen, dann steht ihr Text hier in der Reihenfolge der Show.
        </p>
        <button
          v-for="(entry, index) in entries"
          :key="entry.key"
          :ref="element => (entryElements[index] = element)"
          type="button"
          class="timeline-show-player_entry"
          :class="[
            `timeline-color--${entry.color}`,
            { 'is-active': entry.time <= time && time < entry.end, 'is-past': entry.end <= time, 'is-point': entry.point },
          ]"
          :title="`Zu ${formatTimelineTime(entry.time)} springen`"
          @click="seek(entry.time)"
        >
          <span class="timeline-show-player_entry-time">{{ formatTimelineTime(entry.time) }}</span>
          <span class="timeline-show-player_entry-body">
            <span class="timeline-show-player_entry-head">
              {{ entry.title }}<template v-if="entry.where"> · {{ entry.where }}</template>
            </span>
            <template v-if="entry.point">
              <span v-if="entry.note" class="timeline-show-player_entry-other">{{ entry.note }}</span>
            </template>
            <template v-else>
              <span
                v-for="(piece, number) in entry.pieces"
                :key="number"
                :class="piece.own ? 'timeline-show-player_entry-own' : 'timeline-show-player_entry-other'"
              >
                <em v-if="!piece.own && piece.speaker">{{ piece.speaker }}: </em>{{ piece.text }}
              </span>
            </template>
          </span>
        </button>
      </div>

      <!-- Die Verläufe aller Charaktere untereinander, mit gemeinsamer Nadel -->
      <div
        ref="bar"
        class="timeline-show-player_tracks"
        role="slider"
        tabindex="0"
        aria-label="Stelle im Ablauf"
        aria-valuemin="0"
        :aria-valuemax="timeline.duration"
        :aria-valuenow="Math.round(time)"
        :aria-valuetext="formatTimelineTime(Math.floor(time))"
        @keydown="onBarKeydown"
      >
        <div v-for="row in rows" :key="row.id" class="timeline-show-player_row" :class="`timeline-color--${row.color}`">
          <span class="timeline-show-player_row-name" :title="row.name">{{ row.name }}</span>
          <span class="timeline-show-player_row-bar" @pointerdown="onBarPointerDown">
            <span
              v-for="(segment, index) in row.segments"
              :key="index"
              class="timeline-role-player_segment"
              :class="{ 'is-transition': segment.transition, 'is-area': segment.area }"
              :style="{ left: `${segment.start / timeline.duration * 100}%`, width: `${(segment.end - segment.start) / timeline.duration * 100}%` }"
              :title="segment.title"
            >
              <span v-if="!segment.transition">{{ segment.title }}</span>
            </span>
            <span class="timeline-role-player_needle" :style="{ left: `${time / timeline.duration * 100}%` }" />
          </span>
        </div>
        <p v-if="!rows.length" class="timeline-show-player_empty">Noch keine Verläufe im Zeitablauf.</p>
      </div>
    </div>
  </AppModal>
</template>

<script setup>
import { ref, computed, watch, nextTick, onBeforeUnmount } from 'vue'
import AppModal from '@components/ui/AppModal.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import { PlayIcon, PauseIcon, SkipBackIcon, Volume2Icon, VolumeXIcon, ChevronLeftIcon, ChevronRightIcon } from '@lucide/vue'
import { formatTimelineTime, clockAt } from '@utils/timelineModel'
import { scriptPassages } from '@utils/scriptPassages'

/**
 * Player für die ganze Show: das Skript aller Rollen in der Reihenfolge der
 * Zeit (aus den Zeitmarken, je Rolle — utils/scriptPassages.js), dazwischen die
 * Punkte (Effekte), und darunter die Verläufe aller Charaktere untereinander
 * mit einer gemeinsamen Nadel. Die Musik des Ablaufs läuft mit: die der Ebene
 * der aktuellen Skriptstelle (Standard), alle Ebenen, eine bestimmte oder keine.
 *
 * "Durchlauf" meint die ganze Show (z.B. die n-te Gästegruppe): gezeigt werden
 * die Zeitmarken für alle Durchläufe und die für den gewählten — bei jeder
 * Rolle, auch wenn sie nur einen Verlauf hat — und je Rolle ihr n-ter Verlauf
 * (hat sie weniger, ihr letzter).
 */
const props = defineProps({
  timeline: { type: Object, required: true },
  audio: { type: Object, default: () => ({}) },
  volume: { type: Number, default: 0.8 },
  cues: { type: Array, default: () => [] },
  roles: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:volume', 'media-error'])

const DRIFT = 0.35
/** So lange gilt ein Punkt in der Liste als "gerade dran" (Sekunden) */
const POINT_SECONDS = 5

const modal = ref(null)
const list = ref(null)
const bar = ref(null)
const opened = ref(false)
const time = ref(0)
const playing = ref(false)
const run = ref(1)
// 'auto' = die Ebene der Skriptstelle, die gerade dran ist; '' = alle; '-' = keine; sonst eine Ebene
const audioLayer = ref('auto')
const entryElements = ref([])

const clock = computed(() => clockAt(props.timeline.startTime, time.value))
const layerTitle = id => props.timeline.layers.find(layer => layer.id === id)?.title || 'Ohne Namen'
// So viele Durchläufe hat die Show: die meisten Verläufe einer Rolle (z.B. Gästegruppen)
// bzw. der höchste Durchlauf, für den im Skript eine Zeitmarke steht
const maxRuns = computed(() => Math.max(
  1,
  ...props.timeline.characters.map(character => character.tracks.length),
  ...props.cues.filter(token => token.t === 'mark').map(token => token.run || 0),
))
const roleTitle = id => props.roles.find(role => role.ID === id)?.Title

/** Je Charakter der Verlauf dieses Durchlaufs (hat er weniger: sein letzter) */
const cast = computed(() => props.timeline.characters
  .filter(character => character.tracks.length)
  .map((character) => {
    const index = Math.min(run.value, character.tracks.length) - 1
    return { character, track: character.tracks[index], run: index + 1 }
  }))

/** Ebene eines Verlaufs zur Zeit `at` (auf einer schrägen Strecke: "A → B") */
function whereAt(track, at) {
  const waypoints = track.waypoints
  const index = waypoints.findLastIndex(waypoint => waypoint.time <= at)
  if (index < 0) return layerTitle(waypoints[0].layerId)
  const from = waypoints[index]
  const to = waypoints[index + 1]
  return to && to.layerId !== from.layerId && to.time > at ? `${layerTitle(from.layerId)} → ${layerTitle(to.layerId)}` : layerTitle(from.layerId)
}

/** Stationen und Übergänge eines Verlaufs über die ganze Dauer (wie im Rollen-Player) */
function segmentsOf(track) {
  const waypoints = track.waypoints
  const segments = []
  const add = (start, end, layerId, transition, area, toLayer = null, label = '') => {
    if (end <= start) return
    const last = segments.at(-1)
    if (last && !transition && !last.transition && last.layerId === layerId && !area && !last.area) {
      last.end = end
      return
    }
    segments.push({
      start,
      end,
      layerId,
      transition,
      area,
      title: transition ? `${layerTitle(layerId)} → ${layerTitle(toLayer)}` : (area && label ? label : layerTitle(layerId)),
    })
  }
  add(0, waypoints[0].time, waypoints[0].layerId, false, !!track.startArea, null, track.startLabel)
  waypoints.forEach((waypoint, index) => {
    const next = waypoints[index + 1]
    if (!next) add(waypoint.time, props.timeline.duration, waypoint.layerId, false, waypoint.area, null, waypoint.label)
    else add(waypoint.time, next.time, waypoint.layerId, next.layerId !== waypoint.layerId, waypoint.area, next.layerId, waypoint.label)
  })
  return segments
}

/**
 * Die Zeilen in der Reihenfolge des ersten Textes: wer zuerst spricht, steht
 * oben. Charaktere ohne getakteten Text folgen in ihrer bisherigen Reihenfolge.
 */
const rows = computed(() => {
  const firstText = new Map()
  for (const entry of entries.value) {
    if (entry.trackId && !firstText.has(entry.trackId)) firstText.set(entry.trackId, entry.time)
  }
  return cast.value
    .map(({ character, track, run: number }, index) => ({
      id: track.id,
      color: character.color,
      name: (character.title || 'Ohne Namen') + (character.tracks.length > 1 ? ` ${number}` : ''),
      segments: segmentsOf(track),
      first: firstText.get(track.id) ?? Infinity,
      index,
    }))
    .sort((a, b) => (a.first === b.first ? a.index - b.index : a.first - b.first))
})

/**
 * Alles mit einer Zeit, der Reihe nach: die Abschnitte jeder Rolle (eigener Text
 * hervorgehoben) und die Punkte. Text, den eine andere Rolle nur mitliest, steht
 * einmal — bei der Rolle, die ihn spricht, sonst beim frühesten Abschnitt.
 */
const entries = computed(() => {
  const result = []
  for (const character of props.timeline.characters) {
    if (!character.roleId) continue
    // Auch Rollen ohne Verlauf haben Text (dann ohne Ebene und ohne Zeile unten)
    const track = cast.value.find(entry => entry.character === character)?.track ?? null
    // Der Durchlauf gilt für die ganze Show: auch Rollen mit nur einem Verlauf haben je Durchlauf eigene Marken
    for (const passage of scriptPassages(props.cues, character.roleId, run.value, props.timeline.duration)) {
      result.push({
        key: `${character.id}-${passage.time}-${result.length}`,
        trackId: track?.id ?? null,
        track,
        time: passage.time,
        end: passage.end,
        color: character.color,
        title: character.title || 'Ohne Namen',
        where: track ? whereAt(track, passage.time) : '',
        roleId: character.roleId,
        pieces: passage.pieces.map(piece => ({
          block: piece.block,
          text: piece.text,
          own: piece.roles.includes(character.roleId),
          speaker: piece.direction ? 'Regie' : piece.roles.map(roleTitle).filter(Boolean).join(', '),
        })),
      })
    }
  }
  // Text in Absätzen ohne Rolle (Erzählung, Regie) mit eigenen Zeitmarken
  for (const passage of scriptPassages(props.cues, 0, run.value, props.timeline.duration)) {
    result.push({
      key: `free-${passage.time}-${result.length}`,
      time: passage.time,
      end: passage.end,
      color: 'default',
      title: passage.pieces.every(piece => piece.direction) ? 'Regie' : 'Ohne Rolle',
      where: '',
      pieces: passage.pieces.map(piece => ({
        block: piece.block,
        text: piece.text,
        own: !piece.roles.length,
        speaker: piece.roles.map(roleTitle).filter(Boolean).join(', '),
      })),
    })
  }
  result.sort((a, b) => a.time - b.time)
  const spoken = new Set(result.flatMap(entry => entry.pieces.filter(piece => piece.own).map(piece => piece.block)))
  const seen = new Set()
  for (const entry of result) {
    entry.pieces = entry.pieces.filter((piece) => {
      if (piece.own) return true
      if (spoken.has(piece.block) || seen.has(piece.block)) return false
      seen.add(piece.block)
      return true
    })
  }
  for (const point of props.timeline.points) {
    result.push({
      key: `point-${point.id}`,
      time: point.time,
      end: point.time + POINT_SECONDS,
      color: point.color,
      title: point.title || 'Punkt',
      where: layerTitle(point.layerId),
      note: point.note,
      point: true,
      pieces: [],
    })
  }
  return result.filter(entry => entry.point || entry.pieces.length).sort((a, b) => a.time - b.time)
})

// Mitlaufen: der zuletzt begonnene Eintrag steht in der Mitte der Liste
const currentIndex = computed(() => entries.value.findLastIndex(entry => entry.time <= time.value))
watch(currentIndex, (index) => {
  const element = entryElements.value[index]
  const container = list.value
  if (!element || !container) return
  container.scrollTo({ top: element.offsetTop - container.clientHeight / 2 + element.offsetHeight / 2, behavior: 'smooth' })
})

// ── Uhr und Ton ───────────────────────────────────────────────────────
/** Ebenen, in denen Musik liegt (für die Auswahl, was zu hören ist) */
const audioLayers = computed(() => props.timeline.layers.filter(layer =>
  props.timeline.clips.some(clip => clip.kind === 'audio' && clip.layerId === layer.id)
))
/** Ebene, in der ein Verlauf zur Zeit `at` (überwiegend) ist — auf einer schrägen Strecke ab der Mitte die neue */
function layerAt(track, at) {
  const waypoints = track.waypoints
  const index = waypoints.findLastIndex(waypoint => waypoint.time <= at)
  if (index < 0) return waypoints[0].layerId
  const from = waypoints[index]
  const to = waypoints[index + 1]
  if (!to || to.layerId === from.layerId || to.time <= from.time) return from.layerId
  return (at - from.time) / (to.time - from.time) < 0.5 ? from.layerId : to.layerId
}

/**
 * "Musik der aktuellen Stelle": die Ebene, in der die Rolle der Skriptstelle
 * gerade ist, die zuletzt begonnen hat — vor der ersten die der nächsten.
 */
const followLayer = computed(() => {
  const spoken = entries.value.filter(entry => entry.track)
  const current = spoken.findLast(entry => entry.time <= time.value) ?? spoken[0]
  return current ? layerAt(current.track, time.value) : null
})
const heardLayer = computed(() => (audioLayer.value === 'auto' ? followLayer.value ?? '' : audioLayer.value))
const audible = computed(() => props.timeline.clips.filter(clip =>
  clip.kind === 'audio'
  && clip.start <= time.value && time.value < clip.start + clip.length
  && (heardLayer.value === '' || clip.layerId === heardLayer.value)
  && props.audio[clip.fileId]?.url
))

const players = new Map()
let frame = 0
let startedAt = 0
let startedTime = 0

function syncAudio() {
  const wanted = new Map(audible.value.map(clip => [clip.id, clip]))
  for (const [id, audio] of players) {
    if (wanted.has(id)) continue
    audio.pause()
    players.delete(id)
  }
  for (const [id, clip] of wanted) {
    let audio = players.get(id)
    if (!audio) {
      audio = new Audio(props.audio[clip.fileId].url)
      audio.onerror = () => emit('media-error')
      players.set(id, audio)
    }
    audio.volume = Math.min(1, Math.max(0, props.volume))
    const offset = time.value - clip.start
    if (Math.abs(audio.currentTime - offset) > DRIFT) audio.currentTime = offset
    if (playing.value && audio.paused) audio.play().catch(() => {})
    else if (!playing.value && !audio.paused) audio.pause()
  }
}

function tick() {
  time.value = Math.min(props.timeline.duration, startedTime + (performance.now() - startedAt) / 1000)
  if (time.value >= props.timeline.duration) {
    pause()
    return
  }
  syncAudio()
  frame = requestAnimationFrame(tick)
}

function play() {
  if (time.value >= props.timeline.duration) time.value = 0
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
  time.value = Math.min(props.timeline.duration, Math.max(0, seconds))
  startedAt = performance.now()
  startedTime = time.value
  syncAudio()
}

watch([() => props.volume, heardLayer], syncAudio)

let seekBar = null
function seekFromPointer(event) {
  const rect = seekBar?.getBoundingClientRect()
  if (rect?.width) seek((event.clientX - rect.left) / rect.width * props.timeline.duration)
}

function onBarPointerDown(event) {
  if (event.button !== undefined && event.button !== 0) return
  event.preventDefault()
  seekBar = event.currentTarget
  bar.value?.focus()
  seekFromPointer(event)
  window.addEventListener('pointermove', seekFromPointer)
  window.addEventListener('pointerup', endSeek)
  window.addEventListener('pointercancel', endSeek)
}

function endSeek() {
  window.removeEventListener('pointermove', seekFromPointer)
  window.removeEventListener('pointerup', endSeek)
  window.removeEventListener('pointercancel', endSeek)
}

function onBarKeydown(event) {
  if (event.key === ' ') {
    event.preventDefault()
    toggle()
    return
  }
  const step = { ArrowLeft: -1, ArrowRight: 1 }[event.key]
  if (!step) return
  event.preventDefault()
  seek(time.value + step * (event.shiftKey ? 10 : 1))
}

function stop() {
  cancelAnimationFrame(frame)
  endSeek()
  playing.value = false
  for (const audio of players.values()) audio.pause()
  players.clear()
}

/** Öffnet den Player am Anfang (pausiert — erst lesen, dann starten) */
function open() {
  stop()
  time.value = 0
  run.value = 1
  opened.value = true
  modal.value?.open()
  nextTick(() => list.value?.scrollTo({ top: 0 }))
}

function close() {
  stop()
  opened.value = false
  modal.value?.close()
}

onBeforeUnmount(stop)

defineExpose({ open })
</script>
