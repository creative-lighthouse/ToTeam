// Bilder für das Whiteboard vorbereiten, bevor sie in den Bunny-Speicher der
// Organisation gehen (maps/boardimage). Anders als im Foto-Totem bleibt
// Transparenz erhalten — auf einem Board sind Logos und Screenshots häufig —,
// und es gibt nur eine Fassung statt Ansicht + Vorschaubild.

import { isAcceptedImage } from '@utils/photoUpload'

export const BOARD_IMAGE_MAX = 2560
const JPEG_QUALITY = 0.86
const WEBP_QUALITY = 0.9

/** Bilddateien aus einem Drop oder Einfügen (DataTransfer bzw. ClipboardData). */
export function imageFilesFrom(transfer) {
  return Array.from(transfer?.files ?? []).filter(isAcceptedImage)
}

/** Liegen beim Ziehen Dateien in der Hand? (Inhalt ist erst beim Loslassen lesbar) */
export function isFileDrag(event) {
  return Array.from(event.dataTransfer?.types ?? []).includes('Files')
}

function toBlob(canvas, type, quality) {
  return new Promise((resolve, reject) => {
    canvas.toBlob(blob => (blob ? resolve(blob) : reject(new Error('Bild konnte nicht umgewandelt werden'))), type, quality)
  })
}

/**
 * Auf höchstens BOARD_IMAGE_MAX verkleinern (EXIF-Drehung wird dabei angewandt).
 * Fotos bleiben JPEG; alles andere wird WebP, damit Transparenz bleibt — kann
 * der Browser kein WebP schreiben, liefert toBlob() PNG, das nimmt der Server auch.
 * @returns {Promise<{ blob: Blob, width: number, height: number }>}
 */
export async function prepareBoardImage(file) {
  let bitmap
  try {
    bitmap = await createImageBitmap(file, { imageOrientation: 'from-image' })
  } catch {
    throw new Error('Dieses Bildformat kann der Browser nicht lesen')
  }
  try {
    const factor = Math.min(1, BOARD_IMAGE_MAX / Math.max(bitmap.width, bitmap.height))
    const width = Math.max(1, Math.round(bitmap.width * factor))
    const height = Math.max(1, Math.round(bitmap.height * factor))
    const canvas = document.createElement('canvas')
    canvas.width = width
    canvas.height = height
    const ctx = canvas.getContext('2d')
    ctx.imageSmoothingQuality = 'high'
    ctx.drawImage(bitmap, 0, 0, width, height)
    const blob = file.type === 'image/jpeg'
      ? await toBlob(canvas, 'image/jpeg', JPEG_QUALITY)
      : await toBlob(canvas, 'image/webp', WEBP_QUALITY)
    return { blob, width, height }
  } finally {
    bitmap.close?.()
  }
}
