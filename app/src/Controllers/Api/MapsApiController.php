<?php

namespace App\Controllers\Api;

use App\Maps\BoardImage;
use App\Maps\BoardPresence;
use App\Maps\Map;
use App\Maps\MapTilesSettings;
use App\Maps\MapLayer;
use App\Maps\MapPOI;
use App\Maps\SeatingPlanContent;
use App\Tickets\TicketBookingSeat;
use App\Photos\PhotoStorageConfig;
use App\Inventory\InventoryItem;
use App\Inventory\InventoryRental;
use App\Rooms\Room;
use App\Teams\OrgEvent;
use App\Teams\OrgEventItemPlacement;
use App\Teams\Organization;
use App\Teams\OrgPermissions;
use App\Text\TextAccess;
use App\Text\TextPage;
use App\Text\TextPageActivity;
use App\Text\TextPlanPages;
use App\Controllers\ApiController;
use SilverStripe\Assets\Image;
use SilverStripe\Assets\Upload;
use SilverStripe\Assets\Upload_Validator;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;

/**
 * Class \App\Controllers\Api\MapsApiController
 *
 */
class MapsApiController extends ApiController
{
    // formatImages() für die Bilder der ausgeliehenen Objekte — wie im Inventar
    use AttachmentUploads;

    private static $url_segment = 'api/v1/maps';

    private static $allowed_actions = [
        'index',
        'view',
        'managedorgs',
        'createboard',
        'saveboard',
        'createseating',
        'saveseating',
        'boardsync',
        'boardimage',
        'boardimages',
        'createmap',
        'updatemap',
        'deletemap',
        'uploadbackgroundimage',
        'savelayer',
        'deletelayer',
        'uploadlayerimage',
        'createlayer',
        'reorderlayers',
        'eventPlans',
        'eventPlanCreate',
        'eventPlacementSave',
    ];

    /** Ausleihen, deren Objekte auf den Lageplänen eines Events erscheinen */
    private const EVENT_RENTAL_STATUSES = ['requested', 'approved', 'handed_over', 'returned'];

    public function index(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        try {
            $organizationIDs = $member->getOrganizationIDs();

            $canManageAny = false;
            foreach ($organizationIDs as $orgID) {
                $orgCheck = Organization::get()->byID($orgID);
                if ($orgCheck && $orgCheck->exists() && (
                    $member->hasOrgPermission($orgCheck, OrgPermissions::TEXT_SITEPLANS_EDIT)
                    || $member->hasOrgPermission($orgCheck, OrgPermissions::TEXT_BOARDS_EDIT)
                    || $member->hasOrgPermission($orgCheck, OrgPermissions::TEXT_SEATING_EDIT)
                )) {
                    $canManageAny = true;
                    break;
                }
            }
            if (!$canManageAny) {
                foreach (OrgEvent::get()->filter('OrganizationID', $organizationIDs ?: [0]) as $event) {
                    if ($this->canManageEventPlans($event, $member)) {
                        $canManageAny = true;
                        break;
                    }
                }
            }

            if (empty($organizationIDs)) {
                return $this->jsonResponse(['maps' => [], 'eventPlans' => [], 'canManageAny' => $canManageAny]);
            }

            // Lagepläne von Events stehen im Tab "Events" (eventPlansOverview())
            $maps = Map::get()
                ->filter(['Active' => true, 'ParentID' => $organizationIDs, 'EventID' => 0])
                ->sort('Created', 'DESC');

            $activeByBoard = $this->activeBoardMembers($organizationIDs);
            $mapsData = [];
            foreach ($maps as $map) {
                $org = $map->Parent();
                $mapsData[] = [
                    'id'                  => $map->ID,
                    'title'               => $map->Title,
                    'type'                => $map->apiType(),
                    'shortText'           => $map->ShortText,
                    'thumbnailUrl'        => $map->BackgroundImage()->exists()
                        ? $map->BackgroundImage()->FillMax(400, 300)->getURL()
                        : null,
                    'organizationTitle'   => $org->exists() ? $org->Title : null,
                    'organizationLogoUrl' => $org->exists() ? $org->RenderLogo(80) : null,
                ] + $this->overviewDetails($map, $activeByBoard);
            }

            return $this->jsonResponse([
                'maps'         => $mapsData,
                'eventPlans'   => $this->eventPlansOverview($organizationIDs),
                'canManageAny' => $canManageAny,
            ]);
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler beim Laden der Lagepläne: ' . $e->getMessage(), 500);
        }
    }

    public function view(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        try {
            $mapID = $request->param('ID');
            $map   = Map::get()->byID($mapID);

            if (!$map || !$map->exists()) {
                return $this->errorResponse('Lageplan nicht gefunden', 404);
            }

            if (!$this->canViewMap($map, $member)) {
                return $this->errorResponse('Zugriff verweigert', 403);
            }

            $page = $map->textPage();
            $data = $this->formatMap($map) + [
                'canEdit'  => $this->canManageMap($map, $member),
                'pageHash' => $page?->Hash,
                'locked'   => $page ? $page->isLocked() : false,
            ];
            if (!$map->isSitePlan()) {
                $data['boardImages'] = BoardImage::urlsForBoard($map);
                $data['imageStorage'] = $this->imageStorageInfo($map, $member);
            }

            // Umgebungskarte hinter dem Plan (MapDetail.vue) — nur mit echten Eckkoordinaten,
            // vorhandenen Kartendaten und wenn der Plan im heruntergeladenen Bereich liegt
            $data['basemap'] = null;
            $corners = array_map([Map::class, 'parseCoordinates'], [
                $map->CoordinatesUpperLeft, $map->CoordinatesUpperRight,
                $map->CoordinatesLowerLeft, $map->CoordinatesLowerRight,
            ]);
            if (!in_array(null, $corners, true)) {
                $lat = array_sum(array_column($corners, 0)) / 4;
                $lng = array_sum(array_column($corners, 1)) / 4;
                $data['basemap'] = MapTilesSettings::current()->clientConfig($lat, $lng);
            }

            // Lageplan eines Events: dazu das Event und die dafür ausgeliehenen Objekte
            $event = $map->EventID ? $map->Event() : null;
            if ($event && $event->exists()) {
                if (!$event->isInternalFor($member)) {
                    return $this->errorResponse('Zugriff verweigert', 403);
                }
                $data['event'] = [
                    'ID'         => $event->ID,
                    'Title'      => $event->Title,
                    'URLSegment' => $event->URLSegment,
                ];
                $data['eventPlans'] = [];
                foreach ($event->SitePlans()->sort('Title', 'ASC') as $plan) {
                    if ($plan->isSitePlan() && $this->canViewMap($plan, $member)) {
                        $data['eventPlans'][] = ['ID' => $plan->ID, 'Title' => $plan->Title, 'PageHash' => $plan->textPage()?->Hash];
                    }
                }
                $data['items'] = $this->eventItems($event);
            }

            return $this->jsonResponse(['map' => $data]);
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler beim Laden des Lageplans: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Lagepläne der Events, die man sehen darf (Events der eigenen Organisationen) —
     * je Event und Plan ein Eintrag mit den Eckdaten des Events für die Übersicht
     * (Tab "Events"). Reihenfolge und Aufteilung in kommend/vergangen macht das Frontend.
     */
    private function eventPlansOverview(array $organizationIDs): array
    {
        $maps = Map::get()->filter([
            'EventID:GreaterThan'  => 0,
            'Event.OrganizationID' => $organizationIDs ?: [0],
        ]);
        $entries = [];
        $eventData = [];
        $activeByBoard = $this->activeBoardMembers($organizationIDs);
        foreach ($maps as $map) {
            $event = $map->Event();
            if (!isset($eventData[$event->ID])) {
                $org = $event->Organization();
                $eventData[$event->ID] = array_merge([
                    'ID'                  => $event->ID,
                    'Title'               => $event->Title,
                    'URLSegment'          => $event->URLSegment,
                    'DateStart'           => $event->DateStart ?: null,
                    'DateEnd'             => $event->DateEnd ?: null,
                    'TimeStart'           => $event->AllDay ? null : ($event->TimeStart ?: null),
                    'TimeEnd'             => $event->AllDay ? null : ($event->TimeEnd ?: null),
                    'AllDay'              => (bool) $event->AllDay,
                    'OrganizationTitle'   => $org->exists() ? $org->Title : null,
                    'OrganizationLogoURL' => $org->exists() ? $org->RenderLogo(80) : null,
                ], $event->dateRange());
            }
            $placed = 0;
            foreach ($event->ItemPlacements()->filter('MapID', $map->ID) as $placement) {
                if ($placement->isPlaced()) {
                    $placed++;
                }
            }
            $entries[] = [
                'mapId'        => $map->ID,
                'title'        => $map->Title,
                'type'         => $map->apiType(),
                'thumbnailUrl' => $map->BackgroundImage()->exists()
                    ? $map->BackgroundImage()->FillMax(400, 300)->getURL()
                    : null,
                'placedCount'  => $placed,
                'event'        => $eventData[$event->ID],
            ] + $this->overviewDetails($map, $activeByBoard);
        }
        return $entries;
    }

    /** Höchstzahl Elemente/Verbindungen in der Vorschau einer Board-Kachel */
    private const PREVIEW_MAX_ITEMS = 150;
    private const PREVIEW_MAX_CONNECTIONS = 200;

    /**
     * Typspezifische Angaben für die Kachel in der Übersicht: Lagepläne zählen
     * Ebenen und Marker, Boards liefern eine verkleinerte Vorschau (nur die
     * Geometrie, ohne Text), die Anzahl der Elemente, die letzte Änderung und
     * wer gerade daran arbeitet.
     *
     * @param array<int, array<int, array>> $activeByBoard aus activeBoardMembers()
     */
    private function overviewDetails(Map $map, array $activeByBoard): array
    {
        if ($map->isSeating()) {
            return [
                'seatCount' => SeatingPlanContent::seatCount($map),
                'showCount' => (int) $map->TicketShows()->count(),
                'editedAt'  => $map->LastEdited ? date('c', strtotime($map->LastEdited)) : null,
                'seatingPreview' => SeatingPlanContent::preview($map),
            ];
        }
        if ($map->Type !== 'board') {
            $layerIDs = $map->MapLayers()->column('ID');
            return [
                'layerCount'  => count($layerIDs),
                'markerCount' => $layerIDs ? MapPOI::get()->filter('ParentID', $layerIDs)->count() : 0,
            ];
        }

        $content = $this->decodeBoardContent($map);
        $keys = ['id', 'type', 'x', 'y', 'width', 'height', 'color', 'radius', 'borderWidth', 'borderStyle', 'borderColor', 'rotation'];
        $items = [];
        foreach (array_slice($content['items'], 0, self::PREVIEW_MAX_ITEMS) as $item) {
            if (is_array($item)) {
                // Statt des Texts nur, ob es welchen gibt — die Kachel deutet ihn als Zeilen an
                $items[] = array_intersect_key($item, array_flip($keys))
                    + ['hasText' => trim((string) ($item['text'] ?? '')) !== ''];
            }
        }

        return [
            'itemCount'     => count($content['items']),
            'editedAt'      => $map->LastEdited ? date('c', strtotime($map->LastEdited)) : null,
            'activeMembers' => $activeByBoard[$map->ID] ?? [],
            'preview'       => [
                'items'       => $items,
                'connections' => array_values(array_filter(
                    array_slice($content['connections'], 0, self::PREVIEW_MAX_CONNECTIONS),
                    'is_array'
                )),
            ],
        ];
    }

    /**
     * Wer gerade an welchem Board der Organisationen ist (BoardPresence, siehe
     * boardsync) — in einer Abfrage für alle Kacheln der Übersicht.
     *
     * @return array<int, array<int, array{memberId: int, name: string, avatarUrl: ?string}>>
     */
    private function activeBoardMembers(array $organizationIDs): array
    {
        $boardIDs = Map::get()->filter([
            'Type'     => 'board',
            'ParentID' => $organizationIDs ?: [0],
        ])->column('ID');
        if (!$boardIDs) {
            return [];
        }

        $byBoard = [];
        $active = BoardPresence::get()->filter([
            'MapID'                => $boardIDs,
            'LastSeen:GreaterThan' => BoardPresence::thresholdFor(BoardPresence::ACTIVE_SECONDS),
        ]);
        foreach ($active as $entry) {
            $member = $entry->Member();
            if (!$member || !$member->exists()) {
                continue;
            }
            $byBoard[$entry->MapID][] = [
                'memberId'  => (int) $member->ID,
                'name'      => $member->getDisplayName(),
                'avatarUrl' => $member->hasMethod('RenderProfileImage') ? $member->RenderProfileImage() : null,
            ];
        }
        return $byBoard;
    }

    /**
     * Ob Bilder auf diesem Board möglich sind: Sie liegen im Bunny-Speicher der
     * Organisation (derselbe wie für das Foto-Totem). Fehlt er, zeigt das Board
     * einen Hinweis — und wer die Organisation verwalten darf, kann ihn dort einrichten.
     */
    private function imageStorageInfo(Map $board, Member $member): array
    {
        $org = $board->Parent();
        $config = PhotoStorageConfig::forOrganization((int) $board->ParentID);
        return [
            'configured'        => $config && $config->isComplete(),
            'canManage'         => $org->exists() && $member->hasOrgPermission($org, OrgPermissions::ORG_MANAGE_SETTINGS),
            'organizationId'    => (int) $board->ParentID,
            'organizationTitle' => $org->exists() ? $org->Title : null,
        ];
    }

    /**
     * POST /api/v1/maps/boardimage/$ID (multipart: file) — ein Bild für das Board
     * in den Bunny-Speicher der Organisation hochladen. Das Element dazu legt der
     * Client an und speichert es wie jedes andere mit `saveboard` (`imageId`).
     * Dasselbe Bild auf demselben Board wird nur einmal gespeichert.
     */
    public function boardimage(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $board = Map::get()->byID((int) $request->param('ID'));
        if (!$board || !$board->exists() || $board->isSitePlan()) {
            return $this->errorResponse('Board nicht gefunden', 404);
        }
        if (!$this->canManageMap($board, $member)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }
        $config = PhotoStorageConfig::forOrganization((int) $board->ParentID);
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
        if ($file['size'] > self::BOARD_IMAGE_MAX_SIZE) {
            return $this->errorResponse('Das Bild darf höchstens 15 MB groß sein', 400);
        }
        $mime = mime_content_type($file['tmp_name']);
        $extension = self::BOARD_IMAGE_TYPES[$mime] ?? null;
        $size = $extension ? getimagesize($file['tmp_name']) : false;
        if (!$extension || !$size) {
            return $this->errorResponse('Nur JPEG, PNG und WebP werden angenommen', 400);
        }

        $hash = sha1_file($file['tmp_name']);
        $image = BoardImage::get()->filter(['MapID' => $board->ID, 'Hash' => $hash])->first();
        if (!$image) {
            $image = BoardImage::create([
                'MapID'        => $board->ID,
                'UploadedByID' => $member->ID,
                'StoragePath'  => sprintf(
                    'boards/%d/%d/%s.%s',
                    $board->ParentID,
                    $board->ID,
                    bin2hex(random_bytes(16)),
                    $extension
                ),
                'Hash'         => $hash,
                'Width'        => (int) $size[0],
                'Height'       => (int) $size[1],
                'FileSize'     => (int) $file['size'],
            ]);
            try {
                $config->client()->upload($file['tmp_name'], $image->StoragePath, $mime);
            } catch (\RuntimeException $e) {
                return $this->errorResponse($e->getMessage(), 502);
            }
            $image->write();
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
     * GET /api/v1/maps/boardimages/$ID — frische (neu signierte) Links aller
     * Bilder eines Boards; der Client fragt sie ab, wenn ein Link abgelaufen ist.
     */
    public function boardimages(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $board = Map::get()->byID((int) $request->param('ID'));
        if (!$board || !$board->exists() || $board->isSitePlan() || !$this->canViewMap($board, $member)) {
            return $this->errorResponse('Board nicht gefunden', 404);
        }
        $event = $board->EventID ? $board->Event() : null;
        if ($event && $event->exists() && !$event->isInternalFor($member)) {
            return $this->errorResponse('Board nicht gefunden', 404);
        }

        return $this->jsonResponse([
            'images'  => BoardImage::urlsForBoard($board),
            'storage' => $this->imageStorageInfo($board, $member),
        ]);
    }

    /** Bearbeiten-Recht im Text-Totem je Plan-Typ (OrgPermissions::TEXT_GROUPS) */
    private const EDIT_CODES = [
        Map::TYPE_MAP     => OrgPermissions::TEXT_SITEPLANS_EDIT,
        Map::TYPE_BOARD   => OrgPermissions::TEXT_BOARDS_EDIT,
        Map::TYPE_SEATING => OrgPermissions::TEXT_SEATING_EDIT,
    ];

    /**
     * Plan ansehen: wie seine Seite im Text-Totem (Rechte je Seitentyp,
     * Sichtbarkeit nach Rollen, nicht im Papierkorb). Pläne ohne Seite (gibt es
     * nach dev/build eigentlich nicht mehr): Mitglieder der Organisation.
     */
    private function canViewMap(Map $map, Member $member): bool
    {
        $page = $map->textPage();
        if (!$page) {
            return in_array((int) $map->ParentID, array_map('intval', $member->getOrganizationIDs()), true);
        }
        $access = TextAccess::for($member, (int) $page->OrganizationID);
        return $access && $access->canView($page) && !$page->isTrashed();
    }

    /**
     * Plan bearbeiten (Inhalt, Ebenen, Marker, Hintergrund): wer die Seite im
     * Text-Totem bearbeiten darf — eine gesperrte Seite niemand. Pläne eines
     * Events zusätzlich, wer das Event verwalten darf.
     */
    private function canManageMap(Map $map, Member $member): bool
    {
        $page = $map->textPage();
        if ($page) {
            if ($page->isTrashed() || $page->isLocked()) {
                return false;
            }
            $access = TextAccess::for($member, (int) $page->OrganizationID);
            if ($access && $access->canEditPage($page)) {
                return true;
            }
        } elseif ($member->hasOrgPermission($map->Parent(), self::EDIT_CODES[$map->apiType()] ?? OrgPermissions::TEXT_SITEPLANS_EDIT)) {
            return true;
        }
        $event = $map->EventID ? $map->Event() : null;
        return $event && $event->exists() && $event->canBeManagedBy($member);
    }

    /** Ebenen und Marker bearbeiten: wie canManageMap() */
    private function canManageLayers(Map $map, Member $member): bool
    {
        return $this->canManageMap($map, $member);
    }

    /** Lageplan mit Ebenen und Markern im Format des MapRenderers */
    private function formatMap(Map $map): array
    {
        $layersData = [];
        foreach ($map->MapLayers() as $layer) {
            $poisData = [];
            foreach ($layer->POIs() as $poi) {
                $poiRoom = $poi->Room();
                $poisData[] = [
                    'id'          => $poi->ID,
                    'title'       => $poi->Title,
                    'description' => $poi->Description,
                    'active'      => (bool) $poi->Active,
                    'position'    => $poi->Coordinates,
                    'markerColor' => $poi->getMarkerColor(),
                    'markerText'  => $poi->getMarkerText(),
                    'type'        => $poi->Type ?: 'marker',
                    // Fläche: Eckpunkte als "lat,lng" wie position
                    'shape'       => $poi->Type === 'area'
                        ? array_map(fn (array $p) => $p[0] . ',' . $p[1], $poi->getShapePoints())
                        : null,
                    'roomId'      => ($poiRoom && $poiRoom->exists()) ? $poiRoom->ID : null,
                    'room'        => ($poiRoom && $poiRoom->exists()) ? [
                        'id'    => $poiRoom->ID,
                        'title' => $poiRoom->Title,
                    ] : null,
                ];
            }
            $layersData[] = [
                'id'         => $layer->ID,
                'title'      => $layer->Title,
                'active'     => (bool) $layer->Active,
                'imageUrl'   => $layer->Image()->exists() ? $layer->Image()->getAbsoluteURL() : '',
                'layerColor' => $layer->LayerColor ?: '#999999',
                'pois'       => $poisData,
            ];
        }

        $boardContent = $map->isBoard()
            ? $this->decodeBoardContent($map)
            : ['items' => [], 'connections' => []];
        $seating = $map->isSeating() ? SeatingPlanContent::decode($map) : null;

        return [
            'id'                    => $map->ID,
            'type'                  => $map->apiType(),
            'eventId'               => (int) $map->EventID ?: null,
            'seatingItems'          => $seating['items'] ?? [],
            'seatingWalls'          => $seating['walls'] ?? [],
            'seatingSettings'       => $seating['settings'] ?? null,
            'organizationId'        => $map->ParentID,
            'title'                 => $map->Title,
            'shortText'             => $map->ShortText,
            'backgroundImage'       => $map->BackgroundImage()->exists()
                ? $map->BackgroundImage()->getAbsoluteURL()
                : null,
            'coordinatesUpperLeft'  => $map->CoordinatesUpperLeft,
            'coordinatesUpperRight' => $map->CoordinatesUpperRight,
            'coordinatesLowerLeft'  => $map->CoordinatesLowerLeft,
            'coordinatesLowerRight' => $map->CoordinatesLowerRight,
            'layers'                => $layersData,
            'boardItems'            => $boardContent['items'],
            'boardConnections'      => $boardContent['connections'],
            'boardVersion'          => (int) $map->BoardVersion,
        ];
    }

    public function managedorgs(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        try {
            $managedOrgIDs = [];
            foreach ($member->getOrganizationIDs() as $orgID) {
                $orgCheck = Organization::get()->byID($orgID);
                if ($orgCheck && $orgCheck->exists() && $member->hasOrgPermission($orgCheck, OrgPermissions::TEXT_SEATING_EDIT)) {
                    $managedOrgIDs[] = $orgID;
                }
            }

            $orgs = Organization::get()->filter('ID', $managedOrgIDs ?: [0])->sort('Title ASC');
            $data = [];
            foreach ($orgs as $org) {
                $data[] = ['id' => $org->ID, 'title' => $org->Title, 'logoUrl' => $org->RenderLogo(40)];
            }

            $events = [];
            foreach (OrgEvent::get()->filter('OrganizationID', $member->getOrganizationIDs() ?: [0])->sort('Title', 'ASC') as $event) {
                if (!$this->canManageEventPlans($event, $member, Map::TYPE_SEATING)) {
                    continue;
                }
                $org = $event->Organization();
                $events[] = [
                    'id' => $event->ID,
                    'title' => $event->Title,
                    'organizationTitle' => $org->exists() ? $org->Title : '',
                ];
            }

            return $this->jsonResponse(['organizations' => $data, 'events' => $events]);
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Erlaubte Formen und Farben der Board-Elemente — die Gegenstücke stehen in
     * app/client/src/vue/utils/boardItems.js (BOARD_ITEM_TYPES / BOARD_COLORS).
     */
    private const BOARD_ITEM_TYPES = ['text', 'sticky', 'rect', 'ellipse', 'diamond', 'triangle', 'heart', 'cloud', 'image'];

    /** Board-Bilder: höchstens so groß (der Browser verkleinert vorher auf 2560px) */
    private const BOARD_IMAGE_MAX_SIZE = 15 * 1024 * 1024;

    private const BOARD_IMAGE_TYPES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    private const BOARD_ITEM_COLORS = [
        'default', 'gray', 'red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple', 'pink',
    ];

    private const BOARD_BORDER_STYLES = ['solid', 'dashed', 'longdashed'];

    /** 'auto' = Rahmenton der Füllfarbe, sonst eine Board-Farbe oder 'dark' (BORDER_COLORS in boardItems.js) */
    private const BOARD_BORDER_COLORS = [
        'auto', 'default', 'gray', 'red', 'orange', 'yellow', 'green', 'teal', 'blue', 'purple', 'pink', 'dark',
    ];

    /** Kleinster Bildausschnitt (Anteil des Originals) — MIN_CROP in boardItems.js */
    private const BOARD_MIN_CROP = 0.02;

    private const BOARD_ALIGN_X = ['left', 'center', 'right'];

    private const BOARD_ALIGN_Y = ['top', 'middle', 'bottom'];

    private const BOARD_CONNECTION_SIDES = ['n', 'e', 's', 'w'];

    private const BOARD_CONNECTION_SHAPES = ['elbow', 'curved'];

    private const BOARD_MIN_SIZE = 40;
    private const BOARD_MAX_SIZE = 2000;
    private const BOARD_MAX_RADIUS = 48;
    private const BOARD_MAX_BORDER_WIDTH = 12;
    private const BOARD_MAX_CONNECTIONS = 1000;

    /**
     * Board-Inhalt entpacken. Ältere Boards speichern nur eine Liste von
     * Elementen, neuere ein Objekt mit `items` und `connections`.
     *
     * @return array{items: array<int, mixed>, connections: array<int, mixed>}
     */
    private function decodeBoardContent(Map $map): array
    {
        $decoded = json_decode((string) $map->BoardContent, true);
        if (!is_array($decoded)) {
            return ['items' => [], 'connections' => []];
        }
        if (array_is_list($decoded)) {
            return ['items' => $decoded, 'connections' => []];
        }

        return [
            'items' => is_array($decoded['items'] ?? null) ? $decoded['items'] : [],
            'connections' => is_array($decoded['connections'] ?? null) ? $decoded['connections'] : [],
        ];
    }

    /**
     * Bildausschnitt {x, y, w, h} als Anteile des Originals, auf das Bild begrenzt.
     * Ungültiges ergibt das ganze Bild.
     */
    private function cleanCrop(mixed $crop): array
    {
        $crop = is_array($crop) ? $crop : [];
        $number = fn (string $key, float $default) => is_numeric($crop[$key] ?? null) ? (float) $crop[$key] : $default;
        $width = max(self::BOARD_MIN_CROP, min(1.0, $number('w', 1.0)));
        $height = max(self::BOARD_MIN_CROP, min(1.0, $number('h', 1.0)));

        return [
            'x' => max(0.0, min(1.0 - $width, $number('x', 0.0))),
            'y' => max(0.0, min(1.0 - $height, $number('y', 0.0))),
            'w' => $width,
            'h' => $height,
        ];
    }

    /** POST /api/v1/maps/createboard {title, organizationId? | eventId?} */
    public function createboard(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $data = $this->getJsonBody();
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 255) {
            return $this->errorResponse('Bitte gib einen gültigen Titel ein.', 400);
        }

        $eventID = (int) ($data['eventId'] ?? 0);
        $orgID = (int) ($data['organizationId'] ?? 0);
        if (($eventID > 0) === ($orgID > 0)) {
            return $this->errorResponse('Wähle genau eine Organisation oder ein Event.', 400);
        }

        if ($eventID > 0) {
            $event = OrgEvent::get()->byID($eventID);
            if (!$event || !$event->isInternalFor($member)) {
                return $this->errorResponse('Event nicht gefunden', 404);
            }
            if (!$this->canManageEventPlans($event, $member, Map::TYPE_BOARD)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }
            $orgID = (int) $event->OrganizationID;
        } else {
            $org = Organization::get()->byID($orgID);
            if (!$org || !in_array($orgID, array_map('intval', $member->getOrganizationIDs()), true)) {
                return $this->errorResponse('Organisation nicht gefunden', 404);
            }
            if (!$member->hasOrgPermission($org, OrgPermissions::TEXT_BOARDS_EDIT)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }
        }

        $board = Map::create([
            'Title' => $title,
            'Type' => 'board',
            'BoardContent' => '[]',
            'ParentID' => $orgID,
            'EventID' => $eventID ?: 0,
            'AuthorID' => $member->ID,
            'Active' => true,
        ]);
        $board->write();

        return $this->successResponse(['boardId' => $board->ID], 'Board erstellt');
    }

    /** POST /api/v1/maps/saveboard/$ID {title, items} */
    public function saveboard(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $board = Map::get()->byID((int) $request->param('ID'));
        if (!$board || !$board->exists() || $board->Type !== 'board') {
            return $this->errorResponse('Board nicht gefunden', 404);
        }
        if (!$this->canManageMap($board, $member)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $data = $this->getJsonBody();
        $title = trim((string) ($data['title'] ?? $board->Title));
        $items = $data['items'] ?? null;
        $connections = $data['connections'] ?? [];
        $titleIsValid = $title !== '' && mb_strlen($title) <= 255;
        $itemsAreValid = is_array($items) && count($items) <= 500;
        $connectionsAreValid = is_array($connections) && count($connections) <= self::BOARD_MAX_CONNECTIONS;
        if (!$titleIsValid || !$itemsAreValid || !$connectionsAreValid) {
            return $this->errorResponse('Ungültiger Board-Inhalt.', 400);
        }

        $cleanItems = [];
        $itemIDs = [];
        // Bilder dürfen nur auf Bilder dieses Boards zeigen
        $boardImageIDs = array_map('intval', $board->BoardImages()->column('ID'));
        $usedImageIDs = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id'], $item['text'])) {
                return $this->errorResponse('Ungültiges Board-Element.', 400);
            }
            $id = mb_substr((string) $item['id'], 0, 80);
            $text = (string) $item['text'];
            if ($id === '' || isset($itemIDs[$id]) || mb_strlen($text) > 10000) {
                return $this->errorResponse('Ungültiges oder zu langes Board-Element.', 400);
            }
            // Unbekannte Typen/Farben fallen auf den Standard zurück, statt den
            // ganzen Speichervorgang zu verwerfen — alte Boards kennen nur Textkarten.
            $type = in_array($item['type'] ?? '', self::BOARD_ITEM_TYPES, true)
                ? (string) $item['type']
                : self::BOARD_ITEM_TYPES[0];
            $imageID = null;
            if ($type === 'image') {
                $imageID = (int) ($item['imageId'] ?? 0);
                // Bild fehlt (noch im Hochladen oder fremd): Element still weglassen
                if (!in_array($imageID, $boardImageIDs, true)) {
                    continue;
                }
                $usedImageIDs[$imageID] = $imageID;
                // Bilder tragen keinen Text
                $text = '';
            }
            $itemIDs[$id] = true;
            $color = in_array($item['color'] ?? '', self::BOARD_ITEM_COLORS, true)
                ? (string) $item['color']
                : self::BOARD_ITEM_COLORS[0];
            $borderStyle = in_array($item['borderStyle'] ?? '', self::BOARD_BORDER_STYLES, true)
                ? (string) $item['borderStyle']
                : self::BOARD_BORDER_STYLES[0];
            // Nur Haftnotizen beginnen links oben, alles andere mittig
            $defaultAlignX = $type === 'sticky' ? 'left' : 'center';
            $defaultAlignY = $type === 'sticky' ? 'top' : 'middle';
            $cleanItems[] = [
                'id' => $id,
                'type' => $type,
                'text' => $text,
                'x' => max(-100000, min(100000, (float) ($item['x'] ?? 0))),
                'y' => max(-100000, min(100000, (float) ($item['y'] ?? 0))),
                'width' => max(self::BOARD_MIN_SIZE, min(self::BOARD_MAX_SIZE, (float) ($item['width'] ?? 240))),
                'height' => max(self::BOARD_MIN_SIZE, min(self::BOARD_MAX_SIZE, (float) ($item['height'] ?? 160))),
                'color' => $color,
                'radius' => max(0, min(self::BOARD_MAX_RADIUS, (float) ($item['radius'] ?? 0))),
                'borderStyle' => $borderStyle,
                'borderWidth' => max(0, min(self::BOARD_MAX_BORDER_WIDTH, (float) ($item['borderWidth'] ?? 0))),
                'alignX' => in_array($item['alignX'] ?? '', self::BOARD_ALIGN_X, true)
                    ? (string) $item['alignX']
                    : $defaultAlignX,
                'alignY' => in_array($item['alignY'] ?? '', self::BOARD_ALIGN_Y, true)
                    ? (string) $item['alignY']
                    : $defaultAlignY,
                'rotation' => fmod(fmod((float) ($item['rotation'] ?? 0), 360) + 360, 360),
                'borderColor' => in_array($item['borderColor'] ?? '', self::BOARD_BORDER_COLORS, true)
                    ? (string) $item['borderColor']
                    : 'auto',
            ] + ($imageID !== null ? ['imageId' => $imageID, 'crop' => $this->cleanCrop($item['crop'] ?? null)] : []);
        }

        // Verbindungen hängen an zwei Elementen. Fehlt eines (z.B. weil es
        // zwischendurch gelöscht wurde), wird die Verbindung still verworfen
        // statt das ganze Speichern abzulehnen.
        $cleanConnections = [];
        $connectionIDs = [];
        foreach ($connections as $connection) {
            if (!is_array($connection)) {
                continue;
            }
            $id = mb_substr((string) ($connection['id'] ?? ''), 0, 80);
            $fromID = mb_substr((string) ($connection['fromId'] ?? ''), 0, 80);
            $toID = mb_substr((string) ($connection['toId'] ?? ''), 0, 80);
            $idIsUsable = $id !== '' && !isset($connectionIDs[$id]);
            $endsExist = isset($itemIDs[$fromID], $itemIDs[$toID]) && $fromID !== $toID;
            if (!$idIsUsable || !$endsExist) {
                continue;
            }
            $connectionIDs[$id] = true;
            $axis = $connection['offsetAxis'] ?? null;
            $offsetAxis = in_array($axis, ['x', 'y'], true) && is_numeric($connection['offset'] ?? null)
                ? (string) $axis
                : null;
            $cleanConnections[] = [
                'id' => $id,
                'fromId' => $fromID,
                'fromSide' => in_array($connection['fromSide'] ?? '', self::BOARD_CONNECTION_SIDES, true)
                    ? (string) $connection['fromSide']
                    : 'e',
                'toId' => $toID,
                'toSide' => in_array($connection['toSide'] ?? '', self::BOARD_CONNECTION_SIDES, true)
                    ? (string) $connection['toSide']
                    : 'w',
                'color' => in_array($connection['color'] ?? '', self::BOARD_ITEM_COLORS, true)
                    ? (string) $connection['color']
                    : self::BOARD_ITEM_COLORS[0],
                'borderStyle' => in_array($connection['borderStyle'] ?? '', self::BOARD_BORDER_STYLES, true)
                    ? (string) $connection['borderStyle']
                    : self::BOARD_BORDER_STYLES[0],
                'borderWidth' => max(1, min(self::BOARD_MAX_BORDER_WIDTH, (float) ($connection['borderWidth'] ?? 2))),
                'shape' => in_array($connection['shape'] ?? '', self::BOARD_CONNECTION_SHAPES, true)
                    ? (string) $connection['shape']
                    : self::BOARD_CONNECTION_SHAPES[0],
                'arrowStart' => (bool) ($connection['arrowStart'] ?? false),
                'arrowEnd' => (bool) ($connection['arrowEnd'] ?? true),
                // Seitlich verschobener Zwischenabschnitt; ohne gültige Achse automatisch
                'offset' => $offsetAxis === null ? null : max(-100000, min(100000, (float) $connection['offset'])),
                'offsetAxis' => $offsetAxis,
            ];
        }

        $content = json_encode(
            ['items' => $cleanItems, 'connections' => $cleanConnections],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($content === false || strlen($content) > 1000000) {
            return $this->errorResponse('Der Board-Inhalt ist zu groß.', 400);
        }

        // Hat zwischendurch jemand anders gespeichert, gewinnt niemand blind:
        // der Client bekommt den aktuellen Stand zurück, mischt ihn und schickt erneut
        $clientVersion = isset($data['version']) ? (int) $data['version'] : null;
        if ($clientVersion !== null && $clientVersion !== (int) $board->BoardVersion) {
            $current = $this->decodeBoardContent($board);

            return $this->jsonResponse([
                'success' => false,
                'conflict' => true,
                'error' => 'Das Board wurde zwischenzeitlich geändert.',
                'version' => (int) $board->BoardVersion,
                'title' => $board->Title,
                'items' => $current['items'],
                'connections' => $current['connections'],
                'images' => BoardImage::urlsForBoard($board),
            ], 409);
        }

        $board->Title = $title;
        $board->BoardContent = $content;
        $board->BoardVersion = (int) $board->BoardVersion + 1;
        $board->write();
        BoardImage::pruneUnused($board, array_values($usedImageIDs));

        return $this->successResponse(['version' => (int) $board->BoardVersion], 'Board gespeichert');
    }

    /**
     * POST /api/v1/maps/createseating {title, eventId | organizationId, sourceId?}
     *
     * Ein Sitzplan gehört entweder einer Organisation — eine wiederverwendbare
     * Vorlage, z.B. der Saal im Gemeindehaus, Tab "Allgemein" — oder einem Event;
     * gebucht wird nur auf Sitzplänen eines Events. Mit `sourceId` wird ein
     * vorhandener Sitzplan der eigenen Organisationen kopiert (samt Grundriss-
     * Bildern, {@see SeatingPlanContent::copy()}).
     */
    public function createseating(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $data = $this->getJsonBody();
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '' || mb_strlen($title) > 255) {
            return $this->errorResponse('Bitte gib einen gültigen Titel ein.', 400);
        }

        $eventID = (int) ($data['eventId'] ?? 0);
        $orgID = (int) ($data['organizationId'] ?? 0);
        if (($eventID > 0) === ($orgID > 0)) {
            return $this->errorResponse('Wähle genau eine Organisation oder ein Event.', 400);
        }
        if ($eventID > 0) {
            $event = OrgEvent::get()->byID($eventID);
            if (!$event || !$event->isInternalFor($member)) {
                return $this->errorResponse('Event nicht gefunden', 404);
            }
            if (!$this->canManageEventPlans($event, $member, Map::TYPE_SEATING)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }
            $orgID = (int) $event->OrganizationID;
        } else {
            $org = Organization::get()->byID($orgID);
            if (!$org || !in_array($orgID, array_map('intval', $member->getOrganizationIDs()), true)) {
                return $this->errorResponse('Organisation nicht gefunden', 404);
            }
            if (!$member->hasOrgPermission($org, OrgPermissions::TEXT_SEATING_EDIT)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }
        }

        $sourceID = (int) ($data['sourceId'] ?? 0);
        if ($sourceID > 0) {
            $source = Map::get()->filter([
                'ID' => $sourceID,
                'ParentID' => $member->getOrganizationIDs() ?: [0],
            ])->first();
            if (!$source || !$source->isSeating()) {
                return $this->errorResponse('Vorlage nicht gefunden', 404);
            }
            $copy = SeatingPlanContent::copy($source, $orgID, $eventID, $title, (int) $member->ID);
            return $this->successResponse([
                'seatingId' => (int) $copy['plan']->ID,
                'droppedImages' => $copy['droppedImages'],
            ], 'Sitzplan kopiert');
        }

        $plan = Map::create([
            'Title' => $title,
            'Type' => Map::TYPE_SEATING,
            'BoardContent' => json_encode(['items' => [], 'walls' => [], 'settings' => []]),
            'ParentID' => $orgID,
            'EventID' => $eventID,
            'AuthorID' => $member->ID,
            'Active' => true,
        ]);
        $plan->write();

        return $this->successResponse(['seatingId' => (int) $plan->ID, 'droppedImages' => 0], 'Sitzplan erstellt');
    }

    /**
     * POST /api/v1/maps/saveseating/$ID {title, items, walls, settings, version}
     *
     * Wie saveboard: der Client schickt den ganzen Plan; hat jemand anders
     * zwischendurch gespeichert (version weicht ab), kommt 409 mit dem aktuellen
     * Stand zurück, den der Client einmischt und erneut schickt.
     *
     * Sitze, auf die schon Buchungen verweisen, dürfen trotzdem gelöscht werden —
     * die Buchungen behalten ihre Platzbeschriftung, in der Verwaltung erscheinen
     * sie dann als "nicht mehr im Plan". Die Antwort meldet solche Sitze
     * (`orphanedSeats`), damit der Editor warnen kann.
     */
    public function saveseating(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $plan = Map::get()->byID((int) $request->param('ID'));
        if (!$plan || !$plan->exists() || !$plan->isSeating()) {
            return $this->errorResponse('Sitzplan nicht gefunden', 404);
        }
        if (!$this->canManageMap($plan, $member)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $data = $this->getJsonBody();
        $title = trim((string) ($data['title'] ?? $plan->Title));
        if ($title === '' || mb_strlen($title) > 255) {
            return $this->errorResponse('Bitte gib einen gültigen Titel ein.', 400);
        }

        $imageIDs = array_map('intval', $plan->BoardImages()->column('ID'));
        $clean = SeatingPlanContent::clean($data['items'] ?? null, $data['walls'] ?? [], $data['settings'] ?? [], $imageIDs);
        if (is_string($clean)) {
            return $this->errorResponse($clean, 400);
        }

        $clientVersion = isset($data['version']) ? (int) $data['version'] : null;
        if ($clientVersion !== null && $clientVersion !== (int) $plan->BoardVersion) {
            $current = SeatingPlanContent::decode($plan);
            return $this->jsonResponse([
                'success' => false,
                'conflict' => true,
                'error' => 'Der Sitzplan wurde zwischenzeitlich geändert.',
                'version' => (int) $plan->BoardVersion,
                'title' => $plan->Title,
                'items' => $current['items'],
                'walls' => $current['walls'],
                'settings' => $current['settings'],
                'images' => BoardImage::urlsForBoard($plan),
            ], 409);
        }

        $content = json_encode(
            ['items' => $clean['items'], 'walls' => $clean['walls'], 'settings' => $clean['settings']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($content === false || strlen($content) > 4000000) {
            return $this->errorResponse('Der Sitzplan ist zu groß.', 400);
        }

        $plan->Title = $title;
        $plan->BoardContent = $content;
        $plan->BoardVersion = (int) $plan->BoardVersion + 1;
        $plan->write();
        BoardImage::pruneUnused($plan, $clean['usedImageIDs']);

        // Gebuchte Sitze, die es im Plan nicht mehr gibt
        $seatIDs = [];
        foreach ($clean['items'] as $item) {
            if ($item['type'] === 'seat') {
                $seatIDs[$item['id']] = true;
            }
        }
        $orphaned = [];
        foreach (TicketBookingSeat::get()->filter('ShowID', $plan->TicketShows()->column('ID') ?: [0]) as $seat) {
            if (!isset($seatIDs[$seat->SeatID])) {
                $orphaned[$seat->SeatID] = $seat->SeatLabel;
            }
        }

        return $this->successResponse([
            'version' => (int) $plan->BoardVersion,
            'orphanedSeats' => array_values($orphaned),
        ], 'Sitzplan gespeichert');
    }

    /**
     * POST /api/v1/maps/boardsync/$ID {version, cursor?: {x, y}, leave?: bool}
     *
     * Ein Aufruf für beides: er frischt die eigene Anwesenheit auf und liefert
     * die der anderen zurück — und den Board-Inhalt nur dann, wenn sich die
     * Version seit dem Stand des Clients geändert hat. Zwei getrennte
     * Endpunkte würden die Zahl der Anfragen beim Abfragen im Sekundentakt
     * ohne Gegenwert verdoppeln.
     */
    public function boardsync(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $board = Map::get()->byID((int) $request->param('ID'));
        if (!$board || !$board->exists() || $board->Type !== 'board') {
            return $this->errorResponse('Board nicht gefunden', 404);
        }
        if (!$this->canViewMap($board, $member)) {
            return $this->errorResponse('Zugriff verweigert', 403);
        }

        $data = $this->getJsonBody();

        if (!empty($data['leave'])) {
            $presence = BoardPresence::get()->filter(['MapID' => $board->ID, 'MemberID' => $member->ID])->first();
            $presence?->delete();

            return $this->jsonResponse(['version' => (int) $board->BoardVersion, 'presence' => []]);
        }

        $cursor = is_array($data['cursor'] ?? null) ? $data['cursor'] : null;
        $presence = BoardPresence::forBoard((int) $board->ID, (int) $member->ID);
        $presence->HasCursor = $cursor !== null;
        $presence->CursorX = $cursor === null ? 0 : max(-100000, min(100000, (float) ($cursor['x'] ?? 0)));
        $presence->CursorY = $cursor === null ? 0 : max(-100000, min(100000, (float) ($cursor['y'] ?? 0)));
        $presence->LastSeen = DBDatetime::now()->Rfc2822();
        $presence->write();

        BoardPresence::get()
            ->filter([
                'MapID' => $board->ID,
                'LastSeen:LessThan' => BoardPresence::thresholdFor(BoardPresence::PRUNE_SECONDS),
            ])
            ->removeAll();

        $others = [];
        $active = BoardPresence::get()->filter([
            'MapID' => $board->ID,
            'MemberID:not' => $member->ID,
            'LastSeen:GreaterThan' => BoardPresence::thresholdFor(BoardPresence::ACTIVE_SECONDS),
        ]);
        foreach ($active as $entry) {
            $other = $entry->Member();
            if (!$other || !$other->exists()) {
                continue;
            }
            $others[] = [
                'memberId' => (int) $other->ID,
                'name' => $other->getDisplayName(),
                'avatarUrl' => $other->hasMethod('RenderProfileImage') ? $other->RenderProfileImage() : null,
                'cursor' => $entry->HasCursor
                    ? ['x' => (float) $entry->CursorX, 'y' => (float) $entry->CursorY]
                    : null,
            ];
        }

        $response = ['version' => (int) $board->BoardVersion, 'presence' => $others];

        $clientVersion = isset($data['version']) ? (int) $data['version'] : -1;
        if ($clientVersion !== (int) $board->BoardVersion) {
            $content = $this->decodeBoardContent($board);
            $response['title'] = $board->Title;
            $response['items'] = $content['items'];
            $response['connections'] = $content['connections'];
            $response['images'] = BoardImage::urlsForBoard($board);
        }

        return $this->jsonResponse($response);
    }

    public function deletemap(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        try {
            $mapID = $request->param('ID');
            $map   = Map::get()->byID($mapID);

            if (!$map || !$map->exists()) {
                return $this->errorResponse('Lageplan nicht gefunden', 404);
            }

            if (!$this->canManageMap($map, $member)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }

            // Pläne sind Seiten im Text-Totem: in deren Papierkorb statt endgültig löschen
            if ($page = $map->textPage()) {
                $page->moveToTrash($member);
                TextPageActivity::log($page, $member, 'trash');
                return $this->successResponse([], 'Lageplan in den Papierkorb verschoben');
            }
            $map->delete();

            return $this->successResponse([], 'Lageplan gelöscht');
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler beim Löschen: ' . $e->getMessage(), 500);
        }
    }

    public function createmap(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        try {
            $data = $this->getJsonBody();

            if (empty($data['title'])) {
                return $this->errorResponse('Titel ist erforderlich', 400);
            }

            $orgID = (int) ($data['organizationId'] ?? 0);
            $org   = Organization::get()->byID($orgID);
            if (!$org || !$org->exists()) {
                return $this->errorResponse('Organisation nicht gefunden', 404);
            }

            if (!$member->hasOrgPermission($org, OrgPermissions::TEXT_SITEPLANS_EDIT)) {
                return $this->errorResponse('Keine Berechtigung für diese Organisation', 403);
            }

            $map                       = Map::create();
            $map->Title                = $data['title'];
            $map->ShortText            = $data['shortText'] ?? '';
            $map->ParentID             = $orgID;
            $map->AuthorID             = $member->ID;
            $map->CoordinatesUpperLeft  = $data['coordinatesUpperLeft'] ?? '';
            $map->CoordinatesUpperRight = $data['coordinatesUpperRight'] ?? '';
            $map->CoordinatesLowerLeft  = $data['coordinatesLowerLeft'] ?? '';
            $map->CoordinatesLowerRight = $data['coordinatesLowerRight'] ?? '';
            $map->Active               = true;
            $map->write();

            return $this->successResponse(['mapId' => $map->ID], 'Lageplan erstellt');
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler beim Erstellen: ' . $e->getMessage(), 500);
        }
    }

    /** POST /api/v1/maps/updatemap/$ID {title?, shortText?} — Titel und Beschreibung ändern */
    public function updatemap(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        $map = Map::get()->byID((int) $request->param('ID'));
        if (!$map || !$map->exists()) {
            return $this->errorResponse('Lageplan nicht gefunden', 404);
        }

        if (!$this->canManageMap($map, $member)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $data = $this->getJsonBody();
        if (array_key_exists('title', $data)) {
            $title = trim((string) $data['title']);
            if ($title === '') {
                return $this->errorResponse('Titel ist erforderlich', 400);
            }
            if (mb_strlen($title) > 255) {
                return $this->errorResponse('Der Titel ist zu lang', 400);
            }
            $map->Title = $title;
        }
        if (array_key_exists('shortText', $data)) {
            $map->ShortText = trim((string) $data['shortText']);
        }

        // Eckkoordinaten: alle vier oder keine; vorhandene Marker werden mit umgerechnet
        $corners = null;
        if (isset($data['coordinates']) && is_array($data['coordinates'])) {
            $corners = [];
            foreach (['UL', 'UR', 'LL', 'LR'] as $key) {
                $value = trim((string) ($data['coordinates'][$key] ?? ''));
                if ($value !== '' && !Map::parseCoordinates($value)) {
                    return $this->errorResponse('Ungültige Koordinaten: "' . $value . '" (Format: Breitengrad, Längengrad)', 400);
                }
                $corners[$key] = $value;
            }
            $filled = count(array_filter($corners, fn ($v) => $v !== ''));
            if ($filled !== 0 && $filled !== 4) {
                return $this->errorResponse('Bitte alle vier Eckkoordinaten angeben oder alle leer lassen', 400);
            }
        }

        $map->write();
        if ($corners !== null) {
            $map->changeCorners($corners);
        }

        return $this->successResponse([], 'Lageplan gespeichert');
    }

    public function uploadbackgroundimage(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        try {
            $mapID = $request->param('ID');
            $map   = Map::get()->byID($mapID);

            if (!$map || !$map->exists()) {
                return $this->errorResponse('Lageplan nicht gefunden', 404);
            }

            if (!$this->canManageMap($map, $member)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }

            if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                return $this->errorResponse('Keine Datei hochgeladen', 400);
            }

            $validator = new Upload_Validator();
            $validator->setAllowedExtensions(['jpg', 'jpeg', 'png', 'webp']);
            $validator->setAllowedMaxFileSize(10 * 1024 * 1024);

            $upload = new Upload();
            $upload->setValidator($validator);

            $file   = new Image();
            $result = $upload->loadIntoFile($_FILES['image'], $file, 'Maps');

            if (!$result) {
                return $this->errorResponse('Upload-Fehler: ' . implode(', ', $upload->getErrors()), 400);
            }

            $file->write();
            $file->publishSingle();

            $map->BackgroundImageID = $file->ID;
            $map->write();

            return $this->successResponse(['imageUrl' => $file->getAbsoluteURL()], 'Bild hochgeladen');
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler: ' . $e->getMessage(), 500);
        }
    }

    public function deletelayer(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        try {
            $layerID = $request->param('ID');
            $layer   = MapLayer::get()->byID($layerID);

            if (!$layer || !$layer->exists()) {
                return $this->errorResponse('Ebene nicht gefunden', 404);
            }

            $layerMap = $layer->Parent();
            $layerOrg = ($layerMap && $layerMap->exists()) ? $layerMap->Parent() : null;
            if (!$layerOrg || !$layerOrg->exists() || !$this->canManageLayers($layerMap, $member)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }

            $layer->delete();

            return $this->successResponse([], 'Ebene gelöscht');
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler beim Löschen: ' . $e->getMessage(), 500);
        }
    }

    public function savelayer(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        try {
            $layerID = $request->param('ID');
            if (!$layerID) {
                return $this->errorResponse('Keine Layer-ID angegeben', 400);
            }

            $layer = MapLayer::get()->byID($layerID);
            if (!$layer || !$layer->exists()) {
                return $this->errorResponse('Ebene nicht gefunden', 404);
            }

            $layerMap = $layer->Parent();
            $layerOrg = ($layerMap && $layerMap->exists()) ? $layerMap->Parent() : null;
            if (!$layerOrg || !$layerOrg->exists() || !$this->canManageLayers($layerMap, $member)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }

            $data = $this->getJsonBody();
            if (!$data) {
                return $this->errorResponse('Ungültige Daten', 400);
            }

            if (isset($data['title'])) {
                $layer->Title = $data['title'];
            }
            if (isset($data['description'])) {
                $layer->Description = $data['description'];
            }
            if (isset($data['layerColor'])) {
                $layer->LayerColor = $data['layerColor'];
            }
            if (isset($data['active'])) {
                $layer->Active = (bool) $data['active'];
            }

            $sentPoiIds = [];

            if (isset($data['pois']) && is_array($data['pois'])) {
                foreach ($data['pois'] as $poiData) {
                    $isNew = !empty($poiData['isNew']);

                    if ($isNew) {
                        $poi           = MapPOI::create();
                        $poi->ParentID = $layer->ID;
                        $poi->Active   = true;
                    } else {
                        if (!isset($poiData['id'])) {
                            continue;
                        }
                        $poi = MapPOI::get()->byID((int) $poiData['id']);
                        if (!$poi || $poi->ParentID != $layer->ID) {
                            continue;
                        }
                    }

                    if (isset($poiData['title'])) {
                        $poi->Title = $poiData['title'];
                    }
                    if (isset($poiData['description'])) {
                        $poi->Description = $poiData['description'];
                    }
                    if (isset($poiData['position'])) {
                        $poi->Coordinates = $poiData['position'];
                    }
                    if (isset($poiData['markerColor'])) {
                        $poi->MarkerColor = $poiData['markerColor'];
                    }
                    if (isset($poiData['markerText'])) {
                        $poi->MarkerText = $poiData['markerText'];
                    }
                    if (isset($poiData['active'])) {
                        $poi->Active = (bool) $poiData['active'];
                    }

                    $type = $poiData['type'] ?? 'marker';
                    if ($type === 'area') {
                        // Räume als Fläche gibt es nur auf Lageplänen eines Events
                        if (!$layerMap->EventID) {
                            return $this->errorResponse('Räume als Fläche gibt es nur auf Lageplänen eines Events', 400);
                        }
                        $points = [];
                        foreach (is_array($poiData['shape'] ?? null) ? $poiData['shape'] : [] as $value) {
                            $point = Map::parseCoordinates(is_string($value) ? $value : null);
                            if ($point) {
                                $points[] = $point;
                            }
                        }
                        if (count($points) < 3 || count($points) > MapPOI::MAX_SHAPE_POINTS) {
                            return $this->errorResponse(sprintf('Der Raum „%s“ braucht mindestens 3 Eckpunkte', $poiData['title'] ?? ''), 400);
                        }
                        $poi->Type = 'area';
                        $poi->RoomID = 0;
                        $poi->setShapePoints($points);
                    } elseif ($type === 'room') {
                        $roomID = (int) ($poiData['roomId'] ?? 0);
                        $room   = $roomID ? Room::get()->byID($roomID) : null;
                        if (!$room || !$room->exists() || (int) $room->OrganizationID !== (int) $layerOrg->ID) {
                            return $this->errorResponse('Ungültiger oder fremder Raum für Raummarker', 400);
                        }
                        $poi->Type   = 'room';
                        $poi->RoomID = $roomID;
                    } else {
                        $poi->Type   = 'marker';
                        $poi->RoomID = 0;
                        $poi->Shape  = null;
                    }

                    $poi->write();
                    $sentPoiIds[] = $poi->ID; // Track real ID (handles both new and existing)
                }

                foreach ($layer->POIs() as $existingPOI) {
                    if (!in_array($existingPOI->ID, $sentPoiIds)) {
                        $existingPOI->delete();
                    }
                }
            }

            $layer->write();

            return $this->successResponse([], 'Ebene gespeichert');
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler beim Speichern: ' . $e->getMessage(), 500);
        }
    }

    public function uploadlayerimage(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        try {
            $layerID = $request->param('ID');
            $layer   = MapLayer::get()->byID($layerID);

            if (!$layer || !$layer->exists()) {
                return $this->errorResponse('Ebene nicht gefunden', 404);
            }

            $layerMap = $layer->Parent();
            $layerOrg = ($layerMap && $layerMap->exists()) ? $layerMap->Parent() : null;
            if (!$layerOrg || !$layerOrg->exists() || !$this->canManageLayers($layerMap, $member)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }

            if (!isset($_FILES['image']) || $_FILES['image']['error'] !== UPLOAD_ERR_OK) {
                return $this->errorResponse('Keine Datei hochgeladen', 400);
            }

            $validator = new Upload_Validator();
            $validator->setAllowedExtensions(['jpg', 'jpeg', 'png', 'webp']);
            $validator->setAllowedMaxFileSize(10 * 1024 * 1024);

            $upload = new Upload();
            $upload->setValidator($validator);

            $file   = new Image();
            $result = $upload->loadIntoFile($_FILES['image'], $file, 'MapLayers');

            if (!$result) {
                return $this->errorResponse('Upload-Fehler: ' . implode(', ', $upload->getErrors()), 400);
            }

            $file->write();
            $file->publishSingle();

            $layer->ImageID = $file->ID;
            $layer->write();

            return $this->successResponse(['imageUrl' => $file->getAbsoluteURL()], 'Bild hochgeladen');
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler: ' . $e->getMessage(), 500);
        }
    }

    public function createlayer(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        try {
            $mapID = $request->param('ID');
            $map   = Map::get()->byID($mapID);

            if (!$map || !$map->exists()) {
                return $this->errorResponse('Lageplan nicht gefunden', 404);
            }

            if (!$this->canManageLayers($map, $member)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }

            $data = $this->getJsonBody();

            $layer             = MapLayer::create();
            $layer->Title      = $data['title'] ?? 'Neue Ebene';
            $layer->Description = $data['description'] ?? '';
            $layer->LayerColor = $data['layerColor'] ?? '#999999';
            $layer->ParentID   = $map->ID;
            $layer->Active     = true;
            $layer->SortOrder  = $map->MapLayers()->count();
            $layer->write();

            return $this->successResponse([
                'layerId' => $layer->ID,
                'layer'   => [
                    'id'         => $layer->ID,
                    'title'      => $layer->Title,
                    'active'     => true,
                    'imageUrl'   => '',
                    'layerColor' => $layer->LayerColor,
                    'pois'       => [],
                ],
            ], 'Ebene erstellt');
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler: ' . $e->getMessage(), 500);
        }
    }

    /** POST /api/v1/maps/reorderlayers/$ID — body: { layerIds: [id, id, ...] } in the new display order */
    public function reorderlayers(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }

        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }

        try {
            $mapID = $request->param('ID');
            $map   = Map::get()->byID($mapID);

            if (!$map || !$map->exists()) {
                return $this->errorResponse('Lageplan nicht gefunden', 404);
            }

            if (!$this->canManageLayers($map, $member)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }

            $data = $this->getJsonBody();
            $layerIDs = $data['layerIds'] ?? null;
            if (!is_array($layerIDs)) {
                return $this->errorResponse('Ungültige Daten', 400);
            }

            foreach ($layerIDs as $sortOrder => $layerID) {
                $layer = MapLayer::get()->byID((int) $layerID);
                if (!$layer || $layer->ParentID != $map->ID) {
                    continue; // ignore stray/foreign IDs rather than failing the whole reorder
                }
                $layer->SortOrder = $sortOrder;
                $layer->write();
            }

            return $this->successResponse([], 'Reihenfolge gespeichert');
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler beim Speichern der Reihenfolge: ' . $e->getMessage(), 500);
        }
    }

    // ---------------------------------------------------------------------
    // Lagepläne eines Events (OrgEvent): ausgeliehene Objekte platzieren
    // ---------------------------------------------------------------------

    /** Event per ID oder URL-Segment — nur für Mitglieder der Organisation */
    private function findEventFor(string $key, Member $member): ?OrgEvent
    {
        $event = ctype_digit($key)
            ? OrgEvent::get()->byID((int) $key)
            : ($key !== '' ? OrgEvent::get()->filter('URLSegment', $key)->first() : null);
        return $event && $event->isInternalFor($member) ? $event : null;
    }

    /**
     * Pläne eines Events anlegen und Objekte platzieren darf, wer das Event
     * verwalten oder Pläne dieses Typs im Text-Totem bearbeiten darf
     */
    private function canManageEventPlans(OrgEvent $event, Member $member, string $type = Map::TYPE_MAP): bool
    {
        return $event->canBeManagedBy($member)
            || $member->hasOrgPermission($event->Organization(), self::EDIT_CODES[$type] ?? OrgPermissions::TEXT_SITEPLANS_EDIT);
    }

    /**
     * Alle Objekte aus den Ausleihen des Events (ohne abgelehnte/stornierte), mit
     * Platz und Notiz. Objekte, die schon einen Eintrag haben, aber in keiner
     * Ausleihe mehr stehen, bleiben sichtbar — sonst ginge z.B. die DMX-Adresse
     * stillschweigend verloren. `Number` ist die laufende Nummer auf den Markern.
     */
    private function eventItems(OrgEvent $event): array
    {
        $placements = [];
        foreach ($event->ItemPlacements() as $placement) {
            $placements[(int) $placement->ItemID] = $placement;
        }

        $entries = [];
        foreach ($event->Rentals()->filter('Status', self::EVENT_RENTAL_STATUSES)->sort('Created', 'ASC') as $rental) {
            foreach ($rental->Items() as $item) {
                $entries[$item->ID] ??= $this->formatEventItem($item, $rental, $placements[$item->ID] ?? null);
            }
        }
        foreach ($placements as $itemID => $placement) {
            if (!isset($entries[$itemID]) && $placement->Item()->exists()) {
                $entries[$itemID] = $this->formatEventItem($placement->Item(), null, $placement);
            }
        }

        $entries = array_values($entries);
        usort($entries, fn ($a, $b) => strnatcasecmp((string) $a['Title'], (string) $b['Title'])
            ?: strnatcasecmp((string) $a['InventoryNumber'], (string) $b['InventoryNumber']));
        foreach ($entries as $i => &$entry) {
            $entry['Number'] = $i + 1;
        }
        return $entries;
    }

    private function formatEventItem(InventoryItem $item, ?InventoryRental $rental, ?OrgEventItemPlacement $placement): array
    {
        $type = $item->Type();
        $placed = $placement && $placement->isPlaced();
        return [
            'ItemID'            => $item->ID,
            'Title'             => $item->Title,
            'InventoryNumber'   => $item->InventoryNumber,
            'Type'              => $type && $type->exists() ? $type->Title : null,
            // Bilder des Objekts für den Detail-Dialog — Format wie im Inventar (Lightbox)
            'Images'            => $this->formatImages($item->Images()),
            'RentalID'          => $rental?->ID,
            'RentalStatus'      => $rental?->Status,
            'RentalStatusLabel' => $rental ? (InventoryRental::STATUS_LABELS[$rental->Status] ?? $rental->Status) : null,
            'Note'              => $placement ? (string) $placement->Note : '',
            // Eigener Text im Marker — leer: das Frontend zeigt die laufende Nummer
            'MarkerText'        => $placement ? (string) $placement->MarkerText : '',
            'MapID'             => $placed ? (int) $placement->MapID : null,
            'Position'          => $placed ? $placement->Coordinates : null,
        ];
    }

    /** Gesamter Stand für die Karten "Lagepläne" und "Inventar" der Event-Seite */
    private function formatEventPlans(OrgEvent $event, Member $member): array
    {
        $items = $this->eventItems($event);
        $placedCounts = array_count_values(array_filter(array_column($items, 'MapID')));

        $plans = [];
        foreach ($event->SitePlans()->sort('Title', 'ASC') as $map) {
            if (!$map->isSitePlan() || !$this->canViewMap($map, $member)) {
                continue;
            }
            $plans[] = [
                'ID'           => $map->ID,
                'PageHash'     => $map->textPage()?->Hash,
                'Title'        => $map->Title,
                'ThumbnailURL' => $map->BackgroundImage()->exists() ? $map->BackgroundImage()->FillMax(400, 300)->getURL() : null,
                'PlacedCount'  => $placedCounts[$map->ID] ?? 0,
            ];
        }

        // Vorlagen zum Kopieren: alle Lagepläne der eigenen Organisationen, auch die
        // anderer Events (z.B. der Plan vom letzten Jahr)
        $canManage = $this->canManageEventPlans($event, $member);
        $sources = [];
        if ($canManage) {
            $maps = Map::get()->filter(['ParentID' => $member->getOrganizationIDs() ?: [0], 'Active' => true])
                ->sort('Title', 'ASC');
            foreach ($maps as $map) {
                if (!$map->isSitePlan() || !$this->canViewMap($map, $member)) {
                    continue;
                }
                $mapEvent = $map->EventID ? $map->Event() : null;
                $sources[] = [
                    'ID'                => $map->ID,
                    'Title'             => $map->Title,
                    'OrganizationTitle' => $map->Parent()->exists() ? $map->Parent()->Title : null,
                    'EventTitle'        => $mapEvent && $mapEvent->exists() ? $mapEvent->Title : null,
                ];
            }
        }

        return [
            'plans'            => $plans,
            'copySources'      => $sources,
            'items'            => $items,
            'CanManage'        => $canManage,
            'CanRequestRental' => $member->hasOrgPermission($event->Organization(), OrgPermissions::INVENTORY_REQUEST_RENTAL),
        ];
    }

    /** GET /api/v1/maps/eventPlans/$ID — Lagepläne und ausgeliehene Objekte eines Events */
    public function eventPlans(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        $event = $this->findEventFor((string) $request->param('ID'), $member);
        if (!$event) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        return $this->jsonResponse($this->formatEventPlans($event, $member));
    }

    /**
     * POST /api/v1/maps/eventPlanCreate/$ID {Title, SourceMapID?}
     * Legt einen eigenen Lageplan des Events an — leer oder als Kopie eines Lageplans
     * der eigenen Organisationen (samt Ebenen und Markern). Antwort: { mapId, ...Stand }.
     * Das Hintergrundbild eines leeren Plans lädt das Frontend danach hoch.
     */
    public function eventPlanCreate(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $event = $this->findEventFor((string) $request->param('ID'), $member);
        if (!$event) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        if (!$this->canManageEventPlans($event, $member)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $body = $this->getJsonBody();
        $title = trim((string) ($body['Title'] ?? ''));
        if ($title === '') {
            return $this->errorResponse('Titel ist erforderlich', 400);
        }

        $sourceID = (int) ($body['SourceMapID'] ?? 0);
        if ($sourceID) {
            $source = Map::get()->filter(['ID' => $sourceID, 'ParentID' => $member->getOrganizationIDs() ?: [0]])->first();
            if (!$source || !$source->isSitePlan()) {
                return $this->errorResponse('Vorlage nicht gefunden', 404);
            }
            $map = $source->copyForEvent($event, $title, $member->ID);
        } else {
            $map = Map::create([
                'Title'    => $title,
                'ParentID' => $event->OrganizationID,
                'EventID'  => $event->ID,
                'AuthorID' => $member->ID,
                'Active'   => true,
            ]);
            $map->write();
        }

        return $this->successResponse(['mapId' => $map->ID] + $this->formatEventPlans($event, $member), 'Lageplan angelegt');
    }

    /**
     * POST /api/v1/maps/eventPlacementSave/$ID {ItemID, MapID?, Position?, Note?, MarkerText?}
     * Platziert ein Objekt des Events (MapID + Position "lat,lng"), nimmt es vom
     * Lageplan (MapID null/0) und/oder ändert die Notiz. Nur übergebene Schlüssel
     * werden geändert. Antwort: die aktualisierte Objektliste.
     */
    public function eventPlacementSave(HTTPRequest $request): HTTPResponse
    {
        $member = $this->requireAuth();
        if (!$member) {
            return $this->errorResponse('Unauthorized', 401);
        }
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $event = $this->findEventFor((string) $request->param('ID'), $member);
        if (!$event) {
            return $this->errorResponse('Event nicht gefunden', 404);
        }
        if (!$this->canManageEventPlans($event, $member)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }

        $body = $this->getJsonBody();
        $itemID = (int) ($body['ItemID'] ?? 0);
        if (!in_array($itemID, array_column($this->eventItems($event), 'ItemID'), true)) {
            return $this->errorResponse('Das Objekt ist für dieses Event nicht ausgeliehen', 400);
        }

        $placement = $event->ItemPlacements()->filter('ItemID', $itemID)->first()
            ?? OrgEventItemPlacement::create(['EventID' => $event->ID, 'ItemID' => $itemID]);

        if (array_key_exists('MapID', $body)) {
            $mapID = (int) $body['MapID'];
            if ($mapID) {
                $map = $event->SitePlans()->byID($mapID);
                if (!$map || !$map->isSitePlan()) {
                    return $this->errorResponse('Lageplan gehört nicht zu diesem Event', 400);
                }
                $position = $this->normalizePosition((string) ($body['Position'] ?? ''));
                if (!$position) {
                    return $this->errorResponse('Ungültige Position', 400);
                }
                $placement->MapID = $mapID;
                $placement->Coordinates = $position;
            } else {
                $placement->MapID = 0;
                $placement->Coordinates = null;
            }
        }
        if (array_key_exists('MarkerText', $body)) {
            $markerText = trim((string) $body['MarkerText']);
            if (mb_strlen($markerText) > 4) {
                return $this->errorResponse('Der Marker-Text darf höchstens 4 Zeichen haben', 400);
            }
            $placement->MarkerText = $markerText;
        }
        if (array_key_exists('Note', $body)) {
            $note = trim((string) $body['Note']);
            if (mb_strlen($note) > 2000) {
                return $this->errorResponse('Die Notiz ist zu lang', 400);
            }
            $placement->Note = $note;
        }
        $this->writeOrDropPlacement($placement);

        return $this->successResponse(['items' => $this->eventItems($event)], 'Gespeichert');
    }

    /**
     * "lat,lng" wie bei MapPOI — auf 8 Nachkommastellen, da JavaScript kleine Werte
     * (Lagepläne ohne echte Koordinaten liegen um 0) auch als "1e-7" schreibt
     */
    private function normalizePosition(string $value): ?string
    {
        $parts = array_map('trim', explode(',', $value));
        if (count($parts) !== 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            return null;
        }
        [$lat, $lng] = array_map('floatval', $parts);
        if (abs($lat) > 90 || abs($lng) > 180) {
            return null;
        }
        $format = fn (float $n) => rtrim(rtrim(sprintf('%.8F', $n), '0'), '.') ?: '0';
        return $format($lat) . ',' . $format($lng);
    }

    /** Ein Eintrag ohne Platz, Notiz und Marker-Text hat keinen Inhalt mehr */
    private function writeOrDropPlacement(OrgEventItemPlacement $placement): void
    {
        if (!$placement->MapID && trim((string) $placement->Note) === '' && trim((string) $placement->MarkerText) === '') {
            if ($placement->isInDB()) {
                $placement->delete();
            }
            return;
        }
        $placement->write();
    }
}
