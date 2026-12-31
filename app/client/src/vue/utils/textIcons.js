import {
  FileTextIcon, SheetIcon, ChartGanttIcon, DramaIcon, NotebookPenIcon, BookOpenIcon, ClipboardListIcon, ListChecksIcon, ScrollTextIcon,
  LightbulbIcon, InfoIcon, TriangleAlertIcon, WrenchIcon, HammerIcon, ZapIcon, CableIcon, LampIcon, FlashlightIcon,
  SpeakerIcon, MicIcon, MusicIcon, ClapperboardIcon, CameraIcon, PaletteIcon, SparklesIcon, GhostIcon, SkullIcon,
  TicketIcon, CalendarIcon, CircleCheckIcon, PinIcon, FolderIcon, CompassIcon, MapIcon, MapPinIcon, HouseIcon,
  TreesIcon, TruckIcon, PackageIcon, UtensilsIcon, UsersIcon, EuroIcon, MegaphoneIcon, PresentationIcon,
  GraduationCapIcon, ArmchairIcon, ScaleIcon, ShieldIcon, KeyIcon, SettingsIcon, StarIcon, HeartIcon, FlagIcon,
  ShirtIcon, ScissorsIcon, PartyPopperIcon, ClockIcon, HandshakeIcon, MailIcon, ShoppingCartIcon, HeartPulseIcon,
  CarIcon, BusIcon, Building2Icon, WarehouseIcon, MonitorIcon, LaptopIcon, SmartphoneIcon, WifiIcon, PlugIcon, ProjectorIcon,
  CloudIcon, BrushIcon, MirrorRoundIcon, VenetianMaskIcon, SprayCanIcon, NetworkIcon, RouterIcon, ServerIcon, EthernetPortIcon,
  ConstructionIcon, HardHatIcon, DrillIcon, ScrewdriverIcon, ToolboxIcon, RulerIcon, PencilRulerIcon, PaintRollerIcon, PaintBucketIcon, BrickWallIcon, ShovelIcon, TrafficConeIcon, ForkliftIcon,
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
  'timeline': ChartGanttIcon,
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
  'construction': ConstructionIcon,
  'hard-hat': HardHatIcon,
  'drill': DrillIcon,
  'screwdriver': ScrewdriverIcon,
  'toolbox': ToolboxIcon,
  'ruler': RulerIcon,
  'pencil-ruler': PencilRulerIcon,
  'paint-roller': PaintRollerIcon,
  'paint-bucket': PaintBucketIcon,
  'brick-wall': BrickWallIcon,
  'shovel': ShovelIcon,
  'traffic-cone': TrafficConeIcon,
  'forklift': ForkliftIcon,
  'zap': ZapIcon,
  'cable': CableIcon,
  'plug': PlugIcon,
  'wifi': WifiIcon,
  'network': NetworkIcon,
  'router': RouterIcon,
  'server': ServerIcon,
  'ethernet-port': EthernetPortIcon,
  'monitor': MonitorIcon,
  'laptop': LaptopIcon,
  'smartphone': SmartphoneIcon,
  'projector': ProjectorIcon,
  'lamp': LampIcon,
  'flashlight': FlashlightIcon,
  'speaker': SpeakerIcon,
  'mic': MicIcon,
  'music': MusicIcon,
  'clapperboard': ClapperboardIcon,
  'camera': CameraIcon,
  'palette': PaletteIcon,
  'brush': BrushIcon,
  'mirror-round': MirrorRoundIcon,
  'venetian-mask': VenetianMaskIcon,
  'spray-can': SprayCanIcon,
  'shirt': ShirtIcon,
  'scissors': ScissorsIcon,
  'sparkles': SparklesIcon,
  'cloud': CloudIcon,
  'ghost': GhostIcon,
  'skull': SkullIcon,
  'ticket': TicketIcon,
  'party-popper': PartyPopperIcon,
  'calendar': CalendarIcon,
  'clock': ClockIcon,
  'circle-check': CircleCheckIcon,
  'pin': PinIcon,
  'folder': FolderIcon,
  'compass': CompassIcon,
  'map': MapIcon,
  'map-pin': MapPinIcon,
  'house': HouseIcon,
  'building-2': Building2Icon,
  'warehouse': WarehouseIcon,
  'trees': TreesIcon,
  'truck': TruckIcon,
  'car': CarIcon,
  'bus': BusIcon,
  'package': PackageIcon,
  'shopping-cart': ShoppingCartIcon,
  'utensils': UtensilsIcon,
  'users': UsersIcon,
  'handshake': HandshakeIcon,
  'mail': MailIcon,
  'euro': EuroIcon,
  'megaphone': MegaphoneIcon,
  'presentation': PresentationIcon,
  'armchair': ArmchairIcon,
  'graduation-cap': GraduationCapIcon,
  'scale': ScaleIcon,
  'shield': ShieldIcon,
  'heart-pulse': HeartPulseIcon,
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
  { key: 'timeline', label: 'Zeitablauf', icon: 'timeline' },
  // Nur auf oberster Ebene (enthält Seiten, steht in eigenem Abschnitt)
  { key: 'notebook', label: 'Notizbuch', icon: 'book-open' },
  // Pläne (Inhalt in einer Map, eingebetteter Editor); Lagepläne sind Boards
  { key: 'board', label: 'Board', icon: 'presentation' },
  { key: 'seating', label: 'Sitzplan', icon: 'armchair' },
]

const TYPE_DEFAULTS = Object.fromEntries(PAGE_TYPES.map(t => [t.key, t.icon]))

/** Name des Standard-Icons eines Seitentyps (wie TextPageType::defaultIcon() im Backend) */
export function defaultPageIcon(type = 'document') {
  return TYPE_DEFAULTS[type] ?? 'file-text'
}

/** Lucide-Komponente für eine Seite (Icon oder Standard des Typs) */
export function pageIcon(icon, type = 'document') {
  return PAGE_ICONS[icon] ?? PAGE_ICONS[TYPE_DEFAULTS[type] ?? 'file-text']
}

/** Kategorien der Icon-Auswahl (TextIconPicker); jedes Icon aus PAGE_ICONS steht in genau einer */
export const PAGE_ICON_GROUPS = [
  { label: 'Dokumente & Planung', keys: ['file-text', 'drama', 'sheet', 'timeline', 'notebook-pen', 'book-open', 'clipboard-list', 'list-checks', 'scroll-text', 'folder', 'calendar', 'clock', 'mail'] },
  { label: 'Symbole', keys: ['info', 'triangle-alert', 'circle-check', 'pin', 'star', 'heart', 'flag', 'sparkles', 'cloud'] },
  { label: 'Bühne & Kreatives', keys: ['clapperboard', 'presentation', 'armchair', 'ticket', 'party-popper', 'music', 'mic', 'speaker', 'camera', 'palette', 'brush', 'mirror-round', 'venetian-mask', 'spray-can', 'shirt', 'scissors', 'ghost', 'skull'] },
  { label: 'Bau & Handwerk', keys: ['construction', 'hard-hat', 'hammer', 'wrench', 'drill', 'screwdriver', 'toolbox', 'ruler', 'pencil-ruler', 'paint-roller', 'paint-bucket', 'brick-wall', 'shovel', 'traffic-cone', 'forklift'] },
  { label: 'Technik', keys: ['settings', 'key', 'zap', 'cable', 'plug', 'lightbulb', 'lamp', 'flashlight', 'wifi', 'network', 'router', 'server', 'ethernet-port', 'monitor', 'laptop', 'smartphone', 'projector'] },
  { label: 'Orte & Fahrzeuge', keys: ['compass', 'map', 'map-pin', 'house', 'building-2', 'warehouse', 'trees', 'truck', 'car', 'bus'] },
  { label: 'Menschen & Organisation', keys: ['users', 'handshake', 'megaphone', 'euro', 'scale', 'shield', 'heart-pulse', 'graduation-cap', 'package', 'shopping-cart', 'utensils'] },
]
