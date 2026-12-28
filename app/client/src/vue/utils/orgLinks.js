/**
 * Pfad zur Detailseite einer Organisation: über den Benutzernamen, sonst über die
 * ID (der Benutzername ist optional; `organizations/detail` löst beides auf).
 * Nimmt `Username` und `ID` bzw. `OrgID` (Profil-Listen); null ohne beides.
 */
export function orgKey(org) {
  if (!org) return null
  return org.Username || org.OrgID || org.ID || null
}

export function orgPath(org, suffix = '') {
  const key = orgKey(org)
  return key ? `/organizations/${encodeURIComponent(key)}${suffix}` : null
}
