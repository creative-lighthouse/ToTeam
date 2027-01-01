<?php

namespace App\Extensions;

use App\Text\TextAccess;
use App\Tasks\Task;
use App\Teams\Department;
use SilverStripe\Assets\Image;
use App\HumanResources\Allergy;
use SilverStripe\Core\Extension;
use App\SuggestionBox\Suggestion;
use SilverStripe\Forms\FieldList;
use App\Calendar\Absence;
use App\Calendar\AppointmentParticipation;
use App\Events\EventDayParticipation;
use SilverStripe\Forms\DropdownField;
use App\Teams\Organization;
use App\Teams\OrganizationMembership;
use App\Teams\OrgPermissions;
use App\Teams\TotemContext;

/**
 * Class \App\Extensions\MemberExtension
 *
 * @property \SilverStripe\Security\Member|\App\Extensions\MemberExtension $owner
 * @property ?string $Joindate
 * @property ?string $Username
 * @property ?string $NameVisibility
 * @property ?string $FoodPreference
 * @property ?string $DateOfBirth
 * @property ?string $Hash
 * @property bool $PasswordSet
 * @property bool $NotifyEvents
 * @property bool $NotifyAnnouncements
 * @property bool $NotifyMeals
 * @property bool $NotifyApplications
 * @property bool $NotifyInventory
 * @property bool $NotifyFeedback
 * @property bool $IsGuest
 * @property int $ProfileImageID
 * @property int $GuestOrganizationID
 * @method \SilverStripe\Assets\Image ProfileImage()
 * @method \App\Teams\Organization GuestOrganization()
 * @method \SilverStripe\ORM\DataList|\App\Teams\OrganizationMembership[] OrganizationMemberships()
 * @method \SilverStripe\ORM\ManyManyList|\App\HumanResources\Allergy[] Allergies()
 */
class MemberExtension extends Extension
{
    /**
     * Punkte, die man sich in die Appbar legen kann (= Einträge des Mehr-Menüs;
     * "events" hängt am Totem "calendar"). Dashboard und Mehr stehen immer drin.
     */
    public const APP_BAR_ITEMS = [
        'announcements', 'calendar', 'events', 'food', 'links', 'tasks',
        'notes', 'marketing', 'inventory', 'feedback', 'photos', 'money',
    ];

    /** Belegung, solange jemand nichts eingestellt hat */
    public const APP_BAR_DEFAULT = ['announcements', 'notes', 'calendar'];

    /** Höchstens so viele frei gewählte Punkte (zusätzlich zu Dashboard und Mehr) */
    public const APP_BAR_MAX = 5;

    private static $db = [
        "Joindate"         => "Date",
        "Username"         => "Varchar(50)",
        "NameVisibility"   => "Enum('full,first,username','full')",
        "FoodPreference" => "Varchar(255)",
        "DateOfBirth"    => "Date",
        "Hash"           => "Varchar(255)",
        // Whether this member has deliberately set a password via
        // ProfileApiController::setPassword(). Member::Password is never
        // actually empty (SilverStripe always hashes/salts it on write, even
        // when blank), so that field alone can't tell us this.
        "PasswordSet"    => "Boolean(0)",
        "NotifyEvents"   => "Boolean(1)",
        "NotifyAnnouncements" => "Boolean(1)",
        "NotifyMeals"    => "Boolean(1)",
        "NotifyApplications" => "Boolean(1)",
        "NotifyInventory"    => "Boolean(1)",
        "NotifyFeedback"     => "Boolean(1)",
        // Gast-Mitglied: kein echter Account (keine E-Mail, kein Login), existiert nur in
        // GuestOrganization. Taucht dort wie ein Mitglied auf; andere tragen seine
        // Zu-/Absagen ein. Beim Beitritt kann eine echte Person ihn übernehmen (GuestMerger).
        "IsGuest"            => "Boolean(0)",
        // Eigene Belegung der Appbar als JSON-Liste von APP_BAR_ITEMS; leer = APP_BAR_DEFAULT.
        // Zugriff über getAppBarKeys()/setAppBarKeys() (nicht get/setAppBarConfig, das sind die Feld-Accessoren)
        "AppBarConfig"       => "Text",
    ];

    private static $defaults = [
        "NotifyEvents"       => true,
        "NotifyAnnouncements" => true,
        "NotifyMeals"        => true,
        "NotifyApplications" => true,
        "NotifyInventory"    => true,
        "NotifyFeedback"     => true,
    ];

    private static $has_one = [
        "ProfileImage" => Image::class,
        // Nur bei Gästen: die einzige Organisation, in der sie existieren
        "GuestOrganization" => Organization::class,
    ];

    private static $many_many = [
        "Allergies" => Allergy::class,
    ];

    private static $has_many = [
        "OrganizationMemberships" => OrganizationMembership::class . '.Member',
    ];

    private static $belongs_many = [
        "Tasks"       => Task::class,
        "Suggestions" => Suggestion::class,
    ];

    private static $owns = [
        'ProfileImage',
    ];

    private static $field_labels = [
        'Joindate' => 'Mitglied seit',
        'FoodPreference' => 'Essenspräferenz',
        'Allergies' => 'Allergien',
    ];

    /**
     * Update Fields
     * @return FieldList
     */
    public function updateCMSFields(FieldList $fields)
    {
        $fields->replaceField('FoodPreference', DropdownField::create('FoodPreference', 'Essenspräferenz', [
            'None' => 'Keine',
            'Vegetarian' => 'Vegetarisch',
            'Vegan' => 'Vegan',
        ]));
        return $fields;
    }

    /**
     * Event handler called before writing to the database.
     *
     * @uses DataExtension->onAfterWrite()
     */
    public function onBeforeWrite()
    {
        if (!$this->owner->Hash) {
            $this->owner->Hash = md5(uniqid(rand(), true));
        }
    }

    public function onBeforeDelete()
    {
        $id = $this->owner->ID;

        foreach (Absence::get()->filter('MemberID', $id) as $absence) {
            $absence->Organisations()->removeAll();
            $absence->delete();
        }

        foreach (AppointmentParticipation::get()->filter('MemberID', $id) as $participation) {
            $participation->delete();
        }

        foreach (EventDayParticipation::get()->filter('MemberID', $id) as $participation) {
            $participation->delete();
        }

        foreach (OrganizationMembership::get()->filter('MemberID', $id) as $membership) {
            $membership->delete();
        }
    }

    public function getParticipations()
    {
        return EventDayParticipation::get()->filter('MemberID', $this->owner->ID);
    }

    public function RenderFoodPreference()
    {
        switch ($this->owner->FoodPreference) {
            case 'Vegetarian':
                return 'Vegetarisch';
            case 'Vegan':
                return 'Vegan';
            default:
                return 'Keine';
        }
    }

    public function RenderAllergies()
    {
        $allergies = $this->owner->Allergies();
        if ($allergies->count() == 0) {
            return 'Keine Allergien';
        }

        $titles = [];
        foreach ($allergies as $allergy) {
            $titles[] = $allergy->Title;
        }
        return implode(', ', $titles);
    }

    public function getGravatar($size = 200)
    {
        //Generate a Gravatar for the user
        $s = $size; //Size in pixels (max 2048)
        $d = 'identicon'; //Default replacement for missing image
        $r = 'g'; //Rating
        $img = false; //Returning full image tag
        $atts = array(); //Extra attributes to add

        $url = 'https://www.gravatar.com/avatar/';
        $url .= md5(strtolower(trim($this->owner->Email ?? '')));
        $url .= "?s=$s&d=$d&r=$r";
        if ($img) {
            $url = '<img src="' . $url . '"';
            foreach ($atts as $key => $val) {
                $url .= ' ' . $key . '="' . $val . '"';
            }
            $url .= ' />';
        }
        return $url;
    }

    public function RenderName()
    {
        return $this->owner->FirstName;
    }

    public function getDisplayName(): string
    {
        $visibility = $this->owner->NameVisibility ?: 'full';
        return match ($visibility) {
            'first'    => $this->owner->FirstName ?? '',
            'username' => $this->owner->Username ?: ($this->owner->FirstName ?? ''),
            default    => trim(($this->owner->FirstName ?? '') . ' ' . ($this->owner->Surname ?? '')),
        };
    }

    public function RenderProfileImage()
    {
        if ($this->owner->ProfileImageID && $this->owner->ProfileImage()->exists()) {
            return $this->owner->ProfileImage()->Fill(180, 180)->getURL();
        }
        return $this->getGravatar(180);
    }

    public function getTodaysParticipations()
    {
        $today = date('Y-m-d');
        return $this->getParticipations()->filter('Parent.Date', $today)->filterAny('Type', ['Accept', 'Maybe']);
    }

    public function getMembershipInOrg(Organization $org): ?OrganizationMembership
    {
        return OrganizationMembership::get()->filter([
            'MemberID'       => $this->owner->ID,
            'OrganizationID' => $org->ID,
        ])->first();
    }

    public function getRoleInOrg(Organization $org): ?string
    {
        return $this->getMembershipInOrg($org)?->Role;
    }

    /**
     * Ob der Nutzer in dieser Organisation eine Rolle mit der angegebenen granularen
     * Berechtigung (App\Teams\OrgPermissions) hat. ORG_ADMIN wirkt dabei als Wildcard.
     */
    public function hasOrgPermission(Organization $org, string $code): bool
    {
        if (!TotemContext::allows($this->owner, (int) $org->ID)) {
            return false;
        }
        $membership = $this->getMembershipInOrg($org);
        if (!$membership || $membership->Role !== 'member') {
            return false;
        }

        foreach ($membership->Roles() as $role) {
            if ($role->hasPermission($code)) {
                return true;
            }
        }
        return false;
    }

    public function isAdminOfOrg(Organization $org): bool
    {
        return $this->hasOrgPermission($org, OrgPermissions::ORG_ADMIN);
    }

    /**
     * Alle Berechtigungs-Codes, die der Nutzer in dieser Organisation effektiv hat
     * (Vereinigung aller zugewiesenen Rollen). Bei ORG_ADMIN werden alle Codes
     * zurückgegeben, da ORG_ADMIN als Wildcard wirkt. Fürs Frontend gedacht, damit
     * dort einfache `Permissions.includes('CODE')`-Prüfungen möglich sind.
     * @return string[]
     */
    public function getOrgPermissionCodes(Organization $org): array
    {
        if (!TotemContext::allows($this->owner, (int) $org->ID)) {
            return [];
        }
        $membership = $this->getMembershipInOrg($org);
        if (!$membership || $membership->Role !== 'member') {
            return [];
        }

        $codes = [];
        foreach ($membership->Roles() as $role) {
            if ($role->hasPermission(OrgPermissions::ORG_ADMIN)) {
                return OrgPermissions::allCodes();
            }
            $codes = [...$codes, ...$role->getPermissionCodes()];
        }
        return array_values(array_unique($codes));
    }

    public function isActiveMemberOfOrg(Organization $org): bool
    {
        return $this->getMembershipInOrg($org)?->Role === 'member'
            && TotemContext::allows($this->owner, (int) $org->ID);
    }

    /**
     * Organisationen, in denen die Person Mitglied ist — während einer API-Anfrage
     * nur die, in denen sie das Totem des Controllers hat ({@see TotemContext}).
     */
    public function getOrganizationIDs(): array
    {
        $ids = $this->allOrganizationIDs();
        return TotemContext::current() === null
            ? $ids
            : array_values(array_filter($ids, fn ($id) => TotemContext::allows($this->owner, (int) $id)));
    }

    /** Alle Organisationen mit aktiver Mitgliedschaft, unabhängig vom Totem */
    public function allOrganizationIDs(): array
    {
        return OrganizationMembership::get()
            ->filter([
                'MemberID' => $this->owner->ID,
                'Role'     => 'member',
            ])
            ->column('OrganizationID');
    }

    /**
     * Ob die Person dieses Totem in der Organisation nutzen darf: eingeschaltet für
     * die Organisation (Geld immer) und nicht von allen ihren Rollen ausgeblendet.
     */
    public function hasTotemInOrg(Organization $org, string $key): bool
    {
        if ($key !== 'money' && !($org->getEnabledTotems()[$key] ?? true)) {
            return false;
        }
        return !in_array($key, $this->hiddenTotemsInOrg($org), true);
    }

    /**
     * Gewählte Punkte der Appbar in ihrer Reihenfolge (ohne Dashboard und Mehr)
     *
     * @return string[]
     */
    public function getAppBarKeys(): array
    {
        $raw = $this->owner->AppBarConfig;
        if ($raw === null || $raw === '') {
            return self::APP_BAR_DEFAULT;
        }
        $keys = json_decode($raw, true);
        return is_array($keys) ? self::cleanAppBarKeys($keys) : self::APP_BAR_DEFAULT;
    }

    /** @param mixed $keys Liste aus der API; null setzt auf die Standardbelegung zurück */
    public function setAppBarKeys($keys): void
    {
        $this->owner->AppBarConfig = $keys === null
            ? null
            : json_encode(self::cleanAppBarKeys(is_array($keys) ? $keys : []));
    }

    /**
     * Nur bekannte Punkte, jeder einmal, höchstens APP_BAR_MAX
     *
     * @return string[]
     */
    public static function cleanAppBarKeys(array $keys): array
    {
        $clean = [];
        foreach ($keys as $key) {
            if (is_string($key) && in_array($key, self::APP_BAR_ITEMS, true) && !in_array($key, $clean, true)) {
                $clean[] = $key;
            }
        }
        return array_slice($clean, 0, self::APP_BAR_MAX);
    }

    /**
     * Returns which Totems (feature modules) should be visible to this member,
     * i.e. enabled in at least one of the organizations they are an active member of.
     * Members without any organization see every Totem, since no org has restricted anything yet.
     *
     * @return array<string, bool>
     */
    public function getEnabledTotems(): array
    {
        $organizationIDs = $this->allOrganizationIDs();

        if (empty($organizationIDs)) {
            return array_fill_keys(array_keys(Organization::config()->get('totem_fields')), true);
        }

        $enabled = [];
        foreach (Organization::get()->filter('ID', $organizationIDs) as $organization) {
            $hidden = $this->hiddenTotemsInOrg($organization);
            // "money" gibt es nur je Rolle, auf Organisationsebene ist es immer an
            foreach ($organization->getEnabledTotems() + ['money' => true] as $totemKey => $isEnabled) {
                $isEnabled = $isEnabled && !in_array($totemKey, $hidden, true);
                // Notizen-Totem: nur mit mindestens einem Recht für einen Seitentyp
                if ($totemKey === 'notes' && $isEnabled) {
                    $isEnabled = TextAccess::groupsOf($this->owner, $organization)[0] !== [];
                }
                $enabled[$totemKey] = ($enabled[$totemKey] ?? false) || $isEnabled;
            }
        }

        return $enabled;
    }

    /**
     * Totems, die die Rollen dieses Mitglieds in der Organisation ausblenden: nur die,
     * die ALLE seine Rollen ausblenden (wie bei Rechten genügt eine Rolle, die es erlaubt).
     * Ohne Rolle und für Administratoren ist nichts ausgeblendet.
     *
     * @return string[]
     */
    private function hiddenTotemsInOrg(Organization $organization): array
    {
        $membership = $this->owner->getMembershipInOrg($organization);
        $roles = $membership ? $membership->Roles() : null;
        if (!$roles || !$roles->exists()) {
            return [];
        }
        $hidden = null;
        foreach ($roles as $role) {
            if ($role->hasPermission(OrgPermissions::ORG_ADMIN)) {
                return [];
            }
            $hidden = $hidden === null ? $role->getHiddenTotemKeys() : array_values(array_intersect($hidden, $role->getHiddenTotemKeys()));
        }
        return $hidden ?? [];
    }
}
