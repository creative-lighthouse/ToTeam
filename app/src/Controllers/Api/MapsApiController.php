<?php

namespace App\Controllers\Api;

use App\Maps\BoardImage;
use App\Maps\BoardPresence;
use App\Maps\Map;
use App\Maps\MapTilesSettings;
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
    private static $totem = 'notes';

    private static $allowed_actions = [
        'view',
        'managedorgs',
        'createboard',
        'saveboard',
        'createseating',
        'saveseating',
        'boardsync',
        'boardimage',
        'boardimages',
        'deletemap',
        'eventPlans',
        'eventPlanCreate',
        'eventPlanLink',
        'eventPlanUnlink',
        'eventPlacementSave',
    ];

    /** Ausleihen, deren Objekte auf den Boards eines Events erscheinen */
    private const EVENT_RENTAL_STATUSES = ['requested', 'approved', 'handed_over', 'returned'];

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
                return $this->errorResponse('Plan nicht gefunden', 404);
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
            // Bilder aus alten Lageplänen, die noch auf dem ToTeam-Server liegen
            $data['legacyImageCount'] = BoardImage::get()->filter(['MapID' => $map->ID, 'LegacyFileID:GreaterThan' => 0])->count();
            $data['boardImages'] = BoardImage::urlsForBoard($map);
            $data['imageStorage'] = $this->imageStorageInfo($map, $member);
            if ($map->isBoard()) {
                // Räume der Organisation — für Raummarker (Auswahl und Anzeige)
                $data['rooms'] = [];
                foreach (Room::get()->filter('OrganizationID', (int) $map->ParentID)->sort('Title') as $room) {
                    if ($room->canView($member)) {
                        $data['rooms'][] = ['ID' => (int) $room->ID, 'Title' => $room->Title];
                    }
                }
                // Kartendaten (mit heruntergeladenem Bereich `BBox`) für Verorten und
                // Umgebungskarte — ob der Plan darin liegt, prüft der Client an den Passpunkten
                $data['tiles'] = MapTilesSettings::current()->areaClientConfig();
                // Bekannter Ort als Startpunkt der Karte beim Verorten (Event-Adresse)
                $boardEventRecord = $map->EventID ? $map->Event() : null;
                $data['geoHint'] = $boardEventRecord && $boardEventRecord->exists() && $boardEventRecord->Latitude
                    ? ['lat' => (float) $boardEventRecord->Latitude, 'lng' => (float) $boardEventRecord->Longitude]
                    : null;
            }

            // Plan eines Events: dazu das Event und die dafür ausgeliehenen Objekte
            $event = $map->EventID ? $map->Event() : null;
            if ($event && $event->exists() && !$event->isInternalFor($member)) {
                return $this->errorResponse('Zugriff verweigert', 403);
            }
            if ($map->isBoard()) {
                // Event-Kontext: alle Events, die das Board benutzen; gewählt per ?event=ID
                // (0 = Grundplan), ohne Angabe das eigene Event des Boards
                $linked = $this->boardEvents($map, $member);
                $data['linkedEvents'] = [];
                foreach ($linked as $linkedEvent) {
                    $data['linkedEvents'][] = [
                        'ID'         => (int) $linkedEvent->ID,
                        'Title'      => $linkedEvent->Title,
                        'URLSegment' => $linkedEvent->URLSegment,
                        'DateStart'  => $linkedEvent->DateStart ?: null,
                        'DateEnd'    => $linkedEvent->DateEnd ?: null,
                        'Own'        => (int) $linkedEvent->ID === (int) $map->EventID,
                        'CanManage'  => $this->canManageEventPlans($linkedEvent, $member, Map::TYPE_BOARD),
                    ];
                }
                usort($data['linkedEvents'], fn ($a, $b) => strcmp((string) $b['DateStart'], (string) $a['DateStart']));
                $requested = $request->getVar('event');
                $event = $requested !== null && $requested !== ''
                    ? ($linked[(int) $requested] ?? null)
                    : ($linked[(int) $map->EventID] ?? null);
            }
            if ($event && $event->exists()) {
                $data['event'] = [
                    'ID'         => $event->ID,
                    'Title'      => $event->Title,
                    'URLSegment' => $event->URLSegment,
                ];
                $data['eventPlans'] = [];
                foreach ($this->eventPlanMaps($event) as $plan) {
                    if ($this->canViewMap($plan, $member)) {
                        $data['eventPlans'][] = ['ID' => $plan->ID, 'Title' => $plan->Title, 'PageHash' => $plan->textPage()?->Hash];
                    }
                }
                $data['items'] = $this->eventItems($event);
            }

            return $this->jsonResponse(['map' => $data]);
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler beim Laden des Plans: ' . $e->getMessage(), 500);
        }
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
        if (!$board || !$board->exists()) {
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
        if (!$board || !$board->exists() || !$this->canViewMap($board, $member)) {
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

    /** Bearbeiten-Recht im Notizen-Totem je Plan-Typ (OrgPermissions::NOTES_GROUPS) */
    private const EDIT_CODES = [
        Map::TYPE_BOARD   => OrgPermissions::NOTES_BOARDS_EDIT,
        Map::TYPE_SEATING => OrgPermissions::NOTES_SEATING_EDIT,
    ];

    /**
     * Plan ansehen: wie seine Seite im Notizen-Totem (Rechte je Seitentyp,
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
     * Notizen-Totem bearbeiten darf — eine gesperrte Seite niemand. Pläne eines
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
        } elseif ($member->hasOrgPermission($map->Parent(), self::EDIT_CODES[$map->Type] ?? OrgPermissions::NOTES_BOARDS_EDIT)) {
            return true;
        }
        $event = $map->EventID ? $map->Event() : null;
        return $event && $event->exists() && $event->canBeManagedBy($member);
    }

    /** Plan (Board oder Sitzplan) für die Editoren */
    private function formatMap(Map $map): array
    {
        $boardContent = $map->isBoard()
            ? $this->decodeBoardContent($map)
            : ['items' => [], 'connections' => [], 'layers' => [], 'geo' => null];
        $seating = $map->isSeating() ? SeatingPlanContent::decode($map) : null;

        return [
            'id'                    => $map->ID,
            'type'                  => $map->Type,
            'eventId'               => (int) $map->EventID ?: null,
            'seatingItems'          => $seating['items'] ?? [],
            'seatingWalls'          => $seating['walls'] ?? [],
            'seatingSettings'       => $seating['settings'] ?? null,
            'organizationId'        => $map->ParentID,
            'title'                 => $map->Title,
            'boardItems'            => $boardContent['items'],
            'boardConnections'      => $boardContent['connections'],
            'boardLayers'           => $boardContent['layers'] ?? [],
            'boardGeo'              => $boardContent['geo'] ?? null,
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
                if ($orgCheck && $orgCheck->exists() && $member->hasOrgPermission($orgCheck, OrgPermissions::NOTES_SEATING_EDIT)) {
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
    private const BOARD_ITEM_TYPES = ['text', 'sticky', 'rect', 'ellipse', 'diamond', 'triangle', 'heart', 'cloud', 'image', 'marker', 'area'];

    /** Plan-Elemente: dürfen statt einer Farbe die ihrer Ebene tragen ('layer') */
    private const BOARD_PLAN_TYPES = ['marker', 'area'];

    /** Höchstens so viele Eckpunkte hat eine Raum-Fläche */
    private const BOARD_MAX_AREA_POINTS = 200;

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

    /** Ebenen eines Boards (Gegenstück: utils/boardLayers.js) */
    private const BOARD_MAX_LAYERS = 50;
    private const BOARD_LAYER_TITLE_MAX = 100;

    /** Verortung eines Boards (Gegenstück: utils/boardGeo.js) */
    private const BOARD_GEO_MODES = ['similarity', 'affine', 'projective'];
    private const BOARD_MAX_GEO_POINTS = 20;

    /**
     * Board-Inhalt entpacken. Ältere Boards speichern nur eine Liste von
     * Elementen, neuere ein Objekt mit `items` und `connections`.
     *
     * Ebenen kamen später dazu: fehlen sie, legt der Client eine Standard-Ebene an.
     *
     * @return array{items: array<int, mixed>, connections: array<int, mixed>, layers: array<int, mixed>, geo: ?array}
     */
    private function decodeBoardContent(Map $map): array
    {
        $decoded = json_decode((string) $map->BoardContent, true);
        if (!is_array($decoded)) {
            return ['items' => [], 'connections' => [], 'layers' => [], 'geo' => null];
        }
        if (array_is_list($decoded)) {
            return ['items' => $decoded, 'connections' => [], 'layers' => [], 'geo' => null];
        }

        return [
            'items' => is_array($decoded['items'] ?? null) ? $decoded['items'] : [],
            'connections' => is_array($decoded['connections'] ?? null) ? $decoded['connections'] : [],
            'layers' => is_array($decoded['layers'] ?? null) ? $decoded['layers'] : [],
            'geo' => is_array($decoded['geo'] ?? null) ? $decoded['geo'] : null,
        ];
    }

    /**
     * Ebenen säubern: eindeutige IDs, Titel, Farbe als Board-Farbschlüssel,
     * `hidden` = standardmäßig ausgeblendet, `locked` = Elemente nicht auswählbar.
     * Die Reihenfolge ist die Stapelfolge (erste = unten).
     *
     * `eventId` = Ebene gehört einem Event, das den Plan benutzt (Event-Kontext).
     *
     * @return array<int, array{id: string, title: string, color: string, hidden: bool, locked: bool, eventId: ?int}>
     */
    private function cleanBoardLayers(array $layers, array $eventIDs = []): array
    {
        $clean = [];
        $seen = [];
        foreach (array_slice($layers, 0, self::BOARD_MAX_LAYERS) as $layer) {
            if (!is_array($layer)) {
                continue;
            }
            $id = mb_substr(trim((string) ($layer['id'] ?? '')), 0, 80);
            if ($id === '' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $title = trim((string) ($layer['title'] ?? ''));
            $clean[] = [
                'id' => $id,
                'title' => mb_substr($title !== '' ? $title : 'Ebene ' . (count($clean) + 1), 0, self::BOARD_LAYER_TITLE_MAX),
                'color' => in_array($layer['color'] ?? '', self::BOARD_ITEM_COLORS, true) ? (string) $layer['color'] : 'blue',
                'hidden' => (bool) ($layer['hidden'] ?? false),
                'locked' => (bool) ($layer['locked'] ?? false),
                // Ebene eines Events, das den Plan benutzt — sonst Grundplan (null)
                'eventId' => in_array((int) ($layer['eventId'] ?? 0), $eventIDs, true) ? (int) $layer['eventId'] : null,
            ];
        }

        return $clean;
    }

    /** IDs aller Events, die das Board benutzen: das eigene (Map.Event) und verknüpfte (OrgEvent.Plans) */
    private function boardEventIDs(Map $map): array
    {
        $ids = array_map('intval', $map->LinkedEvents()->column('ID'));
        if ($map->EventID) {
            $ids[] = (int) $map->EventID;
        }
        return array_values(array_unique($ids));
    }

    /**
     * Events, die das Board benutzen und deren internen Teil man sehen darf, nach ID.
     *
     * @return array<int, OrgEvent>
     */
    private function boardEvents(Map $map, Member $member): array
    {
        $events = [];
        foreach ($this->boardEventIDs($map) as $id) {
            $event = OrgEvent::get()->byID($id);
            if ($event && $event->isInternalFor($member)) {
                $events[$id] = $event;
            }
        }
        return $events;
    }

    /** Events des Boards, deren Ebenen und Objekte man bearbeiten darf */
    private function manageableBoardEventIDs(Map $map, Member $member): array
    {
        $ids = [];
        foreach ($this->boardEvents($map, $member) as $id => $event) {
            if ($this->canManageEventPlans($event, $member, Map::TYPE_BOARD)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Speichern mit Rechten nur für Events (`$eventIDs`): Grundplan, Titel und Verortung
     * müssen gleich bleiben, geändert werden dürfen nur Ebenen dieser Events und Elemente
     * darauf (samt Verbindungen zwischen ihnen). Liefert die Fehlermeldung oder null.
     *
     * Verglichen wird lose über den JSON-Stand: gespeicherte Elemente können Felder
     * noch nicht haben, die das Säubern heute ergänzt — die zählen nicht als Änderung.
     */
    private function eventOnlyChangeError(Map $board, array $new, bool $geoSent, array $eventIDs): ?string
    {
        $old = $this->decodeBoardContent($board);
        $json = fn ($value) => json_decode((string) json_encode($value), true);
        if ($new['title'] !== $board->Title) {
            return 'Den Titel des Plans darf nur ändern, wer den Plan bearbeiten darf.';
        }
        if ($geoSent && $json($new['geo']) != $json($this->cleanBoardGeo($old['geo']))) {
            return 'Die Verortung darf nur ändern, wer den Plan bearbeiten darf.';
        }

        $byID = fn (array $list) => array_column(array_filter($json($list), 'is_array'), null, 'id');
        $oldLayers = $byID($old['layers']);
        $newLayers = $byID($new['layers']);
        $isEventLayer = fn (?array $layer) => $layer !== null && in_array((int) ($layer['eventId'] ?? 0), $eventIDs, true);
        // Eine Ebene ist "frei", wenn sie vorher und nachher (soweit vorhanden) zu einem dieser Events gehört
        $free = fn (?string $id) => $id !== null
            && (!isset($newLayers[$id]) || $isEventLayer($newLayers[$id]))
            && (!isset($oldLayers[$id]) || $isEventLayer($oldLayers[$id]))
            && (isset($newLayers[$id]) || isset($oldLayers[$id]));
        $baseMessage = 'Den Grundplan darf nur ändern, wer den Plan bearbeiten darf — nur die Ebenen des Events.';

        // Ohne gespeicherte Ebenen legt der Client die Standard-Ebene erst an
        if ($oldLayers) {
            foreach (array_keys($oldLayers + $newLayers) as $id) {
                $changed = ($oldLayers[$id] ?? null) != ($newLayers[$id] ?? null);
                if ($changed && !$free((string) $id)) {
                    return $baseMessage;
                }
            }
            $baseOrder = fn (array $layers) => array_values(array_filter(array_keys($layers), fn ($id) => !$free((string) $id)));
            if ($baseOrder($oldLayers) !== $baseOrder($newLayers)) {
                return $baseMessage;
            }
        }

        $fallback = array_key_first($oldLayers) ?? array_key_first($newLayers);
        $oldItems = $byID($old['items']);
        foreach ($oldItems as $id => $item) {
            if (!isset($item['layerId']) || (!isset($oldLayers[$item['layerId']]) && $oldLayers)) {
                $oldItems[$id]['layerId'] = $fallback;
            }
        }
        $newItems = $byID($new['items']);
        $layerOf = fn (string $id) => $newItems[$id]['layerId'] ?? $oldItems[$id]['layerId'] ?? null;
        foreach (array_keys($oldItems + $newItems) as $id) {
            $before = $oldItems[$id] ?? null;
            $after = $newItems[$id] ?? null;
            $changed = $before === null || $after === null;
            foreach ($before && $after ? array_intersect_key($before, $after) : [] as $key => $value) {
                if ($value != $after[$key]) {
                    $changed = true;
                    break;
                }
            }
            $layersOk = (!$before || $free($before['layerId'] ?? null)) && (!$after || $free($after['layerId'] ?? null));
            if ($changed && !$layersOk) {
                return $baseMessage;
            }
        }
        $baseItemOrder = fn (array $items) => array_values(array_filter(
            array_keys($items),
            fn ($id) => !$free($items[$id]['layerId'] ?? null)
        ));
        if ($baseItemOrder($oldItems) !== $baseItemOrder($newItems)) {
            return $baseMessage;
        }

        $oldConnections = $byID($old['connections']);
        $newConnections = $byID($new['connections']);
        foreach (array_keys($oldConnections + $newConnections) as $id) {
            $before = $oldConnections[$id] ?? null;
            $after = $newConnections[$id] ?? null;
            $changed = $before === null || $after === null;
            foreach ($before && $after ? array_intersect_key($before, $after) : [] as $key => $value) {
                if ($value != $after[$key]) {
                    $changed = true;
                    break;
                }
            }
            if (!$changed) {
                continue;
            }
            $connection = $after ?? $before;
            $from = $layerOf((string) ($connection['fromId'] ?? ''));
            $to = $layerOf((string) ($connection['toId'] ?? ''));
            // Mit einem gelöschten Element fällt die Verbindung ohnehin weg
            if (($from !== null && !$free($from)) || ($to !== null && !$free($to))) {
                if ($after !== null || ($from !== null && $to !== null && isset($newItems[$connection['fromId']], $newItems[$connection['toId']]))) {
                    return $baseMessage;
                }
            }
        }

        return null;
    }

    /** Eigene und verknüpfte Boards eines Events (ohne Sitzpläne), nach Titel */
    private function eventPlanMaps(OrgEvent $event): array
    {
        $maps = [];
        foreach ($event->SitePlans() as $map) {
            $maps[$map->ID] = $map;
        }
        foreach ($event->Plans() as $map) {
            $maps[$map->ID] ??= $map;
        }
        $maps = array_filter($maps, fn (Map $map) => $map->isBoard());
        usort($maps, fn (Map $a, Map $b) => strcasecmp((string) $a->Title, (string) $b->Title));
        return $maps;
    }

    /**
     * Verortung säubern (Gegenstück: utils/boardGeo.js): Art der Abbildung und
     * Passpunkte Board-Pixel ↔ lat/lng. Unvollständige Punkte fallen weg; null, wenn
     * es keine Punkte gibt.
     *
     * @return array{mode: string, points: array<int, array{id: string, x: float, y: float, lat: float, lng: float}>}|null
     */
    private function cleanBoardGeo(mixed $geo): ?array
    {
        if (!is_array($geo)) {
            return null;
        }
        $points = [];
        $seen = [];
        foreach (array_slice(is_array($geo['points'] ?? null) ? $geo['points'] : [], 0, self::BOARD_MAX_GEO_POINTS) as $point) {
            if (!is_array($point)) {
                continue;
            }
            $id = mb_substr(trim((string) ($point['id'] ?? '')), 0, 80);
            $values = [$point['x'] ?? null, $point['y'] ?? null, $point['lat'] ?? null, $point['lng'] ?? null];
            if ($id === '' || isset($seen[$id]) || in_array(false, array_map('is_numeric', $values), true)) {
                continue;
            }
            [$x, $y, $lat, $lng] = array_map('floatval', $values);
            if (abs($lat) > 85 || abs($lng) > 180) {
                continue;
            }
            $seen[$id] = true;
            $points[] = [
                'id' => $id,
                'x' => max(-100000, min(100000, round($x, 2))),
                'y' => max(-100000, min(100000, round($y, 2))),
                'lat' => round($lat, 7),
                'lng' => round($lng, 7),
            ];
        }
        if (!$points) {
            return null;
        }

        return [
            'mode' => in_array($geo['mode'] ?? '', self::BOARD_GEO_MODES, true) ? (string) $geo['mode'] : self::BOARD_GEO_MODES[0],
            'points' => $points,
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

    /**
     * Zusatzfelder der Plan-Elemente: Marker (Text im Marker ≤ 4 Zeichen, Beschreibung,
     * optional ein Raum der Organisation) und Raum-Flächen (Beschreibung, Eckpunkte als
     * Anteile ihres Kastens, mindestens drei — sonst ein Rechteck).
     */
    private function cleanPlanItemFields(string $type, array $item, array $roomIDs): array
    {
        $description = mb_substr(trim((string) ($item['description'] ?? '')), 0, 2000);
        if ($type === 'marker') {
            $roomID = (int) ($item['roomId'] ?? 0);
            return [
                'markerText' => mb_substr(trim((string) ($item['markerText'] ?? '')), 0, 4),
                'description' => $description,
                'roomId' => in_array($roomID, $roomIDs, true) ? $roomID : null,
            ];
        }

        $points = [];
        foreach (array_slice(is_array($item['points'] ?? null) ? $item['points'] : [], 0, self::BOARD_MAX_AREA_POINTS) as $point) {
            if (is_array($point) && is_numeric($point[0] ?? null) && is_numeric($point[1] ?? null)) {
                $points[] = [
                    round(max(0.0, min(1.0, (float) $point[0])), 5),
                    round(max(0.0, min(1.0, (float) $point[1])), 5),
                ];
            }
        }
        if (count($points) < 3) {
            $points = [[0, 0], [1, 0], [1, 1], [0, 1]];
        }

        return ['description' => $description, 'points' => $points];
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
            if (!$member->hasOrgPermission($org, OrgPermissions::NOTES_BOARDS_EDIT)) {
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
        // Wer nur ein Event verwaltet, das den Plan mitbenutzt, darf nur dessen Ebenen ändern
        $restrictedTo = null;
        if (!$this->canManageMap($board, $member)) {
            $restrictedTo = $board->textPage()?->isLocked() ? [] : $this->manageableBoardEventIDs($board, $member);
            if (!$restrictedTo) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }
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

        // Ohne `layers` im Aufruf bleiben die gespeicherten Ebenen
        $layers = $this->cleanBoardLayers(
            is_array($data['layers'] ?? null) ? $data['layers'] : $this->decodeBoardContent($board)['layers'],
            $this->boardEventIDs($board)
        );
        // Ebenso die Verortung: `geo: null` löscht sie, fehlt der Schlüssel, bleibt sie
        $geo = array_key_exists('geo', $data)
            ? $this->cleanBoardGeo($data['geo'])
            : $this->cleanBoardGeo($this->decodeBoardContent($board)['geo']);
        $layerIDs = array_flip(array_column($layers, 'id'));
        // Elemente ohne (gültige) Ebene landen auf der untersten
        $fallbackLayerID = $layers[0]['id'] ?? null;

        // Raummarker dürfen nur auf Räume der Organisation des Boards zeigen
        $roomIDs = array_map('intval', Room::get()->filter('OrganizationID', (int) $board->ParentID)->column('ID'));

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
            $isPlanItem = in_array($type, self::BOARD_PLAN_TYPES, true);
            $color = in_array($item['color'] ?? '', self::BOARD_ITEM_COLORS, true)
                || ($isPlanItem && ($item['color'] ?? '') === 'layer')
                ? (string) $item['color']
                : ($isPlanItem ? 'layer' : self::BOARD_ITEM_COLORS[0]);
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
            ] + ($imageID !== null ? ['imageId' => $imageID, 'crop' => $this->cleanCrop($item['crop'] ?? null)] : [])
              + ($isPlanItem ? $this->cleanPlanItemFields($type, $item, $roomIDs) : [])
              + ($fallbackLayerID !== null ? [
                  'layerId' => isset($layerIDs[(string) ($item['layerId'] ?? '')])
                      ? (string) $item['layerId']
                      : $fallbackLayerID,
              ] : []);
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
            ['items' => $cleanItems, 'connections' => $cleanConnections, 'layers' => $layers, 'geo' => $geo],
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
                'layers' => $current['layers'],
                'geo' => $current['geo'],
                'images' => BoardImage::urlsForBoard($board),
            ], 409);
        }

        if ($restrictedTo !== null) {
            $error = $this->eventOnlyChangeError(
                $board,
                ['title' => $title, 'items' => $cleanItems, 'connections' => $cleanConnections, 'layers' => $layers, 'geo' => $geo],
                array_key_exists('geo', $data),
                $restrictedTo
            );
            if ($error) {
                return $this->errorResponse($error, 403);
            }
        }

        $board->Title = $title;
        $board->BoardContent = $content;
        $board->BoardVersion = (int) $board->BoardVersion + 1;
        $board->write();
        BoardImage::pruneUnused($board, array_values($usedImageIDs));
        MapPOI::syncBoardAreas($board, $cleanItems);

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
            if (!$member->hasOrgPermission($org, OrgPermissions::NOTES_SEATING_EDIT)) {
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
            $response['layers'] = $content['layers'];
            $response['geo'] = $content['geo'];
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
                return $this->errorResponse('Plan nicht gefunden', 404);
            }

            if (!$this->canManageMap($map, $member)) {
                return $this->errorResponse('Keine Berechtigung', 403);
            }

            // Pläne sind Seiten im Notizen-Totem: in deren Papierkorb statt endgültig löschen
            if ($page = $map->textPage()) {
                $page->moveToTrash($member);
                TextPageActivity::log($page, $member, 'trash');
                return $this->successResponse([], 'Plan in den Papierkorb verschoben');
            }
            $map->delete();

            return $this->successResponse([], 'Plan gelöscht');
        } catch (\Exception $e) {
            return $this->errorResponse('Fehler beim Löschen: ' . $e->getMessage(), 500);
        }
    }

    // ---------------------------------------------------------------------
    // Boards eines Events (OrgEvent): ausgeliehene Objekte platzieren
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
     * verwalten oder Pläne dieses Typs im Notizen-Totem bearbeiten darf
     */
    private function canManageEventPlans(OrgEvent $event, Member $member, string $type = Map::TYPE_BOARD): bool
    {
        return $event->canBeManagedBy($member)
            || $member->hasOrgPermission($event->Organization(), self::EDIT_CODES[$type] ?? OrgPermissions::NOTES_BOARDS_EDIT);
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

    /** Gesamter Stand für die Karten "Pläne" und "Inventar" der Event-Seite */
    private function formatEventPlans(OrgEvent $event, Member $member): array
    {
        $items = $this->eventItems($event);
        $placedCounts = array_count_values(array_filter(array_column($items, 'MapID')));

        $plans = [];
        foreach ($this->eventPlanMaps($event) as $map) {
            if (!$this->canViewMap($map, $member)) {
                continue;
            }
            $plans[] = [
                'ID'           => $map->ID,
                'PageHash'     => $map->textPage()?->Hash,
                'Title'        => $map->Title,
                'Type'         => $map->Type,
                // Mitbenutzt (z.B. Gelände der Organisation) statt eigener Plan des Events
                'Linked'       => (int) $map->EventID !== (int) $event->ID,
                'PlacedCount'  => $placedCounts[$map->ID] ?? 0,
            ];
        }

        $canManage = $this->canManageEventPlans($event, $member);

        // Zum Mitbenutzen: Boards der Organisation des Events (keine eigenen anderer Events)
        $linkSources = [];
        if ($canManage) {
            $linkedIDs = array_column($plans, 'ID');
            $boards = Map::get()->filter(['ParentID' => (int) $event->OrganizationID, 'Type' => Map::TYPE_BOARD, 'EventID' => 0])
                ->sort('Title', 'ASC');
            foreach ($boards as $map) {
                if (!in_array((int) $map->ID, $linkedIDs, true) && $this->canViewMap($map, $member)) {
                    $linkSources[] = ['ID' => $map->ID, 'Title' => $map->Title];
                }
            }
        }

        return [
            'plans'            => $plans,
            'linkSources'      => $linkSources,
            'items'            => $items,
            'CanManage'        => $canManage,
            'CanRequestRental' => $member->hasOrgPermission($event->Organization(), OrgPermissions::INVENTORY_REQUEST_RENTAL),
        ];
    }

    /** GET /api/v1/maps/eventPlans/$ID — Boards und ausgeliehene Objekte eines Events */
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
     * POST /api/v1/maps/eventPlanCreate/$ID {Title}
     * Legt ein leeres, eigenes Board des Events an. Antwort: { mapId, ...Stand }.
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

        // Ein eigenes Board des Events. Kopien gibt es nicht mehr — einen Plan der
        // Organisation benutzt das Event mit (eventPlanLink)
        $map = Map::create([
            'Title'        => $title,
            'Type'         => Map::TYPE_BOARD,
            'BoardContent' => '[]',
            'ParentID'     => $event->OrganizationID,
            'EventID'      => $event->ID,
            'AuthorID'     => $member->ID,
            'Active'       => true,
        ]);
        $map->write();

        return $this->successResponse(['mapId' => $map->ID] + $this->formatEventPlans($event, $member), 'Board angelegt');
    }

    /**
     * POST /api/v1/maps/eventPlanLink/$ID {MapID} — ein Board der Organisation für das
     * Event mitbenutzen (wie eine weitere Vorstellung auf demselben Sitzplan): keine Kopie,
     * Event-Eigenes kommt auf Ebenen des Events.
     */
    public function eventPlanLink(HTTPRequest $request): HTTPResponse
    {
        return $this->changeEventPlanLink($request, true);
    }

    /**
     * POST /api/v1/maps/eventPlanUnlink/$ID {MapID} — Board nicht mehr mitbenutzen. Die
     * Ebenen des Events bleiben im Board (unsichtbar, kommen beim erneuten Verknüpfen
     * wieder), Objekte darauf gelten als nicht platziert (Notizen bleiben).
     */
    public function eventPlanUnlink(HTTPRequest $request): HTTPResponse
    {
        return $this->changeEventPlanLink($request, false);
    }

    private function changeEventPlanLink(HTTPRequest $request, bool $link): HTTPResponse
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
        if (!$this->canManageEventPlans($event, $member, Map::TYPE_BOARD)) {
            return $this->errorResponse('Keine Berechtigung', 403);
        }
        $map = Map::get()->byID((int) ($this->getJsonBody()['MapID'] ?? 0));
        if (!$map || !$map->isBoard() || (int) $map->EventID === (int) $event->ID) {
            return $this->errorResponse('Plan nicht gefunden', 404);
        }
        if ($link) {
            $sameOrg = (int) $map->ParentID === (int) $event->OrganizationID;
            if (!$sameOrg || $map->EventID || !$this->canViewMap($map, $member)) {
                return $this->errorResponse('Dieser Plan kann nicht verknüpft werden', 400);
            }
            $event->Plans()->add($map);
        } else {
            $event->Plans()->remove($map);
            foreach ($event->ItemPlacements()->filter('MapID', $map->ID) as $placement) {
                $placement->MapID = 0;
                $placement->Coordinates = null;
                $this->writeOrDropPlacement($placement);
            }
        }

        return $this->successResponse(
            ['mapId' => (int) $map->ID] + $this->formatEventPlans($event, $member),
            $link ? 'Plan verknüpft' : 'Plan gelöst'
        );
    }

    /**
     * POST /api/v1/maps/eventPlacementSave/$ID {ItemID, MapID?, Position?, Note?, MarkerText?}
     * Platziert ein Objekt des Events (MapID + Position "x,y" in Board-Pixeln), nimmt es vom
     * Board (MapID null/0) und/oder ändert die Notiz. Nur übergebene Schlüssel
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
                $map = $this->eventPlanMaps($event);
                $map = current(array_filter($map, fn (Map $candidate) => (int) $candidate->ID === $mapID)) ?: null;
                if (!$map) {
                    return $this->errorResponse('Der Plan gehört nicht zu diesem Event', 400);
                }
                $position = $this->normalizeBoardPosition((string) ($body['Position'] ?? ''));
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

    /** Position auf einem Board: "x,y" in Board-Pixeln, auf eine Nachkommastelle */
    private function normalizeBoardPosition(string $value): ?string
    {
        $parts = array_map('trim', explode(',', $value));
        if (count($parts) !== 2 || !is_numeric($parts[0]) || !is_numeric($parts[1])) {
            return null;
        }
        [$x, $y] = array_map(fn ($n) => round(max(-100000, min(100000, (float) $n)), 1), $parts);
        return $x . ',' . $y;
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
