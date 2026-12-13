<template>
  <!-- Umgebungskarte unter einem verorteten Board: eine nach Norden ausgerichtete,
       nicht bedienbare MapLibre-Karte, die per CSS matrix3d so gedreht, skaliert,
       geschert (und bei perspektivischer Verortung entzerrt) wird, dass sie unter dem
       unverändert gezeichneten Board liegt. Bedient wird nur das Board. -->
  <div class="board-geo-basemap" aria-hidden="true">
    <!-- Größe und Matrix setzt sync() direkt am Element (keine reaktive Bindung) -->
    <div ref="mapEl" class="board-geo-basemap_map" />
    <span class="board-geo-basemap_attribution">© OpenStreetMap</span>
  </div>
</template>

<script setup>
import { ref, watch, onMounted, onBeforeUnmount } from 'vue'
import { loadMapLibre, createMap } from '@utils/map'
import { homographyFromPoints, homographyToCss } from '@utils/boardGeo'

const props = defineProps({
  // Kartenkonfiguration aus der API ({ TilesURL, AssetsURL, MaxZoom, BBox })
  config: { type: Object, required: true },
  // createGeoTransform() des Boards
  transform: { type: Object, required: true },
  offset: { type: Object, required: true },
  zoom: { type: Number, required: true },
  // Größe der Zeichenfläche in Pixeln
  width: { type: Number, required: true },
  height: { type: Number, required: true },
})

// Erdumfang am Äquator in Metern; MapLibre rechnet mit 512px-Kacheln
const EARTH_CIRCUMFERENCE = 40075016.686
const TILE_SIZE = 512
const MAX_ZOOM = 24
const MAX_SIZE = 6000

const mapEl = ref(null)
let map = null
let size = 0
let frame = 0

function screenToWorld(x, y) {
  return { x: (x - props.offset.x) / props.zoom, y: (y - props.offset.y) / props.zoom }
}

function sync() {
  frame = 0
  if (!map || !mapEl.value || !props.width || !props.height) return
  const { transform, width, height } = props

  // Mitte und Maßstab der Ansicht → Kartenausschnitt (Norden oben)
  const centerWorld = screenToWorld(width / 2, height / 2)
  const center = transform.toGeo(centerWorld.x, centerWorld.y)
  const metersPerPixel = transform.metersPerUnit(centerWorld.x, centerWorld.y) / props.zoom
  if (!Number.isFinite(center.lat) || !(metersPerPixel > 0)) return
  const zoom = Math.log2((EARTH_CIRCUMFERENCE * Math.cos((center.lat * Math.PI) / 180)) / (TILE_SIZE * metersPerPixel))
  map.jumpTo({ center: [center.lng, center.lat], zoom: Math.min(MAX_ZOOM, Math.max(0, zoom)), bearing: 0, pitch: 0 })

  // Die vier Ecken der Zeichenfläche auf der Karte suchen …
  const screens = [{ x: 0, y: 0 }, { x: width, y: 0 }, { x: width, y: height }, { x: 0, y: height }]
  const geos = screens.map(point => {
    const world = screenToWorld(point.x, point.y)
    return transform.toGeo(world.x, world.y)
  })
  if (geos.some(geo => !Number.isFinite(geo.lat) || !Number.isFinite(geo.lng))) return
  let projected = geos.map(geo => map.project([geo.lng, geo.lat]))

  // … die Kartenfläche groß genug machen, dass sie (gedreht/geschert) alles abdeckt …
  const mid = { x: size / 2, y: size / 2 }
  const reach = Math.max(...projected.map(p => Math.hypot(p.x - mid.x, p.y - mid.y)))
  const needed = Math.min(MAX_SIZE, Math.ceil(reach * 2 + 128))
  if (Math.abs(needed - size) > 64 || reach * 2 > size) {
    size = needed
    mapEl.value.style.width = `${size}px`
    mapEl.value.style.height = `${size}px`
    map.resize()
    map.jumpTo({ center: [center.lng, center.lat], zoom: Math.min(MAX_ZOOM, Math.max(0, zoom)), bearing: 0, pitch: 0 })
    projected = geos.map(geo => map.project([geo.lng, geo.lat]))
  }

  // … und Kartenpixel → Bildschirmpixel als Homographie aus diesen vier Paaren
  const matrix = homographyFromPoints(projected, screens)
  if (matrix) mapEl.value.style.transform = homographyToCss(matrix)
}

function scheduleSync() {
  if (!frame) frame = requestAnimationFrame(sync)
}

watch(() => [props.transform, props.offset, props.zoom, props.width, props.height], scheduleSync)

onMounted(async () => {
  const maplibregl = await loadMapLibre()
  if (!mapEl.value) return
  size = 1024
  mapEl.value.style.width = `${size}px`
  mapEl.value.style.height = `${size}px`
  map = createMap(maplibregl, mapEl.value, props.config, {
    navigation: false,
    interactive: false,
    attributionControl: false,
    cooperativeGestures: false,
    maxZoom: MAX_ZOOM,
    fadeDuration: 0,
  })
  map.once('load', scheduleSync)
  scheduleSync()
})

onBeforeUnmount(() => {
  cancelAnimationFrame(frame)
  map?.remove()
  map = null
})
</script>
