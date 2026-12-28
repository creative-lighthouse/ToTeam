import { shallowRef } from 'vue'

/**
 * Bestätigungsdialog im App-Stil statt window.confirm() — aus Komponenten und Stores:
 *
 *   import { confirmDialog } from '@utils/confirm'
 *   if (!await confirmDialog({
 *     title: 'Organisation verlassen?',
 *     text: 'Du verlierst sofort den Zugriff …',   // Absätze mit \n\n
 *     confirmLabel: 'Verlassen',
 *     danger: true,                                // roter Bestätigen-Button
 *   })) return
 *
 * Liefert true (bestätigt) oder false (abgebrochen, X, Esc). Gezeigt von
 * ui/AppConfirmModal, das App.vue einmal einbindet. Ein neuer Aufruf beendet einen
 * noch offenen Dialog mit false.
 */
export const confirmRequest = shallowRef(null)

export function confirmDialog(options = {}) {
  confirmRequest.value?.resolve(false)
  return new Promise(resolve => {
    confirmRequest.value = {
      title: 'Bist du sicher?',
      text: '',
      confirmLabel: 'Bestätigen',
      cancelLabel: 'Abbrechen',
      danger: false,
      ...options,
      resolve,
    }
  })
}
