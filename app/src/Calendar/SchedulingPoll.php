<?php

namespace App\Calendar;

use App\Notifications\PendingNotificationJob;
use App\Teams\Organization;
use Override;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\PermissionProvider;

/**
 * Class \App\Calendar\SchedulingPoll
 *
 * @property ?string $Title
 * @property ?string $Description
 * @property ?string $Location
 * @property ?string $Status
 * @property ?string $DecidedAt
 * @property int $FinalAppointmentID
 * @property int $FinalOptionID
 * @property int $DecidedByID
 * @method \App\Calendar\Appointment FinalAppointment()
 * @method \App\Calendar\SchedulingPollOption FinalOption()
 * @method \SilverStripe\Security\Member DecidedBy()
 * @method \SilverStripe\ORM\DataList|\App\Calendar\SchedulingPollOption[] Options()
 * @method \SilverStripe\ORM\ManyManyList|\App\Teams\Organization[] Organisations()
 * @method \SilverStripe\ORM\ManyManyList|\SilverStripe\Security\Member[] InvitedMembers()
 * @mixin \SilverStripe\Assets\AssetControlExtension
 * @mixin \SilverStripe\Assets\Shortcodes\FileLinkTracking
 * @mixin \SilverStripe\CMS\Model\SiteTreeLinkTracking
 * @mixin \SilverStripe\Versioned\RecursivePublishable
 * @mixin \SilverStripe\Versioned\VersionedStateExtension
 */
class SchedulingPoll extends DataObject implements PermissionProvider
{
    private static $db = [
        "Title" => "Varchar",
        "Description" => "Text",
        "Location" => "Varchar(511)",
        "Status" => "Enum('Open,Decided','Open')",
        "DecidedAt" => "Datetime",
    ];

    // Festgelegt (Status Decided): die Terminfindung bleibt samt Stimmen erhalten,
    // damit sie sich wieder zurückverwandeln lässt (SchedulingPollApiController::reopen)
    private static $has_one = [
        'FinalAppointment' => Appointment::class,
        'FinalOption' => SchedulingPollOption::class,
        'DecidedBy' => Member::class,
    ];

    private static $many_many = [
        'Organisations' => Organization::class,
        'InvitedMembers' => Member::class,
    ];

    private static $has_many = [
        'Options' => SchedulingPollOption::class,
    ];

    private static $owns = [
        'Options',
    ];

    private static $field_labels = [
        "Title" => "Titel",
        "Description" => "Beschreibung",
        "Location" => "Ort",
        "Status" => "Status",
        "Options" => "Terminoptionen",
    ];

    private static $summary_fields = [
        "Title" => "Titel",
        "Status" => "Status",
    ];

    private static $table_name = 'SchedulingPoll';
    private static $singular_name = "Terminfindung";
    private static $plural_name = "Terminfindungen";

    /**
     * Termin-ID → ID der festgelegten Terminfindung, aus der er entstanden ist
     * (eine Abfrage für eine ganze Terminliste).
     *
     * @param int[] $appointmentIDs
     * @return array<int, int>
     */
    public static function sourcePollIDs(array $appointmentIDs): array
    {
        $appointmentIDs = array_values(array_filter(array_map('intval', $appointmentIDs)));
        if (!$appointmentIDs) {
            return [];
        }
        $map = [];
        $polls = self::get()->filter(['Status' => 'Decided', 'FinalAppointmentID' => $appointmentIDs]);
        foreach ($polls as $poll) {
            $map[(int) $poll->FinalAppointmentID] = (int) $poll->ID;
        }
        return $map;
    }

    /** Löscht die Terminfindung samt Optionen, Stimmen und Verknüpfungen */
    public function deleteWithOptions(): void
    {
        foreach ($this->Options() as $option) {
            $option->OptionParticipations()->removeAll();
            $option->delete();
        }
        $this->Organisations()->removeAll();
        $this->InvitedMembers()->removeAll();
        $this->delete();
    }

    #[Override]
    public function onAfterWrite()
    {
        parent::onAfterWrite();

        $changedFields = $this->getChangedFields(false, 1);
        $isNew = isset($changedFields['ID']) && empty($changedFields['ID']['before']);

        if ($isNew) {
            PendingNotificationJob::create([
                'SourceClass' => self::class,
                'SourceID'    => $this->ID,
                'EventType'   => 'poll_created',
            ])->write();
        }
    }

    public function getLink()
    {
        return "/app/calendar?pollID=" . $this->ID;
    }

    public function providePermissions()
    {
        return [
            'CREATE_SCHEDULINGPOLLS' => [
                'name' => 'Terminfindungen erstellen',
                'category' => 'Termine',
                'help' => 'Erlaubt das Erstellen von Terminfindungen'
            ],
            'EDIT_SCHEDULINGPOLLS' => [
                'name' => 'Terminfindungen bearbeiten',
                'category' => 'Termine',
                'help' => 'Erlaubt das Bearbeiten von Terminfindungen'
            ],
            'VIEW_SCHEDULINGPOLLS' => [
                'name' => 'Terminfindungen ansehen',
                'category' => 'Termine',
                'help' => 'Erlaubt das Ansehen von Terminfindungen'
            ],
            'DELETE_SCHEDULINGPOLLS' => [
                'name' => 'Terminfindungen löschen',
                'category' => 'Termine',
                'help' => 'Erlaubt das Löschen von Terminfindungen'
            ],
        ];
    }

    public function canCreate($member = null, $context = [])
    {
        return Permission::check('CREATE_SCHEDULINGPOLLS', 'any', $member);
    }

    public function canEdit($member = null, $context = [])
    {
        return Permission::check('EDIT_SCHEDULINGPOLLS', 'any', $member);
    }

    public function canDelete($member = null, $context = [])
    {
        return Permission::check('DELETE_SCHEDULINGPOLLS', 'any', $member);
    }

    public function canView($member = null, $context = [])
    {
        return Permission::check('VIEW_SCHEDULINGPOLLS', 'any', $member);
    }
}
