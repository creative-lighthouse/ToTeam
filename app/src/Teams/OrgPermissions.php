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

    /** Veraltet (Lagepläne leben im Notizen-Totem): nur noch für die Migration */
    public const MAPS_MANAGE_MAPS = 'MAPS_MANAGE_MAPS';
    public const MAPS_MANAGE_LAYERS = 'MAPS_MANAGE_LAYERS';

    public const ROOMS_CREATE = 'ROOMS_CREATE';
    public const ROOMS_EDIT = 'ROOMS_EDIT';
    public const ROOMS_DELETE = 'ROOMS_DELETE';

    /**
     * Veraltet: früher "alle Seiten anlegen und bearbeiten". Wird von
     * {@see \App\Text\TextPermissionMigration} in die Rechte je Seitentyp überführt.
     */
    public const NOTES_EDIT = 'NOTES_EDIT';

    // Notizen-Totem: Rechte je Seitentyp ({@see self::NOTES_GROUPS}). Bearbeiten schließt
    // Ansehen ein; wer keines davon hat, sieht das Totem nicht.
    public const NOTES_DOCUMENTS_VIEW = 'NOTES_DOCUMENTS_VIEW';
    public const NOTES_DOCUMENTS_EDIT = 'NOTES_DOCUMENTS_EDIT';
    public const NOTES_SCRIPTS_VIEW = 'NOTES_SCRIPTS_VIEW';
    public const NOTES_SCRIPTS_EDIT = 'NOTES_SCRIPTS_EDIT';
    public const NOTES_SHEETS_VIEW = 'NOTES_SHEETS_VIEW';
    public const NOTES_SHEETS_EDIT = 'NOTES_SHEETS_EDIT';
    public const NOTES_TIMELINES_VIEW = 'NOTES_TIMELINES_VIEW';
    public const NOTES_TIMELINES_EDIT = 'NOTES_TIMELINES_EDIT';
    public const NOTES_BOARDS_VIEW = 'NOTES_BOARDS_VIEW';
    public const NOTES_BOARDS_EDIT = 'NOTES_BOARDS_EDIT';
    public const NOTES_SEATING_VIEW = 'NOTES_SEATING_VIEW';
    public const NOTES_SEATING_EDIT = 'NOTES_SEATING_EDIT';

    /**
     * Rechte-Gruppen des Notizen-Totems: Gruppe => [view, edit, Bezeichnung]. Welcher
     * Seitentyp zu welcher Gruppe gehört, sagt TextPageType::permissionGroup().
     */
    public const NOTES_GROUPS = [
        'documents' => [self::NOTES_DOCUMENTS_VIEW, self::NOTES_DOCUMENTS_EDIT, 'Dokumente & Notizbücher'],
        'scripts'   => [self::NOTES_SCRIPTS_VIEW, self::NOTES_SCRIPTS_EDIT, 'Skripte'],
        'sheets'    => [self::NOTES_SHEETS_VIEW, self::NOTES_SHEETS_EDIT, 'Tabellen'],
        'timelines' => [self::NOTES_TIMELINES_VIEW, self::NOTES_TIMELINES_EDIT, 'Zeitabläufe'],
        'boards'    => [self::NOTES_BOARDS_VIEW, self::NOTES_BOARDS_EDIT, 'Boards & Lagepläne'],
        'seating'   => [self::NOTES_SEATING_VIEW, self::NOTES_SEATING_EDIT, 'Sitzpläne'],
    ];

    /** Rechte-Liste der Kategorie "Notizen": je Gruppe "… ansehen" und "… anlegen und bearbeiten" */
    private static function notesCategoryEntries(): array
    {
        $entries = [];
        foreach (self::NOTES_GROUPS as [$view, $edit, $label]) {
            $entries[$view] = $label . ' ansehen';
            $entries[$edit] = $label . ' anlegen und bearbeiten';
        }
        return $entries;
    }

    /** @return string[] alle Ansehen-Rechte des Notizen-Totems */
    public static function notesViewCodes(): array
    {
        return array_column(self::NOTES_GROUPS, 0);
    }

    /** @return string[] alle Bearbeiten-Rechte des Notizen-Totems */
    public static function notesEditCodes(): array
    {
        return array_column(self::NOTES_GROUPS, 1);
    }
    /** Nur noch für die Datenmigration (MigrateScriptsToTextTask) */
    public const LEGACY_SCRIPT_EDIT = 'SCRIPT_EDIT';
    public const SCRIPT_MANAGE_ROLES = 'SCRIPT_MANAGE_ROLES';
    /** Notizen-Totem: Sperren fremder Seiten ändern und aufheben (die eigene darf der Ersteller immer) */
    public const NOTES_LOCK = 'NOTES_LOCK';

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
                self::ORG_ADMIN => 'Administrator',
                self::ORG_MANAGE_MEMBERS => 'Mitglieder verwalten',
                self::ORG_MANAGE_ROLES => 'Rollen & Berechtigungen verwalten',
                self::ORG_MANAGE_SETTINGS => 'Organisationsprofil bearbeiten',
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
                self::ROOMS_DELETE => 'Räume löschen',
            ],
            'Notizen' => [
                ...self::notesCategoryEntries(),
                self::SCRIPT_MANAGE_ROLES => 'Skript-Rollen verwalten & zuweisen',
                self::NOTES_LOCK => 'Gesperrte Seiten entsperren und Sperren ändern',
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
                self::TICKETS_MANAGE => 'Vorstellungen & Ticketbuchungen verwalten',
                self::TICKETS_CHECKIN => 'Einlasskontrolle',
            ],
        ];
    }

    /**
     * Totems, die eine Rolle sehen darf (Kategorie "Totems" in der Rollenverwaltung):
     * Schlüssel wie in Organization::$totem_fields bzw. im Frontend (hasTotem()),
     * dazu "money", das es nur je Rolle gibt. Standardmäßig sind alle an; eine Rolle
     * speichert nur, welche sie ausblendet ({@see OrgRole::getHiddenTotemKeys()}).
     * @var array<string, array{0: string, 1: string}> Schlüssel => [Bezeichnung, Beschreibung]
     */
    public const TOTEMS = [
        'announcements' => ['Feed', 'Der Feed mit Beiträgen der Organisation und ihrer Mitglieder, inklusive Archiv abgelaufener Beiträge.'],
        'calendar'      => ['Kalender & Events', 'Kalender mit Terminen, Zu- und Absagen, Terminfindungen und die Übersicht der Events mit ihren Event-Seiten.'],
        'food'          => ['Essen', 'Mahlzeiten an Terminen, Essens-Vorschläge und die eigenen Essens-Zu- und Absagen.'],
        'links'         => ['Links', 'Die gesammelten Links der Organisation.'],
        'tasks'         => ['Aufgaben', 'Die Aufgabenliste der Organisation mit Verantwortlichen und Unterstützern.'],
        'notes'         => ['Notizen', 'Dokumente, Notizbücher, Skripte, Tabellen, Zeitabläufe, Boards und Sitzpläne. Welche Seitentypen jemand sieht, regeln zusätzlich die Rechte unter „Notizen“.'],
        'marketing'     => ['Marketing', 'Plakat-Verteilung: wo welche Plakate hängen und wer sie verteilt hat.'],
        'inventory'     => ['Inventar', 'Inventar-Objekte, Räume, Lager und Ausleihen.'],
        'feedback'      => ['Feedback', 'Gesammeltes Feedback der Mitglieder mit „+1“ und Kommentaren.'],
        'photos'        => ['Fotos', 'Die Fotogalerie der Organisation mit Ordnern je Event, Suche und Diashow.'],
        'money'         => ['Geld', 'Kassen, Budgets und Buchungen, inklusive Auslagen zur Erstattung.'],
    ];

    /**
     * Totem, ohne das die Rechte einer Kategorie nichts bewirken. Ist es für die
     * Organisation ausgeschaltet, graut die Rollenverwaltung die Kategorie aus.
     */
    public const CATEGORY_TOTEMS = [
        'Aufgaben'     => 'tasks',
        'Geld'         => 'money',
        'Kalender'     => 'calendar',
        'Essen'        => 'food',
        'Links'        => 'links',
        'Räume'        => 'inventory',
        'Notizen'      => 'notes',
        'Marketing'    => 'marketing',
        'Mitteilungen' => 'announcements',
        'Inventar'     => 'inventory',
        'Lager'        => 'inventory',
        'Feedback'     => 'feedback',
        'Fotos'        => 'photos',
        'Tickets'      => 'calendar',
    ];

    /** Wo die Rechte einer Kategorie wirken (für die Kurzbeschreibung) */
    private const CATEGORY_WHERE = [
        'Organisation' => 'Organisation verwalten',
        'Aufgaben'     => 'Totem Aufgaben',
        'Geld'         => 'Totem Geld',
        'Kalender'     => 'Totem Kalender & Events',
        'Essen'        => 'Totem Essen',
        'Links'        => 'Totem Links',
        'Räume'        => 'Totem Inventar, Bereich „Räume“',
        'Notizen'      => 'Totem Notizen',
        'Marketing'    => 'Totem Marketing',
        'Mitteilungen' => 'Totem Feed',
        'Inventar'     => 'Totem Inventar',
        'Lager'        => 'Totem Inventar, Bereich „Lager“',
        'Feedback'     => 'Totem Feedback',
        'Fotos'        => 'Totem Fotos',
        'Tickets'      => 'Event-Seiten: Buchungen und Einlass',
    ];

    /**
     * Beschreibung je Code für das (?) in der Rollenverwaltung: wo das Recht wirkt
     * und was es erlaubt. Text-Rechte kommen aus {@see self::NOTES_GROUPS}.
     * @return array<string, array{where: string, text: string}>
     */
    public static function descriptions(): array
    {
        $texts = [
            self::ORG_ADMIN => 'Wer dieses Recht hat, darf in dieser Organisation alles – auch alles, was durch neue Berechtigungen später dazukommt – und sieht alle Totems. Die übrigen Einstellungen der Rolle spielen dann keine Rolle. Es muss immer mindestens eine Person mit diesem Recht geben, damit die Organisation verwaltet werden kann.',
            self::ORG_MANAGE_MEMBERS => 'Öffnet „Organisation verwalten“ für die Mitgliederliste: Personen per Benutzername einladen und Einladungen zurückziehen, Bewerbungen annehmen oder ablehnen, Mitglieder entfernen und ihnen Rollen zuweisen. Dazu gehören Gast-Mitglieder ohne eigenen Zugang (anlegen, bearbeiten, löschen) und das Bestätigen, wenn sich jemand als Gast ausgibt. Administratoren können nur von Administratoren entfernt werden.',
            self::ORG_MANAGE_ROLES => 'Rollen in „Organisation verwalten“ anlegen, umbenennen und löschen und festlegen, welche Berechtigungen und Totems eine Rolle hat. Außerdem können Mitgliedern Rollen zugewiesen werden. Vorsicht: Wer Rollen verwalten darf, kann sich darüber selbst weitere Rechte geben.',
            self::ORG_MANAGE_SETTINGS => 'Das Logo der Organisation ändern (daraus ergibt sich auch ihre Akzentfarbe im Kalender) und den Bunny-Speicher der Organisation einrichten. Dieser Speicher wird für das Foto-Totem und für Bilder auf Boards und Sitzplänen gebraucht.',

            self::TASKS_CREATE => 'Neue Aufgaben für die Organisation anlegen. Mit dem Feedback-Totem lässt sich darüber auch ein Feedback in eine Aufgabe umwandeln.',
            self::TASKS_EDIT => 'Aufgaben der Organisation bearbeiten: Titel und Beschreibung, Status, Verantwortliche und Unterstützer ändern.',
            self::TASKS_DELETE => 'Aufgaben der Organisation endgültig löschen.',

            self::MONEY_ACCOUNTS_CREATE => 'Neue Kassen anlegen, z. B. eine Vereinskasse oder eine Kasse für ein Event.',
            self::MONEY_ACCOUNTS_EDIT => 'Titel, IBAN und Einstellungen bestehender Kassen ändern, etwa ob neue Buchungen erst freigegeben werden müssen oder zu welchem Event eine Kasse gehört.',
            self::MONEY_ACCOUNTS_DELETE => 'Kassen der Organisation löschen.',
            self::MONEY_BUDGETS_MANAGE => 'Budgets innerhalb der Kassen anlegen, ändern und löschen, z. B. ein Deko-Budget mit Obergrenze. Buchungen können dann einem Budget zugeordnet werden.',
            self::MONEY_APPROVE_ENTRIES => 'Eingereichte Buchungen in Kassen mit Freigabepflicht freigeben oder ablehnen und Auslagen als erstattet markieren. Wer das darf, sieht offene Buchungen als Zahl am Menüpunkt „Geld“.',
            self::MONEY_DEPOSITS_ENTER => 'Einnahmen in die Kassen der Organisation eintragen.',
            self::MONEY_WITHDRAWALS_ENTER => 'Ausgaben in die Kassen eintragen, z. B. eigene Auslagen mit Beleg zur Erstattung einreichen.',

            self::CALENDAR_MANAGE => 'Termine und Events anlegen und bearbeiten, Teilnehmende einladen, Terminfindungen erstellen und bearbeiten. Auf Event-Seiten darf man außerdem die Pläne des Events (Boards, Sitzpläne) bearbeiten und Inhalte hinzufügen.',
            self::CALENDAR_DELETE => 'Termine und Terminfindungen löschen.',
            self::CALENDAR_RECORD_RSVP => 'Für Gast-Mitglieder ohne eigenen Zugang zu- oder absagen, per Rechtsklick „RSVP anpassen“ in der Teilnehmerliste, inklusive Notiz, eigener Uhrzeit und Mitfahrgelegenheit.',
            self::CALENDAR_FINALIZE_POLLS => 'In einer Terminfindung eine der Optionen auswählen und daraus den endgültigen Termin machen. Die Terminfindung wird dabei durch den Termin ersetzt, die Eingeladenen werden übernommen.',

            self::FOOD_MANAGE_MEALS => 'Mahlzeiten an Terminen anlegen, planen und bearbeiten.',
            self::FOOD_APPROVE_SUGGESTIONS => 'Essens-Vorschläge der Mitglieder bestätigen und einer Mahlzeit zuordnen.',
            self::FOOD_RECORD_RSVP => 'Für Gast-Mitglieder ohne eigenen Zugang zu einer Mahlzeit zu- oder absagen.',

            self::LINKS_MANAGE => 'Links der Organisation anlegen, bearbeiten und löschen.',

            self::ROOMS_CREATE => 'Neue Räume der Organisation anlegen. Jeder Raum wird automatisch auch zum Lagerpunkt im Lager.',
            self::ROOMS_EDIT => 'Bestehende Räume bearbeiten und im Lager einsortieren.',
            self::ROOMS_DELETE => 'Räume der Organisation löschen.',

            self::SCRIPT_MANAGE_ROLES => 'Rollen in Skripten anlegen und auf Event-Seiten besetzen (Rollenplan), auch ohne Skripte selbst bearbeiten zu dürfen.',
            self::NOTES_LOCK => 'Sperren auf Seiten ändern oder aufheben, die andere gesetzt haben. Eine neue Sperre setzen darf jeder, der die Seite bearbeiten darf; ändern darf sie sonst nur, wer die Seite angelegt hat.',

            self::MARKETING_MANAGE_SIZES => 'Die Liste der Plakat-Größen pflegen, aus der man beim Eintragen einer Verteilung wählt.',
            self::MARKETING_MANAGE_ENTRIES => 'Verteil-Einträge anderer bearbeiten und löschen. Die eigenen Einträge darf jeder ändern.',

            self::ANNOUNCEMENTS_CREATE => 'Beiträge im Feed im Namen der Organisation schreiben statt als Person, öffentlich oder nur für Mitglieder. Solche Beiträge benachrichtigen die Mitglieder, auch geplante zum Veröffentlichungszeitpunkt.',

            self::INVENTORY_CREATE => 'Neue Inventar-Objekte für die Organisation anlegen.',
            self::INVENTORY_EDIT => 'Inventar-Objekte der Organisation bearbeiten, z. B. Beschreibung, Bilder und Lagerort.',
            self::INVENTORY_DELETE => 'Inventar-Objekte der Organisation löschen.',
            self::INVENTORY_MANAGE_TYPES => 'Inventar-Arten (z. B. Scheinwerfer, Kostüm, Kiste) und ihre Felder anlegen und bearbeiten.',
            self::INVENTORY_REQUEST_RENTAL => 'Ausleihen von Objekten und Räumen beantragen, auch direkt von einer Event-Seite für ein Event.',
            self::INVENTORY_APPROVE_RENTALS => 'Ausleih-Anträge für Objekte und Räume der Organisation genehmigen, ablehnen und verwalten. Offene Anträge erscheinen als Zahl am Menüpunkt „Inventar“.',

            self::STORAGE_CREATE => 'Neue Lagerpunkte wie Orte, Gebäude, Regale oder Kisten anlegen.',
            self::STORAGE_EDIT => 'Lagerpunkte umbenennen, bearbeiten und per Ziehen umsortieren oder verschachteln.',
            self::STORAGE_DELETE => 'Lagerpunkte löschen. Ihr Inhalt rückt dabei eine Ebene nach oben.',

            self::FEEDBACK_MODERATE => 'Feedback und Kommentare anderer löschen. Eigenes Feedback darf jeder bearbeiten und löschen.',

            self::PHOTOS_UPLOAD => 'Fotos in die Galerie der Organisation hochladen. Dafür muss ihr Bunny-Speicher eingerichtet sein.',
            self::PHOTOS_MANAGE => 'Fotos anderer bearbeiten, taggen und löschen. Eigene Fotos darf jeder bearbeiten.',

            self::TICKETS_MANAGE => 'Auf der Event-Seite Vorstellungen anlegen, Buchungen ansehen, ändern, stornieren und erneut verschicken, Plätze von Hand vergeben, Preisklassen pflegen und den Buchungslink verwalten. Sieht Namen und E-Mail-Adressen der Buchenden und darf auch die Einlasskontrolle nutzen.',
            self::TICKETS_CHECKIN => 'Die Einlasskontrolle einer Vorstellung öffnen: Plätze abhaken und Tickets per QR-Code scannen. Sieht die Namen der Buchenden, aber nicht ihre E-Mail-Adressen.',
        ];

        foreach (self::NOTES_GROUPS as [$view, $edit, $label]) {
            $texts[$view] = "{$label} im Notizen-Totem sehen und öffnen. Ohne irgendein Ansehen-Recht erscheint das Notizen-Totem nicht im Menü.";
            $texts[$edit] = "{$label} im Notizen-Totem anlegen, bearbeiten, verschieben und in den Papierkorb legen. Schließt das Ansehen ein.";
        }
        $texts[self::NOTES_BOARDS_EDIT] .= ' Boards eines Events dürfen zusätzlich alle bearbeiten, die Termine verwalten dürfen.';

        $descriptions = [];
        foreach (self::categories() as $category => $permissions) {
            foreach (array_keys($permissions) as $code) {
                $descriptions[$code] = [
                    'where' => $code === self::ORG_ADMIN ? 'Überall in dieser Organisation' : (self::CATEGORY_WHERE[$category] ?? $category),
                    'text' => $texts[$code] ?? '',
                ];
            }
        }
        return $descriptions;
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
