import MapListTile from './MapListTile.vue'
import MapEventPlanLink from './MapEventPlanLink.vue'

// Kacheln der Übersicht "Pläne & Boards" (views/Map.vue) — eingebettet in das
// Raster der Seite, damit Karte, Schatten und Spaltenbreite stimmen.
const hoursAgo = hours => new Date(Date.now() - hours * 3600 * 1000).toISOString()

const boardPreview = {
  items: [
    { id: 'a', type: 'sticky', x: 0, y: 0, width: 160, height: 160, color: 'yellow', radius: 4, borderWidth: 0, hasText: true },
    { id: 'b', type: 'text', x: 260, y: 20, width: 240, height: 140, color: 'default', radius: 12, borderWidth: 1, hasText: true },
    { id: 'c', type: 'diamond', x: 600, y: 10, width: 180, height: 140, color: 'orange', borderWidth: 3, hasText: true },
    { id: 'd', type: 'ellipse', x: 300, y: 260, width: 160, height: 160, color: 'green', borderWidth: 2, hasText: false },
    { id: 'e', type: 'rect', x: 600, y: 260, width: 200, height: 120, color: 'blue', radius: 8, borderWidth: 2, borderStyle: 'dashed', rotation: 15, hasText: true },
  ],
  connections: [
    { id: 'c1', fromId: 'a', fromSide: 'e', toId: 'b', toSide: 'w', arrowEnd: true },
    { id: 'c2', fromId: 'b', fromSide: 'e', toId: 'c', toSide: 'w', shape: 'curved', color: 'orange' },
    { id: 'c3', fromId: 'c', fromSide: 's', toId: 'e', toSide: 'n' },
  ],
}

const entries = [
  {
    id: 1, type: 'map', title: 'Vereinsgelände', shortText: 'Hauptgelände mit Bühne',
    thumbnailUrl: null, layerCount: 3, markerCount: 14,
  },
  {
    id: 2, type: 'board', title: 'Ideen Sommerfest', itemCount: 5, editedAt: hoursAgo(26),
    preview: boardPreview,
    activeMembers: [
      { memberId: 1, name: 'Anna Beispiel', avatarUrl: null },
      { memberId: 2, name: 'Ben Muster', avatarUrl: null },
    ],
  },
  { id: 3, type: 'board', title: 'Neues Board', itemCount: 0, editedAt: hoursAgo(0.01), preview: { items: [], connections: [] } },
]

const eventEntry = {
  mapId: 4, type: 'map', title: 'Aufbauplan', thumbnailUrl: null, layerCount: 1, markerCount: 2, placedCount: 7,
  event: { Title: 'Halloweenhaus 2026', OrganizationTitle: 'Der Verein', OrganizationLogoURL: null },
}

export default {
  title: 'Maps/MapListTile',
  component: MapListTile,
  render: () => ({
    components: { MapListTile, MapEventPlanLink },
    setup() {
      return { entries, eventEntry }
    },
    template: `
      <div class="section section--MapPage"><div class="section_content">
        <ul class="map-list">
          <li v-for="entry in entries" :key="entry.id" class="map-entry">
            <MapListTile :entry="entry" to="#" organization-title="Der Verein" />
          </li>
          <li class="map-entry"><MapEventPlanLink :entry="eventEntry" /></li>
        </ul>
      </div></div>`,
  }),
}

export const Overview = {}

export const Dark = {
  decorators: [() => ({
    setup() {
      document.body.classList.add('theme--dark')
    },
    template: '<story />',
  })],
}
