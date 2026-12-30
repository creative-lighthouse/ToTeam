<template>
  <!--
    Werkzeug "Verorten": Passpunkte zwischen Board und Karte zuordnen. Ein Klick aufs Board
    setzt einen neuen Punkt, ein Klick auf die kleine Karte (oder eingefügte Koordinaten)
    gibt ihm seinen Ort. Ab zwei Punkten liegt die Umgebungskarte live unter dem Board.
  -->
  <aside class="board-geo-panel" aria-label="Verorten" @pointerdown.stop @wheel.stop @keydown.stop>
    <header class="board-geo-panel_head">
      <EarthIcon :size="18" :stroke-width="1.75" aria-hidden="true" />
      <h2>Verorten</h2>
      <button type="button" class="board-geo-panel_close" aria-label="Verorten beenden" title="Fertig" @click="$emit('close')">
        <XIcon :size="18" aria-hidden="true" />
      </button>
    </header>

    <p class="board-geo-panel_hint">
      <template v-if="draft">
        <strong>Punkt {{ points.length + 1 }}:</strong> Klicke dieselbe Stelle auf der Karte an
        <template v-if="!tiles"> oder füge Koordinaten ein</template>.
      </template>
      <template v-else-if="points.length < 2">
        Klicke eine markante Stelle im Plan an (Gebäudeecke, Wegkreuzung) und dann dieselbe Stelle auf der Karte.
        Mindestens zwei Punkte, möglichst weit auseinander.
      </template>
      <template v-else>
        Ziehe Punkte im Plan oder auf der Karte, um nachzubessern. Weitere Punkte gleichen aus.
      </template>
    </p>

    <div v-if="tiles" ref="mapEl" class="board-geo-panel_map" :class="{ 'is-picking': Boolean(draft || activePoint) }" />
    <p v-else class="board-geo-panel_note">
      Für diesen Bereich gibt es keine Kartendaten. Koordinaten lassen sich trotzdem einfügen
      (z.B. aus einer Online-Karte: „53.5511, 9.9937“).
    </p>

    <ol class="board-geo-panel_points">
      <li
        v-for="(point, index) in points"
        :key="point.id"
        :class="{ 'is-active': point.id === activeId, 'is-off': residualOf(point) > RESIDUAL_WARN_METERS }"
        @click="$emit('select', point.id)"
      >
        <span class="board-geo-panel_number">{{ index + 1 }}</span>
        <input
          class="board-geo-panel_coords"
          :value="formatLatLng(point)"
          aria-label="Koordinaten (Breite, Länge)"
          @focus="$emit('select', point.id)"
          @change="onCoords(point.id, $event)"
        />
        <span class="board-geo-panel_residual" :title="residualTitle">
          {{ residualLabel(point) }}
        </span>
        <button type="button" class="board-geo-panel_remove" aria-label="Punkt entfernen" title="Punkt entfernen" @click.stop="$emit('remove', point.id)">
          <Trash2Icon :size="15" aria-hidden="true" />
        </button>
      </li>
      <li v-if="draft" class="is-active is-draft" @click="$emit('select', draft.id)">
        <span class="board-geo-panel_number">{{ points.length + 1 }}</span>
        <input
          ref="draftInput"
          class="board-geo-panel_coords"
          placeholder="Karte anklicken oder Breite, Länge einfügen"
          aria-label="Koordinaten (Breite, Länge)"
          @change="onCoords(draft.id, $event)"
        />
        <span class="board-geo-panel_residual" />
        <button type="button" class="board-geo-panel_remove" aria-label="Punkt verwerfen" title="Punkt verwerfen" @click.stop="$emit('remove', draft.id)">
          <Trash2Icon :size="15" aria-hidden="true" />
        </button>
      </li>
    </ol>

    <label class="board-geo-panel_field">
      <span>Art</span>
      <select :value="mode" @change="$emit('mode', $event.target.value)">
        <option v-for="entry in GEO_MODES" :key="entry.key" :value="entry.key">
          {{ entry.label }} — {{ entry.hint }} (ab {{ entry.minPoints }} Punkten)
        </option>
      </select>
    </label>

    <ul v-if="transform?.warnings.length" class="board-geo-panel_warnings">
      <li v-for="warning in transform.warnings" :key="warning">{{ warning }}</li>
    </ul>

    <label v-if="transform && tiles" class="board-geo-panel_field board-geo-panel_field--range">
      <span>Plan-Deckkraft</span>
      <input type="range" min="0.1" max="1" step="0.05" :value="opacity" @input="$emit('opacity', Number($event.target.value))" />
    </label>

    <footer class="board-geo-panel_actions">
      <button v-if="points.length" type="button" class="board-geo-panel_clear" @click="confirmClear">Verortung entfernen</button>
      <button type="button" class="board-geo-panel_done" @click="$emit('close')">Fertig</button>
    </footer>
  </aside>
</template>

<script setup>
import { ref, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue'
import { EarthIcon, Trash2Icon, XIcon } from '@lucide/vue'
import { loadMapLibre, createMap } from '@utils/map'
import { GEO_MODES, RESIDUAL_WARN_METERS, formatLatLng, parseLatLng } from '@utils/boardGeo'
import { toast } from '@utils/toast'
import { confirmDialog } from '@utils/confirm'

const props = defineProps({
  // Vollständige Passpunkte [{ id, x, y, lat, lng }]
  points: { type: Array, required: true },
  mode: { type: String, default: 'similarity' },
  // createGeoTransform() oder null
  transform: { type: Object, default: null },
  // Punkt im Board ohne Ort ({ id, x, y }) oder null
  draft: { type: Object, default: null },
  activeId: { type: String, default: null },
  // Kartendaten ({ TilesURL, AssetsURL, BBox }) oder null
  tiles: { type: Object, default: null },
  // Startpunkt der Karte ohne Passpunkte, z.B. die Adresse des Events
  hint: { type: Object, default: null },
  opacity: { type: Number, default: 0.6 },
})

const emit = defineEmits(['close', 'select', 'locate', 'remove', 'mode', 'opacity', 'clear'])

const mapEl = ref(null)
const draftInput = ref(null)
let maplibre = null
let map = null
let markers = []

const activePoint = computed(() => props.points.find(point => point.id === props.activeId) ?? null)

const residualTitle = 'Abweichung: wie weit der Punkt nach der berechneten Verortung von seinem Ort auf der Karte entfernt liegt'

function residualOf(point) {
  return props.transform?.residuals[point.id] ?? null
}

function residualLabel(point) {
  const value = residualOf(point)
  if (value === null) return ''
  return value < 0.1 ? '±0 m' : `±${value < 10 ? value.toFixed(1) : Math.round(value)} m`
}

function onCoords(id, event) {
  const value = event.target.value
  if (!value.trim()) return
  const latLng = parseLatLng(value)
  if (!latLng) {
    toast.warning('Koordinaten nicht erkannt', { text: 'Bitte als „Breite, Länge“ eingeben, z.B. 53.5511, 9.9937.' })
    return
  }
  emit('locate', id, latLng)
  focusOn(latLng)
}

async function confirmClear() {
  if (await confirmDialog({ title: 'Verortung dieses Boards entfernen?', text: 'Umgebungskarte und Standort sind dann aus.', confirmLabel: 'Entfernen', danger: true })) emit('clear')
}

// ── Karte ──────────────────────────────────────────────────────────────────

function focusOn({ lat, lng }) {
  map?.easeTo({ center: [lng, lat], zoom: Math.max(map.getZoom(), 17) })
}

function fitInitial() {
  if (!map) return
  if (props.points.length >= 2) {
    const lngs = props.points.map(point => point.lng)
    const lats = props.points.map(point => point.lat)
    map.fitBounds([[Math.min(...lngs), Math.min(...lats)], [Math.max(...lngs), Math.max(...lats)]], { padding: 40, maxZoom: 18, duration: 0 })
  } else if (props.points.length === 1) {
    map.jumpTo({ center: [props.points[0].lng, props.points[0].lat], zoom: 17 })
  } else if (props.hint) {
    map.jumpTo({ center: [props.hint.lng, props.hint.lat], zoom: 16 })
  } else if (Array.isArray(props.tiles?.BBox)) {
    const [minLon, minLat, maxLon, maxLat] = props.tiles.BBox
    map.fitBounds([[minLon, minLat], [maxLon, maxLat]], { padding: 10, duration: 0 })
  }
}

function markerElement(label, className) {
  const element = document.createElement('div')
  element.className = `board-geo-panel_marker ${className}`
  element.textContent = label
  return element
}

function renderMarkers() {
  markers.forEach(marker => marker.remove())
  markers = []
  if (!map || !maplibre) return
  props.points.forEach((point, index) => {
    const marker = new maplibre.Marker({
      element: markerElement(String(index + 1), point.id === props.activeId ? 'is-active' : ''),
      draggable: true,
    })
      .setLngLat([point.lng, point.lat])
      .addTo(map)
    marker.on('dragstart', () => emit('select', point.id))
    marker.on('dragend', () => {
      const { lat, lng } = marker.getLngLat()
      emit('locate', point.id, { lat, lng })
    })
    markers.push(marker)
  })
  // Wo der neue Punkt nach der bisherigen Verortung liegen müsste — als Orientierung
  if (props.draft && props.transform) {
    const guess = props.transform.toGeo(props.draft.x, props.draft.y)
    markers.push(
      new maplibre.Marker({ element: markerElement(String(props.points.length + 1), 'is-guess') })
        .setLngLat([guess.lng, guess.lat])
        .addTo(map)
    )
  }
}

watch(() => [props.points, props.activeId, props.draft, props.transform], renderMarkers, { deep: true })

// Neuer Punkt im Plan gesetzt: Eingabefeld bereit, Karte zur Vermutung schwenken
watch(() => props.draft?.id, async id => {
  if (!id) return
  await nextTick()
  if (!props.tiles) draftInput.value?.focus()
  if (props.transform && map) {
    const guess = props.transform.toGeo(props.draft.x, props.draft.y)
    map.easeTo({ center: [guess.lng, guess.lat] })
  }
})

onMounted(async () => {
  if (!props.tiles) return
  maplibre = await loadMapLibre()
  if (!mapEl.value) return
  map = createMap(maplibre, mapEl.value, props.tiles, {
    cooperativeGestures: false,
    maxZoom: 21,
    attributionControl: { compact: true },
  })
  map.getCanvas().style.cursor = 'crosshair'
  map.on('click', event => {
    const target = props.draft?.id ?? props.activeId
    if (!target) {
      toast.info('Erst im Plan klicken', { text: 'Setze zuerst einen Punkt im Plan, dann hier seinen Ort.', key: 'geo-pick' })
      return
    }
    emit('locate', target, { lat: event.lngLat.lat, lng: event.lngLat.lng })
  })
  map.once('load', () => {
    fitInitial()
    renderMarkers()
  })
  fitInitial()
})

onBeforeUnmount(() => {
  markers.forEach(marker => marker.remove())
  map?.remove()
  map = null
})
</script>
