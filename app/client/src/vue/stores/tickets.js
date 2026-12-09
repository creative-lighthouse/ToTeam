import { defineStore } from 'pinia'
import { apiGet, apiPost, clearCacheForEndpoint } from '@utils/api'
import { toast } from '@utils/toast'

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

  // `link` = Token des geheimen Buchungslinks (/app/book/:token), wenn man darüber kam —
  // damit sind auch Vorstellungen nicht öffentlicher Events buchbar

  /** Event per Segment, ID oder Token des Buchungslinks */
  async function fetchPublicEvent(key) {
    return unwrap(await apiGet(`/tickets/event/${key}`, false))
  }

  async function fetchShow(showId, link = null) {
    const query = link ? `?link=${encodeURIComponent(link)}` : ''
    return unwrap(await apiGet(`/tickets/show/${showId}${query}`, false))
  }

  /** Live-Belegung: mit dem Fingerabdruck der letzten Antwort, sonst nur { unchanged: true } */
  async function pollShow(showId, fingerprint, link = null) {
    const params = new URLSearchParams({ fp: fingerprint ?? '' })
    if (link) params.set('link', link)
    return unwrap(await apiGet(`/tickets/show/${showId}?${params}`, false))
  }

  /** Sitzplan zum eigenen Ticket ({ plan, own, taken }); mit `fingerprint` nur die Belegung */
  async function fetchTicketPlan(token, fingerprint = null) {
    const query = fingerprint === null ? '' : `?fp=${encodeURIComponent(fingerprint)}`
    return unwrap(await apiGet(`/tickets/ticketPlan/${token}${query}`, false))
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
    toast.success(data?.sourceId ? 'Sitzplan kopiert' : 'Sitzplan angelegt', { text: data?.title || undefined })
    return result.data
  }

  // silent: ohne Toast (z.B. wenn der Aufrufer selbst eine passendere Meldung zeigt)
  async function saveShow(eventId, showId, data, { silent = false } = {}) {
    const result = showId
      ? await apiPost(`/tickets/showUpdate/${showId}`, data)
      : await apiPost(`/tickets/showStore/${eventId}`, data)
    const show = unwrap(result).data.show
    if (!silent) toast.success(showId ? 'Vorstellung gespeichert' : 'Vorstellung angelegt', { text: show?.DateLabel })
    return show
  }

  /** Neuer Buchungslink, der alte wird ungültig; liefert den Pfad */
  async function resetBookingLink(eventId) {
    return unwrap(await apiPost(`/tickets/linkReset/${eventId}`, {})).data.BookingLink
  }

  // ── Preisklassen ─────────────────────────────────────────────────────────

  /** Anlegen oder speichern ({ title, price (null = ohne), color }); liefert { priceClass, priceClasses } */
  async function savePriceClass(eventId, classId, data) {
    const result = classId
      ? await apiPost(`/tickets/priceClassUpdate/${classId}`, data)
      : await apiPost(`/tickets/priceClassStore/${eventId}`, data)
    const payload = unwrap(result).data
    toast.success(classId ? 'Preisklasse gespeichert' : 'Preisklasse angelegt', { text: payload.priceClass?.Title })
    return payload
  }

  async function deletePriceClass(classId) {
    const payload = unwrap(await apiPost(`/tickets/priceClassDelete/${classId}`, {})).data
    toast.success('Preisklasse gelöscht')
    return payload
  }

  /** Plätze eines Sitzplans einer Klasse zuordnen (0 = Klasse entfernen); liefert { seatClasses, priceClasses } */
  async function assignPriceClass(planId, seatIds, priceClassId) {
    const payload = unwrap(await apiPost(`/tickets/priceClassAssign/${planId}`, { seatIds, priceClassId })).data
    const count = seatIds.length === 1 ? '1 Platz' : `${seatIds.length} Plätze`
    toast.success(priceClassId ? `${count} zugeordnet` : `Preisklasse bei ${count === '1 Platz' ? '1 Platz' : count} entfernt`)
    return payload
  }

  async function deleteShow(showId) {
    unwrap(await apiPost(`/tickets/showDelete/${showId}`, {}))
    toast.success('Vorstellung gelöscht')
  }

  async function fetchBookings(showId, fingerprint = null) {
    const query = fingerprint === null ? '' : `?fp=${encodeURIComponent(fingerprint)}`
    return unwrap(await apiGet(`/tickets/bookings/${showId}${query}`, false))
  }

  // ── Einlasskontrolle ─────────────────────────────────────────────────────

  /** Stand der Einlasskontrolle; `withPlan` beim Öffnen, danach mit Fingerabdruck pollen */
  async function fetchCheckIn(showId, { withPlan = false, fingerprint = '' } = {}) {
    const params = new URLSearchParams()
    if (withPlan) params.set('plan', '1')
    if (fingerprint) params.set('fp', fingerprint)
    return unwrap(await apiGet(`/tickets/checkin/${showId}?${params}`, false))
  }

  async function setCheckIn(showId, seatIds, checked) {
    return unwrap(await apiPost(`/tickets/checkinSet/${showId}`, { seatIds, checked }))
  }

  /** Liefert die Antwort ungefiltert — auch Fehlschläge ({ result: unknown|wrongShow|cancelled }) tragen den Stand */
  async function scanCheckIn(showId, code) {
    return apiPost(`/tickets/checkinScan/${showId}`, { code })
  }

  /** Liefert die Antwort ungefiltert (409 = Plätze inzwischen belegt, mit neuem Stand) */
  async function manualBooking(showId, data) {
    const result = await apiPost(`/tickets/manualBooking/${showId}`, data)
    if (result?.success) {
      const count = data?.seatIds?.length ?? 0
      toast.success('Buchung angelegt', { text: count === 1 ? '1 Platz' : `${count} Plätze` })
    }
    return result
  }

  async function updateBooking(bookingId, data) {
    const result = unwrap(await apiPost(`/tickets/bookingUpdate/${bookingId}`, data)).data
    toast.success('Buchung gespeichert')
    return result
  }

  async function cancelBooking(bookingId, notify = false) {
    const result = unwrap(await apiPost(`/tickets/bookingCancel/${bookingId}`, { notify })).data
    toast.success('Buchung storniert', { text: notify ? 'Die Person wurde per E-Mail benachrichtigt.' : undefined })
    return result
  }

  async function resendBooking(bookingId, email = null) {
    const result = unwrap(await apiPost(`/tickets/bookingResend/${bookingId}`, {})).data
    toast.success('Ticket verschickt', { text: email || undefined })
    return result
  }

  return {
    fetchPublicEvent,
    fetchShow,
    pollShow,
    book,
    fetchTicket,
    fetchTicketPlan,
    cancelTicket,
    fetchOverview,
    createSeatingPlan,
    saveShow,
    deleteShow,
    savePriceClass,
    deletePriceClass,
    assignPriceClass,
    resetBookingLink,
    fetchBookings,
    fetchCheckIn,
    setCheckIn,
    scanCheckIn,
    manualBooking,
    updateBooking,
    cancelBooking,
    resendBooking,
  }
})
