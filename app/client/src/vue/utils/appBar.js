// Alle Punkte, die in der Appbar oder im Mehr-Menü stehen können. Welche davon
// in der Appbar liegen, stellt jede Person selbst ein ("Appbar anpassen",
// gespeichert als `AppBarItems` am Mitglied). Dashboard und Mehr stehen immer
// drin und sind deshalb nicht in der Liste. Neue Punkte auch in
// MemberExtension::APP_BAR_ITEMS eintragen.

import dashboardTotem from '../../../icons/totems/dashboard_totem.png'
import dashboardTotemInactive from '../../../icons/totems/dashboard_totem_inactive.png'
import nachrichtenTotem from '../../../icons/totems/nachrichten_totem.png'
import nachrichtenTotemInactive from '../../../icons/totems/nachrichten_totem_inactive.png'
import kalenderTotem from '../../../icons/totems/kalender_totem.png'
import kalenderTotemInactive from '../../../icons/totems/kalender_totem_inactive.png'
import essenTotem from '../../../icons/totems/essen_totem.png'
import essenTotemInactive from '../../../icons/totems/essen_totem_inactive.png'
import downloadsTotem from '../../../icons/totems/downloads_totem.png'
import downloadsTotemInactive from '../../../icons/totems/downloads_totem_inactive.png'
import todosTotem from '../../../icons/totems/todos_totem.png'
import todosTotemInactive from '../../../icons/totems/todos_totem_inactive.png'
import skriptTotem from '../../../icons/totems/skript_totem.png'
import skriptTotemInactive from '../../../icons/totems/skript_totem_inactive.png'
import marketingTotem from '../../../icons/totems/marketing_totem.png'
import marketingTotemInactive from '../../../icons/totems/marketing_totem_inactive.png'
import inventarTotem from '../../../icons/totems/inventar_totem.png'
import inventarTotemInactive from '../../../icons/totems/inventar_totem_inactive.png'
import kummerkastenTotem from '../../../icons/totems/kummerkasten_totem.png'
import kummerkastenTotemInactive from '../../../icons/totems/kummerkasten_totem_inactive.png'
import geldTotem from '../../../icons/totems/geld_totem.png'
import geldTotemInactive from '../../../icons/totems/geld_totem_inactive.png'

export const DASHBOARD_ITEM = {
  key: 'dashboard',
  label: 'Dashboard',
  shortLabel: 'Dashboard',
  to: '/',
  routes: ['Dashboard'],
  icon: dashboardTotem,
  iconInactive: dashboardTotemInactive,
}

/**
 * key = gespeicherter Schlüssel, totem = Totem, ohne das der Punkt fehlt,
 * routes = Routennamen, auf denen er als aktiv gilt, shortLabel = Name in der
 * Leiste, badge = Name des Zählers in AppMenu (offene Anträge usw.)
 */
export const APP_BAR_ITEMS = [
  { key: 'announcements', totem: 'announcements', label: 'Feed', shortLabel: 'Feed', to: '/announcements', routes: ['Announcements', 'AnnouncementDetail'], icon: nachrichtenTotem, iconInactive: nachrichtenTotemInactive },
  { key: 'calendar', totem: 'calendar', label: 'Kalender', shortLabel: 'Kalender', to: '/calendar', routes: ['Calendar'], icon: kalenderTotem, iconInactive: kalenderTotemInactive },
  { key: 'events', totem: 'calendar', label: 'Events', shortLabel: 'Events', to: '/events', routes: ['Events'], icon: kalenderTotem, iconInactive: kalenderTotemInactive, tag: 'Alpha' },
  { key: 'food', totem: 'food', label: 'Essen', shortLabel: 'Essen', to: '/food', routes: ['Food'], icon: essenTotem, iconInactive: essenTotemInactive, tag: 'Beta' },
  { key: 'links', totem: 'links', label: 'Links & Downloads', shortLabel: 'Links', to: '/links', routes: ['Links'], icon: downloadsTotem, iconInactive: downloadsTotemInactive },
  { key: 'tasks', totem: 'tasks', label: 'Aufgaben', shortLabel: 'Aufgaben', to: '/tasks', routes: ['Tasks'], icon: todosTotem, iconInactive: todosTotemInactive },
  { key: 'notes', totem: 'notes', label: 'Notizen', shortLabel: 'Notizen', to: '/notes', routes: ['Notes', 'NotesPage'], icon: skriptTotem, iconInactive: skriptTotemInactive },
  { key: 'marketing', totem: 'marketing', label: 'Marketing', shortLabel: 'Marketing', to: '/marketing', routes: ['Marketing'], icon: marketingTotem, iconInactive: marketingTotemInactive, tag: 'Beta' },
  { key: 'inventory', totem: 'inventory', label: 'Inventar', shortLabel: 'Inventar', to: '/inventory', routes: ['Inventory', 'InventoryRentals'], icon: inventarTotem, iconInactive: inventarTotemInactive, tag: 'Alpha', badge: 'rentals' },
  { key: 'feedback', totem: 'feedback', label: 'Feedback', shortLabel: 'Feedback', to: '/feedback', routes: ['OrgFeedback'], icon: kummerkastenTotem, iconInactive: kummerkastenTotemInactive, tag: 'Alpha' },
  // TODO: eigenes Logo für das Foto-Totem (bis dahin das Marketing-Totem)
  { key: 'photos', totem: 'photos', label: 'Fotos', shortLabel: 'Fotos', to: '/photos', routes: ['Photos'], icon: marketingTotem, iconInactive: marketingTotemInactive, tag: 'Alpha' },
  { key: 'money', totem: 'money', label: 'Geld', shortLabel: 'Geld', to: '/money', routes: ['Money', 'MoneyAccountDetail'], icon: geldTotem, iconInactive: geldTotemInactive, badge: 'entries' },
]

/** Belegung, solange jemand nichts eingestellt hat (wie MemberExtension::APP_BAR_DEFAULT) */
export const APP_BAR_DEFAULT = ['announcements', 'notes', 'calendar']

/** Höchstens so viele frei gewählte Punkte, zusätzlich zu Dashboard und Mehr */
export const APP_BAR_MAX = 5

const BY_KEY = Object.fromEntries(APP_BAR_ITEMS.map(item => [item.key, item]))

export function appBarItem(key) {
  return BY_KEY[key] ?? null
}

/**
 * Gewählte Punkte als Objekte, nur bekannte und für die Person verfügbare
 * @param {string[]|null|undefined} keys gespeicherte Belegung (null = Standard)
 * @param {(totem: string) => boolean} hasTotem
 */
export function pinnedAppBarItems(keys, hasTotem) {
  const list = Array.isArray(keys) ? keys : APP_BAR_DEFAULT
  return list
    .map(appBarItem)
    .filter(item => item && hasTotem(item.totem))
    .slice(0, APP_BAR_MAX)
}
