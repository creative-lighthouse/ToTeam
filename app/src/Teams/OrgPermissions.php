<?php

namespace App\Teams;

/**
 * Class \App\Teams\OrgPermissions
 *
 * Fester, entwicklerdefinierter Katalog aller Berechtigungs-Codes, die einer
 * organisationsspezifischen Rolle (App\Teams\OrgRole) zugewiesen werden können.
 * ORG_ADMIN ist ein Wildcard und schließt alle anderen Codes automatisch ein
 * (siehe OrgRole::hasPermission()).
 */
class OrgPermissions
{
    public const ORG_ADMIN = 'ORG_ADMIN';
    public const ORG_MANAGE_MEMBERS = 'ORG_MANAGE_MEMBERS';
    public const ORG_MANAGE_ROLES = 'ORG_MANAGE_ROLES';
    public const ORG_MANAGE_SETTINGS = 'ORG_MANAGE_SETTINGS';

    public const TASKS_CREATE = 'TASKS_CREATE';
    public const TASKS_EDIT = 'TASKS_EDIT';
    public const TASKS_DELETE = 'TASKS_DELETE';

    public const MONEY_ACCOUNTS_CREATE = 'MONEY_ACCOUNTS_CREATE';
    public const MONEY_ACCOUNTS_EDIT = 'MONEY_ACCOUNTS_EDIT';
    public const MONEY_ACCOUNTS_DELETE = 'MONEY_ACCOUNTS_DELETE';
    public const MONEY_BUDGETS_MANAGE = 'MONEY_BUDGETS_MANAGE';
    public const MONEY_APPROVE_ENTRIES = 'MONEY_APPROVE_ENTRIES';
    public const MONEY_DEPOSITS_ENTER = 'MONEY_DEPOSITS_ENTER';
    public const MONEY_WITHDRAWALS_ENTER = 'MONEY_WITHDRAWALS_ENTER';

    public const CALENDAR_MANAGE = 'CALENDAR_MANAGE';
    public const CALENDAR_DELETE = 'CALENDAR_DELETE';
    public const CALENDAR_RECORD_RSVP = 'CALENDAR_RECORD_RSVP';
    // Termin einer Terminfindung festlegen (macht aus der Umfrage einen Termin)
    public const CALENDAR_FINALIZE_POLLS = 'CALENDAR_FINALIZE_POLLS';

    public const FOOD_MANAGE_MEALS = 'FOOD_MANAGE_MEALS';
    public const FOOD_APPROVE_SUGGESTIONS = 'FOOD_APPROVE_SUGGESTIONS';
    public const FOOD_RECORD_RSVP = 'FOOD_RECORD_RSVP';

    public const LINKS_MANAGE = 'LINKS_MANAGE';

    /** Veraltet (Lagepläne leben im Text-Totem): nur noch für die Migration */
    public const MAPS_MANAGE_MAPS = 'MAPS_MANAGE_MAPS';
    public const MAPS_MANAGE_LAYERS = 'MAPS_MANAGE_LAYERS';

    public const ROOMS_CREATE = 'ROOMS_CREATE';
    public const ROOMS_EDIT = 'ROOMS_EDIT';
    public const ROOMS_VIEW = 'ROOMS_VIEW';
    public const ROOMS_DELETE = 'ROOMS_DELETE';

    /**
     * Veraltet: früher "alle Seiten anlegen und bearbeiten". Wird von
     * {@see \App\Text\TextPermissionMigration} in die Rechte je Seitentyp überführt.
     */
    public const TEXT_EDIT = 'TEXT_EDIT';

    // Text-Totem: Rechte je Seitentyp ({@see self::TEXT_GROUPS}). Bearbeiten schließt
    // Ansehen ein; wer keines davon hat, sieht das Totem nicht.
    public const TEXT_DOCUMENTS_VIEW = 'TEXT_DOCUMENTS_VIEW';
    public const TEXT_DOCUMENTS_EDIT = 'TEXT_DOCUMENTS_EDIT';
    public const TEXT_SCRIPTS_VIEW = 'TEXT_SCRIPTS_VIEW';
    public const TEXT_SCRIPTS_EDIT = 'TEXT_SCRIPTS_EDIT';
    public const TEXT_SHEETS_VIEW = 'TEXT_SHEETS_VIEW';
    public const TEXT_SHEETS_EDIT = 'TEXT_SHEETS_EDIT';
    public const TEXT_BOARDS_VIEW = 'TEXT_BOARDS_VIEW';
    public const TEXT_BOARDS_EDIT = 'TEXT_BOARDS_EDIT';
    public const TEXT_SEATING_VIEW = 'TEXT_SEATING_VIEW';
    public const TEXT_SEATING_EDIT = 'TEXT_SEATING_EDIT';

    /**
     * Rechte-Gruppen des Text-Totems: Gruppe => [view, edit, Bezeichnung]. Welcher
     * Seitentyp zu welcher Gruppe gehört, sagt TextPageType::permissionGroup().
     */
    public const TEXT_GROUPS = [
        'documents' => [self::TEXT_DOCUMENTS_VIEW, self::TEXT_DOCUMENTS_EDIT, 'Dokumente & Notizbücher'],
        'scripts'   => [self::TEXT_SCRIPTS_VIEW, self::TEXT_SCRIPTS_EDIT, 'Skripte'],
        'sheets'    => [self::TEXT_SHEETS_VIEW, self::TEXT_SHEETS_EDIT, 'Tabellen'],
        'boards'    => [self::TEXT_BOARDS_VIEW, self::TEXT_BOARDS_EDIT, 'Boards & Lagepläne'],
        'seating'   => [self::TEXT_SEATING_VIEW, self::TEXT_SEATING_EDIT, 'Sitzpläne'],
    ];

    /** Rechte-Liste der Kategorie "Texte": je Gruppe "… ansehen" und "… anlegen und bearbeiten" */
    private static function textCategoryEntries(): array
    {
        $entries = [];
        foreach (self::TEXT_GROUPS as [$view, $edit, $label]) {
            $entries[$view] = $label . ' ansehen';
            $entries[$edit] = $label . ' anlegen und bearbeiten';
        }
        return $entries;
    }

    /** @return string[] alle Ansehen-Rechte des Text-Totems */
    public static function textViewCodes(): array
    {
        return array_column(self::TEXT_GROUPS, 0);
    }

    /** @return string[] alle Bearbeiten-Rechte des Text-Totems */
    public static function textEditCodes(): array
    {
        return array_column(self::TEXT_GROUPS, 1);
    }
    /** Nur noch für die Datenmigration (MigrateScriptsToTextTask) */
    public const LEGACY_SCRIPT_EDIT = 'SCRIPT_EDIT';
    public const SCRIPT_MANAGE_ROLES = 'SCRIPT_MANAGE_ROLES';
    /** Text-Totem: Sperren fremder Seiten ändern und aufheben (die eigene darf der Ersteller immer) */
    public const TEXT_LOCK = 'TEXT_LOCK';

    public const MARKETING_MANAGE_SIZES = 'MARKETING_MANAGE_SIZES';
    public const MARKETING_MANAGE_ENTRIES = 'MARKETING_MANAGE_ENTRIES';

    public const ANNOUNCEMENTS_CREATE = 'ANNOUNCEMENTS_CREATE';

    public const INVENTORY_CREATE = 'INVENTORY_CREATE';
    public const INVENTORY_EDIT = 'INVENTORY_EDIT';
    public const INVENTORY_DELETE = 'INVENTORY_DELETE';
    public const INVENTORY_MANAGE_TYPES = 'INVENTORY_MANAGE_TYPES';
    public const INVENTORY_REQUEST_RENTAL = 'INVENTORY_REQUEST_RENTAL';
    public const INVENTORY_APPROVE_RENTALS = 'INVENTORY_APPROVE_RENTALS';

    public const STORAGE_CREATE = 'STORAGE_CREATE';
    public const STORAGE_EDIT = 'STORAGE_EDIT';
    public const STORAGE_DELETE = 'STORAGE_DELETE';

    public const FEEDBACK_MODERATE = 'FEEDBACK_MODERATE';

    public const PHOTOS_UPLOAD = 'PHOTOS_UPLOAD';
    public const PHOTOS_MANAGE = 'PHOTOS_MANAGE';

    public const TICKETS_MANAGE = 'TICKETS_MANAGE';
    public const TICKETS_CHECKIN = 'TICKETS_CHECKIN';

    /**
     * Alle Berechtigungen gruppiert nach Kategorie, für die Rollen-Verwaltungs-UI.
     * @return array<string, array<string, string>> Kategorie => [Code => Label]
     */
    public static function categories(): array
    {
        return [
            'Organisation' => [
                self::ORG_ADMIN => 'Administrator (darf alles)',
                self::ORG_MANAGE_MEMBERS => 'Mitglieder verwalten',
                self::ORG_MANAGE_ROLES => 'Rollen & Berechtigungen verwalten',
                self::ORG_MANAGE_SETTINGS => 'Organisationsprofil (Logo etc.) bearbeiten',
            ],
            'Aufgaben' => [
                self::TASKS_CREATE => 'Aufgaben erstellen',
                self::TASKS_EDIT => 'Aufgaben bearbeiten',
                self::TASKS_DELETE => 'Aufgaben löschen',
            ],
            'Geld' => [
                self::MONEY_ACCOUNTS_CREATE => 'Kassen erstellen',
                self::MONEY_ACCOUNTS_EDIT => 'Kassen bearbeiten',
                self::MONEY_ACCOUNTS_DELETE => 'Kassen löschen',
                self::MONEY_BUDGETS_MANAGE => 'Budgets verwalten',
                self::MONEY_APPROVE_ENTRIES => 'Buchungen freigeben',
                self::MONEY_DEPOSITS_ENTER => 'Einnahmen eingeben',
                self::MONEY_WITHDRAWALS_ENTER => 'Ausgaben eingeben',
            ],
            'Kalender' => [
                self::CALENDAR_MANAGE => 'Termine verwalten',
                self::CALENDAR_DELETE => 'Termine löschen',
                self::CALENDAR_RECORD_RSVP => 'Zu-/Absagen für andere eintragen',
                self::CALENDAR_FINALIZE_POLLS => 'Termin einer Terminfindung festlegen',
            ],
            'Essen' => [
                self::FOOD_MANAGE_MEALS => 'Mahlzeiten verwalten',
                self::FOOD_APPROVE_SUGGESTIONS => 'Essens-Vorschläge bestätigen',
                self::FOOD_RECORD_RSVP => 'Zu-/Absagen für andere eintragen',
            ],
            'Links' => [
                self::LINKS_MANAGE => 'Links verwalten',
            ],
            'Räume' => [
                self::ROOMS_CREATE => 'Räume erstellen',
                self::ROOMS_EDIT => 'Räume bearbeiten',
                self::ROOMS_VIEW => 'Räume ansehen',
                self::ROOMS_DELETE => 'Räume löschen',
            ],
            'Texte' => [
                ...self::textCategoryEntries(),
                self::SCRIPT_MANAGE_ROLES => 'Skript-Rollen verwalten & zuweisen',
                self::TEXT_LOCK => 'Gesperrte Seiten entsperren und Sperren ändern',
            ],
            'Marketing' => [
                self::MARKETING_MANAGE_SIZES => 'Plakat-Größen verwalten',
                self::MARKETING_MANAGE_ENTRIES => 'Fremde Verteil-Einträge bearbeiten/löschen',
            ],
            'Mitteilungen' => [
                self::ANNOUNCEMENTS_CREATE => 'Im Feed im Namen der Organisation posten',
            ],
            'Inventar' => [
                self::INVENTORY_CREATE => 'Inventar anlegen',
                self::INVENTORY_EDIT => 'Inventar bearbeiten',
                self::INVENTORY_DELETE => 'Inventar löschen',
                self::INVENTORY_MANAGE_TYPES => 'Inventar-Arten verwalten',
                self::INVENTORY_REQUEST_RENTAL => 'Ausleihe beantragen',
                self::INVENTORY_APPROVE_RENTALS => 'Ausleih-Anträge genehmigen & verwalten',
            ],
            'Lager' => [
                self::STORAGE_CREATE => 'Lagerpunkte anlegen',
                self::STORAGE_EDIT => 'Lagerpunkte bearbeiten',
                self::STORAGE_DELETE => 'Lagerpunkte löschen',
            ],
            'Feedback' => [
                self::FEEDBACK_MODERATE => 'Fremdes Feedback und Kommentare löschen',
            ],
            'Fotos' => [
                self::PHOTOS_UPLOAD => 'Fotos hochladen',
                self::PHOTOS_MANAGE => 'Fremde Fotos bearbeiten, taggen & löschen',
            ],
            'Tickets' => [
                self::TICKETS_MANAGE => 'Vorstellungen & Ticketbuchungen verwalten (sieht Namen und E-Mails der Buchenden)',
                self::TICKETS_CHECKIN => 'Einlasskontrolle (Plätze abhaken, Tickets scannen; sieht die Namen der Buchenden)',
            ],
        ];
    }

    /**
     * @return string[] Alle gültigen Codes (zur Validierung von Nutzereingaben)
     */
    public static function allCodes(): array
    {
        $codes = [];
        foreach (self::categories() as $permissions) {
            $codes = [...$codes, ...array_keys($permissions)];
        }
        return $codes;
    }
}
