// Gemeinsame Helfer fürs Essens-Totem (Übersicht und Essensplaner)

import { FOOD_PREFERENCE_ICONS } from '@utils/statusIcons'

/** Mahlzeiten (mit `date`) nach Tag gruppieren, Reihenfolge bleibt erhalten */
export function groupMealsByDay(meals) {
  const groups = []
  for (const meal of meals) {
    const last = groups[groups.length - 1]
    if (last && last.date === meal.date) {
      last.meals.push(meal)
    } else {
      groups.push({ date: meal.date, meals: [meal] })
    }
  }
  return groups
}

export const PREFERENCE_LABELS = { Vegetarian: 'Vegetarisch', Vegan: 'Vegan' }

/** Icon hinter dem Titel eines Gerichts — `{ icon, label, tone }` (utils/statusIcons.js) */
export const PREFERENCE_ICONS = FOOD_PREFERENCE_ICONS
