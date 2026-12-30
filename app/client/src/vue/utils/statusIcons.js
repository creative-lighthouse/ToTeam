// Lucide-Icons für Zustände, die an mehreren Stellen gleich aussehen sollen:
// Teilnahme (Termine, Mahlzeiten, Terminfindung) und Essensvorlieben. Die Farbe
// kommt über die Klasse `status-icon--<tone>` (base/status-icon.scss), damit
// sie im Dark Mode mitgeht.
//
//   <component :is="icon.icon" :class="['status-icon', `status-icon--${icon.tone}`]" role="img" :aria-label="icon.label" />

import {
  CircleCheckIcon,
  CircleQuestionMarkIcon,
  CircleXIcon,
  CircleDashedIcon,
  VeganIcon,
  CircleLetterVIcon,
} from '@lucide/vue'

/** Nach `AppointmentParticipation.Type` (Accept/Maybe/Decline), ohne Antwort `None` */
export const PARTICIPATION_ICONS = {
  Accept: { icon: CircleCheckIcon, label: 'Zugesagt', tone: 'good' },
  Maybe: { icon: CircleQuestionMarkIcon, label: 'Vielleicht', tone: 'warning' },
  Decline: { icon: CircleXIcon, label: 'Abgesagt', tone: 'bad' },
  None: { icon: CircleDashedIcon, label: 'Keine Antwort', tone: 'neutral' },
}

/** Nach `FoodPreference` (Vegetarian/Vegan); ohne Vorliebe gibt es kein Icon */
export const FOOD_PREFERENCE_ICONS = {
  Vegetarian: { icon: CircleLetterVIcon, label: 'Vegetarisch', tone: 'veggie' },
  Vegan: { icon: VeganIcon, label: 'Vegan', tone: 'veggie' },
}

/** CSS-Klassen für ein Icon aus den Tabellen oben */
export const statusIconClass = entry => ['status-icon', `status-icon--${entry.tone}`]
