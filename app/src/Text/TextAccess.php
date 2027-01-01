<?php

namespace App\Text;

use App\Teams\Organization;
use App\Teams\OrgPermissions;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

/**
 * Was ein Mitglied im Notizen-Totem einer Organisation sehen und tun darf.
 * Einmal pro Anfrage und Organisation berechnen ({@see self::for()}), statt pro
 * Seite nachzufragen — die Sichtbarkeit hängt am ganzen Seitenbaum.
 *
 * Sichtbarkeit: Standard sehen alle Mitglieder alle Seiten. Eine Seite mit
 * `VisibleForRoles` sieht nur, wer eine dieser OrgRoles hat — und das gilt für
 * alle Unterseiten mit: eine Seite ist nur sichtbar, wenn jede eingeschränkte
 * Seite auf dem Weg zur Wurzel (sie selbst eingeschlossen) sichtbar ist. Eine
 * Unterseite kann also nie sichtbarer sein als ihre Eltern. Administratoren
 * der Organisation sehen immer alles (sonst könnte eine Seite unerreichbar werden).
 *
 * Seitentypen: Rechte gibt es je Gruppe ({@see OrgPermissions::NOTES_GROUPS},
 * {@see \App\Text\Types\TextPageType::permissionGroup()}) zum Ansehen und zum
 * Anlegen/Bearbeiten (schließt Ansehen ein). Eine Seite, deren Typ man nicht
 * sehen darf, ist unsichtbar — ihre Unterseiten nicht: im Baum steht sie dann
 * als Platzhalter ({@see self::isPlaceholder()}). Das Totem selbst sieht, wer
 * mindestens eine Gruppe sehen darf.
 */
class TextAccess
{
    /** @var array<string, self> Cache pro Anfrage: "memberID-orgID" */
    private static array $cache = [];

    public readonly bool $isMember;
    public readonly bool $isAdmin;
    /** Irgendeinen Seitentyp anlegen/bearbeiten (Papierkorb, Import, Seiten anordnen) */
    public readonly bool $canEdit;
    /** @var string[] Rechte-Gruppen, die das Mitglied sehen darf */
    public readonly array $viewGroups;
    /** @var string[] Rechte-Gruppen, die das Mitglied anlegen und bearbeiten darf */
    public readonly array $editGroups;
    public readonly bool $canManageRoles;
    /** Sperren fremder Seiten ändern/aufheben ({@see OrgPermissions::NOTES_LOCK}, Admins immer) */
    public readonly bool $canManageLocks;

    /** @var int[] OrgRole-IDs des Mitglieds in dieser Organisation */
    private array $roleIDs = [];
    /** @var array<int, int[]>|null pageID => erlaubte RollenIDs (nur eingeschränkte Seiten) */
    private ?array $restrictions = null;
    /** @var array<int, int>|null pageID => ParentID (alle Seiten der Org, auch im Papierkorb) */
    private ?array $parents = null;
    /** @var array<int, string> pageID => Type */
    private array $types = [];
    /** @var array<int, true> geschlossene Notizbücher (Archiv) */
    private array $closed = [];
    /** @var array<int, array{0: ?string, 1: ?string}> pageID => [LockStart, LockEnd] (nur Seiten mit Sperre) */
    private array $locks = [];
    /** @var array<int, bool> */
    private array $visible = [];

    private function __construct(public readonly Member $member, public readonly Organization $org)
    {
        $membership = $member->getMembershipInOrg($org);
        // Notizen-Totem muss für die Organisation an und nicht von allen Rollen ausgeblendet sein
        $inOrg = $membership && $membership->Role === 'member' && $member->hasTotemInOrg($org, 'notes');
        [$view, $edit] = $inOrg ? self::groupsOf($member, $org) : [[], []];
        $this->viewGroups = $view;
        $this->editGroups = $edit;
        $this->isMember = $inOrg && $view !== [];
        $this->isAdmin = $this->isMember && $member->isAdminOfOrg($org);
        $this->canEdit = $this->isMember && $edit !== [];
        $this->canManageRoles = $this->canEditType('script') || ($this->isMember && $member->hasOrgPermission($org, OrgPermissions::SCRIPT_MANAGE_ROLES));
        $this->canManageLocks = $this->isAdmin || ($this->isMember && $member->hasOrgPermission($org, OrgPermissions::NOTES_LOCK));
        if ($this->isMember) {
            $this->roleIDs = array_map('intval', $membership->Roles()->column('ID'));
        }
    }

    /**
     * Gruppen, die das Mitglied sehen bzw. bearbeiten darf (Bearbeiten schließt
     * Ansehen ein; Admins über den Platzhalter alles).
     * @return array{0: string[], 1: string[]}
     */
    public static function groupsOf(Member $member, Organization $org): array
    {
        $view = [];
        $edit = [];
        foreach (OrgPermissions::NOTES_GROUPS as $group => [$viewCode, $editCode]) {
            if ($member->hasOrgPermission($org, $editCode)) {
                $edit[] = $group;
                $view[] = $group;
            } elseif ($member->hasOrgPermission($org, $viewCode)) {
                $view[] = $group;
            }
        }
        return [$view, $edit];
    }

    public function canViewType(?string $type): bool
    {
        return $this->isMember && in_array(TextPage::groupForType($type), $this->viewGroups, true);
    }

    public function canEditType(?string $type): bool
    {
        // Unbekannte Typen (z.B. der frühere Lageplan) lassen sich weder anlegen noch umwandeln
        if (!isset(TextPage::pageTypes()[(string) $type])) {
            return false;
        }
        return $this->isMember && in_array(TextPage::groupForType($type), $this->editGroups, true);
    }

    public static function for(Member $member, Organization|int $org): ?self
    {
        $org = $org instanceof Organization ? $org : Organization::get()->byID($org);
        if (!$org || !$org->exists()) {
            return null;
        }
        $key = $member->ID . '-' . $org->ID;
        return self::$cache[$key] ??= new self($member, $org);
    }

    /** Nach Änderungen an Rollen/Sichtbarkeit innerhalb derselben Anfrage (und in Tests) */
    public static function reset(): void
    {
        self::$cache = [];
    }

    private function load(): void
    {
        if ($this->parents !== null) {
            return;
        }
        $this->parents = [];
        $this->restrictions = [];
        $rows = DB::prepared_query(
            'SELECT "ID", "ParentID", "Type", "LockStart", "LockEnd", "ClosedAt" FROM "TextPage" WHERE "OrganizationID" = ?',
            [$this->org->ID]
        );
        foreach ($rows as $row) {
            $this->parents[(int) $row['ID']] = (int) $row['ParentID'];
            $this->types[(int) $row['ID']] = (string) $row['Type'];
            if ($row['ClosedAt']) {
                $this->closed[(int) $row['ID']] = true;
            }
            if ($row['LockStart']) {
                $this->locks[(int) $row['ID']] = [$row['LockStart'], $row['LockEnd']];
            }
        }
        $rows = DB::prepared_query(
            'SELECT j."TextPageID", j."OrgRoleID" FROM "TextPage_VisibleForRoles" j
             INNER JOIN "TextPage" p ON p."ID" = j."TextPageID" WHERE p."OrganizationID" = ?',
            [$this->org->ID]
        );
        foreach ($rows as $row) {
            $this->restrictions[(int) $row['TextPageID']][] = (int) $row['OrgRoleID'];
        }
    }

    /** Ob die Seite selbst (ohne Vorfahren) eingeschränkt ist */
    public function isRestricted(int $pageID): bool
    {
        $this->load();
        return !empty($this->restrictions[$pageID]);
    }

    /** Ob die Seite oder einer ihrer Vorfahren eingeschränkt ist */
    public function isRestrictedInPath(int $pageID): bool
    {
        $this->load();
        $seen = [];
        for ($id = $pageID; $id && !isset($seen[$id]); $id = $this->parents[$id] ?? 0) {
            $seen[$id] = true;
            if (!empty($this->restrictions[$id])) {
                return true;
            }
        }
        return false;
    }

    /** Seite sehen: Sichtbarkeit nach Rollen (samt Vorfahren) und Seitentyp */
    public function canView(TextPage|int $page): bool
    {
        if (!$this->isMember) {
            return false;
        }
        $id = $page instanceof TextPage ? (int) $page->ID : $page;
        return $this->canViewType($this->typeOf($page)) && $this->canViewPath($id);
    }

    /**
     * Im Baum als Platzhalter zeigen: die Seite dürfte man nach Rollen sehen,
     * nur ihren Typ nicht — wohl aber Unterseiten.
     */
    public function isPlaceholder(TextPage|int $page): bool
    {
        $id = $page instanceof TextPage ? (int) $page->ID : $page;
        return $this->isMember && !$this->canViewType($this->typeOf($page)) && $this->canViewPath($id);
    }

    private function typeOf(TextPage|int $page): string
    {
        if ($page instanceof TextPage) {
            return (string) $page->Type;
        }
        $this->load();
        return $this->types[$page] ?? '';
    }

    /**
     * Liegt die Seite in einem geschlossenen Notizbuch (oder ist selbst eins)?
     * Dann erscheint sie nicht im Baum, nur im Archiv — per Link bleibt sie erreichbar.
     */
    public function isArchived(int $pageID): bool
    {
        $this->load();
        if (!$this->closed) {
            return false;
        }
        $seen = [];
        for ($id = $pageID; $id && !isset($seen[$id]); $id = $this->parents[$id] ?? 0) {
            $seen[$id] = true;
            if (isset($this->closed[$id])) {
                return true;
            }
        }
        return false;
    }

    /** Sichtbarkeit nach Rollen: jede eingeschränkte Seite auf dem Weg zur Wurzel */
    public function canViewPath(int $id): bool
    {
        if (!$this->isMember) {
            return false;
        }
        if ($this->isAdmin) {
            return true;
        }
        if (isset($this->visible[$id])) {
            return $this->visible[$id];
        }
        $this->load();
        $result = true;
        $seen = [];
        for ($cur = $id; $cur && !isset($seen[$cur]); $cur = $this->parents[$cur] ?? 0) {
            $seen[$cur] = true;
            $allowed = $this->restrictions[$cur] ?? [];
            if ($allowed && !array_intersect($allowed, $this->roleIDs)) {
                $result = false;
                break;
            }
        }
        return $this->visible[$id] = $result;
    }

    /**
     * Inhalt, Titel usw. der Seite ändern. Eine gesperrte Seite ({@see TextPage::isLocked()})
     * darf niemand bearbeiten — auch nicht, wer sie entsperren dürfte: erst entsperren.
     * $ignoreLock für Dinge, die die Sperre nicht betrifft (Unterseiten anlegen,
     * verschieben, Sichtbarkeit).
     */
    public function canEditPage(TextPage|int $page, bool $ignoreLock = false): bool
    {
        if (!$this->canEditType($this->typeOf($page)) || !$this->canView($page)) {
            return false;
        }
        return $ignoreLock || !$this->isLocked($page);
    }

    public function isLocked(TextPage|int $page): bool
    {
        if ($page instanceof TextPage) {
            return $page->isLocked();
        }
        $this->load();
        $lock = $this->locks[$page] ?? null;
        return $lock !== null && TextPage::lockActive($lock[0], $lock[1]);
    }

    /** Eine neue Sperre setzen: wer bearbeiten darf (die Sperre selbst ignoriert) */
    public function canLock(TextPage $page): bool
    {
        return $this->canEditPage($page, true) || ($this->canManageLocks && $this->canView($page));
    }

    /**
     * Eine bestehende (laufende oder geplante) Sperre ändern oder aufheben: der
     * Ersteller der Seite oder wer NOTES_LOCK hat. Ohne Sperre wie canLock().
     */
    public function canManageLock(TextPage $page): bool
    {
        if (!$this->canView($page)) {
            return false;
        }
        if (!$page->hasLock()) {
            return $this->canLock($page);
        }
        return $this->canManageLocks || (int) $page->CreatedByID === (int) $this->member->ID;
    }

    /**
     * Sichtbarkeit setzen: nur Bearbeiter, die die Seite sehen. Wer kein Admin
     * ist, muss danach selbst noch Zugriff haben (sonst sperrt man sich aus).
     */
    public function canRestrictTo(array $roleIDs): bool
    {
        return $this->isAdmin || !$roleIDs || (bool) array_intersect($roleIDs, $this->roleIDs);
    }

    /**
     * Alle sichtbaren Seiten-IDs einer Liste.
     * @param int[] $ids
     * @return int[]
     */
    public function filterVisible(array $ids): array
    {
        return array_values(array_filter($ids, fn ($id) => $this->canView((int) $id)));
    }

    /** IDs der Seite und aller Unterseiten (beliebig tief) */
    public function subtreeIDs(int $pageID): array
    {
        $this->load();
        $children = [];
        foreach ($this->parents as $id => $parent) {
            $children[$parent][] = $id;
        }
        $result = [];
        $queue = [$pageID];
        while ($queue) {
            $id = array_shift($queue);
            if (isset($result[$id])) {
                continue;
            }
            $result[$id] = true;
            foreach ($children[$id] ?? [] as $child) {
                $queue[] = $child;
            }
        }
        return array_keys($result);
    }

    /** Ob $candidate die Seite selbst oder eine ihrer Unterseiten ist (gegen Zyklen beim Verschieben) */
    public function isInSubtree(int $pageID, int $candidate): bool
    {
        return in_array($candidate, $this->subtreeIDs($pageID), true);
    }
}
