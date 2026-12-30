import { shallowRef } from 'vue'

/**
 * Eingabedialog im App-Stil statt window.prompt() — aus Komponenten und Stores:
 *
 *   import { promptDialog } from '@utils/prompt'
 *   const url = await promptDialog({
 *     title: 'Link bearbeiten',
 *     label: 'Adresse',
 *     value: previous,                   // Vorbelegung (wird markiert)
 *     text: 'Leer lassen, um …',         // optionaler Hinweis unter dem Feld
 *     placeholder: 'https://…',
 *     confirmLabel: 'Übernehmen',
 *     maxlength: 200,                    // optional, mit Zeichenzähler
 *     inputmode: 'url',                  // optional, Tastatur auf Handys
 *   })
 *   if (url === null) return             // abgebrochen (Abbrechen, X, Esc)
 *
 * Liefert den eingegebenen Text (auch leer) oder null. Enter übernimmt. Gezeigt von
 * ui/AppPromptModal, das App.vue einmal einbindet. Ein neuer Aufruf beendet einen
 * noch offenen Dialog mit null.
 */
export const promptRequest = shallowRef(null)

export function promptDialog(options = {}) {
  promptRequest.value?.resolve(null)
  return new Promise(resolve => {
    promptRequest.value = {
      title: '',
      label: '',
      value: '',
      text: '',
      placeholder: '',
      confirmLabel: 'Übernehmen',
      cancelLabel: 'Abbrechen',
      maxlength: null,
      inputmode: undefined,
      ...options,
      resolve,
    }
  })
}
