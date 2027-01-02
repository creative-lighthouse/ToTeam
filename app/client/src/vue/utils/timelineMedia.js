// Dateien für Musik- und Bild-Clips eines Zeitablaufs: was angenommen wird und
// wie lang eine Audiodatei ist (das meldet der Browser beim Hochladen mit, der
// Server liest die Datei nicht aus — siehe TextAudio).

export const AUDIO_ACCEPT = '.mp3,.m4a,.aac,.ogg,.oga,.wav,.flac,audio/*'
export const IMAGE_ACCEPT = 'image/jpeg,image/png,image/webp,image/gif'

export const AUDIO_MAX_SIZE = 50 * 1024 * 1024
export const IMAGE_MAX_SIZE = 15 * 1024 * 1024

export function isAcceptedFile(kind, file) {
  if (!file) return false
  if (kind === 'image') return /^image\/(jpeg|png|webp|gif)$/.test(file.type)
  return /^audio\//.test(file.type) || /\.(mp3|m4a|aac|ogg|oga|wav|flac)$/i.test(file.name)
}

/** Länge einer Audiodatei in Sekunden; wirft, wenn der Browser sie nicht lesen kann */
export function audioDuration(file) {
  return new Promise((resolve, reject) => {
    const url = URL.createObjectURL(file)
    const audio = new Audio()
    const done = (fn, value) => {
      URL.revokeObjectURL(url)
      fn(value)
    }
    audio.preload = 'metadata'
    audio.onloadedmetadata = () => {
      if (Number.isFinite(audio.duration) && audio.duration > 0) done(resolve, audio.duration)
      else done(reject, new Error('Die Länge der Audiodatei ließ sich nicht bestimmen.'))
    }
    audio.onerror = () => done(reject, new Error('Der Browser kann diese Audiodatei nicht lesen.'))
    audio.src = url
  })
}

/** So viele Lautstärkewerte je Datei (unabhängig von ihrer Länge reicht das für die Kurve im Balken) */
export const MAX_PEAKS = 400

/**
 * Audiodatei auswerten: Länge und eine grobe Lautstärkekurve (`peaks`, Werte
 * 0…100 — je Abschnitt der lauteste Ausschlag, über alle Kanäle). Dafür wird die
 * Datei im Browser dekodiert; das braucht bei großen Dateien kurz viel Speicher.
 * Gelingt es nicht (zu wenig Speicher, unbekanntes Format), bleibt es bei der
 * Länge und `peaks` ist null — der Balken zeigt dann Streifen.
 *
 * @returns {Promise<{ duration: number, peaks: number[]|null }>}
 */
export async function analyzeAudio(file) {
  const AudioContextClass = window.AudioContext || window.webkitAudioContext
  if (AudioContextClass) {
    let context = null
    try {
      context = new AudioContextClass()
      const buffer = await context.decodeAudioData(await file.arrayBuffer())
      const count = Math.max(50, Math.min(MAX_PEAKS, Math.round(buffer.duration * 4)))
      const size = Math.max(1, Math.floor(buffer.length / count))
      // Nicht jede Probe ansehen: bei langen Stücken reicht jede n-te für den Eindruck
      const step = Math.max(1, Math.floor(size / 200))
      const channels = Array.from({ length: buffer.numberOfChannels }, (_, index) => buffer.getChannelData(index))
      const peaks = []
      for (let bucket = 0; bucket < count; bucket++) {
        let max = 0
        const end = Math.min(buffer.length, (bucket + 1) * size)
        for (const data of channels) {
          for (let i = bucket * size; i < end; i += step) {
            const value = Math.abs(data[i])
            if (value > max) max = value
          }
        }
        peaks.push(Math.min(100, Math.round(max * 100)))
      }
      if (Number.isFinite(buffer.duration) && buffer.duration > 0) return { duration: buffer.duration, peaks }
    } catch {
      // unten: nur die Länge
    } finally {
      context?.close?.()
    }
  }
  return { duration: await audioDuration(file), peaks: null }
}

/**
 * Lautstärkekurve als SVG-Pfad in einem Feld `peaks.length` × 100, gespiegelt um
 * die Mitte (oben und unten) — gestreckt wird über `preserveAspectRatio="none"`.
 */
export function waveformPath(peaks) {
  if (!peaks?.length) return ''
  const top = peaks.map((peak, index) => `${index === 0 ? 'M' : 'L'}${index + 0.5} ${50 - Math.max(2, peak) / 2}`)
  const bottom = peaks.map((peak, index) => `L${index + 0.5} ${50 + Math.max(2, peak) / 2}`).reverse()
  return `${top.join(' ')} ${bottom.join(' ')} Z`
}
