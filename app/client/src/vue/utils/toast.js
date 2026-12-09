import { useToastStore } from '@stores/toasts'

// Kurzform für Toasts (stores/toasts.js) — aus Komponenten und Stores gleichermaßen:
//   import { toast } from '@utils/toast'
//   toast.success('Aufgabe angelegt')
// Alle liefern die id, mit toast.dismiss(id) lässt sich einer vorzeitig schließen.
export const toast = {
  success: (title, options) => useToastStore().show('success', title, options),
  info: (title, options) => useToastStore().show('info', title, options),
  warning: (title, options) => useToastStore().show('warning', title, options),
  error: (title, options) => useToastStore().show('error', title, options),
  dismiss: id => useToastStore().dismiss(id),
}
