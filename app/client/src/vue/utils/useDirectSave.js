import { ref, computed, onBeforeUnmount } from 'vue'

/**
 * Direktes Speichern für Modals ohne "Speichern"-Knopf: jede Änderung ruft
 * `schedule()`, gespeichert wird nach `delay` ms Ruhe (Tippen, Pfeiltasten in
 * Radio-Listen und schnelles Antippen mehrerer Chips ergeben eine Anfrage).
 * Läuft schon ein Speichern, folgt genau eines danach mit dem neuesten Stand.
 *
 * `save` ist async und wirft bei Fehlern einen Error mit lesbarer Meldung.
 * `flush()` speichert Ausstehendes sofort und wartet darauf — beim "Fertig"
 * und beim Schließen des Modals aufrufen.
 *
 *   const saver = useDirectSave(async () => { … })
 *   watch(selected, saver.schedule, { deep: true })
 *   <AppSaveState :state="saver.state.value" :error="saver.error.value" />
 */
export function useDirectSave(save, { delay = 400 } = {}) {
  const state = ref('idle') // idle | pending | saving | saved | error
  const error = ref(null)
  let timer = null
  let running = null
  let again = false

  function schedule() {
    clearTimeout(timer)
    state.value = 'pending'
    error.value = null
    timer = setTimeout(() => { timer = null; run() }, delay)
  }

  function run() {
    if (running) {
      again = true
      return running
    }
    running = (async () => {
      do {
        again = false
        state.value = 'saving'
        error.value = null
        try {
          await save()
          if (!again) state.value = 'saved'
        } catch (err) {
          state.value = 'error'
          error.value = err?.message || 'Speichern fehlgeschlagen.'
        }
      } while (again)
    })().finally(() => { running = null })
    return running
  }

  /** Ausstehendes sofort speichern; liefert true, wenn alles gespeichert ist */
  async function flush() {
    if (timer) {
      clearTimeout(timer)
      timer = null
      await run()
    } else if (running) {
      await running
    }
    return state.value !== 'error'
  }

  /** Beim Öffnen: Anzeige zurücksetzen, ohne etwas zu speichern */
  function reset() {
    clearTimeout(timer)
    timer = null
    state.value = 'idle'
    error.value = null
  }

  const busy = computed(() => state.value === 'pending' || state.value === 'saving')

  // Seite verlassen mit offenem Modal: Ausstehendes trotzdem abschicken
  onBeforeUnmount(() => { if (timer) flush() })

  return { state, error, busy, schedule, flush, reset }
}
