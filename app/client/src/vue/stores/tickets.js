import { defineStore } from 'pinia'
import { apiGet, apiPost, clearCacheForEndpoint } from '@utils/api'

// Ticketbuchung auf Sitzplänen (api/v1/tickets, TicketsApiController).
// Kein Cache: Belegungen ändern sich laufend, und die öffentlichen Seiten
// brauchen immer den aktuellen Stand.

/** Fehlerantwort der API ({ success: false, error }) als Exception */
function unwrap(result) {
  if (result?.success === false) {
    const error = new Error(result.error || 'Unbekannter Fehler')
    error.payload = result
    throw error
  }
  return result
}

export const useTicketsStore = defineStore('tickets', () => {
  // ── Öffentlich ───────────────────────────────────────────────────────────

  async function fetchPublicEvent(segment) {
    return unwrap(await apiGet(`/tickets/event/${segment}`, false))
  }

  async function fetchShow(showId) {
    return unwrap(await apiGet(`/tickets/show/${showId}`, false))
  }

  /** Liefert die Antwort ungefiltert — bei 409 stehen darin die inzwischen belegten Plätze */
  async function book(showId, payload) {
    return apiPost(`/tickets/book/${showId}`, payload)
  }

  async function fetchTicket(token) {
    return unwrap(await apiGet(`/tickets/ticket/${token}`, false))
  }

  async function cancelTicket(token) {
    return unwrap(await apiPost(`/tickets/cancel/${token}`, {})).data
  }

  // ── Event-Seite & Verwaltung ─────────────────────────────────────────────

  async function fetchOverview(eventKey) {
    return unwrap(await apiGet(`/tickets/overview/${eventKey}`, false))
  }

  /**
   * Sitzplan anlegen (POST /maps/createseating): für ein Event oder eine Organisation
   * ({ title, eventId | organizationId }), mit `sourceId` als Kopie eines vorhandenen.
   * Liefert { seatingId, droppedImages }.
   */
  async function createSeatingPlan(data) {
    const result = unwrap(await apiPost('/maps/createseating', data))
    await clearCacheForEndpoint('/maps')
    return result.data
  }

  async function saveShow(eventId, showId, data) {
    const result = showId
      ? await apiPost(`/tickets/showUpdate/${showId}`, data)
      : await apiPost(`/tickets/showStore/${eventId}`, data)
    return unwrap(result).data.show
  }

  async function deleteShow(showId) {
    unwrap(await apiPost(`/tickets/showDelete/${showId}`, {}))
  }

  async function fetchBookings(showId) {
    return unwrap(await apiGet(`/tickets/bookings/${showId}`, false))
  }

  /** Liefert die Antwort ungefiltert (409 = Plätze inzwischen belegt, mit neuem Stand) */
  async function manualBooking(showId, data) {
    return apiPost(`/tickets/manualBooking/${showId}`, data)
  }

  async function updateBooking(bookingId, data) {
    return unwrap(await apiPost(`/tickets/bookingUpdate/${bookingId}`, data)).data
  }

  async function cancelBooking(bookingId, notify = false) {
    return unwrap(await apiPost(`/tickets/bookingCancel/${bookingId}`, { notify })).data
  }

  async function resendBooking(bookingId) {
    return unwrap(await apiPost(`/tickets/bookingResend/${bookingId}`, {})).data
  }

  return {
    fetchPublicEvent,
    fetchShow,
    book,
    fetchTicket,
    cancelTicket,
    fetchOverview,
    createSeatingPlan,
    saveShow,
    deleteShow,
    fetchBookings,
    manualBooking,
    updateBooking,
    cancelBooking,
    resendBooking,
  }
})
