<template>
  <!--
    Kamera-Scanner für Ticket-QR-Codes (Einlasskontrolle). Meldet jeden erkannten
    Code mit `scan`; derselbe Code wird erst nach einer Pause erneut gemeldet, damit
    ein vor der Kamera gehaltenes Ticket nicht zehnmal einlässt. Erkennung über die
    eingebaute BarcodeDetector-API (Chrome/Android), sonst über jsQR (z.B. iOS Safari).
    Kamera nur über HTTPS (bzw. localhost).
  -->
  <div class="ticket-qr-scanner">
    <video ref="video" class="ticket-qr-scanner_video" playsinline muted />
    <div class="ticket-qr-scanner_frame" aria-hidden="true" />
    <p v-if="error" class="ticket-qr-scanner_error" role="alert">{{ error }}</p>
    <p v-else-if="!running" class="ticket-qr-scanner_hint">Kamera wird gestartet…</p>
  </div>
</template>

<script setup>
import { ref, onMounted, onBeforeUnmount } from 'vue'

const emit = defineEmits(['scan'])

// Derselbe Inhalt wird frühestens nach dieser Pause erneut gemeldet
const REPEAT_MS = 4000
// jsQR rechnet auf der CPU — nicht jedes Bild prüfen
const SCAN_INTERVAL_MS = 200

const video = ref(null)
const error = ref(null)
const running = ref(false)
let stream = null
let detector = null
let canvas = null
let context = null
let jsQR = null
let frameRequest = null
let lastScanAt = 0
let busy = false
const recent = new Map()

async function start() {
  if (!navigator.mediaDevices?.getUserMedia) {
    error.value = 'Dieser Browser kann nicht auf die Kamera zugreifen (nur über HTTPS möglich).'
    return
  }
  try {
    stream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: { ideal: 'environment' }, width: { ideal: 1280 }, height: { ideal: 720 } },
      audio: false,
    })
  } catch (e) {
    error.value = e?.name === 'NotAllowedError'
      ? 'Kein Zugriff auf die Kamera. Erlaube ihn in den Browser-Einstellungen oder tippe die Buchungsnummer ein.'
      : 'Die Kamera konnte nicht gestartet werden.'
    return
  }
  if (!video.value) {
    stop()
    return
  }
  video.value.srcObject = stream
  await video.value.play().catch(() => {})

  if ('BarcodeDetector' in window) {
    try {
      const formats = await window.BarcodeDetector.getSupportedFormats?.()
      if (!formats || formats.includes('qr_code')) detector = new window.BarcodeDetector({ formats: ['qr_code'] })
    } catch {
      detector = null
    }
  }
  if (!detector) {
    jsQR = (await import('jsqr')).default
    canvas = document.createElement('canvas')
    context = canvas.getContext('2d', { willReadFrequently: true })
  }
  running.value = true
  frameRequest = requestAnimationFrame(tick)
}

async function detect() {
  const el = video.value
  if (!el || el.readyState < 2 || !el.videoWidth) return null
  if (detector) {
    const codes = await detector.detect(el)
    return codes[0]?.rawValue ?? null
  }
  // Für jsQR verkleinert: schneller, und Ticket-Codes sind groß genug
  const scale = Math.min(1, 640 / el.videoWidth)
  canvas.width = Math.round(el.videoWidth * scale)
  canvas.height = Math.round(el.videoHeight * scale)
  context.drawImage(el, 0, 0, canvas.width, canvas.height)
  const image = context.getImageData(0, 0, canvas.width, canvas.height)
  return jsQR(image.data, image.width, image.height, { inversionAttempts: 'dontInvert' })?.data ?? null
}

async function tick(now) {
  if (!running.value) return
  frameRequest = requestAnimationFrame(tick)
  if (busy || now - lastScanAt < SCAN_INTERVAL_MS) return
  lastScanAt = now
  busy = true
  try {
    const text = await detect()
    if (text) {
      const seenAt = recent.get(text)
      if (!seenAt || Date.now() - seenAt > REPEAT_MS) {
        recent.set(text, Date.now())
        navigator.vibrate?.(60)
        emit('scan', text)
      }
    }
  } catch {
    // Einzelnes Bild nicht lesbar — weiter mit dem nächsten
  } finally {
    busy = false
  }
}

function stop() {
  running.value = false
  cancelAnimationFrame(frameRequest)
  stream?.getTracks().forEach(track => track.stop())
  stream = null
}

/** Nach einem Fehlschlag denselben Code sofort wieder annehmen */
function forget(text) {
  recent.delete(text)
}

onMounted(start)
onBeforeUnmount(stop)

defineExpose({ forget })
</script>
