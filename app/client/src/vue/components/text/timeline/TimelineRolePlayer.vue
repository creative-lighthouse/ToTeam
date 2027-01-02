<template>
  <AppModal ref="modal" class="app-modal--wide timeline-role-player" :class="colorClass" :title="title" @close="close">
    <div v-if="track" class="timeline-role-player_body" :class="{ 'has-script': passages.length }">
      <!-- Was die Rolle gerade sieht: die Bilder der Ebene(n), beim Wechsel überblendet -->
      <div class="timeline-role-player_stage">
        <div
          v-for="scene in scenes"
          :key="scene.layerId"
          class="timeline-role-player_scene"
          :style="{ opacity: scene.weight }"
        >
          <div v-if="scene.images.length" class="timeline-role-player_images" :style="{ '--Columns': scene.columns, '--Rows': scene.rows }">
            <img
              v-for="image in scene.images"
              :key="image.id"
              :src="image.url"
              :alt="image.title"
              @error="$emit('media-error')"
            />
          </div>
          <div v-else class="timeline-role-player_empty">
            <DoorOpenIcon :size="36" aria-hidden="true" />
            <span>{{ scene.title }}</span>
          </div>
        </div>

        <!-- Punkte (Effekte) der Ebene, kurz eingeblendet, wenn die Nadel sie erreicht -->
        <TransitionGroup name="timeline-role-player-cue" tag="div" class="timeline-role-player_cues" aria-live="polite">
          <div v-for="cue in cues" :key="cue.id" class="timeline-role-player_cue" :class="`timeline-color--${cue.color}`">
            <strong>{{ cue.title || 'Punkt' }}</strong>
            <span v-if="cue.note">{{ cue.note }}</span>
          </div>
        </TransitionGroup>
      </div>

      <!-- Skript: der Abschnitt zwischen zwei Zeitmarken zum Mitsprechen, der eigene Text hervorgehoben -->
      <div v-if="passages.length" class="timeline-role-player_script">
        <div class="timeline-role-player_countdown">
          <template v-if="passage">
            <span>{{ nextPassage ? 'Nächster Abschnitt in' : 'Noch' }} <strong>{{ formatTimelineTime(Math.ceil(passage.end - time)) }}</strong></span>
            <span class="timeline-role-player_countdown-bar"><span :style="{ width: `${passageProgress * 100}%` }" /></span>
          </template>
          <span v-else-if="nextPassage">Text beginnt in <strong>{{ formatTimelineTime(Math.ceil(nextPassage.time - time)) }}</strong></span>
        </div>
        <div v-if="passage" class="timeline-role-player_passage">
          <p
            v-for="(piece, index) in passage.pieces"
            :key="index"
            :class="{ 'is-own': isOwn(piece), 'is-direction': piece.direction, 'is-heading': piece.heading }"
          >
            <span v-if="roleNames(piece)" class="timeline-role-player_speaker">{{ roleNames(piece) }}</span>
            {{ piece.text }}
          </p>
        </div>
        <div v-if="nextPassage" class="timeline-role-player_passage timeline-role-player_passage--next" aria-hidden="true">
          <p
            v-for="(piece, index) in nextPassage.pieces.slice(0, 2)"
            :key="index"
            :class="{ 'is-own': isOwn(piece), 'is-direction': piece.direction }"
          >
            <span v-if="roleNames(piece)" class="timeline-role-player_speaker">{{ roleNames(piece) }}</span>
            {{ piece.text }}
          </p>
        </div>
      </div>

      <!-- Wo der Verlauf gerade ist -->
      <div class="timeline-role-player_where">
        <span class="timeline-role-player_layer">
          <template v-if="place.to">{{ place.from }} <ArrowRightIcon :size="16" aria-label="nach" /> {{ place.to }}</template>
          <template v-else>{{ place.from }}</template>
        </span>
        <span v-if="place.area !== null" class="timeline-role-player_area">{{ place.area || 'Bereich' }}</span>
        <span class="timeline-role-player_music">
          <MusicIcon :size="14" aria-hidden="true" />
          {{ musicText }}
        </span>
      </div>

      <!-- Player: die Musik der Ebene, in der der Verlauf gerade ist -->
      <div class="timeline-role-player_controls">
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

      <!-- Zeitleiste nur dieses Verlaufs: seine Stationen, die Punkte dort und die Nadel -->
      <div
        ref="bar"
        class="timeline-role-player_bar"
        role="slider"
        tabindex="0"
        aria-label="Stelle im Ablauf"
        aria-valuemin="0"
        :aria-valuemax="timeline.duration"
        :aria-valuenow="Math.round(time)"
        :aria-valuetext="formatTimelineTime(Math.floor(time))"
        @pointerdown="onBarPointerDown"
        @keydown="onBarKeydown"
      >
        <span
          v-for="(segment, index) in segments"
          :key="index"
          class="timeline-role-player_segment"
          :class="{ 'is-transition': segment.transition, 'is-area': segment.area }"
          :style="{ left: `${segment.start / timeline.duration * 100}%`, width: `${(segment.end - segment.start) / timeline.duration * 100}%` }"
          :title="segment.title"
        >
          <span v-if="!segment.transition">{{ segment.title }}</span>
        </span>
        <span
          v-for="mark in marks"
          :key="mark.id"
          class="timeline-role-player_mark"
          :style="{ left: `${mark.time / timeline.duration * 100}%` }"
        />
        <span class="timeline-role-player_needle" :style="{ left: `${time / timeline.duration * 100}%` }" />
      </div>
    </div>
  </AppModal>
</template>

<script setup>
import { ref, computed, watch, onBeforeUnmount } from 'vue'
import AppModal from '@components/ui/AppModal.vue'
import AppIconButton from '@components/ui/AppIconButton.vue'
import { PlayIcon, PauseIcon, SkipBackIcon, Volume2Icon, VolumeXIcon, DoorOpenIcon, ArrowRightIcon, MusicIcon } from '@lucide/vue'
import { formatTimelineTime, clockAt } from '@utils/timelineModel'
import { scriptPassages, passageAt } from '@utils/scriptPassages'

/**
 * Vorschau eines Verlaufs über die Zeit ("Rollen-Player"): was diese Rolle zu
 * jedem Zeitpunkt sieht und hört. Maßgeblich ist die Ebene, in der ihre Linie
 * gerade ist — deren Bilder stehen oben (mehrere gleichzeitig als Raster),
 * deren Musik spielt, deren Punkte werden kurz eingeblendet. Auf einer schrägen
 * Strecke (Wechsel der Ebene) wird über die Dauer des Übergangs von der alten
 * in die neue Ebene geblendet, Bild wie Ton. Vor dem ersten und nach dem
 * letzten Wegpunkt gilt die Ebene, in der die Linie waagerecht weiterläuft.
 *
 * Hat das zugeordnete Skript Zeitmarken (`cues`), steht der Abschnitt zwischen
 * der letzten und der nächsten Marke zum Mitsprechen da — der Text der eigenen
 * Rolle hervorgehoben, der der anderen zum Mitlesen, mit der Zeit bis zum
 * nächsten Abschnitt. Zeitmarken gelten je Rolle: es zählen nur die Marken in
 * Absätzen dieser Rolle (utils/scriptPassages.js). Der Durchlauf einer Marke
 * meint die ganze Show: bei mehreren Verläufen der Rolle gelten die Marken für
 * alle und die für die Nummer dieses Verlaufs, bei nur einem Verlauf alle.
 *
 * Eine eigene Uhr (`time`, aus performance.now()) wie beim Mix der Seite; jedes
 * gerade hörbare Musikstück hat ein Audio-Element, das an die Uhr angeglichen wird.
 */
const props = defineProps({
  timeline: { type: Object, required: true },
  // fileId → { url } (page.Images) bzw. { url, title } (page.Audio)
  images: { type: Object, default: () => ({}) },
  audio: { type: Object, default: () => ({}) },
  volume: { type: Number, default: 0.8 },
  // Zeitmarken und Text des Skripts (TypeData.ScriptCues) und dessen Rollen (für die Namen)
  cues: { type: Array, default: () => [] },
  roles: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:volume', 'media-error'])

/** So lange bleibt ein Punkt eingeblendet (Sekunden im Ablauf) */
const CUE_SECONDS = 5
/** Ab dieser Abweichung wird ein Musikstück an die Uhr angeglichen */
const DRIFT = 0.35

const modal = ref(null)
const bar = ref(null)
const character = ref(null)
const track = ref(null)
const time = ref(0)
const playing = ref(false)

const title = computed(() => {
  if (!character.value) return 'Verlauf'
  const name = character.value.title || 'Ohne Namen'
  const number = character.value.tracks.indexOf(track.value) + 1
  return character.value.tracks.length > 1 && number ? `${name} · Verlauf ${number}` : name
})
// Nummer des Verlaufs unter denen seiner Rolle = der "Durchlauf" der Zeitmarken
const run = computed(() => (character.value ? character.value.tracks.indexOf(track.value) + 1 : 0))
// Der Durchlauf einer Zeitmarke meint die ganze Show (z.B. die n-te Gästegruppe). Hat die
// Rolle mehrere Verläufe, ist dieser der n-te Durchlauf; hat sie nur einen, erlebt er alle
// Durchläufe — dann zählen ihre Marken für jeden.
const passages = computed(() => {
  if (!track.value || !character.value?.roleId) return []
  const forRun = character.value.tracks.length > 1 ? run.value : null
  return scriptPassages(props.cues, character.value.roleId, forRun, props.timeline.duration)
})
const passageIndex = computed(() => passageAt(passages.value, time.value))
const passage = computed(() => passages.value[passageIndex.value] ?? null)
const nextPassage = computed(() => passages.value[passageIndex.value + 1] ?? null)
const passageProgress = computed(() => {
  const current = passage.value
  if (!current || current.end <= current.time) return 0
  return Math.min(1, Math.max(0, (time.value - current.time) / (current.end - current.time)))
})
const isOwn = piece => !!character.value?.roleId && piece.roles.includes(character.value.roleId)
const roleNames = piece => piece.roles
  .map(id => props.roles.find(role => role.ID === id)?.Title)
  .filter(Boolean)
  .join(', ')

const colorClass = computed(() => `timeline-color--${character.value?.color ?? 'default'}`)
const clock = computed(() => clockAt(props.timeline.startTime, time.value))
const layerTitle = id => props.timeline.layers.find(layer => layer.id === id)?.title || 'Ohne Namen'

/**
 * Wo der Verlauf zur Zeit `at` ist: Ebenen mit Gewicht (zusammen 1) — eine, oder
 * zwei auf einer schrägen Strecke — und der Wegpunkt davor (für Bereiche).
 */
function positionAt(at) {
  const waypoints = track.value?.waypoints ?? []
  if (!waypoints.length) return { weights: [], before: null }
  const index = waypoints.findLastIndex(waypoint => waypoint.time <= at)
  // Vor dem ersten Wegpunkt: der Bereich vom Beginn des Ablaufs hängt am Verlauf
  if (index < 0) {
    return {
      weights: [{ layerId: waypoints[0].layerId, weight: 1 }],
      before: track.value.startArea ? { area: true, label: track.value.startLabel } : null,
    }
  }
  const from = waypoints[index]
  const to = waypoints[index + 1]
  if (!to || to.layerId === from.layerId || to.time <= from.time) {
    return { weights: [{ layerId: from.layerId, weight: 1 }], before: from }
  }
  const progress = Math.min(1, Math.max(0, (at - from.time) / (to.time - from.time)))
  return {
    weights: [
      { layerId: from.layerId, weight: 1 - progress },
      { layerId: to.layerId, weight: progress },
    ],
    before: from,
  }
}

const position = computed(() => positionAt(time.value))
const weightOf = layerId => position.value.weights.find(entry => entry.layerId === layerId)?.weight ?? 0

const place = computed(() => {
  const [from, to] = position.value.weights
  return {
    from: from ? layerTitle(from.layerId) : '',
    to: to ? layerTitle(to.layerId) : null,
    area: position.value.before?.area ? position.value.before.label : null,
  }
})

const covers = (clip, at) => clip.start <= at && at < clip.start + clip.length

/** Je Ebene, in der der Verlauf gerade ist: ihre Bilder als Raster (2 → nebeneinander, 3 → 2 + 1 …) */
const scenes = computed(() => position.value.weights.map(({ layerId, weight }) => {
  const images = props.timeline.clips
    .filter(clip => clip.kind === 'image' && clip.layerId === layerId && covers(clip, time.value) && props.images[clip.fileId]?.url)
    .map(clip => ({ id: clip.id, url: props.images[clip.fileId].url, title: clip.title || 'Bild' }))
  const columns = Math.ceil(Math.sqrt(images.length)) || 1
  return { layerId, weight, title: layerTitle(layerId), images, columns, rows: Math.ceil(images.length / columns) || 1 }
}))

/** Punkte der Ebene, in der der Verlauf (überwiegend) ist, die gerade erreicht wurden */
const cues = computed(() => props.timeline.points.filter(point =>
  point.time <= time.value && time.value < point.time + CUE_SECONDS && weightOf(point.layerId) >= 0.5
))

/** Musik, die gerade zu hören ist: Clip und Anteil (0…1) nach der Ebene */
const audible = computed(() => props.timeline.clips
  .filter(clip => clip.kind === 'audio' && covers(clip, time.value) && weightOf(clip.layerId) > 0 && props.audio[clip.fileId]?.url)
  .map(clip => ({ clip, weight: weightOf(clip.layerId) })))

const musicText = computed(() => {
  if (!audible.value.length) return 'Keine Musik an dieser Stelle'
  return audible.value.map(({ clip }) => clip.title || props.audio[clip.fileId]?.title || 'Musik').join(' + ')
})

// ── Zeitleiste des Verlaufs ───────────────────────────────────────────
/** Stationen (waagerecht, mit Ebenenname) und Übergänge (schräg) über die ganze Dauer */
const segments = computed(() => {
  const waypoints = track.value?.waypoints ?? []
  if (!waypoints.length) return []
  const list = []
  const add = (start, end, layerId, transition, area, toLayer = null, label = '') => {
    if (end <= start) return
    const last = list.at(-1)
    // Gleiche Ebene hintereinander: eine Station (Bereiche bleiben eigene Abschnitte)
    if (last && !transition && !last.transition && last.layerId === layerId && !area && !last.area) {
      last.end = end
      return
    }
    list.push({
      start,
      end,
      layerId,
      transition,
      area,
      // Ein beschrifteter Bereich heißt wie seine Beschriftung ("Pause")
      title: transition ? `${layerTitle(layerId)} → ${layerTitle(toLayer)}` : (area && label ? label : layerTitle(layerId)),
    })
  }
  add(0, waypoints[0].time, waypoints[0].layerId, false, !!track.value.startArea, null, track.value.startLabel)
  waypoints.forEach((waypoint, index) => {
    const next = waypoints[index + 1]
    if (!next) add(waypoint.time, props.timeline.duration, waypoint.layerId, false, waypoint.area, null, waypoint.label)
    else add(waypoint.time, next.time, waypoint.layerId, next.layerId !== waypoint.layerId, waypoint.area, next.layerId, waypoint.label)
  })
  return list
})

/** Striche für die Punkte, die der Verlauf miterlebt (er ist dann in ihrer Ebene) */
const marks = computed(() => props.timeline.points.filter(point =>
  (positionAt(point.time).weights.find(entry => entry.layerId === point.layerId)?.weight ?? 0) >= 0.5
))

// ── Uhr und Ton ───────────────────────────────────────────────────────
const players = new Map() // Clip-ID → Audio
let frame = 0
let startedAt = 0
let startedTime = 0

function syncAudio() {
  const wanted = new Map(audible.value.map(entry => [entry.clip.id, entry]))
  for (const [id, audio] of players) {
    if (wanted.has(id)) continue
    audio.pause()
    players.delete(id)
  }
  for (const [id, { clip, weight }] of wanted) {
    let audio = players.get(id)
    if (!audio) {
      audio = new Audio(props.audio[clip.fileId].url)
      audio.onerror = () => emit('media-error')
      players.set(id, audio)
    }
    audio.volume = Math.min(1, Math.max(0, props.volume * weight))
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

watch(() => props.volume, syncAudio)

function seekFromPointer(event) {
  const rect = bar.value?.getBoundingClientRect()
  if (rect?.width) seek((event.clientX - rect.left) / rect.width * props.timeline.duration)
}

function onBarPointerDown(event) {
  if (event.button !== undefined && event.button !== 0) return
  event.preventDefault()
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

/** Öffnet den Player für einen Verlauf und spielt vom Anfang */
function open(forCharacter, forTrack) {
  stop()
  character.value = forCharacter
  track.value = forTrack
  time.value = 0
  modal.value?.open()
  play()
}

function close() {
  stop()
  modal.value?.close()
}

onBeforeUnmount(stop)

defineExpose({ open })
</script>
