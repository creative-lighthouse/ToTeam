import {
  FileTextIcon, SheetIcon, DramaIcon, NotebookPenIcon, BookOpenIcon, ClipboardListIcon, ListChecksIcon, ScrollTextIcon,
  LightbulbIcon, InfoIcon, TriangleAlertIcon, WrenchIcon, HammerIcon, ZapIcon, CableIcon, LampIcon, FlashlightIcon,
  SpeakerIcon, MicIcon, MusicIcon, ClapperboardIcon, CameraIcon, PaletteIcon, SparklesIcon, GhostIcon, SkullIcon,
  TicketIcon, CalendarIcon, CircleCheckIcon, PinIcon, FolderIcon, CompassIcon, MapIcon, MapPinIcon, HouseIcon,
  TreesIcon, TruckIcon, PackageIcon, UtensilsIcon, UsersIcon, EuroIcon, MegaphoneIcon, PresentationIcon,
  GraduationCapIcon, ArmchairIcon, ScaleIcon, ShieldIcon, KeyIcon, SettingsIcon, StarIcon, HeartIcon, FlagIcon,
} from '@lucide/vue'

/**
 * Icons für Text-Seiten: im Feld `TextPage.Icon` steht der Lucide-Name
 * (kebab-case). Unbekannte Werte (z.B. alte Emoji) zeigen das Standard-Icon
 * des Seitentyps (siehe TextPageType::defaultIcon() im Backend).
 */
export const PAGE_ICONS = {
  'file-text': FileTextIcon,
  'drama': DramaIcon,
  'sheet': SheetIcon,
  'notebook-pen': NotebookPenIcon,
  'book-open': BookOpenIcon,
  'clipboard-list': ClipboardListIcon,
  'list-checks': ListChecksIcon,
  'scroll-text': ScrollTextIcon,
  'lightbulb': LightbulbIcon,
  'info': InfoIcon,
  'triangle-alert': TriangleAlertIcon,
  'wrench': WrenchIcon,
  'hammer': HammerIcon,
  'zap': ZapIcon,
  'cable': CableIcon,
  'lamp': LampIcon,
  'flashlight': FlashlightIcon,
  'speaker': SpeakerIcon,
  'mic': MicIcon,
  'music': MusicIcon,
  'clapperboard': ClapperboardIcon,
  'camera': CameraIcon,
  'palette': PaletteIcon,
  'sparkles': SparklesIcon,
  'ghost': GhostIcon,
  'skull': SkullIcon,
  'ticket': TicketIcon,
  'calendar': CalendarIcon,
  'circle-check': CircleCheckIcon,
  'pin': PinIcon,
  'folder': FolderIcon,
  'compass': CompassIcon,
  'map': MapIcon,
  'map-pin': MapPinIcon,
  'house': HouseIcon,
  'trees': TreesIcon,
  'truck': TruckIcon,
  'package': PackageIcon,
  'utensils': UtensilsIcon,
  'users': UsersIcon,
  'euro': EuroIcon,
  'megaphone': MegaphoneIcon,
  'presentation': PresentationIcon,
  'armchair': ArmchairIcon,
  'graduation-cap': GraduationCapIcon,
  'scale': ScaleIcon,
  'shield': ShieldIcon,
  'key': KeyIcon,
  'settings': SettingsIcon,
  'star': StarIcon,
  'heart': HeartIcon,
  'flag': FlagIcon,
}

/** Seitentypen in der Reihenfolge des "+"-Menüs */
export const PAGE_TYPES = [
  { key: 'document', label: 'Dokument', icon: 'file-text' },
  { key: 'script', label: 'Skript', icon: 'drama' },
  { key: 'sheet', label: 'Tabelle', icon: 'sheet' },
  // Nur auf oberster Ebene (enthält Seiten, steht in eigenem Abschnitt)
  { key: 'notebook', label: 'Notizbuch', icon: 'book-open' },
  // Pläne (Inhalt in einer Map, eingebetteter Editor)
  { key: 'siteplan', label: 'Lageplan', icon: 'map' },
  { key: 'board', label: 'Board', icon: 'presentation' },
  { key: 'seating', label: 'Sitzplan', icon: 'armchair' },
]

const TYPE_DEFAULTS = Object.fromEntries(PAGE_TYPES.map(t => [t.key, t.icon]))

/** Lucide-Komponente für eine Seite (Icon oder Standard des Typs) */
export function pageIcon(icon, type = 'document') {
  return PAGE_ICONS[icon] ?? PAGE_ICONS[TYPE_DEFAULTS[type] ?? 'file-text']
}
