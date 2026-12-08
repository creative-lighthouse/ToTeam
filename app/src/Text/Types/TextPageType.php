<?php

namespace App\Text\Types;

use App\Text\TextAccess;
use App\Text\TextPage;

/**
 * Ein Seitentyp des Text-Totems. Neue Typen: Klasse von hier ableiten und in
 * {@see \App\Text\TextPage::$page_types} eintragen; das Frontend braucht dazu
 * eine Komponente in `components/text/types/`.
 */
abstract class TextPageType
{
    abstract public function key(): string;

    abstract public function label(): string;

    /** Standard-Icon neuer Seiten dieses Typs (Lucide-Name, siehe utils/textIcons.js) */
    public function defaultIcon(): string
    {
        return 'file-text';
    }

    /**
     * Zusatz-Kontext für {@see \App\Text\TextContent::sanitize()}, z.B. die
     * erlaubten Rollen-IDs eines Skripts.
     */
    public function sanitizeContext(TextPage $page): array
    {
        return [];
    }

    /** Zusätzliche Daten für die Detailansicht (unter `TypeData`) */
    public function apiData(TextPage $page, TextAccess $access): array
    {
        return [];
    }

    /** Typ-spezifische Felder beim Speichern übernehmen; Fehlermeldung oder null */
    public function applyBody(TextPage $page, array $body, TextAccess $access): ?string
    {
        return null;
    }

    /** Aufräumen, bevor die Seite endgültig gelöscht wird */
    public function onPurge(TextPage $page): void
    {
    }
}
