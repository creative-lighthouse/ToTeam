import { defineStore } from 'pinia'
import { ref } from 'vue'

export const useUiStore = defineStore('ui', () => {
  const navStyle = ref(localStorage.getItem('navStyle') || 'AppMenu--default')

  function setNavStyle(style) {
    navStyle.value = style
    localStorage.setItem('navStyle', style)
  }

  // "Appbar anpassen" von außerhalb der Appbar öffnen (z.B. Einstellungen):
  // AppMenu beobachtet den Zähler und öffnet sein Modal
  const appBarCustomizeRequest = ref(0)
  function requestAppBarCustomize() {
    appBarCustomizeRequest.value++
  }

  return { navStyle, setNavStyle, appBarCustomizeRequest, requestAppBarCustomize }
})
