<?php

namespace App\Text\Types;

use App\Text\TextAccess;
use App\Text\TextContent;
use App\Text\TextImage;
use App\Text\TextPage;

/**
 * Ein Seitentyp des Notizen-Totems. Neue Typen: Klasse von hier ableiten und in
 * {@see \App\Text\TextPage::$page_types} eintragen; das Frontend braucht dazu
 * eine Komponente in `components/text/types/`.
 */
abstract class TextPageType
{
    abstract public function key(): string;

    abstract public function label(): string;

    /**
     * Rechte-Gruppe des Typs ({@see \App\Teams\OrgPermissions::NOTES_GROUPS}): wer
     * Seiten dieses Typs sehen bzw. anlegen und bearbeiten darf.
     */
    public function permissionGroup(): string
    {
        return 'documents';
    }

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

    // ── Inhalt ─────────────────────────────────────────────────────────
    // Standard: TipTap-Dokument (TextContent). Typen mit eigenem Format
    // (z.B. Tabellen) überschreiben diese vier Methoden.

    /** Inhalt einer neuen, leeren Seite */
    public function emptyContent(): array
    {
        return TextContent::emptyDoc();
    }

    /** Gespeicherten Inhalt (JSON) lesen; Unbrauchbares wird zum leeren Inhalt */
    public function decodeContent(?string $json): array
    {
        return TextContent::decode($json);
    }

    /** Eingehenden Inhalt bereinigen (Allowlist) */
    public function sanitizeContent(TextPage $page, array|string|null $raw): array
    {
        $context = $this->sanitizeContext($page) + [
            'imageIds' => $page->ID ? array_map('intval', TextImage::get()->filter('PageID', $page->ID)->column('ID')) : [],
            'pageIds'  => $page->OrganizationID
                ? array_map('intval', TextPage::get()->filter('OrganizationID', $page->OrganizationID)->column('ID'))
                : [],
        ];
        return TextContent::sanitize($raw, $context);
    }

    /** Reiner Text für die Volltextsuche */
    public function plainText(TextPage $page, array $content): string
    {
        $linked = TextContent::collectIds($content, 'pageId');
        $titles = $linked ? TextPage::get()->filter('ID', $linked)->map('ID', 'Title')->toArray() : [];
        return TextContent::plainText($content, $titles);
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

    /** Nach dem Anlegen einer neuen Seite über die API (z.B. den Inhalt anderswo anlegen) */
    public function afterCreate(TextPage $page, \SilverStripe\Security\Member $member): void
    {
    }

    /** Aufräumen, bevor die Seite endgültig gelöscht wird */
    public function onPurge(TextPage $page): void
    {
    }
}
