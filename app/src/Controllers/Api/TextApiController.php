<?php

namespace App\Controllers\Api;

use App\Controllers\ApiController;
use App\Photos\PhotoStorageConfig;
use App\Teams\Organization;
use App\Teams\OrgPermissions;
use App\Teams\OrgRole;
use App\Text\TextAccess;
use App\Text\TextAudio;
use App\Text\TextContent;
use App\Text\TextImage;
use App\Text\TextPage;
use App\Text\TextPageVersion;
use App\Text\TextProtocolAttendee;
use App\Text\TextProtocol;
use App\Text\TextCollab;
use App\Text\TextPageFavorite;
use App\Text\TextComment;
use App\Text\TextPageActivity;
use App\Text\TextCommentLike;
use App\Text\Types\NotebookType;
use App\Text\Types\PlanType;
use App\Text\TextPlanPages;
use App\Maps\Map;
use App\Teams\OrgEvent;
use App\Text\Export\TextExporter;
use App\Text\Import\TextImporter;
use App\Calendar\Appointment;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\ORM\DB;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Security\Member;

/**
 * API des Notizen-Totems (`api/v1/notes`): Seitenbaum pro Organisation, Seiten
 * lesen/anlegen/bearbeiten/verschieben, Sichtbarkeit, Papierkorb, Versionen,
 * Suche und Bilder. Rechte: {@see TextAccess} (Mitglied + Totem aktiv +
 * Sichtbarkeit; ansehen/bearbeiten je Seitentyp, siehe OrgPermissions::NOTES_GROUPS).
 */
class TextApiController extends ApiController
{
    private static $url_segment = 'api/v1/notes';
    private static $totem = 'notes';

    /** Seitentypen mit Fließtext-Editor — nur dort lassen sich Textstellen kommentieren */
    private const COMMENT_TYPES = ['document', 'script', 'notebook'];

    /**
     * Auf oberster Ebene stehen nur Notizbücher; alle anderen Seiten gehören in
     * eins. Ältere Seiten ohne Notizbuch bleiben, wo sie sind (der Baum zeigt sie
     * unter "Legacy"), es kommen nur keine neuen dazu.
     */
    private const ROOT_ERROR = 'Seiten gehören in ein Notizbuch. Wähle ein Notizbuch oder lege zuerst eins an.';

    private static $allowed_actions = [
        'index',
        'page',
        'lock',
        'unlock',
        'comments',
        'commentStore',
        'commentUpdate',
        'commentRemove',
        'commentLike',
        'status',
        'store',
        'update',
        'move',
        'convert',
        'favorite',
        'home',
        'pageEvents',
        'eventNotebooks',
        'export',
        'import',
        'visibility',
        'remove',
        'trash',
        'restore',
        'purge',
        'versions',
        'version',
        'restoreVersion',
        'search',
        'image',
        'images',
        'audio',
        'protocolAppointments',
        'protocol',
        'protocolSync',
        'protocolAttendee',
        'appointmentProtocols',
        'appointmentProtocol',
        'close',
        'reopen',
        'archive',
        'pageForMap',
    ];

    protected function getDefaultAction()
    {
        return 'index';
    }

    // ── Hilfen ──────────────────────────────────────────────────────────

    /** Organisationen des Mitglieds mit aktivem Notizen-Totem */
    private function textOrganizations(Member $member): array
    {
        $orgs = [];
        foreach ($member->getOrganizationIDs() as $orgID) {
            $access = TextAccess::for($member, (int) $orgID);
            if ($access && $access->isMember) {
                $orgs[] = $access;
            }
        }
        usort($orgs, fn ($a, $b) => strnatcasecmp($a->org->Title, $b->org->Title));
        return $orgs;
    }

    private function formatOrg(TextAccess $access): array
    {
        return [
            'ID'             => (int) $access->org->ID,
            'Title'          => $access->org->Title,
            'LogoURL'        => $access->org->RenderLogo(40),
            'CanEdit'        => $access->canEdit,
            // Seitentypen, die man hier anlegen darf
            'CreatableTypes' => array_values(array_filter(array_keys(TextPage::pageTypes()), fn ($t) => $access->canEditType($t))),
            'CanManageRoles' => $access->canManageRoles,
            'IsAdmin'        => $access->isAdmin,
            // Bunny-Speicher für Bilder (PhotoStorageConfig) einrichten
            'CanManageStorage' => $access->isMember && $access->member->hasOrgPermission($access->org, OrgPermissions::ORG_MANAGE_SETTINGS),
            'HasStorage'     => (bool) PhotoStorageConfig::forOrganization((int) $access->org->ID)?->isComplete(),
        ];
    }

    /**
     * Seite per ID (oder ?hash=) laden und Zugriff prüfen.
     * @return array{0: ?TextPage, 1: ?TextAccess, 2: ?HTTPResponse}
     */
    private function loadPage(HTTPRequest $request, Member $member, bool $allowTrashed = false): array
    {
        $hash = (string) $request->getVar('hash');
        $id = (int) $request->param('ID');
        $page = $hash !== ''
            ? TextPage::get()->filter('Hash', $hash)->first()
            : ($id ? TextPage::get()->byID($id) : null);
        if (!$page) {
            return [null, null, $this->errorResponse('Seite nicht gefunden', 404)];
        }
        $access = TextAccess::for($member, (int) $page->OrganizationID);
        if (!$access || !$access->canView($page)) {
            // Nicht verraten, dass es die Seite gibt
            return [null, null, $this->errorResponse('Seite nicht gefunden', 404)];
        }
        if ($page->isTrashed() && !$allowTrashed) {
            return [null, null, $this->errorResponse('Die Seite liegt im Papierkorb', 410)];
        }
        return [$page, $access, null];
    }

    /** "Probe – 12.03.2026" für den Verlauf (Titel und Datum zum Zeitpunkt der Änderung) */
    private function appointmentLabel(?Appointment $appointment): string
    {
        if (!$appointment || !$appointment->exists()) {
            return '';
        }
        $date = $appointment->DateStart ? date('d.m.Y', strtotime((string) $appointment->DateStart)) : '';
        return trim($appointment->Title . ($date ? ' – ' . $date : ''));
    }

    /** Antwort, wenn bearbeiten nicht erlaubt ist — gesperrte Seiten mit eigenem Hinweis (423) */
    private function editDenied(TextPage $page, TextAccess $access): HTTPResponse
    {
        if ($access->canEditPage($page, true) && $page->isLocked()) {
            return $this->errorResponse('Die Seite ist gesperrt und lässt sich nicht bearbeiten.', 423);
        }
        return $this->errorResponse('Keine Berechtigung', 403);
    }

    private function writePage(TextPage $page): ?string
    {
        try {
            $page->write();
            return null;
        } catch (ValidationException $e) {
            $messages = array_map(fn ($m) => $m['message'], $e->getResult()->getMessages());
            return implode(' ', $messages) ?: 'Ungültige Eingabe';
        }
    }

    private function formatMember(?Member $member): ?array
    {
        return $member && $member->exists() ? [
            'ID'     => (int) $member->ID,
            'Name'   => $member->getDisplayName(),
            'Avatar' => $member->RenderProfileImage(),
        ] : null;
    }

    /** Sichtbare, nicht gelöschte Seiten einer Organisation (für den Baum) */
    private function treeFor(TextAccess $access): array
    {
        $pages = [];
        $placeholders = [];
        $parents = [];
        foreach (TextPage::live()->filter('OrganizationID', $access->org->ID) as $page) {
            // Geschlossene Notizbücher samt Inhalt stehen nur im Archiv
            if ($access->isArchived((int) $page->ID)) {
                continue;
            }
            $parents[(int) $page->ID] = (int) $page->ParentID;
            if ($access->canView($page)) {
                $pages[] = $page->toTreeApi($access);
            } elseif ($access->isPlaceholder($page)) {
                // Typ nicht sichtbar: nur als Platzhalter, wenn darunter Sichtbares liegt
                $placeholders[(int) $page->ID] = ['Hidden' => true] + $page->toTreeApi($access);
            }
        }
        if ($placeholders) {
            $needed = [];
            foreach ($pages as $entry) {
                $seen = [];
                for ($id = $entry['ParentID']; $id && !isset($seen[$id]); $id = $parents[$id] ?? 0) {
                    $seen[$id] = true;
                    if (isset($placeholders[$id])) {
                        $needed[$id] = true;
                    }
                }
            }
            foreach (array_keys($needed) as $id) {
                $pages[] = $placeholders[$id];
            }
            usort($pages, fn ($a, $b) => [$a['SortOrder'], $a['ID']] <=> [$b['SortOrder'], $b['ID']]);
        }
        // Seiten, deren Eltern unsichtbar/gelöscht sind, gibt es nicht im Baum:
        // ihre Eltern sind entweder ebenfalls unsichtbar (Vererbung) oder im Papierkorb
        // (dann liegen sie mit im Papierkorb). Sicherheitshalber auf Wurzel hängen.
        $ids = array_flip(array_column($pages, 'ID'));
        foreach ($pages as &$entry) {
            if ($entry['ParentID'] && !isset($ids[$entry['ParentID']])) {
                $entry['ParentID'] = 0;
            }
        }
        return $pages;
    }

    private function formatPage(TextPage $page, TextAccess $access): array
    {
        $org = $page->Organization();
        $breadcrumbs = [];
        foreach ($page->ancestors() as $ancestor) {
            $breadcrumbs[] = [
                'ID'    => (int) $ancestor->ID,
                'Hash'  => $ancestor->Hash,
                'Title' => $ancestor->Title,
                'Icon'  => $ancestor->Icon,
            ];
        }
        $children = [];
        foreach (TextPage::live()->filter('ParentID', $page->ID) as $child) {
            if ($access->canView($child)) {
                $children[] = $child->toTreeApi($access);
            }
        }
        $doc = $page->contentDoc();
        $linked = TextContent::collectIds($doc, 'pageId');
        $links = [];
        if ($linked) {
            foreach (TextPage::get()->filter(['ID' => $linked, 'OrganizationID' => $page->OrganizationID]) as $target) {
                // Unsichtbare oder gelöschte Ziele zeigt das Frontend als "nicht verfügbar"
                $links[(string) $target->ID] = $access->canView($target) && !$target->isTrashed()
                    ? ['Hash' => $target->Hash, 'Title' => $target->Title, 'Icon' => $target->Icon]
                    : null;
            }
        }

        $editable = $access->canEditPage($page) && !$page->isTrashed();

        return [
            'ID'                   => (int) $page->ID,
            'Hash'                 => $page->Hash,
            'Title'                => $page->Title,
            'Icon'                 => $page->Icon,
            'Type'                 => $page->Type,
            'ParentID'             => (int) $page->ParentID,
            'Version'              => (int) $page->Version,
            'Content'              => $doc,
            'Created'              => $page->Created,
            'LastEdited'           => $page->LastEdited,
            'CreatedBy'            => $this->formatMember($page->CreatedBy()),
            'LastEditedBy'         => $this->formatMember($page->LastEditedBy()),
            'Organization'         => [
                'ID'      => (int) $org->ID,
                'Title'   => $org->Title,
                'LogoURL' => $org->RenderLogo(40),
            ],
            'Breadcrumbs'          => $breadcrumbs,
            'Children'             => $children,
            'Links'                => (object) $links,
            'Images'               => (object) TextImage::urlsForPage($page),
            'Audio'                => (object) TextAudio::urlsForPage($page),
            'VisibleForRoleIDs'    => array_map('intval', $page->VisibleForRoles()->column('ID')),
            'RestrictedByAncestor' => $page->ParentID ? $access->isRestrictedInPath((int) $page->ParentID) : false,
            'Trashed'              => $page->isTrashed(),
            'ExportFormats'        => TextExporter::formatsFor($page),
            'IsFavorite'           => TextPageFavorite::get()->filter(['PageID' => $page->ID, 'MemberID' => $access->member->ID])->exists(),
            // Echtzeit (Hocuspocus): null, wenn nicht eingerichtet
            'Collab'               => TextCollab::apiInfo($page, $access->member),
            'CanEdit'              => $editable,
            'CanDelete'            => $editable,
            // Sperre: null ohne; CanEditUnlocked = dürfte bearbeiten, wenn nicht gesperrt
            // (dann zeigt die Seite "Bearbeiten" ausgegraut statt gar nicht)
            'Lock'                 => $page->lockApi($access),
            'CanLock'              => !$page->isTrashed() && !$page->hasLock() && $access->canLock($page),
            'CanEditUnlocked'      => $access->canEditPage($page, true) && !$page->isTrashed(),
            // Kommentare an Textstellen (nur Seiten mit Fließtext-Editor)
            'CanComment'           => !$page->isTrashed() && in_array($page->Type, self::COMMENT_TYPES, true),
            'CommentCount'         => (int) $page->Comments()->filter('ParentID', 0)->count(),
            'TypeData'             => (object) $page->pageType()->apiData($page, $access),
            // Notizbuch-Archiv: geschlossen (selbst) bzw. liegt in einem geschlossenen Notizbuch
            'Closed'               => $page->ClosedAt ? [
                'At' => $page->ClosedAt,
                'By' => $this->formatMember($page->ClosedBy()),
            ] : null,
            'InArchive'            => $access->isArchived((int) $page->ID),
            'CanClose'             => $page->Type === 'notebook' && !$page->isTrashed() && $access->canEditPage($page, true),
        ];
    }

    // ── Baum & Seiten ───────────────────────────────────────────────────

    /**
     * GET /api/v1/notes?organization=ID — Organisationen mit Notizen-Totem und der
     * Seitenbaum der gewählten (ohne Angabe: der ersten). `roles` sind die
     * OrgRoles der Organisation (für die Sichtbarkeits-Auswahl).
     */
    public function index(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        $orgs = $this->textOrganizations($member);
        $orgID = (int) $request->getVar('organization');
        $current = null;
        foreach ($orgs as $access) {
            if (!$current || (int) $access->org->ID === $orgID) {
                $current = $access;
            }
            if ((int) $access->org->ID === $orgID) {
                break;
            }
        }

        $types = [];
        foreach (TextPage::pageTypes() as $key => $type) {
            $types[] = [
                'Key'       => $key,
                'Label'     => $type->label(),
                'Icon'      => $type->defaultIcon(),
                'Plan'      => $type instanceof PlanType,
                'CanCreate' => $current && $current->canEditType($key),
            ];
        }

        $roles = [];
        if ($current) {
            foreach (OrgRole::get()->filter('OrganizationID', $current->org->ID)->sort('SortOrder') as $role) {
                $roles[] = ['ID' => (int) $role->ID, 'Title' => $role->Title];
            }
        }

        return $this->jsonResponse([
            'organizations' => array_map(fn ($a) => $this->formatOrg($a), $orgs),
            'organization'  => $current ? (int) $current->org->ID : null,
            'favorites'     => $current ? $this->favoriteIDs($current) : [],
            'pages'         => $current ? $this->treeFor($current) : [],
            'roles'         => $roles,
            'types'         => $types,
        ]);
    }

    /** GET /api/v1/notes/page/$ID oder /page?hash=… */
    public function page(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        [$page, $access, $error] = $this->loadPage($request, $member, true);
        if ($error) {
            return $error;
        }
        return $this->jsonResponse(['page' => $this->formatPage($page, $access)]);
    }

    /**
     * GET /api/v1/notes/status/$ID — nur Version und letzte Änderung, damit offene
     * Editoren günstig merken, dass jemand anderes gespeichert hat.
     */
    public function status(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        [$page, , $error] = $this->loadPage($request, $member, true);
        if ($error) {
            return $error;
        }
        return $this->jsonResponse([
            'Version'      => (int) $page->Version,
            'LastEdited'   => $page->LastEdited,
            'LastEditedBy' => $this->formatMember($page->LastEditedBy()),
            'Trashed'      => $page->isTrashed(),
        ]);
    }

    /**
     * POST /api/v1/notes/store {OrganizationID, ParentID?, Title, Type?, Icon?, Content?}
     */
    public function store(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $body = $this->getJsonBody();
        $access = TextAccess::for($member, (int) ($body['OrganizationID'] ?? 0));
        if (!$access || !$access->canEdit) {
            return $this->errorResponse('Keine Berechtigung für diese Organisation', 403);
        }
        $parentID = (int) ($body['ParentID'] ?? 0);
        if ($parentID) {
            $parent = TextPage::get()->byID($parentID);
            if (!$parent || (int) $parent->OrganizationID !== (int) $access->org->ID || $parent->isTrashed() || !$access->canView($parent)) {
                return $this->errorResponse('Übergeordnete Seite nicht gefunden', 404);
            }
        }
        $type = (string) ($body['Type'] ?? 'document');
        if (!TextPage::typeFor($type)) {
            return $this->errorResponse('Unbekannter Seitentyp', 400);
        }
        if (!$access->canEditType($type)) {
            return $this->errorResponse('Keine Berechtigung für diesen Seitentyp', 403);
        }
        if (!$parentID && $type !== 'notebook') {
            return $this->errorResponse(self::ROOT_ERROR, 400);
        }
        if ($parentID && $type === 'notebook') {
            return $this->errorResponse('Notizbücher stehen immer auf der obersten Ebene', 400);
        }

        $page = TextPage::create([
            'OrganizationID' => $access->org->ID,
            'ParentID'       => $parentID,
            'Title'          => mb_substr(trim((string) ($body['Title'] ?? '')), 0, 255) ?: 'Neue Seite',
            'Type'           => $type,
            'Icon'           => $this->cleanIcon($body['Icon'] ?? null),
            'CreatedByID'    => $member->ID,
            'LastEditedByID' => $member->ID,
        ]);
        if ($error = $page->pageType()->applyBody($page, $body, $access)) {
            return $this->errorResponse($error, 400);
        }
        if ($error = $this->writePage($page)) {
            return $this->errorResponse($error, 400);
        }
        if (isset($body['Content'])) {
            $page->setContentDoc($body['Content']);
        } else {
            $page->refreshPlainText();
        }
        $page->write();
        $page->pageType()->afterCreate($page, $member);
        $page->snapshot($member, true);

        return $this->successResponse(['page' => $this->formatPage($page, $access)], 'Seite angelegt');
    }

    /** Lucide-Icon-Name (kebab-case, siehe utils/textIcons.js im Frontend) */
    private function cleanIcon(mixed $icon): ?string
    {
        if (!is_string($icon)) {
            return null;
        }
        $icon = trim($icon);
        return preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $icon) && strlen($icon) <= 40 ? $icon : null;
    }

    /**
     * PUT /api/v1/notes/update/$ID {Title?, Icon?, Content?, BaseVersion?, Force?, …Typfelder}
     *
     * Konfliktwarnung: Wird mit einer BaseVersion gespeichert, die nicht mehr der
     * aktuellen Version entspricht (jemand anderes hat inzwischen gespeichert),
     * antwortet die API mit 409 und dem aktuellen Stand — außer bei Force.
     */
    public function update(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'PUT') {
            return $this->errorResponse('Method not allowed', 405);
        }
        if (strlen((string) $request->getBody()) > TextContent::MAX_BYTES) {
            return $this->errorResponse('Die Seite ist zu groß', 413);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if (!$access->canEditPage($page)) {
            return $this->editDenied($page, $access);
        }

        $body = $this->getJsonBody();
        $base = isset($body['BaseVersion']) ? (int) $body['BaseVersion'] : null;
        $changesContent = array_key_exists('Title', $body) || array_key_exists('Content', $body);
        if ($changesContent && $base !== null && $base !== (int) $page->Version && empty($body['Force'])) {
            $last = $page->LastEditedBy();
            return $this->jsonResponse([
                'success'  => false,
                'conflict' => true,
                'error'    => ($last && $last->exists() ? $last->getDisplayName() : 'Jemand') . ' hat die Seite inzwischen geändert.',
                'page'     => $this->formatPage($page, $access),
            ], 409);
        }

        $before = [$page->Title, $page->Content];
        if (array_key_exists('Title', $body)) {
            $title = mb_substr(trim((string) $body['Title']), 0, 255);
            if ($title === '') {
                return $this->errorResponse('Bitte einen Titel angeben', 400);
            }
            $page->Title = $title;
        }
        if (array_key_exists('Icon', $body)) {
            $page->Icon = $this->cleanIcon($body['Icon']) ?? $page->pageType()->defaultIcon();
        }
        if (array_key_exists('Content', $body)) {
            $page->setContentDoc($body['Content']);
            // Inhalt kam am Echtzeit-Dienst vorbei: dessen Stand ist veraltet
            if ($page->Content !== $before[1]) {
                TextCollab::reset($page);
            }
        }
        if ($error = $page->pageType()->applyBody($page, $body, $access)) {
            return $this->errorResponse($error, 400);
        }

        $changed = [$page->Title, $page->Content] !== $before;
        if ($changed) {
            $page->Version = (int) $page->Version + 1;
            $page->LastEditedByID = $member->ID;
            if ($page->Title !== $before[0]) {
                $page->refreshPlainText();
            }
        }
        if ($error = $this->writePage($page)) {
            return $this->errorResponse($error, 400);
        }
        if ($changed) {
            $page->snapshot($member);
        }

        return $this->successResponse(['page' => $this->formatPage($page, $access)], 'Gespeichert');
    }

    /**
     * POST /api/v1/notes/move/$ID {ParentID, OrderedIDs} — wie im Lager: neue
     * Elternseite (0 = oberste Ebene) und die Reihenfolge der Ebene inkl. der Seite.
     */
    public function move(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if (!$access->canEditPage($page, true)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $body = $this->getJsonBody();
        $orderedIDs = array_values(array_unique(array_map('intval', (array) ($body['OrderedIDs'] ?? []))));
        if (!in_array((int) $page->ID, $orderedIDs, true)) {
            return $this->errorResponse('Ungültige Reihenfolge', 400);
        }
        $parentID = (int) ($body['ParentID'] ?? 0);
        if ($parentID) {
            $parent = TextPage::get()->byID($parentID);
            if (!$parent || (int) $parent->OrganizationID !== (int) $page->OrganizationID || $parent->isTrashed() || !$access->canEditPage($parent, true)) {
                return $this->errorResponse('Ziel nicht gefunden', 404);
            }
            if ($access->isInSubtree((int) $page->ID, $parentID)) {
                return $this->errorResponse('Eine Seite kann nicht unter sich selbst verschoben werden', 400);
            }
            if ($page->Type === 'notebook') {
                return $this->errorResponse('Notizbücher stehen immer auf der obersten Ebene', 400);
            }
        } elseif ($page->Type !== 'notebook' && (int) $page->ParentID !== 0) {
            // Ältere Seiten auf oberster Ebene dürfen dort umsortiert werden, neue kommen nicht dazu
            return $this->errorResponse(self::ROOT_ERROR, 400);
        }

        $parentChanged = (int) $page->ParentID !== $parentID;
        $page->ParentID = $parentID;
        $page->keepSortOrder = true;
        $page->SortOrder = array_search((int) $page->ID, $orderedIDs, true);
        if ($error = $this->writePage($page)) {
            return $this->errorResponse($error, 400);
        }

        $siblings = TextPage::get()->filter([
            'ID'             => $orderedIDs,
            'ParentID'       => $parentID,
            'OrganizationID' => $page->OrganizationID,
        ])->exclude('ID', $page->ID);
        foreach ($siblings as $sibling) {
            $index = array_search((int) $sibling->ID, $orderedIDs, true);
            if ($index !== false && (int) $sibling->SortOrder !== $index && $access->canView($sibling)) {
                $sibling->keepSortOrder = true;
                $sibling->SortOrder = $index;
                $sibling->write();
            }
        }

        if ($parentChanged) {
            TextPageActivity::log($page, $member, 'move', $parentID ? 'nach „' . $parent->Title . '“' : 'auf die oberste Ebene');
        }

        TextAccess::reset();
        $access = TextAccess::for($member, (int) $page->OrganizationID);
        return $this->successResponse(['pages' => $this->treeFor($access)], 'Seite verschoben');
    }

    /**
     * POST /api/v1/notes/convert/$ID {Type} — Seitentyp wechseln (Dokument ⇄ Skript).
     * Was der neue Typ nicht kennt, geht verloren: beim Skript → Dokument die Rollen
     * (samt Besetzungen und Foto-Charakteren), Event-Verknüpfungen und Rollen-Angaben
     * an den Absätzen; beim Dokument → Skript Termin, Datum und Anwesenheit.
     */
    public function convert(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if (!$access->canEditPage($page)) {
            return $this->editDenied($page, $access);
        }

        $type = (string) ($this->getJsonBody()['Type'] ?? '');
        $newType = TextPage::typeFor($type);
        if (!$newType) {
            return $this->errorResponse('Unbekannter Seitentyp', 400);
        }
        // Nur Text-Seiten untereinander: Tabellen haben ein anderes Inhaltsformat
        $convertible = ['document', 'script', 'notebook'];
        if (!in_array($type, $convertible, true) || !in_array($page->Type, $convertible, true)) {
            return $this->errorResponse('Diese Seite lässt sich nicht umwandeln', 400);
        }
        if (!$access->canEditType($type)) {
            return $this->errorResponse('Keine Berechtigung für diesen Seitentyp', 403);
        }
        if ($type === 'notebook' && $page->ParentID) {
            return $this->errorResponse('Nur Seiten auf der obersten Ebene können Notizbücher werden', 400);
        }
        if ($page->Type === 'notebook' && $type !== 'notebook' && !$page->ParentID) {
            return $this->errorResponse('Ein Notizbuch bleibt ein Notizbuch: auf der obersten Ebene stehen nur Notizbücher', 400);
        }
        if ($type === $page->Type) {
            return $this->successResponse(['page' => $this->formatPage($page, $access)]);
        }

        $oldType = $page->pageType();
        if ($page->isScript()) {
            foreach ($page->ScriptRoles() as $role) {
                $role->delete(); // Besetzungen, Foto-Charaktere und Absatz-Verweise gehen mit
            }
        }
        // Event-Zuordnungen gibt es nur bei Skripten und Notizbüchern — jeweils mit eigener Bedeutung
        $page->Events()->removeAll();
        if ($type !== 'document' && ($page->AppointmentID || $page->ProtocolAttendees()->exists())) {
            TextProtocol::unlink($page);
        }

        // Standard-Icon des alten Typs gegen das des neuen tauschen, eigene Icons bleiben
        if (!$page->Icon || $page->Icon === $oldType->defaultIcon() || $page->Icon === 'notebook-pen') {
            $page->Icon = $newType->defaultIcon();
        }
        $page->Type = $type;
        // Neu bereinigen: Rollen/Regieanweisungen gibt es nur im Skript
        $page->setContentDoc($page->contentDoc());
        TextCollab::reset($page);
        $page->Version = (int) $page->Version + 1;
        $page->LastEditedByID = $member->ID;
        if ($error = $this->writePage($page)) {
            return $this->errorResponse($error, 400);
        }
        $page->snapshot($member, true);
        TextPageActivity::log($page, $member, 'convert', $oldType->label() . ' → ' . $newType->label());

        return $this->successResponse(
            ['page' => $this->formatPage($page, $access)],
            'Umgewandelt in ' . $newType->label()
        );
    }

    // ── Favoriten, Startseite, Notizbücher ──────────────────────────────

    /** Favoriten des Nutzers in der Organisation (sichtbar, nicht im Papierkorb), in seiner Reihenfolge */
    private function favoriteIDs(TextAccess $access): array
    {
        $ids = [];
        $favorites = TextPageFavorite::get()->filter([
            'MemberID'            => $access->member->ID,
            'Page.OrganizationID' => $access->org->ID,
            'Page.DeletedAt'      => null,
        ]);
        foreach ($favorites as $favorite) {
            if ($access->canView((int) $favorite->PageID)) {
                $ids[] = (int) $favorite->PageID;
            }
        }
        return $ids;
    }

    /** POST /api/v1/notes/favorite/$ID {Favorite: bool} — Stern an/aus (persönlich) */
    public function favorite(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        $existing = TextPageFavorite::get()->filter(['PageID' => $page->ID, 'MemberID' => $member->ID])->first();
        if (!empty($this->getJsonBody()['Favorite'])) {
            if (!$existing) {
                TextPageFavorite::create([
                    'PageID'    => $page->ID,
                    'MemberID'  => $member->ID,
                    'SortOrder' => TextPageFavorite::get()->filter('MemberID', $member->ID)->max('SortOrder') + 1,
                ])->write();
            }
        } elseif ($existing) {
            $existing->delete();
        }
        return $this->successResponse(['favorites' => $this->favoriteIDs($access)]);
    }

    /**
     * GET /api/v1/notes/home?organization=ID — Startseite: Notizbücher und die
     * zuletzt bearbeiteten Seiten (sichtbar, nicht im Papierkorb).
     */
    public function home(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $access = TextAccess::for($member, (int) $request->getVar('organization'));
        if (!$access || !$access->isMember) {
            return $this->errorResponse('Keine Berechtigung für diese Organisation', 403);
        }

        $card = function (TextPage $page) use ($access) {
            return $page->toTreeApi($access) + [
                'LastEdited'   => $page->LastEdited,
                'LastEditedBy' => $this->formatMember($page->LastEditedBy()),
                'Path'         => implode(' / ', array_map(fn ($p) => $p->Title, $page->ancestors())),
                'Excerpt'      => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $page->PlainText) ?? ''), 0, 160),
            ];
        };

        $recent = [];
        foreach (TextPage::live()->filter('OrganizationID', $access->org->ID)->sort('LastEdited', 'DESC')->limit(60) as $page) {
            if ($access->canView($page) && !$access->isArchived((int) $page->ID)) {
                $recent[] = $card($page);
            }
            if (count($recent) >= 12) {
                break;
            }
        }

        $notebooks = [];
        foreach (TextPage::live()->filter(['OrganizationID' => $access->org->ID, 'Type' => 'notebook', 'ClosedAt' => null]) as $page) {
            if ($access->canView($page)) {
                $notebooks[] = $card($page) + (new NotebookType())->apiData($page, $access);
            }
        }

        return $this->jsonResponse(['recent' => $recent, 'notebooks' => $notebooks]);
    }

    /** Events der Organisation zur Auswahl (neueste zuerst) */
    private function orgEvents(TextPage $page): array
    {
        return array_map(
            fn (OrgEvent $event) => NotebookType::formatEvent($event),
            OrgEvent::get()->filter('OrganizationID', $page->OrganizationID)->sort('DateStart', 'DESC')->limit(100)->toArray()
        );
    }

    /**
     * GET/PUT /api/v1/notes/pageEvents/$ID {EventIDs} — Events eines Notizbuchs
     * (GET liefert zusätzlich die wählbaren Events der Organisation).
     */
    public function pageEvents(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if ($page->Type !== 'notebook') {
            return $this->errorResponse('Nur Notizbücher lassen sich hier Events zuordnen', 400);
        }
        if ($request->httpMethod() === 'GET') {
            return $this->jsonResponse([
                'events'   => $this->orgEvents($page),
                'selected' => array_map('intval', $page->Events()->column('ID')),
            ]);
        }
        if ($request->httpMethod() !== 'PUT') {
            return $this->errorResponse('Method not allowed', 405);
        }
        if (!$access->canEditPage($page, true)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }
        $requested = array_values(array_unique(array_map('intval', (array) ($this->getJsonBody()['EventIDs'] ?? []))));
        $valid = $requested
            ? array_map('intval', OrgEvent::get()->filter(['ID' => $requested, 'OrganizationID' => $page->OrganizationID])->column('ID'))
            : [];
        if (count($valid) !== count($requested)) {
            return $this->errorResponse('Unbekanntes Event', 400);
        }
        $before = array_map('intval', $page->Events()->column('ID'));
        $page->Events()->setByIDList($valid);
        if (array_diff($before, $valid) || array_diff($valid, $before)) {
            $titles = $valid ? OrgEvent::get()->filter('ID', $valid)->sort('DateStart')->column('Title') : [];
            TextPageActivity::log($page, $member, 'events', $titles ? implode(', ', $titles) : 'keine');
        }
        return $this->successResponse(['page' => $this->formatPage($page, $access)], 'Gespeichert');
    }

    /** GET /api/v1/notes/eventNotebooks/$ID — Notizbücher eines Events (für die Event-Seite) */
    public function eventNotebooks(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $event = OrgEvent::get()->byID((int) $request->param('ID'));
        if (!$event || !$event->isInternalFor($member)) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        $access = TextAccess::for($member, (int) $event->OrganizationID);
        $notebooks = [];
        if ($access && $access->isMember) {
            foreach ($event->TextPages()->filter(['Type' => 'notebook', 'DeletedAt' => null])->sort('Title') as $page) {
                if ($access->canView($page)) {
                    $notebooks[] = $page->toTreeApi($access) + [
                        'PageCount'  => count($page->subtree(false)) - 1,
                        'LastEdited' => $page->LastEdited,
                    ];
                }
            }
        }
        return $this->jsonResponse(['notebooks' => $notebooks]);
    }

    /**
     * GET /api/v1/notes/export/$ID?format=pdf|md|json|csv|xlsx[&children=1] —
     * Seite (optional mit allen sichtbaren Unterseiten) als Datei.
     */
    public function export(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        [$page, $access, $error] = $this->loadPage($request, $member, true);
        if ($error) {
            return $error;
        }

        try {
            $file = (new TextExporter($access))->export($page, (string) $request->getVar('format'), (bool) $request->getVar('children'));
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 400);
        }

        $response = $this->getResponse();
        $response->setStatusCode(200);
        $response->addHeader('Content-Type', $file['mime']);
        $ascii = preg_replace('/[^A-Za-z0-9 ._()-]/', '_', $file['filename']);
        $response->addHeader('Content-Disposition', 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($file['filename']));
        $response->addHeader('Cache-Control', 'no-store');
        $response->setBody($file['body']);
        return $response;
    }

    /**
     * POST /api/v1/notes/import (multipart: file, OrganizationID, ParentID?) —
     * CSV, Markdown, JSON (ToTeam) oder ZIP (Docmost, Notion, Markdown-Ordner)
     * als neue Seiten unter ParentID (0 = oberste Ebene).
     */
    public function import(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $access = TextAccess::for($member, (int) $request->postVar('OrganizationID'));
        if (!$access || !$access->canEdit) {
            return $this->errorResponse('Keine Berechtigung für diese Organisation', 403);
        }
        $parentID = (int) $request->postVar('ParentID');
        if ($parentID) {
            $parent = TextPage::get()->byID($parentID);
            if (!$parent || (int) $parent->OrganizationID !== (int) $access->org->ID || $parent->isTrashed() || !$access->canEditPage($parent, true)) {
                return $this->errorResponse('Übergeordnete Seite nicht gefunden', 404);
            }
        }

        $file = $_FILES['file'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
            $tooBig = $file && in_array($file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true);
            return $this->errorResponse($tooBig ? 'Die Datei ist zu groß für den Upload.' : 'Bitte eine Datei auswählen.', 400);
        }

        // Ohne Ziel: in ein neues Notizbuch, benannt nach der Datei (Seiten gehören in ein Notizbuch)
        $createdNotebook = null;
        if (!$parentID) {
            if (!$access->canEditType('notebook')) {
                return $this->errorResponse('Keine Berechtigung, ein Notizbuch für den Import anzulegen', 403);
            }
            $title = trim(preg_replace('/[_-]+/', ' ', pathinfo((string) $file['name'], PATHINFO_FILENAME)));
            $createdNotebook = TextPage::create([
                'OrganizationID' => $access->org->ID,
                'ParentID'       => 0,
                'Title'          => mb_substr($title, 0, 255) ?: 'Import',
                'Type'           => 'notebook',
                'Icon'           => 'book-open',
                'CreatedByID'    => $member->ID,
                'LastEditedByID' => $member->ID,
            ]);
            $createdNotebook->write();
            $createdNotebook->snapshot($member, true);
            $parentID = (int) $createdNotebook->ID;
        }

        try {
            $result = (new TextImporter($access, $member, $parentID))->import($file['tmp_name'], (string) $file['name']);
        } catch (\InvalidArgumentException $e) {
            // Leeres Notizbuch nicht stehen lassen
            $createdNotebook?->delete();
            return $this->errorResponse($e->getMessage(), 400);
        } finally {
            @unlink($file['tmp_name']);
        }

        return $this->successResponse($result, sprintf('%d Seite%s importiert', $result['created'], $result['created'] === 1 ? '' : 'n'));
    }

    /** PUT /api/v1/notes/visibility/$ID {RoleIDs: int[]} — leer = alle Mitglieder */
    public function visibility(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'PUT') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if (!$access->canEditPage($page, true)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $body = $this->getJsonBody();
        $requested = array_values(array_unique(array_map('intval', (array) ($body['RoleIDs'] ?? []))));
        $roleIDs = $requested
            ? array_map('intval', OrgRole::get()->filter(['ID' => $requested, 'OrganizationID' => $page->OrganizationID])->column('ID'))
            : [];
        if (count($roleIDs) !== count($requested)) {
            return $this->errorResponse('Unbekannte Rolle', 400);
        }
        if (!$access->canRestrictTo($roleIDs)) {
            return $this->errorResponse('Du würdest die Seite danach selbst nicht mehr sehen. Wähle mindestens eine deiner Rollen aus.', 400);
        }

        $before = array_map('intval', $page->VisibleForRoles()->column('ID'));
        $page->VisibleForRoles()->setByIDList($roleIDs);
        if (array_diff($before, $roleIDs) || array_diff($roleIDs, $before)) {
            $detail = $roleIDs
                ? 'Nur: ' . implode(', ', OrgRole::get()->filter('ID', $roleIDs)->sort('Title')->column('Title'))
                : 'Alle Mitglieder';
            TextPageActivity::log($page, $member, 'visibility', $detail);
        }
        TextAccess::reset();
        $access = TextAccess::for($member, (int) $page->OrganizationID);

        return $this->successResponse(['page' => $this->formatPage($page, $access)], 'Sichtbarkeit gespeichert');
    }

    // ── Archiv (geschlossene Notizbücher) ───────────────────────────────

    /** POST /api/v1/notes/close/$ID — Notizbuch schließen (ins Archiv) */
    public function close(HTTPRequest $request): HTTPResponse
    {
        return $this->setClosed($request, true);
    }

    /** POST /api/v1/notes/reopen/$ID — geschlossenes Notizbuch wieder öffnen */
    public function reopen(HTTPRequest $request): HTTPResponse
    {
        return $this->setClosed($request, false);
    }

    private function setClosed(HTTPRequest $request, bool $close): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if ($page->Type !== 'notebook') {
            return $this->errorResponse('Nur Notizbücher lassen sich schließen', 400);
        }
        if (!$access->canEditPage($page, true)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }
        if ($close !== (bool) $page->ClosedAt) {
            // Ohne writePage(): Schließen ist keine inhaltliche Änderung (LastEdited bleibt)
            DB::prepared_query(
                'UPDATE "TextPage" SET "ClosedAt" = ?, "ClosedByID" = ? WHERE "ID" = ?',
                [$close ? date('Y-m-d H:i:s') : null, $close ? $member->ID : 0, $page->ID]
            );
            TextPageActivity::log($page, $member, $close ? 'close' : 'reopen');
            TextAccess::reset();
            $page = TextPage::get()->byID($page->ID);
            $access = TextAccess::for($member, (int) $page->OrganizationID);
        }
        return $this->successResponse(
            ['page' => $this->formatPage($page, $access)],
            $close ? 'Notizbuch geschlossen' : 'Notizbuch wieder geöffnet'
        );
    }

    /** GET /api/v1/notes/archive/$ID — geschlossene Notizbücher der Organisation (ID) */
    public function archive(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $access = TextAccess::for($member, (int) $request->param('ID'));
        if (!$access || !$access->isMember) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }
        $entries = [];
        $notebooks = TextPage::live()
            ->filter(['OrganizationID' => $access->org->ID, 'Type' => 'notebook', 'ClosedAt:not' => null])
            ->sort('ClosedAt', 'DESC');
        foreach ($notebooks as $page) {
            if (!$access->canView($page)) {
                continue;
            }
            $entries[] = $page->toTreeApi($access) + (new NotebookType())->apiData($page, $access) + [
                'ClosedAt'  => $page->ClosedAt,
                'ClosedBy'  => $this->formatMember($page->ClosedBy()),
                'CanReopen' => $access->canEditPage($page, true),
            ];
        }
        return $this->jsonResponse(['pages' => $entries]);
    }

    /**
     * GET /api/v1/notes/pageForMap/$ID — Seite eines Plans (Map-ID), für alte Links
     * auf /map/…, /board/…, /seating/… Antwort: { Hash }.
     */
    public function pageForMap(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $map = Map::get()->byID((int) $request->param('ID'));
        $page = $map ? TextPlanPages::pageFor($map) : null;
        $access = $page ? TextAccess::for($member, (int) $page->OrganizationID) : null;
        if (!$page || !$access || !$access->canView($page)) {
            return $this->errorResponse('Plan nicht gefunden', 404);
        }
        return $this->jsonResponse(['Hash' => $page->Hash, 'Trashed' => $page->isTrashed()]);
    }

    // ── Papierkorb ──────────────────────────────────────────────────────

    /** DELETE /api/v1/notes/remove/$ID — Seite samt Unterseiten in den Papierkorb */
    public function remove(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'DELETE') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if (!$access->canEditPage($page)) {
            return $this->editDenied($page, $access);
        }
        // Unterseiten, die der Nutzer nicht sieht, dürfen nicht unbemerkt mit verschwinden
        foreach ($page->subtree(false) as $descendant) {
            if (!$access->canView($descendant)) {
                return $this->errorResponse('Unter dieser Seite liegen Seiten, die du nicht sehen kannst. Bitte eine Administratorin oder einen Administrator fragen.', 403);
            }
            if ($descendant->isLocked()) {
                return $this->errorResponse('Unter dieser Seite liegt eine gesperrte Seite („' . $descendant->Title . '“). Sie muss erst entsperrt werden.', 423);
            }
        }

        $page->moveToTrash($member);
        TextPageActivity::log($page, $member, 'trash');

        return $this->successResponse([], 'In den Papierkorb verschoben');
    }

    /** GET /api/v1/notes/trash/$ID — Papierkorb der Organisation (ID) */
    public function trash(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $access = TextAccess::for($member, (int) $request->param('ID'));
        if (!$access || !$access->canEdit) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        TextPage::purgeExpired((int) $access->org->ID);

        $entries = [];
        $roots = TextPage::get()
            ->filter(['OrganizationID' => $access->org->ID, 'DeletedAt:not' => null])
            ->where('"TrashRootID" = "TextPage"."ID"')
            ->sort('DeletedAt', 'DESC');
        foreach ($roots as $root) {
            if (!$access->canView($root)) {
                continue;
            }
            $entries[] = $root->toTreeApi($access) + [
                'DeletedAt'  => $root->DeletedAt,
                'PurgeAt'    => date('Y-m-d H:i:s', strtotime((string) $root->DeletedAt) + TextPage::TRASH_DAYS * 86400),
                'DeletedBy'  => $this->formatMember($root->DeletedBy()),
                'ChildCount' => TextPage::get()->filter('TrashRootID', $root->ID)->exclude('ID', $root->ID)->count(),
            ];
        }

        return $this->jsonResponse(['pages' => $entries, 'days' => TextPage::TRASH_DAYS]);
    }

    /** POST /api/v1/notes/restore/$ID */
    public function restore(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member, true);
        if ($error) {
            return $error;
        }
        if (!$access->canEdit || !$page->isTrashed() || (int) $page->TrashRootID !== (int) $page->ID) {
            return $this->errorResponse('Diese Seite kann nicht wiederhergestellt werden', 400);
        }

        $page->restoreFromTrash();
        TextPageActivity::log($page, $member, 'untrash');

        return $this->successResponse(['page' => $this->formatPage($page, $access)], 'Seite wiederhergestellt');
    }

    /** DELETE /api/v1/notes/purge/$ID — endgültig löschen (nur aus dem Papierkorb) */
    public function purge(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'DELETE') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member, true);
        if ($error) {
            return $error;
        }
        if (!$access->canEdit || !$page->isTrashed() || (int) $page->TrashRootID !== (int) $page->ID) {
            return $this->errorResponse('Nur Seiten im Papierkorb können endgültig gelöscht werden', 400);
        }

        $page->purge();

        return $this->successResponse([], 'Seite endgültig gelöscht');
    }

    // ── Versionen ───────────────────────────────────────────────────────

    /** GET /api/v1/notes/versions/$ID */
    public function versions(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        [$page, $access, $error] = $this->loadPage($request, $member, true);
        if ($error) {
            return $error;
        }
        $versions = [];
        foreach ($page->Versions()->sort('ID', 'DESC')->limit(200) as $version) {
            $versions[] = $version->toApi();
        }
        $activities = [];
        foreach ($page->Activities()->sort('ID', 'DESC')->limit(200) as $activity) {
            $activities[] = $activity->toApi();
        }
        return $this->jsonResponse([
            'versions'   => $versions,
            'activities' => $activities,
            'CanRestore' => $access->canEditPage($page) && !$page->isTrashed(),
        ]);
    }

    /** GET /api/v1/notes/version/$ID — eine Version mit Inhalt (ID = Versions-ID) */
    public function version(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $version = TextPageVersion::get()->byID((int) $request->param('ID'));
        $page = $version ? $version->Page() : null;
        $access = $page && $page->exists() ? TextAccess::for($member, (int) $page->OrganizationID) : null;
        if (!$access || !$access->canView($page)) {
            return $this->errorResponse('Version nicht gefunden', 404);
        }
        return $this->jsonResponse(['version' => $version->toApi(true), 'images' => (object) TextImage::urlsForPage($page)]);
    }

    /** POST /api/v1/notes/restoreVersion/$ID — Stand einer Version als neue Änderung übernehmen */
    public function restoreVersion(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $version = TextPageVersion::get()->byID((int) $request->param('ID'));
        $page = $version ? $version->Page() : null;
        $access = $page && $page->exists() ? TextAccess::for($member, (int) $page->OrganizationID) : null;
        if (!$access || !$access->canView($page)) {
            return $this->errorResponse('Version nicht gefunden', 404);
        }
        if (!$access->canEditPage($page) || $page->isTrashed()) {
            return $this->editDenied($page, $access);
        }

        $page->Title = $version->Title ?: $page->Title;
        // Erneut bereinigen: Rollen/Bilder könnten inzwischen gelöscht sein
        $page->setContentDoc((string) $version->Content);
        TextCollab::reset($page);
        $page->Version = (int) $page->Version + 1;
        $page->LastEditedByID = $member->ID;
        $page->write();
        $page->snapshot($member, true);
        TextPageActivity::log($page, $member, 'restore_version', 'vom ' . date('d.m.Y H:i', strtotime((string) $version->LastEdited)));

        return $this->successResponse(['page' => $this->formatPage($page, $access)], 'Version wiederhergestellt');
    }

    // ── Suche ───────────────────────────────────────────────────────────

    /**
     * GET /api/v1/notes/search?q=…&organization=ID — Volltextsuche über Titel und
     * Inhalt (MySQL FULLTEXT, Präfixsuche je Wort); Wörter unter 3 Zeichen, die
     * der Index nicht kennt, per LIKE. Nur sichtbare, nicht gelöschte Seiten.
     */
    public function search(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $q = trim((string) $request->getVar('q'));
        $orgID = (int) $request->getVar('organization');
        $accesses = [];
        foreach ($this->textOrganizations($member) as $access) {
            if (!$orgID || (int) $access->org->ID === $orgID) {
                $accesses[(int) $access->org->ID] = $access;
            }
        }
        if ($q === '' || !$accesses) {
            return $this->jsonResponse(['results' => []]);
        }

        $words = array_slice(array_filter(preg_split('/\s+/u', mb_strtolower($q)) ?: []), 0, 8);
        $where = ['"TextPage"."DeletedAt" IS NULL', '"TextPage"."OrganizationID" IN (' . implode(',', array_keys($accesses)) . ')'];
        $params = [];
        $boolean = [];
        foreach ($words as $word) {
            // Zeichen, die im Boolean-Modus Operatoren sind, entfernen
            $clean = preg_replace('/[+\-><()~*"@]+/u', ' ', $word) ?? '';
            $clean = trim($clean);
            if ($clean === '') {
                continue;
            }
            if (mb_strlen($clean) >= 3 && !preg_match('/\s/u', $clean)) {
                $boolean[] = '+' . $clean . '*';
            } else {
                $where[] = '(LOWER("TextPage"."Title") LIKE ? OR LOWER("TextPage"."PlainText") LIKE ?)';
                $like = '%' . addcslashes($clean, '%_\\') . '%';
                $params[] = $like;
                $params[] = $like;
            }
        }
        $score = '0';
        if ($boolean) {
            $match = 'MATCH("TextPage"."Title", "TextPage"."PlainText") AGAINST (? IN BOOLEAN MODE)';
            $where[] = $match;
            $params[] = implode(' ', $boolean);
            $score = 'MATCH("TextPage"."Title", "TextPage"."PlainText") AGAINST (?)';
            array_unshift($params, implode(' ', array_map(fn ($b) => trim($b, '+*'), $boolean)));
        }

        $rows = DB::prepared_query(
            'SELECT "TextPage"."ID", ' . $score . ' AS "Score" FROM "TextPage" WHERE ' . implode(' AND ', $where)
            . ' ORDER BY "Score" DESC, "TextPage"."LastEdited" DESC LIMIT 200',
            $params
        );

        $results = [];
        foreach ($rows as $row) {
            $page = TextPage::get()->byID((int) $row['ID']);
            $access = $page ? ($accesses[(int) $page->OrganizationID] ?? null) : null;
            if (!$access || !$access->canView($page)) {
                continue;
            }
            $results[] = $page->toTreeApi($access) + [
                'OrganizationID' => (int) $page->OrganizationID,
                'Matches'        => self::matches((string) $page->PlainText, $words),
                'Path'           => implode(' / ', array_map(fn ($p) => $p->Title, $page->ancestors())),
            ];
            if (count($results) >= 50) {
                break;
            }
        }

        return $this->jsonResponse(['results' => $results]);
    }

    /**
     * Fundstellen im Suchtext einer Seite: Ausschnitte (je bis zu ±70 Zeichen,
     * überlappende zusammengefasst, höchstens MAX_MATCHES) als Teile
     * [{text, hit}] — das Frontend markiert `hit`-Teile, ohne HTML einzusetzen.
     * `term` + `occurrence` (0-basiert, Groß-/Kleinschreibung egal) sagen dem
     * Editor, welches Vorkommen er anspringen soll (siehe utils/textEditor/findInDoc.js).
     *
     * @param string[] $words kleingeschriebene Suchwörter
     * @return array{count: int, snippets: array<int, array{parts: array, term: string, occurrence: int}>}
     */
    public static function matches(string $text, array $words, int $max = 6): array
    {
        $words = array_values(array_filter(array_map(fn ($w) => trim(preg_replace('/[+\-><()~*"@]+/u', ' ', $w) ?? ''), $words)));
        $lower = mb_strtolower($text);
        $hits = [];
        foreach ($words as $word) {
            $offset = 0;
            $n = 0;
            while (($pos = mb_strpos($lower, $word, $offset)) !== false) {
                $hits[] = ['start' => $pos, 'end' => $pos + mb_strlen($word), 'term' => $word, 'occurrence' => $n++];
                $offset = $pos + max(1, mb_strlen($word));
                if (count($hits) > 500) {
                    break 2;
                }
            }
        }
        usort($hits, fn ($a, $b) => $a['start'] <=> $b['start']);

        // Fenster um die Treffer, überlappende zusammenfassen
        $windows = [];
        foreach ($hits as $hit) {
            $from = max(0, $hit['start'] - 70);
            $to = min(mb_strlen($text), $hit['end'] + 70);
            $last = count($windows) - 1;
            if ($last >= 0 && $from <= $windows[$last]['to']) {
                $windows[$last]['to'] = max($windows[$last]['to'], $to);
                $windows[$last]['hits'][] = $hit;
            } else {
                $windows[] = ['from' => $from, 'to' => $to, 'hits' => [$hit]];
            }
        }

        $snippets = [];
        foreach (array_slice($windows, 0, $max) as $window) {
            $parts = [];
            $cursor = $window['from'];
            foreach ($window['hits'] as $hit) {
                if ($hit['start'] < $cursor) {
                    continue; // überlappende Treffer verschiedener Wörter
                }
                if ($hit['start'] > $cursor) {
                    $parts[] = ['text' => mb_substr($text, $cursor, $hit['start'] - $cursor), 'hit' => false];
                }
                $parts[] = ['text' => mb_substr($text, $hit['start'], $hit['end'] - $hit['start']), 'hit' => true];
                $cursor = $hit['end'];
            }
            if ($cursor < $window['to']) {
                $parts[] = ['text' => mb_substr($text, $cursor, $window['to'] - $cursor), 'hit' => false];
            }
            // Leerraum glätten, Anfang/Ende kennzeichnen
            foreach ($parts as &$part) {
                $part['text'] = preg_replace('/\s+/u', ' ', $part['text']) ?? $part['text'];
            }
            unset($part);
            if ($window['from'] > 0) {
                $parts[0]['text'] = '…' . ltrim($parts[0]['text']);
            }
            if ($window['to'] < mb_strlen($text)) {
                $parts[count($parts) - 1]['text'] = rtrim($parts[count($parts) - 1]['text']) . '…';
            }
            $first = $window['hits'][0];
            $snippets[] = ['parts' => $parts, 'term' => $first['term'], 'occurrence' => $first['occurrence']];
        }

        return ['count' => count($hits), 'snippets' => $snippets];
    }

    // ── Bilder ──────────────────────────────────────────────────────────

    /**
     * POST /api/v1/notes/image/$ID (multipart `file`) — Bild für eine Seite in
     * den Bunny-Speicher der Organisation. Ohne Speicher 409 `needsStorage`.
     */
    public function image(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if (!$access->canEditPage($page)) {
            return $this->editDenied($page, $access);
        }
        $config = PhotoStorageConfig::forOrganization((int) $page->OrganizationID);
        if (!$config || !$config->isComplete()) {
            return $this->jsonResponse([
                'success'      => false,
                'needsStorage' => true,
                'error'        => 'Für diese Organisation ist noch kein Bunny-Speicher eingerichtet.',
            ], 409);
        }

        $file = $_FILES['file'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
            return $this->errorResponse('Datei fehlt oder ist zu groß', 400);
        }
        try {
            $image = self::storeImage($page, $file['tmp_name'], (int) $file['size'], $member);
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), 502);
        }

        return $this->successResponse([
            'image' => [
                'id'     => (int) $image->ID,
                'url'    => $config->client()->publicURL($image->StoragePath),
                'width'  => (int) $image->Width,
                'height' => (int) $image->Height,
            ],
        ]);
    }

    /**
     * Bild aus einer lokalen (temporären) Datei zu Bunny hochladen und als
     * TextImage der Seite anlegen — dieselbe Datei zweimal wird nur einmal gespeichert.
     *
     * @throws \InvalidArgumentException bei ungültiger Datei
     * @throws \RuntimeException wenn Bunny fehlt oder der Upload scheitert
     */
    public static function storeImage(TextPage $page, string $path, int $size, ?Member $by): TextImage
    {
        if ($size > TextImage::MAX_SIZE) {
            throw new \InvalidArgumentException('Das Bild darf höchstens 15 MB groß sein');
        }
        $mime = mime_content_type($path) ?: '';
        $extension = TextImage::TYPES[$mime] ?? null;
        $dimensions = $extension ? getimagesize($path) : false;
        if (!$extension || !$dimensions) {
            throw new \InvalidArgumentException('Nur JPEG, PNG, WebP und GIF werden angenommen');
        }
        $config = PhotoStorageConfig::forOrganization((int) $page->OrganizationID);
        if (!$config || !$config->isComplete()) {
            throw new \RuntimeException('Für diese Organisation ist noch kein Bunny-Speicher eingerichtet.');
        }

        $hash = sha1_file($path);
        $image = TextImage::get()->filter(['PageID' => $page->ID, 'Hash' => $hash])->first();
        if ($image) {
            return $image;
        }
        $image = TextImage::create([
            'PageID'       => $page->ID,
            'UploadedByID' => $by?->ID ?? 0,
            'StoragePath'  => sprintf('text/%d/%d/%s.%s', $page->OrganizationID, $page->ID, bin2hex(random_bytes(16)), $extension),
            'Hash'         => $hash,
            'Width'        => (int) $dimensions[0],
            'Height'       => (int) $dimensions[1],
            'FileSize'     => $size,
        ]);
        $config->client()->upload($path, $image->StoragePath, $mime);
        $image->write();
        return $image;
    }

    /** GET /api/v1/notes/images/$ID — frisch signierte Bild-URLs einer Seite */
    public function images(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        [$page, , $error] = $this->loadPage($request, $member, true);
        if ($error) {
            return $error;
        }
        return $this->jsonResponse([
            'images' => (object) TextImage::urlsForPage($page),
            'audio'  => (object) TextAudio::urlsForPage($page),
        ]);
    }

    /**
     * POST /api/v1/notes/audio/$ID (multipart `file`, `duration` in Sekunden,
     * `title`, optional `peaks` = JSON-Liste der Lautstärkekurve) — Audiodatei für die Musik-Ebene eines Zeitablaufs in den
     * Bunny-Speicher der Organisation. Ohne Speicher 409 `needsStorage`.
     */
    public function audio(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if (!$access->canEditPage($page)) {
            return $this->editDenied($page, $access);
        }
        $config = PhotoStorageConfig::forOrganization((int) $page->OrganizationID);
        if (!$config || !$config->isComplete()) {
            return $this->jsonResponse([
                'success'      => false,
                'needsStorage' => true,
                'error'        => 'Für diese Organisation ist noch kein Bunny-Speicher eingerichtet.',
            ], 409);
        }

        $file = $_FILES['file'] ?? null;
        if (!$file || $file['error'] !== UPLOAD_ERR_OK) {
            return $this->errorResponse('Datei fehlt oder ist zu groß', 400);
        }
        try {
            $audio = self::storeAudio(
                $page,
                $file['tmp_name'],
                (int) $file['size'],
                (float) $request->postVar('duration'),
                (string) ($request->postVar('title') ?: pathinfo((string) $file['name'], PATHINFO_FILENAME)),
                $member,
                TextAudio::cleanPeaks($request->postVar('peaks'))
            );
        } catch (\InvalidArgumentException $e) {
            return $this->errorResponse($e->getMessage(), 400);
        } catch (\RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), 502);
        }

        return $this->successResponse(['audio' => $audio->toApi($config->client())]);
    }

    /**
     * Audiodatei aus einer lokalen (temporären) Datei zu Bunny hochladen und als
     * TextAudio der Seite anlegen — dieselbe Datei zweimal wird nur einmal gespeichert.
     *
     * @throws \InvalidArgumentException bei ungültiger Datei
     * @throws \RuntimeException wenn Bunny fehlt oder der Upload scheitert
     */
    public static function storeAudio(TextPage $page, string $path, int $size, float $duration, string $title, ?Member $by, ?string $peaks = null): TextAudio
    {
        if ($size > TextAudio::MAX_SIZE) {
            throw new \InvalidArgumentException('Die Audiodatei darf höchstens 50 MB groß sein');
        }
        $extension = TextAudio::TYPES[mime_content_type($path) ?: ''] ?? null;
        if (!$extension) {
            throw new \InvalidArgumentException('Nur MP3, M4A/AAC, OGG, WAV und FLAC werden angenommen');
        }
        if ($duration <= 0 || $duration > TextAudio::MAX_DURATION) {
            throw new \InvalidArgumentException('Die Länge der Audiodatei ließ sich nicht bestimmen');
        }
        $config = PhotoStorageConfig::forOrganization((int) $page->OrganizationID);
        if (!$config || !$config->isComplete()) {
            throw new \RuntimeException('Für diese Organisation ist noch kein Bunny-Speicher eingerichtet.');
        }

        $hash = sha1_file($path);
        $audio = TextAudio::get()->filter(['PageID' => $page->ID, 'Hash' => $hash])->first();
        if ($audio) {
            // Dieselbe Datei noch einmal: so bekommt eine ältere nachträglich ihre Kurve
            if ($peaks && !$audio->Peaks) {
                $audio->Peaks = $peaks;
                $audio->write();
            }
            return $audio;
        }
        $mime = TextAudio::CONTENT_TYPES[$extension];
        $audio = TextAudio::create([
            'PageID'       => $page->ID,
            'UploadedByID' => $by?->ID ?? 0,
            'Title'        => mb_substr(trim($title), 0, 255),
            'StoragePath'  => sprintf('text/%d/%d/%s.%s', $page->OrganizationID, $page->ID, bin2hex(random_bytes(16)), $extension),
            'Hash'         => $hash,
            'MimeType'     => $mime,
            'Duration'     => $duration,
            'Peaks'        => $peaks,
            'FileSize'     => $size,
        ]);
        $config->client()->upload($path, $audio->StoragePath, $mime);
        $audio->write();
        return $audio;
    }

    // ── Protokolle ──────────────────────────────────────────────────────

    /**
     * Protokoll-Seite laden, die der Nutzer bearbeiten darf.
     * @return array{0: ?TextPage, 1: ?TextAccess, 2: ?HTTPResponse}
     */
    private function editableProtocol(HTTPRequest $request, Member $member): array
    {
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return [null, null, $error];
        }
        // Termine lassen sich nur mit Dokumenten verknüpfen (Skripte haben ihre Events)
        if ($page->Type !== 'document') {
            return [null, null, $this->errorResponse('Nur Dokumente lassen sich mit einem Termin verknüpfen', 400)];
        }
        if (!$access->canEditPage($page)) {
            return [null, null, $this->editDenied($page, $access)];
        }
        return [$page, $access, null];
    }

    /**
     * GET /api/v1/notes/protocolAppointments/$ID?q= — Termine der Organisation zur
     * Auswahl: die kommenden 60 Tage und vergangene (neueste zuerst), max. 60.
     */
    public function protocolAppointments(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        [$page, , $error] = $this->editableProtocol($request, $member);
        if ($error) {
            return $error;
        }

        $list = Appointment::get()
            ->filter('Organisations.ID', (int) $page->OrganizationID)
            ->filter('DateStart:LessThanOrEqual', date('Y-m-d', strtotime('+60 days')))
            ->sort(['DateStart' => 'DESC', 'TimeStart' => 'DESC']);
        $q = trim((string) $request->getVar('q'));
        if ($q !== '') {
            $list = $list->filter('Title:PartialMatch', $q);
        }

        $appointments = [];
        foreach ($list->limit(60) as $appointment) {
            $appointments[] = TextProtocol::formatAppointment($appointment);
        }
        return $this->jsonResponse(['appointments' => $appointments]);
    }

    /** PUT /api/v1/notes/protocol/$ID {AppointmentID?: int (0 = keiner), ProtocolDate?: 'Y-m-d'|null} */
    public function protocol(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'PUT') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->editableProtocol($request, $member);
        if ($error) {
            return $error;
        }

        $body = $this->getJsonBody();
        $oldAppointmentID = (int) $page->AppointmentID;
        $oldAppointment = $oldAppointmentID ? $this->appointmentLabel($page->Appointment()) : '';
        $oldDate = (string) $page->ProtocolDate;
        if (array_key_exists('AppointmentID', $body)) {
            $appointmentID = (int) $body['AppointmentID'];
            if (!$appointmentID) {
                TextProtocol::unlink($page);
            } else {
                $appointment = Appointment::get()->byID($appointmentID);
                if (!TextProtocol::appointmentInOrg($appointment, (int) $page->OrganizationID)) {
                    return $this->errorResponse('Termin nicht gefunden', 404);
                }
                // Ohne eigenes Datum gilt das des Termins
                if (!$page->ProtocolDate && !array_key_exists('ProtocolDate', $body)) {
                    $page->ProtocolDate = $appointment->DateStart;
                }
                $page->AppointmentID = $appointmentID;
            }
        }
        if (array_key_exists('ProtocolDate', $body) && $page->AppointmentID) {
            $date = $body['ProtocolDate'];
            if ($date !== null && $date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $date)) {
                return $this->errorResponse('Ungültiges Datum', 400);
            }
            $page->ProtocolDate = $date ?: null;
        }
        $page->write();

        $newAppointmentID = (int) $page->AppointmentID;
        if ($newAppointmentID !== $oldAppointmentID) {
            if ($newAppointmentID) {
                TextPageActivity::log($page, $member, 'appointment_link', $this->appointmentLabel($page->Appointment()));
            } else {
                TextPageActivity::log($page, $member, 'appointment_unlink', $oldAppointment);
            }
        } elseif ($newAppointmentID && (string) $page->ProtocolDate !== $oldDate) {
            TextPageActivity::log($page, $member, 'protocol_date', $page->ProtocolDate ? date('d.m.Y', strtotime((string) $page->ProtocolDate)) : 'Datum des Termins');
        }

        return $this->successResponse(['page' => $this->formatPage($page, $access)], 'Gespeichert');
    }

    /**
     * POST /api/v1/notes/protocolSync/$ID — "Aus Zusagen übernehmen": Anwesenheit
     * einmalig aus den Antworten auf den Termin setzen (überschreibt Änderungen von Hand).
     */
    public function protocolSync(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->editableProtocol($request, $member);
        if ($error) {
            return $error;
        }
        if (!TextProtocol::appointmentInOrg($page->AppointmentID ? $page->Appointment() : null, (int) $page->OrganizationID)) {
            return $this->errorResponse('Bitte zuerst einen Termin zuordnen', 400);
        }

        $present = TextProtocol::syncFromRsvps($page);
        TextPageActivity::log($page, $member, 'attendance_sync', sprintf('%d anwesend', $present));

        return $this->successResponse(
            ['page' => $this->formatPage($page, $access)],
            sprintf('%d Zusage%s übernommen', $present, $present === 1 ? '' : 'n')
        );
    }

    /** PUT /api/v1/notes/protocolAttendee/$ID {MemberID, Present} — Anwesenheit von Hand setzen */
    public function protocolAttendee(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'PUT') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->editableProtocol($request, $member);
        if ($error) {
            return $error;
        }

        $body = $this->getJsonBody();
        $memberID = (int) ($body['MemberID'] ?? 0);
        $row = TextProtocolAttendee::get()->filter(['PageID' => $page->ID, 'MemberID' => $memberID])->first();
        if (!$row) {
            if (!in_array($memberID, TextProtocol::eligibleMemberIDs($page), true)) {
                return $this->errorResponse('Diese Person gehört nicht zur Organisation', 400);
            }
            $row = TextProtocolAttendee::create(['PageID' => $page->ID, 'MemberID' => $memberID]);
        }
        $person = Member::get()->byID($memberID);
        $name = $person ? $person->getDisplayName() : 'Unbekannt';
        if (!empty($body['Remove'])) {
            $row->delete();
            TextPageActivity::log($page, $member, 'attendance', $name . ': entfernt');
        } else {
            $row->Present = !empty($body['Present']);
            $row->write();
            TextPageActivity::log($page, $member, 'attendance', $name . ': ' . ($row->Present ? 'anwesend' : 'abwesend'));
        }

        return $this->successResponse(['page' => $this->formatPage($page, $access)]);
    }

    /**
     * GET /api/v1/notes/appointmentProtocols/$ID — Protokolle eines Termins (ID =
     * Termin), die der Nutzer sehen darf, und die Organisationen, in denen er
     * eins anlegen darf. Für den Termin-Dialog im Kalender.
     */
    public function appointmentProtocols(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $appointment = Appointment::get()->byID((int) $request->param('ID'));
        if (!$appointment) {
            return $this->errorResponse('Termin nicht gefunden', 404);
        }

        $protocols = [];
        $creatable = [];
        foreach ($appointment->Organisations() as $org) {
            $access = TextAccess::for($member, $org);
            if (!$access || !$access->isMember) {
                continue;
            }
            $pages = TextPage::live()->filter([
                'OrganizationID' => $org->ID,
                'AppointmentID'  => $appointment->ID,
            ])->sort('Created');
            foreach ($pages as $page) {
                if ($access->canView($page)) {
                    $protocols[] = $page->toTreeApi($access) + [
                        'OrganizationTitle' => $org->Title,
                        'PresentCount'      => $page->ProtocolAttendees()->filter('Present', true)->count(),
                    ];
                }
            }
            if ($access->canEditType('document')) {
                $creatable[] = ['ID' => (int) $org->ID, 'Title' => $org->Title];
            }
        }

        // Ausgeblendet (Schalter "Protokoll" am Termin): nichts anlegen
        if (!$appointment->EnableProtocol) {
            $creatable = [];
        }

        return $this->jsonResponse([
            'protocols'     => $protocols,
            'organizations' => $creatable,
            'enabled'       => (bool) $appointment->EnableProtocol,
        ]);
    }

    /**
     * POST /api/v1/notes/appointmentProtocol/$ID {OrganizationID?} — neues Protokoll
     * für den Termin (ID = Termin). Es landet unter der Seite "Protokolle" der
     * Organisation (wird bei Bedarf angelegt); Titel und Datum kommen vom Termin.
     */
    public function appointmentProtocol(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $appointment = Appointment::get()->byID((int) $request->param('ID'));
        if (!$appointment) {
            return $this->errorResponse('Termin nicht gefunden', 404);
        }

        if (!$appointment->EnableProtocol) {
            return $this->errorResponse('Für diesen Termin sind Protokolle ausgeblendet', 400);
        }

        $body = $this->getJsonBody();
        $orgs = TextProtocol::creatableOrgs($appointment, $member);
        $wanted = (int) ($body['OrganizationID'] ?? 0);
        $access = null;
        foreach ($orgs as $candidate) {
            if (!$wanted || (int) $candidate->org->ID === $wanted) {
                $access = $candidate;
                break;
            }
        }
        if (!$access) {
            return $this->errorResponse('Keine Berechtigung, hier Protokolle anzulegen', 403);
        }

        $parent = $this->protocolContainer($access, $member);
        $date = $appointment->DateStart ? date('d.m.Y', strtotime($appointment->DateStart)) : '';
        $page = TextPage::create([
            'OrganizationID' => $access->org->ID,
            'ParentID'       => $parent ? $parent->ID : 0,
            'Type'           => 'document',
            'Icon'           => 'notebook-pen',
            'Title'          => mb_substr(trim('Protokoll ' . $appointment->Title . ($date ? ' – ' . $date : '')), 0, 255),
            'AppointmentID'  => $appointment->ID,
            'ProtocolDate'   => $appointment->DateStart,
            'CreatedByID'    => $member->ID,
            'LastEditedByID' => $member->ID,
        ]);
        $page->write();
        $page->snapshot($member, true);
        TextPageActivity::log($page, $member, 'appointment_link', $this->appointmentLabel($appointment));

        TextAccess::reset();
        $access = TextAccess::for($member, (int) $page->OrganizationID);

        return $this->successResponse(['page' => $this->formatPage($page, $access)], 'Protokoll angelegt');
    }

    /** Seite "Protokolle" auf oberster Ebene (sichtbar und unbeschränkt), sonst neu anlegen */
    private function protocolContainer(TextAccess $access, Member $member): ?TextPage
    {
        $candidates = TextPage::live()->filter([
            'OrganizationID' => $access->org->ID,
            'ParentID'       => 0,
            'Title'          => 'Protokolle',
        ]);
        foreach ($candidates as $candidate) {
            if ($access->canView($candidate) && !$access->isRestricted((int) $candidate->ID) && !$candidate->ClosedAt) {
                return $candidate;
            }
        }
        $container = TextPage::create([
            'OrganizationID' => $access->org->ID,
            'Title'          => 'Protokolle',
            // Neue Sammelstellen sind Notizbücher (ältere "Protokolle"-Seiten werden weiter genutzt)
            'Type'           => 'notebook',
            'Icon'           => 'book-open',
            'CreatedByID'    => $member->ID,
            'LastEditedByID' => $member->ID,
        ]);
        $container->write();
        $container->snapshot($member, true);
        return $container;
    }

    // ── Sperre ──────────────────────────────────────────────────────────

    /**
     * POST /api/v1/notes/lock/$ID {start?, end?} — Seite sperren (sofort oder ab `start`),
     * optional bis `end` (danach von selbst entsperrt). Ändert auch eine bestehende
     * Sperre — das dürfen nur der Ersteller der Seite und wer NOTES_LOCK hat.
     */
    public function lock(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if (!$access->canManageLock($page)) {
            return $this->errorResponse(
                $page->hasLock()
                    ? 'Die Sperre können nur die Person, die die Seite angelegt hat, und Berechtigte ändern.'
                    : 'Keine Berechtigung',
                403
            );
        }

        $body = $this->getJsonBody();
        $now = time();
        $start = !empty($body['start']) ? strtotime((string) $body['start']) : $now;
        $end = !empty($body['end']) ? strtotime((string) $body['end']) : null;
        if ($start === false || $end === false) {
            return $this->errorResponse('Ungültiges Datum', 400);
        }
        $start = max($start, $now);
        if ($end !== null && $end <= $start) {
            return $this->errorResponse('Das Entsperren muss nach dem Sperren liegen.', 400);
        }

        $hadLock = $page->hasLock();
        $page->setLock($start, $end, (int) $member->ID);
        TextCollab::recheck($page);
        $until = $end ? 'bis ' . date('d.m.Y H:i', $end) : 'bis auf Weiteres';
        if ($hadLock) {
            TextPageActivity::log($page, $member, 'lock_changed', ($start > $now + 60 ? 'ab ' . date('d.m.Y H:i', $start) . ', ' : '') . $until);
        } elseif ($start > $now + 60) {
            TextPageActivity::log($page, $member, 'lock_scheduled', 'ab ' . date('d.m.Y H:i', $start) . ', ' . $until);
        } else {
            TextPageActivity::log($page, $member, 'lock', $until);
        }

        return $this->successResponse(['page' => $this->formatPage($page, $access)], 'Sperre gespeichert');
    }

    /** POST /api/v1/notes/unlock/$ID — Sperre (laufend oder geplant) aufheben */
    public function unlock(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if (!$page->hasLock()) {
            return $this->successResponse(['page' => $this->formatPage($page, $access)]);
        }
        if (!$access->canManageLock($page)) {
            return $this->errorResponse('Entsperren können nur die Person, die die Seite angelegt hat, und Berechtigte.', 403);
        }
        $page->setLock(null, null, (int) $member->ID);
        TextCollab::recheck($page);
        TextPageActivity::log($page, $member, 'unlock');

        return $this->successResponse(['page' => $this->formatPage($page, $access)], 'Seite entsperrt');
    }

    // ── Kommentare ──────────────────────────────────────────────────────

    /** Alle Kommentare einer Seite als Threads (Kommentar + Antworten) */
    private function commentThreads(TextPage $page, TextAccess $access): array
    {
        $all = TextComment::get()->filter('PageID', $page->ID)->toArray();
        $ids = array_map(fn ($c) => (int) $c->ID, $all);
        $likeCounts = [];
        $liked = [];
        if ($ids) {
            $rows = DB::prepared_query(
                'SELECT "CommentID", COUNT(*) AS "Count" FROM "TextCommentLike" WHERE "CommentID" IN (' . DB::placeholders($ids) . ') GROUP BY "CommentID"',
                $ids
            );
            foreach ($rows as $row) {
                $likeCounts[(int) $row['CommentID']] = (int) $row['Count'];
            }
            foreach (TextCommentLike::get()->filter(['CommentID' => $ids, 'MemberID' => $access->member->ID]) as $like) {
                $liked[(int) $like->CommentID] = true;
            }
        }
        $replies = [];
        foreach ($all as $comment) {
            if ($comment->ParentID) {
                $replies[(int) $comment->ParentID][] = $comment->toApi($access, $likeCounts, $liked);
            }
        }
        $threads = [];
        foreach ($all as $comment) {
            if (!$comment->ParentID) {
                $threads[] = $comment->toApi($access, $likeCounts, $liked, $replies[(int) $comment->ID] ?? []);
            }
        }
        return $threads;
    }

    /**
     * Kommentar per ID laden; die Seite muss sichtbar und nicht im Papierkorb sein.
     * @return array{0: ?TextComment, 1: ?TextPage, 2: ?TextAccess, 3: ?HTTPResponse}
     */
    private function loadComment(HTTPRequest $request, Member $member): array
    {
        $comment = TextComment::get()->byID((int) $request->param('ID'));
        $page = $comment ? $comment->Page() : null;
        $access = $page && $page->exists() ? TextAccess::for($member, (int) $page->OrganizationID) : null;
        if (!$comment || !$access || !$access->canView($page) || $page->isTrashed()) {
            return [null, null, null, $this->errorResponse('Kommentar nicht gefunden', 404)];
        }
        return [$comment, $page, $access, null];
    }

    /** GET /api/v1/notes/comments/$ID — Kommentare der Seite */
    public function comments(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        return $this->jsonResponse(['comments' => $this->commentThreads($page, $access)]);
    }

    /**
     * POST /api/v1/notes/commentStore/$ID {content, quote, prefix, suffix} — neuer
     * Kommentar an einer Textstelle; mit {content, parentId} eine Antwort.
     */
    public function commentStore(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$page, $access, $error] = $this->loadPage($request, $member);
        if ($error) {
            return $error;
        }
        if (!in_array($page->Type, self::COMMENT_TYPES, true)) {
            return $this->errorResponse('Diese Seite lässt sich nicht kommentieren.', 400);
        }
        $body = $this->getJsonBody();
        $content = trim((string) ($body['content'] ?? ''));
        if ($content === '' || mb_strlen($content) > TextComment::MAX_CONTENT) {
            return $this->errorResponse('Bitte schreib einen Kommentar (höchstens ' . TextComment::MAX_CONTENT . ' Zeichen).', 400);
        }

        $comment = TextComment::create([
            'PageID'   => $page->ID,
            'AuthorID' => $member->ID,
            'Content'  => $content,
        ]);
        $parentID = (int) ($body['parentId'] ?? 0);
        if ($parentID) {
            $parent = TextComment::get()->filter(['ID' => $parentID, 'PageID' => $page->ID, 'ParentID' => 0])->first();
            if (!$parent) {
                return $this->errorResponse('Kommentar nicht gefunden', 404);
            }
            $comment->ParentID = $parent->ID;
        } else {
            $quote = trim((string) ($body['quote'] ?? ''));
            if ($quote === '' || mb_strlen($quote) > TextComment::MAX_QUOTE) {
                return $this->errorResponse('Bitte markiere eine Textstelle (höchstens ' . TextComment::MAX_QUOTE . ' Zeichen).', 400);
            }
            $comment->Quote = $quote;
            $comment->Prefix = mb_substr((string) ($body['prefix'] ?? ''), -TextComment::CONTEXT_LENGTH);
            $comment->Suffix = mb_substr((string) ($body['suffix'] ?? ''), 0, TextComment::CONTEXT_LENGTH);
        }
        $comment->write();

        return $this->successResponse([
            'id'       => (int) $comment->ID,
            'comments' => $this->commentThreads($page, $access),
        ], 'Kommentar gespeichert');
    }

    /** POST /api/v1/notes/commentUpdate/$ID {content} — eigenen Kommentar ändern */
    public function commentUpdate(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$comment, $page, $access, $error] = $this->loadComment($request, $member);
        if ($error) {
            return $error;
        }
        if ((int) $comment->AuthorID !== (int) $member->ID) {
            return $this->errorResponse('Nur eigene Kommentare lassen sich ändern.', 403);
        }
        $content = trim((string) ($this->getJsonBody()['content'] ?? ''));
        if ($content === '' || mb_strlen($content) > TextComment::MAX_CONTENT) {
            return $this->errorResponse('Bitte schreib einen Kommentar (höchstens ' . TextComment::MAX_CONTENT . ' Zeichen).', 400);
        }
        if ($content !== $comment->Content) {
            $comment->Content = $content;
            $comment->EditedAt = date('Y-m-d H:i:s');
            $comment->write();
        }
        return $this->successResponse(['comments' => $this->commentThreads($page, $access)], 'Kommentar gespeichert');
    }

    /** POST /api/v1/notes/commentRemove/$ID — eigenen Kommentar (Admins: jeden) samt Antworten löschen */
    public function commentRemove(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$comment, $page, $access, $error] = $this->loadComment($request, $member);
        if ($error) {
            return $error;
        }
        if (!$comment->canModerate($access)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }
        $comment->delete();
        return $this->successResponse(['comments' => $this->commentThreads($page, $access)], 'Kommentar gelöscht');
    }

    /** POST /api/v1/notes/commentLike/$ID — "Gefällt mir" umschalten */
    public function commentLike(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        [$comment, , , $error] = $this->loadComment($request, $member);
        if ($error) {
            return $error;
        }
        $existing = TextCommentLike::get()->filter(['CommentID' => $comment->ID, 'MemberID' => $member->ID])->first();
        if ($existing) {
            $existing->delete();
        } else {
            TextCommentLike::create(['CommentID' => $comment->ID, 'MemberID' => $member->ID])->write();
        }
        return $this->successResponse([
            'Liked'     => !$existing,
            'LikeCount' => (int) TextCommentLike::get()->filter('CommentID', $comment->ID)->count(),
        ]);
    }
}
