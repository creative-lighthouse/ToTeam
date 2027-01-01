<?php

namespace App\Teams;

use Override;
use SilverStripe\Forms\CheckboxSetField;
use SilverStripe\ORM\DataObject;

/**
 * Class \App\Teams\OrgRole
 *
 * Eine von einer Organisation selbst definierte Rolle (z.B. "Kassenwart"),
 * der granulare Berechtigungen aus App\Teams\OrgPermissions zugewiesen werden.
 * Mitgliedschaften (OrganizationMembership) können mehrere Rollen gleichzeitig haben.
 *
 * @property ?string $Title
 * @property ?string $Permissions
 * @property int $SortOrder
 * @property int $OrganizationID
 * @method \App\Teams\Organization Organization()
 * @method \SilverStripe\ORM\ManyManyList|\App\Teams\OrganizationMembership[] Memberships()
 * @mixin \SilverStripe\Assets\AssetControlExtension
 * @mixin \SilverStripe\Assets\Shortcodes\FileLinkTracking
 * @mixin \SilverStripe\CMS\Model\SiteTreeLinkTracking
 * @mixin \SilverStripe\Versioned\RecursivePublishable
 * @mixin \SilverStripe\Versioned\VersionedStateExtension
 */
class OrgRole extends DataObject
{
    private static $db = [
        "Title" => "Varchar(255)",
        "Permissions" => "Text",
        // Totems, die diese Rolle NICHT sieht (JSON-Liste von Schlüsseln aus OrgPermissions::TOTEMS).
        // Leer = alle; so sind auch neue Totems automatisch an.
        "HiddenTotems" => "Text",
        "SortOrder" => "Int",
    ];

    private static $has_one = [
        "Organization" => Organization::class,
    ];

    private static $belongs_many_many = [
        "Memberships" => OrganizationMembership::class . '.Roles',
    ];

    private static $field_labels = [
        "Title" => "Titel",
        "Organization" => "Organisation",
    ];

    private static $summary_fields = [
        "Title" => "Titel",
        "Organization.Title" => "Organisation",
    ];

    private static $default_sort = 'SortOrder ASC';

    private static $table_name = 'OrgRole';
    private static $singular_name = "Rolle";
    private static $plural_name = "Rollen";

    #[Override]
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();
        $fields->removeByName('SortOrder');
        $fields->removeByName('Permissions');

        // Checkbox je Berechtigung, gruppiert nach Kategorie über das Label.
        // Bindet direkt an das $db-Feld "Permissions": MultiSelectField::saveInto()
        // JSON-kodiert die Auswahl automatisch in dasselbe Format, das
        // getPermissionCodes()/setPermissionCodes() erwarten.
        $source = [];
        foreach (OrgPermissions::categories() as $category => $permissions) {
            foreach ($permissions as $code => $label) {
                $source[$code] = "{$category}: {$label}";
            }
        }

        $fields->addFieldToTab(
            'Root.Main',
            CheckboxSetField::create('Permissions', 'Berechtigungen', $source)
        );

        return $fields;
    }

    /**
     * @return string[]
     */
    public function getPermissionCodes(): array
    {
        if (!$this->Permissions) {
            return [];
        }
        $decoded = json_decode($this->Permissions, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Abgeschaffte Codes, die beim dev/build aus allen Rollen entfernt werden.
     * (Nicht die veralteten Codes, die eine Migration noch umwandelt, z. B. NOTES_EDIT.)
     */
    private const RETIRED_CODES = [
        'ROOMS_VIEW', // wurde nie geprüft: Räume sehen alle Mitglieder
    ];

    public function requireDefaultRecords()
    {
        parent::requireDefaultRecords();
        if ($roles = \App\Calendar\PollFinalizePermissionMigration::run()) {
            \SilverStripe\ORM\DB::alteration_message(sprintf('Terminfindung: %d Rollen dürfen weiterhin Termine festlegen', $roles), 'created');
        }
        if ($roles = self::removeRetiredCodes()) {
            \SilverStripe\ORM\DB::alteration_message(sprintf('Rollen: abgeschaffte Berechtigungen aus %d Rollen entfernt', $roles), 'changed');
        }
    }

    /** @return int Anzahl geänderter Rollen */
    public static function removeRetiredCodes(): int
    {
        $changed = 0;
        foreach (self::RETIRED_CODES as $code) {
            foreach (self::get()->filter('Permissions:PartialMatch', '"' . $code . '"') as $role) {
                $codes = array_values(array_diff($role->getPermissionCodes(), self::RETIRED_CODES));
                // Direkt schreiben: setPermissionCodes() würde auch noch zu migrierende Altcodes verwerfen
                $role->Permissions = json_encode($codes);
                $role->write();
                $changed++;
            }
        }
        return $changed;
    }

    /**
     * @param string[] $codes
     */
    public function setPermissionCodes(array $codes): void
    {
        $valid = array_intersect($codes, OrgPermissions::allCodes());
        $this->Permissions = json_encode(array_values(array_unique($valid)));
    }

    /** @return string[] Schlüssel der Totems, die diese Rolle ausblendet */
    public function getHiddenTotemKeys(): array
    {
        $decoded = $this->HiddenTotems ? json_decode($this->HiddenTotems, true) : [];
        return is_array($decoded) ? array_values(array_intersect($decoded, array_keys(OrgPermissions::TOTEMS))) : [];
    }

    /** @param string[] $keys */
    public function setHiddenTotemKeys(array $keys): void
    {
        $valid = array_values(array_unique(array_intersect($keys, array_keys(OrgPermissions::TOTEMS))));
        $this->HiddenTotems = $valid ? json_encode($valid) : null;
    }

    public function hasPermission(string $code): bool
    {
        $codes = $this->getPermissionCodes();
        return in_array(OrgPermissions::ORG_ADMIN, $codes, true) || in_array($code, $codes, true);
    }
}
