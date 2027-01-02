# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

ToTeam is a team management web application for non-profit organizations. It features a headless SilverStripe 6 backend (REST API) and a Vue 3 SPA frontend. The CMS locale is `de_DE`.

## Development Environment

This project uses **DDEV** (Docker). All commands should be run via `ddev exec` or their `ddev <tool>` shorthands.

```bash
ddev start          # Start containers; auto-runs yarn install, yarn build, composer install, sake dev/build
ddev stop           # Stop containers
```

The app is served at `https://toteam.ddev.site`.

### Frontend Development

`package.json` and `vite.config.js` live at the **repo root** (not under `app/client/`).

```bash
ddev exec yarn dev  # Start Vite HMR dev server (port 5173, host 0.0.0.0, strictPort)
ddev yarn build     # Production build → app/client/dist/ (with manifest + sourcemaps)
```

Vite dev server URL is configured via `.env` (`VITE_DEV_SERVER_URL`). `vite.config.js` aliases: `@` → `app/client/src`, plus more specific aliases into the Vue tree: `@components`, `@views`, `@stores`, `@utils`, `@models` (all under `app/client/src/vue/...`). Rollup has multiple entry points (`app.js`, `landing.js`, `main.scss`, `editor.scss`).

Storybook (component development/preview, config in `.storybook/`):

```bash
ddev exec yarn storybook          # Dev server on port 6006
ddev exec yarn build-storybook    # Static build
```

### Backend

```bash
ddev sake dev/build flush=1   # Rebuild SilverStripe manifest (run after model/config changes)
ddev composer install
```

## Code Quality

```bash
ddev composer phpstan     # Static analysis (level 1)
ddev composer lint        # PHP CodeSniffer
ddev composer fix         # PHP CodeSniffer auto-fix
ddev composer rector-dry  # Preview code modernization (PHP 8.3 / SS6)
ddev composer rector      # Apply Rector changes
```

## Tests

```bash
ddev composer test                                   # PHPUnit (app/tests/), ~30 s
ddev exec vendor/bin/phpunit --filter MoneyDebtsTest # einzelne Klasse/Methode
```

Backend tests only (no frontend tests). They are `SapphireTest`s that run against a temporary database per test class (`ss_tmpdb_*`, never the dev data); `.ddev/config.tests.yaml` grants the `db` user the rights for that on `ddev start`. `phpunit.xml.dist` sets `SS_PHPUNIT_FLUSH=1` so new test classes are found. The money tests (`app/tests/Money/`) call the real API as different org members via JWT (`MoneyApiTestCase::api()`), so permissions, approvals and the cached balances are covered too; compare amounts with `assertMoney()` (JSON turns `30.0` into `30`).

Because the test manifest covers vendor tests too, SilverStripe loads every class in them — and `silverleague/ideannotator` ships mocks extending `Page`/`PageController`, which this headless app does not have (no `silverstripe/cms`, no `app/src/Page.php`). That killed the whole suite at bootstrap with `Class "Page" not found`. `tools/exclude-vendor-test-manifests.php` writes an empty `_manifest_exclude` into that package's `tests/` (`ManifestFileFinder::EXCLUDE_FILE`) and runs as composer's `post-install-cmd`/`post-update-cmd`, so it survives every `composer install`. Don't "fix" this by adding `Page` stubs to `app/src/` — they would become real DataObjects with their own table.

## Architecture

### Backend (SilverStripe 6 — `app/src/`)

- **Models** live in domain subdirectories: `Teams/`, `Events/`, `Calendar/`, `Announcements/`, `Notifications/`, `Tasks/`, `Food/`, `Maps/`, `Links/`, `SuggestionBox/`, `HumanResources/`, `Feedback/`, `Money/`, `Inventory/`, `Admins/`
- **Organization model** (`Teams/`): there is no `Department`/`Project` nesting — the hierarchy is flat.
  - `Organization` has_many `OrganizationMembership` (its `Memberships`) and `OrgRole` (its `OrgRoles`).
  - `OrganizationMembership` has_one `Member` + `Organization` (+ `InvitedBy`), and many_many `OrgRole` (relation name `Roles`). It also carries a separate `Role` enum field (`applicant`/`invited`/`member`) distinct from the `Roles` many-many; only `member` counts as membership (`getOrganizationIDs()`, `isActiveMemberOfOrg()`).
  - Guests (Gast-Mitglieder): people without an account who exist only in one org — a real `Member` with `IsGuest` + `GuestOrganization` (no email/username/login, notifications skipped in `PushNotificationService::deliver()`), membership `member` with the default role, so they show up everywhere (invites, participant lists, meals). Created/edited in "Organisation verwalten" (`OrgGuestEditModal` incl. food preference and allergies, `organizations/guestStore`/`guestUpdate`; removing a guest deletes it). Their RSVPs are set by people with `CALENDAR_RECORD_RSVP`/`FOOD_RECORD_RSVP` via right-click "RSVP anpassen" (`calendar/GuestRsvpModal`; `calendar/participation` accepts `details` — notes, own time, ride — only for guests). On joining/accepting an invitation, `OrgGuestClaimModal` asks "Bist du einer dieser Gäste?" (`organizations/guests`, first name + initial) → `OrganizationMembership.ClaimGuest`; an admin confirms in "Gast-Übernahmen" (`confirmGuestClaim`, accepts a pending application) and `Teams/GuestMerger` reassigns every has_one/many_many reference from guest to the real member (schema-driven; per-member-unique records like participations keep the real member's), then deletes the guest.
  - Invitations: with `ORG_MANAGE_MEMBERS`, "Organisation verwalten" (`views/OrganizationManage.vue`, `OrgMemberInviteModal` with username suggestions from `organizations/inviteSearch` — without members and pending invitees, applicants flagged) invites by username → `organizations/invite` creates an `invited` membership (an existing applicant is accepted directly) and notifies via `PushNotificationService::notifyInvitation()` (type `applications`, personal). Invitees see them on the dashboard (`organizations/invitations`, `respondInvitation` accept/decline); `join` on an invited membership accepts it. Managers see pending ones in `detail` → `Invitations` and can `cancelInvitation`. Removing members: `organizations/removeMember` (`ORG_MANAGE_MEMBERS`, not oneself, admins only by admins — so at least one admin always remains; `IsAdmin` per member in `detail`), notifies via `notifyMembershipEnded()`. Leaving: `organizations/leave` (button on `views/OrganizationDetail.vue`; also withdraws an application; the last admin is blocked).
  - `Organization::getLogoColor()` is the org's accent color (dominant hue of the logo, computed with GD on first access and cached in `LogoColor`; reset when the logo changes; null without a colorful logo). The calendar API sends it as `OrganizationLogos[].Color`; `EventCard` uses the first org's color for the left stripe (`--EventAccent` via `utils/orgColor.js`; orgs without a logo get the name-hash hue of the `AppOrgLogo` placeholder, colorless logos fall back to `--ColorPrimary`) — all appointments look the same otherwise, all-day ones included.
  - Roles are edited in "Organisation verwalten" with `organizations/OrgRolesEditModal` (`open(roleId | 'new')`): roles on the left (on phones a dropdown at the top), permissions as toggles on the right with a search (label, category, code, description) and "Alle an/aus" per category; the permission list scrolls on its own. `ORG_ADMIN` is not shown in a category but as its own row above all (`orgroles/catalogue` sends it as `admin`); while it is on, every other permission is greyed out and inert under a hint. Every permission has a (?) next to its toggle that opens a small popup (`org-permission-help-modal`) with where it applies and what it allows (`OrgPermissions::descriptions()` = code → `{where, text}`, `where` from `CATEGORY_WHERE`; sent as `descriptions` — new codes need a text, `OrgPermissionsTest` checks it; keep labels short, details go there). The first category "Totems" decides which totems a role sees: `OrgRole.HiddenTotems` (JSON of keys from `OrgPermissions::TOTEMS`, `getHiddenTotemKeys()`/`setHiddenTotemKeys()` — not `get/setHiddenTotems`, those are the field's magic accessors), empty = all, so new totems are on automatically; `orgroles/index` sends `totems` (all, with `enabled` = switched on for the org; `money` exists only per role and is always enabled). `MemberExtension::getEnabledTotems()` hides a totem only if every role of the member in that org hides it (no roles or `ORG_ADMIN` = nothing hidden); it drives the menu and the router guard (`meta.totem`, Geld = `money`). Categories whose totem is off for the whole org (`OrgPermissions::CATEGORY_TOTEMS`, sent as `categoryTotems` by `catalogue`) are greyed out with a hint, as are such totem rows. Changes are kept as a draft per role (dot in the list) and saved together ("2 Rollen speichern"); closing with drafts asks first. `TEXT_*_VIEW` is shown on and disabled while its `_EDIT` is on.
  - **Totem gating in the APIs**: a controller declares `private static $totem = '<key>'` (Announcements, Calendar/SchedulingPoll, Food, Links, Tasks, Text/Skript/Maps → `notes`, Marketing, Inventory/Storage/Rooms → `inventory`, OrgFeedback, Photos, Money); `ApiController::handleAction()` then runs the action inside `Teams/TotemContext::run()`. While a context is set, `hasOrgPermission()`, `getOrgPermissionCodes()`, `isActiveMemberOfOrg()` and `getOrganizationIDs()` treat orgs where the member lacks that totem (`MemberExtension::hasTotemInOrg()`: off for the org, or hidden by all roles) as if the member were an outsider — so lists become empty and public content (public events, share links) still works, no blanket 403. `allOrganizationIDs()` is the unfiltered list. Not gated: Auth, Dashboard, Feedback, OrgRoles, Organizations, Profile, Settings, Tickets, TextCollab. `TextAccess` checks `hasTotemInOrg($org, 'notes')` itself.
  - Organization settings: `organizations/OrgSettingsModal` ("Einstellungen" on `views/OrganizationManage.vue`, `ORG_MANAGE_SETTINGS`): logo (drag & drop or click → `ImageCropModal` → `organizations/uploadLogo`), the cover image (same, cropped to 4:1 / 1600×400 → `organizations/uploadCover` POST, DELETE removes it; like the logo a single local profile image, not in the org's Bunny storage — both are saved immediately, old files removed with `doArchive()` so no draft rows stay behind), the username (optional, validated by `Organization::validate()`; changing it changes the page's address) and the bio below it (= `Organization.Description`, max. `OrganizationsApiController::BIO_MAX_LENGTH` = 1000 chars, shown on `views/OrganizationDetail.vue`), which totems the org uses (`organizations/settings/{id}` GET/PUT `{Username?, Description?, Totems?: {key: bool}}`, Totems only keys of both `Organization::$totem_fields` and `OrgPermissions::TOTEMS`) and the Bunny storage (`PhotoStorageSettingsModal`). After saving roles or settings `authStore.refreshUser()` reloads `EnabledTotems`.
  - Each `Organization` auto-creates 3 default `OrgRole`s on first save (Administrator/Moderator/Mitglied) via `createDefaultRoles()`, using permission codes defined in `OrgPermissions`.
  - `OrgEvent` (UI: "Event", e.g. "Halloweenhaus 2026") belongs to an `Organization` and groups `Appointment`s (`Appointment.Event`). Food suggestions can be made per event (`Food.Event`) and are then assigned to exactly one meal by a food planner. Not to be confused with the legacy `App\Events\EventDay*` classes or the frontend's calendar `Event` model (a single appointment).
  - The internal part of the event page (`views/EventDetail.vue`) shows one card per kind of content as soon as the event has some (Termine if ≥1 appointment, Kassen if ≥1 `MoneyAccount` with `Event` = this event — only balance/target/budget bars via `OrgEventMoney`, Skripte if ≥1 linked script), plus a "Hinzufügen" card (`OrgEventAddActions`) whose buttons depend on the user's rights (`addActions` in `EventDetail.vue` — new kinds go there).
  - `OrgEventInterest` (Event + Member + Type `Interested`/`Going`, one per member and event): anyone who can view an event can mark it (`orgEventInterest` in `CalendarApiController`, counts via `OrgEvent::interestToApi()`). Marked events appear on the dashboard ("Deine anstehenden Events", next 28 days) and in the profile (`ProfileEventsCard`), both fed by `myOrgEvents`. The buttons use the generic `ui/AppCountButton` (button with an attached counter); for members of the event's org (`CanSeeInterests`) the counter is clickable (`count-clickable`) and opens `ui/MemberListModal` with who marked it and when (`orgEventInterests/{id}`, `LastEdited`; names stay hidden from outsiders of public events). The feedback "+1" uses the same modal.
  - `OrgEvent` many_many `Script` (a script can belong to several events). `ScriptRoleAssignment` (Event + ScriptRole + Member + Date, optional TimeStart/TimeEnd) is the per-day casting; Casting days are the days of the event's appointments with `Appointment.EnableRoleCasting` (toggle "Rollenplan", like meals/agenda); the appointment dialog shows them in `EventRoleCastingSection`. Each linked script gets a card with `OrgEventRoleTable` (days × roles); in edit mode a cell click opens `OrgEventRoleAssignModal`. Only people who accepted an appointment with role plan that day can be assigned, and nobody can hold two overlapping roles (checked in `SkriptApiController::eventAssignmentStore()`). Roles are cast **only** there: the script's role view shows the casting read-only (`skript/ScriptRoleEventCasting`, `EventCasting` in `SkriptApiController::formatRole()`), and `MemberIDs`/`Members` of a role are derived = everyone cast for today or later (drives focus/learn mode). The old manual `ScriptRole.Members` relation was removed (table `ScriptRole_Members` left in the DB, unused).
  - Plans & borrowed inventory per event: `InventoryRental.OrgEvent` (has_one; set via `OrgEventID` in `rentalStore`, the request modal opens with an `orgEvent` preset from the event page). Site plans are boards (see "Whiteboards"; the old site-plan editor `MapDetail`/`js/maprenderer.js`, `MapLayer` and the layer/marker endpoints are gone). An event owns boards via `Map.Event` (`OrgEvent.SitePlans` has_many, cascade-deleted with the event — `Map` in `OrgEvent::toApi()` is the surrounding-area map) and uses others via `OrgEvent.Plans` (event context); the event page's "Pläne" card (`events/OrgEventSitePlans`) opens each in the event's context (`?event=ID`), "Hinzufügen → Board" (`OrgEventSitePlanCreateModal`) links an existing board of the org (`maps/eventPlanLink`) or creates an empty one (`maps/eventPlanCreate`, opened with `?edit=1`). Editable by whoever can manage the event (`canManageEventPlans()`: `CALENDAR_MANAGE` or `NOTES_BOARDS_EDIT`) besides the page's own edit rights. `OrgEventItemPlacement` (Event + Item + optional Map, `Coordinates` = board pixels "x,y", free-text `Note`, e.g. DMX address, optional `MarkerText` ≤4 chars) is unique per event and item, saved via `eventPlacementSave`; deleting or unlinking a plan only unplaces (notes stay). Items = those in the event's rentals (not rejected/cancelled); placements of items no longer rented stay visible. Item markers and list badges are colored by item title (`utils/eventItems.js`: same name → same color). `InventoryRental::swapItem()` carries the placement over to the replacement item. Rooms drawn on boards (`area` items) keep one `MapPOI` index row each (`Board` + `BoardItemID`, `MapPOI::syncBoardAreas()`) so photos can tag them (`Photo.MapAreas`).
- **Lager** (Inventar-Totem, Tab "Lager", `InventoryStorageTab`): `Inventory/StorageLocation` = Lagerpunkt (Ort, Gebäude, Kiste, Stellplatz …), verschachtelbar über `Parent` (Zyklen verhindert `validate()`; beim Löschen rückt der Inhalt eine Ebene hoch). Reihenfolge je Ebene über `SortOrder`, per Drag & Drop am Griff (`utils/pointerDrag.js`, Kopf oben/unten = davor/dahinter, Mitte = hinein) → `storage/move` mit `ParentID` + `OrderedIDs`. Unter dem Baum "Nicht einsortiert" (`unassigned` im Index: sichtbare Objekte/Räume ohne Lagerort, je Organisation bzw. Person); Objekte/Räume werden per Drag & Drop mit `storage/place` einsortiert (Recht: das Objekt/den Raum bearbeiten dürfen). Detailansicht `InventoryStorageDetailModal` (Auge-Button am Lagerpunkt; von außen über `InventoryStorageTab.openLocation(id)`). Teilen-Link/NFC-Tag wie bei Objekten/Räumen (`HasShareToken`, `storage/share`): Seite `views/StorageLocationPublic.vue` (`/app/storage/share/:token`, über `storage/public`; ohne Login Besitzer, öffentliche Felder und Inhalt — Einträge nur anklickbar, wenn sie selbst einen Teilen-Link haben (`PublicPath`)). `views/Inventory.vue` öffnet Details per Query `?location=`/`?item=`/`?room=`. Besitz wie bei Objekten: Organisation oder privat, plus `SharedWith`; eigene Rechte `STORAGE_CREATE/EDIT/DELETE`. Arten über `InventoryItemType` mit `AppliesTo` = `storage`. `InventoryItem` hat `StorageLocation` (has_one; wählbar ist jeder sichtbare Lagerpunkt, `StorageLocation::assignTo()`). Jeder Raum ist selbst ein Lagerpunkt: `StorageLocation.Room` (angelegt/synchronisiert in `Room::onAfterWrite()` → `StorageLocation::syncForRoom()`, gelöscht mit dem Raum); wo ein Raum liegt, ist der `Parent` dieses Knotens (`Room.StorageLocation` ist veraltet, nur noch Migration). Raum-Knoten: Name/Organisation vom Raum, `CanEditDetails` false, verschieben darf, wer den Raum bearbeiten darf. Die APIs liefern den Lagerort als `{ ID, Title, Path }` (`apiSummary()`), Räume zusätzlich `StorageNodeID`. API: `StorageApiController` (`api/v1/storage`), Frontend-Store `stores/storage.js`.
- **Foto-Totem** (`views/Photos.vue`, `/app/photos`, totem key `photos` / `Organization.EnablePhotos`): files live in the organization's **own Bunny account** (each org pays Bunny itself), only metadata in the DB. `Photos/PhotoStorageConfig` (one per org: Storage Zone, region host from `REGIONS`, storage password `AccessKey`, `PullZoneURL`, optional Pull-Zone `TokenKey`) is set up in `photos/PhotoStorageSettingsModal` by people with `ORG_MANAGE_SETTINGS` (`photos/settings/{orgID}` GET/PUT, PUT tests the connection first; `testSettings`); keys are write-only and never sent to the client. `Photos/BunnyStorage` uploads/deletes via the Storage API (Guzzle) and builds Pull-Zone URLs — signed with Bunny's SHA256 token auth when a `TokenKey` exists (expiry rounded to full hours so URLs stay cacheable). The browser prepares each photo (`utils/photoUpload.js`): EXIF capture time + GPS via `exifr`, then two JPEGs (view ≤2560px, thumb ≤480px) — the original is never uploaded; coordinates are kept in `Photo.Latitude/Longitude` (for a later map view). `Photo` (Organization, UploadedBy, `Copyright` = free text shown with a leading © — the server strips a typed ©/(c), set per photo inline in the info panel or for a whole batch in the upload modal (last value remembered in localStorage `toteam_photo_copyright`; earlier entries of the org are suggested via `copyrights` in `photos/options`), `StoragePath`/`ThumbPath`, `Hash` = SHA1 to skip duplicates per org, `TakenAt`) many_many `Events` (OrgEvents of the same org), `People` (members incl. guests — `GuestMerger` picks this up automatically), `Characters` (`ScriptRole`s of the org's scripts), `Rooms` (`Room`s of the org), `MapAreas` (rooms drawn as areas on the boards the photo's events own or use — only those are allowed, and they are dropped when the event changes; shown together with `Rooms` under "Räume", ids prefixed `r`/`a` in the panel) and `Tags` (`PhotoTag`, free per-org keywords, created on the fly, unused ones pruned). All org members see all photos; editing/tagging/deleting by the uploader or `PHOTOS_MANAGE`, uploading needs `PHOTOS_UPLOAD`; anyone tagged can remove their own tag (`untagMe`). Deleting a photo deletes both files at Bunny. The gallery is navigated like folders, all state in the URL: organizations (`photos/organizations`, `PhotoFolder` = folder icon in the org's accent color from `utils/orgColor.js` with its logo; people with only one org start inside it) → `?organization=ID` shows one folder per event of the org (`photos/folders/{orgID}`, all events incl. empty ones, with photo counts) plus "Ohne Event" → `?organization=ID&event=ID|none` shows the photos (`index` with `event=none` = photos without any event). There `photos/PhotoSearchBar` searches via `?q=` (`PhotosApiController::searchPhotoIDs()`: free words match title/description/people/characters/keywords partially, all words must match; prefixes `person:`, `charakter:`/`character:`/`rolle:`, `raum:`/`room:`, `schlagwort:`/`tag:`, `titel:`/`copyright:` (partial, title/description/copyright) search only that kind by exact name, quotes for spaces — `parseSearch()`; people by displayed name or first name, so hidden surnames stay unsearchable) and suggests tags while typing (inserting the prefix). The view switches between `PhotoList` (one row per photo with tags from `PeopleNames`/`CharacterNames`/`RoomNames`/`TagNames`, loaded in bulk by `withTagSummaries()`), `PhotoGrid` (small tiles) and `PhotoGridLarge` (square, 4 per row, date/time below, download button top right) via `AppViewToggle`, remembered in localStorage `toteam_photo_view`. A play button there opens `views/PhotoSlideshow.vue` in a new tab (`/app/photos/slideshow?organization=…&event=…[&q=…]`, route with `meta.bare` — `App.vue` then hides header, menu and install banner): loads all photos of the folder page by page, crossfades, speed (3–30 s) and shuffle remembered in localStorage (`toteam_slideshow_interval`/`_shuffle`), space/arrows/F, bars and cursor hide when idle, Wake Lock keeps the screen on, the list is refetched every 3 h or on an image error because the signed URLs expire. Photos can also be dragged onto the whole page there (window drag listeners in `views/Photos.vue`, `PhotoDropOverlay` shows the target or warns when the dragged types are not images — `classifyDraggedItems()`); dropping opens the upload modal with the files, or adds them if it is already open. Accepted formats are defined once in `utils/photoUpload.js` (`ACCEPTED_TYPES`/`isAcceptedImage()`, used by the file picker too). Only there is "+ Hochladen", which opens `PhotoUploadModal` with organization and event fixed (`fixed: true`). The upload modal tags all photos of a batch via `photos/PhotoTagFields` (people, characters, rooms incl. event plan areas, keywords; selection state + API conversion in `utils/photoTagging.js`) — the server adds them in `addTags()`, also to duplicates. A switch "Alle meine Bilder" above the gallery (`?mine=1`, kept on top of the folder query so switching off returns there) shows all photos the user is tagged in across all orgs (`index` with `mine`). List and large tiles have a multi-select (`ui/AppSelectCheckbox`, shift-click selects a range, Esc clears; selectable = `UploadedByID` is the user or org `CanManage`) with `PhotoSelectionBar`: add tags via `PhotoBulkTagModal` → `photos/bulkTag` (only additive, one org at a time) or delete via `photos/bulkRemove`; both skip photos without rights and report `skipped`. Clicking a photo opens `photos/PhotoViewer` (full-screen `<dialog>`, not an AppModal; open photo in `?photo=`): Keys are handled on `document` while it is open (focus lands on `<body>` after an inline field closes): ←/→ page everywhere except in a non-empty text field or a select — so after adding a tag with Enter (the tag search stays open and empty) the arrows move on; neighbor details are preloaded so an open tag search survives paging. `PhotoViewerStage` does the gestures itself with Pointer Events (swipe left/right with the neighbors pre-rendered, swipe down to close, pinch/wheel/double-tap zoom, tap toggles the bars), `PhotoInfoPanel` shows details/tags (side panel, bottom sheet on phones; open state in localStorage `toteam_photo_info`), and is edited inline there, no modal: `PhotoInlineText` (click-to-edit title/description), the event as a one-line select (UI sets a single event, the relation stays many_many), and one `PhotoTagSection` per kind (Personen, Charaktere, Räume, Schlagworte: heading, chips, "+" opens an inline search; Schlagworte can be created from free text). Each change is saved immediately through a queue in `PhotoViewer` (`applyChange` → `photos/update`); the store copies the result into the list item (`syncSummary()`, so list/tiles show new tags after closing) and marks the list stale when the event changed (reloaded on close); which kinds are editable comes from `CanTag` in the detail response (currently all = `CanEdit`, separate so they can get their own permissions later). The download button (bottom right of the viewer, next to the date) goes through `photos/download/{id}`: the server fetches the file from Bunny Storage with the storage key (`BunnyStorage::download()`) and sends it as an attachment, because browsers ignore `<a download>` on the Bunny domain; the client saves it via `apiDownload()` in `utils/api.js` (fetch with auth → blob). The event page shows a Fotos card (`events/OrgEventPhotos`, `photos/eventPhotos/{id}`) once the event has photos. API: `PhotosApiController` (`api/v1/photos`), store `stores/photos.js`. The menu icon is a placeholder (`marketing_totem.png`) until the totem has its own logo.
- **Meal attendees**: only people who accepted or said "Vielleicht" to the meal's appointment count for a meal — `Meal::getAttendingMemberIDs()`, `getRelevantEaters()` (lists and counts in `FoodApiController`) and `getMembersWithoutResponse()` (= attending, but no meal answer yet).
- **RSVP reset** ("Keine Antwort", e.g. tapping the active answer again in `AppButtonGroup`): the `AppointmentParticipation` is deleted (its existence counts as "answered" in ~30 queries), but notes/custom time/ride are kept in `AppointmentParticipationStash` (one per appointment + member) and restored into the next participation in `CalendarApiController::participation()`. Deleting a participation logs all its fields in the history (`history_empty_values` keeps `RideType` "None" out), so merged history entries stay truthful. Time and ride are only shown for Accept/Maybe (`ParticipantCard`, `EventParticipationForm`), even if stored for Decline.
- **Terminfindung festlegen**: creating/editing polls needs `CALENDAR_MANAGE` (deleting `CALENDAR_DELETE`), but turning a poll into an appointment (`scheduling-poll/finalize`, button "Termin festlegen" in `PollDialog`) needs its own `CALENDAR_FINALIZE_POLLS` (default role Moderator). `PollFinalizePermissionMigration` (dev/build via `OrgRole::requireDefaultRecords()`, once per org — `Organization.PollFinalizeMigrated`) gave it to every role that had `CALENDAR_MANAGE`. `PollFinalizeModal` asks via `confirmDialog` before finalizing. The poll is not deleted but kept as `Status` = `Decided` (`DecidedAt`, `DecidedBy`, `FinalAppointment`, `FinalOption`; votes stay, editing/voting/finalizing again → 409; the calendar lists only `Open` polls). `scheduling-poll/reopen/$AppointmentID` (same right; three-dot menu "Zurück in Terminfindung" in `EventDialog`, shown when the calendar sends `CanRevertToPoll`, source in `SourcePollID` via `SchedulingPoll::sourcePollIDs()`) reopens the poll and deletes the appointment with its RSVPs — refused with 409 while the appointment has meals, agenda points or a protocol (`reopenBlockers()`). Deleting such an appointment deletes its decided poll (`Appointment::onAfterDelete()` → `SchedulingPoll::deleteWithOptions()`). Polls finalized before this were deleted back then and can't be reverted.
- **ICS feed** (`Controllers/ICSController`, `/ics?user=<Member.Hash>`): the link is configured in `CalendarIcsLinkModal` and options travel as URL params — `filter` (`all`/`notdeclined`/`invited`/`accepted`, the latter incl. "Vielleicht"; "invited" = listed in `Appointment.InvitedMembers`) `orgs=der_verein,7` (org usernames, ID for orgs without one; only sent when not all of the user's orgs are selected; intersected with their memberships) and `allday=HH:MM-HH:MM` (all-day appointments as one timed entry from first-day start to last-day end). Missing/invalid params fall back to the old behavior, so existing subscriptions keep working. New options go into both places.
- **Feed** (announcements totem, `views/Announcements.vue`, detail page `views/AnnouncementDetail.vue`): `Announcements/FeedPost` replaced the old `Announcement` model completely (old tables are left in the DB, unused). `FeedPost::visibleTo()` decides who sees what (feed, archive of expired posts); `FeedPost::toApi()` is the single API format. Posts made as an organization trigger a push job `new_feed_post` (`PushNotificationService::notifyNewFeedPost()`, member setting `NotifyAnnouncements`; scheduled posts are deferred until their `ReleaseDate`). A post is written as a person or — with `ANNOUNCEMENTS_CREATE` — as an organization, and is `Public` (all of ToTeam) or `Internal` (members of `InternalOrganization`; as an organization always that one). `@username` mentions are resolved server-side (`FeedPost::mentionedMembers()`, only existing usernames) and linked in `FeedPostCard` via `utils/feedContent.js`. Content is light HTML from a TipTap editor (bold/italic/underline only; allowlist in `FeedPost::sanitizeContent()`, checked again client-side); `FeedComposer` suggests people via `announcements/mentionSearch`. On the feed page the composer sits in a collapsible card "Neuen Post erstellen" (`views/Announcements.vue`), collapsed on every visit; opening focuses the editor (`FeedComposer` exposes `focus()`), a draft survives collapsing, posting collapses it again. Events can be shared into the feed (`FeedPost.Event`, `OrgEventFeedShareModal` on the event page reusing `FeedComposer` with `inline`): the text becomes optional, the post shows a wide `OrgEventCard`, and internal events can only be shared internally for their own organization. Posts can be scheduled (`FeedPost.ReleaseDate`) and expire (`ExpiryDate` → archive): until release only the author (or whoever may post for the organization) sees them; visibility is checked at query time.
- **Feedback-Totem** (`views/OrgFeedback.vue`, `/app/feedback`, totem key `feedback` / `Organization.EnableFeedback`): `OrgFeedback/OrgFeedback` (Title, `Content` = light HTML from `ui/AppRichTextEditor` with the script's formatting plus left/center/right alignment (TipTap TextAlign, `align` prop of `AppRichTextToolbar`; only `style="text-align: center|right"` on p/h2–h4 survives), allowlist in `OrgFeedback::sanitizeContent()`; `Sentiment` Positive/Neutral/Negative; Organization + optional `Event`; never anonymous) — a pure collection, not to be confused with the developer bug reports in `App\Feedback\Feedback`/`api/v1/feedback`. All members of the org see all feedback; editing only by the author, deleting by the author or `FEEDBACK_MODERATE`. `OrgFeedbackVote` = "+1" (unique per member, clicking again removes it), `OrgFeedbackComment` = plain-text comments in the detail modal (thumbs-up via `OrgFeedbackCommentLike`, unique per member, toggled with `commentLike/{commentId}`), notified via `PushNotificationService::notifyFeedbackComment()` (type `feedback`, setting `NotifyFeedback`; to the author and earlier commenters). The list shows only titles; details open via `?id=` (also used by notifications). `OrgFeedbackSimilarity` (word overlap + typo/stem tolerance) powers the "Ähnliches Feedback" hint in `OrgFeedbackFormModal` (`orgfeedback/similar`). With `TASKS_CREATE` (and the tasks totem) feedback can become a `Task` (`createTask`, `OrgFeedback.LinkedTask`). The event page shows a Feedback card (`events/OrgEventFeedback`, `eventFeedback/{id}`) in the internal view; deleting an event turns its feedback into general feedback. API: `OrgFeedbackApiController` (`api/v1/orgfeedback`), store `stores/orgFeedback.js`.
- **Notizen-Totem (früher "Texte")**: what users see is "Notizen" — totem key `notes` (`Organization::$totem_fields` → field `EnableSkript`), pages at `/app/notes` and `/app/notes/:hash` (routes `Notes`/`NotesPage`; the old `/text…` addresses redirect), API `api/v1/notes` (`TextApiController`; the collab endpoints stay `api/v1/textcollab`), permission codes `NOTES_*`. `Text/NotesRenameMigration` (dev/build, first in `TextPage::requireDefaultRecords()`) renames stored `TEXT_*` codes and the key `text` in `OrgRole.Permissions`/`HiddenTotems` and `Member.AppBarConfig`. Deliberately not renamed: PHP classes/namespace `App\Text` and tables (`TextPage`, …), the `components/text/`, `stores/text.js`, `views/Text.vue` and SCSS names, localStorage keys `toteam_text_*`, env vars `TEXT_COLLAB_*` and the Bunny path prefix `text/`.
- **Notizen-Totem: Modus, Sperre, Kommentare** (`components/text/TextPageView.vue`): the last chosen mode (view/edit/comment) is remembered in localStorage `toteam_text_mode` (`utils/textEditor/textMode.js`, written only when the user picks it in `TextModeToggle`, so a forced switch — locked page, no rights — doesn't overwrite it; new pages and `?edit=1` still open in edit). **Locking**: `TextPage.LockStart`/`LockEnd`/`LockedBy` (active when start ≤ now < end; set via raw SQL in `setLock()` so `LastEdited` stays). `TextAccess::canEditPage($page, $ignoreLock = false)` is the one gate — a locked page can't be edited by anyone (content, title, icon, convert, trash, versions, images, protocol → 423 via `editDenied()`), while moving, adding/importing child pages, visibility and events pass `ignoreLock`. Any editor may set a new lock (`notes/lock` {start?, end?}); changing/removing one (`notes/unlock`) only the page's creator, `NOTES_LOCK` (admins via wildcard) — `canManageLock()`. The API sends `Lock` {Active, Start, End, By, CanManage}, `CanLock`, `CanEditUnlocked` (greys out "Bearbeiten" instead of hiding it); `TextLockModal` sets now/at a time and an optional auto-unlock. After a change ToTeam calls Hocuspocus `POST /recheck/page-<ID>` (`TextCollab::recheck()`); scheduled starts/ends are picked up by the 60 s access check and a client timer (`refreshPageMeta`). **Comments** (`TextComment` + `TextCommentLike`, types document/script/notebook): not stored in the document — an anchor is `Quote` + up to 60 chars `Prefix`/`Suffix`, resolved client-side in `utils/textEditor/comments.js` (best context match; not found = "losgelöst", listed last) and drawn as ProseMirror decorations (`CommentHighlights`), so readers can comment without write access, on locked pages and in live mode. Context `textComments` is provided by `TextPageView` and injected by `TextEditor` (marks, click → active thread, "Kommentieren" button under a DOM selection in mode `comment`). `TextCommentsPanel` = right column (bottom sheet on phones), shown via the topbar toggle (localStorage `toteam_text_comments`) or in comment mode; one reply level, likes, edit by author, delete by author or org admin; polled every 15 s while shown. No notifications yet. **Versions** ("Versionen" in the page menu) open `TextVersionsPanel` in the same right-hand slot (shared base `scss/components/text/text-side-panel.scss`, transition `text-side-panel-slide`; comments and versions are mutually exclusive, picking a mode closes it). The selected version (newest preselected) replaces the live type component in the main area (`TextVersionPreview`: same type component read-only, live one kept alive with `v-show`), compared with the version before it: texts word by word in the editor (`utils/textEditor/versionDiff.js` — own Myers diff on the plain text, inserted = green decoration, deleted = red struck-through widget, formatting/images don't count), sheets cell by cell (`diffSheetCells()` → `is-diff-added/changed/removed` in `TextSheetPage`). Colors `--DiffInsert/Change/Delete`; the "Änderungen hervorheben" switch is remembered in localStorage `toteam_text_version_diff`. Non-content changes are logged as `TextPageActivity` (Action + frozen `Detail` text + Member; `TextPageActivity::log()`, labels in `LABELS`; `attendance` entries by the same person within 10 min are merged): lock/scheduled/changed/unlock, appointment link/unlink (also when a protocol is created from an appointment), protocol date, attendance (sync and by hand), script/notebook events, visibility, convert, move to another parent, trash/untrash, version restore. `notes/versions` returns them as `activities`; the panel mixes them in by time as non-clickable rows. New logged actions need a label in `LABELS` and an icon in `ACTIVITY_ICONS` (`TextVersionsPanel.vue`).
- **Notizen-Totem: Notizbücher, Legacy, Kontextmenü**: on the top level there are only notebooks; every other page belongs in one. The API enforces it (`TextApiController::ROOT_ERROR`): `store` rejects non-notebooks without `ParentID` (and notebooks with one), `move` rejects moving a page to the top level unless it is already there (older pages may still be reordered there), `convert` keeps top-level notebooks notebooks, `import` without a target creates a notebook named after the file. New collection pages ("Pläne" in `TextPlanPages::container()`, "Protokolle" in `protocolContainer()`) are created as notebooks; existing document ones keep being used. Older top-level pages are shown under the virtual notebook "Legacy" above all notebooks (`LEGACY_ID`/`LEGACY_NODE` in `stores/text.js`, `childrenOf(LEGACY_ID)`, `treeRoots`; only while such pages exist, not draggable, nothing can be dropped into it; `TextTree.resolveTarget()` mirrors the API rules). The sidebar has no "Seiten" section any more and the "Notizbücher" heading doesn't collapse (single notebooks still expand). Right-click, long press (500 ms, touch) or the context-menu key on a tree row opens `text/TextTreeContextMenu` (provided as `textTreeMenu` by `views/Text.vue`): it loads the page (for its `Can*` flags, the open page is reused) and offers Öffnen, (Unter-)Seite anlegen, Favorit, Link kopieren, Exportieren…, Sperren…/Sperre ändern…, Sichtbarkeit…, Notizbuch schließen/wieder öffnen and In den Papierkorb (navigates away first if the open page is affected). Export and import of a page are only in its three-dot menu (no topbar buttons). Page icons are picked in `text/TextIconPicker` (bar and heading): a wide "Standard" button (= `defaultPageIcon(type)`, sent as the type's default) above the icons grouped by `PAGE_ICON_GROUPS` in `utils/textIcons.js` (every key of `PAGE_ICONS` in exactly one group — new icons go into both; the server accepts any kebab-case name), the groups scroll on their own. On phones (≤700px) the sidebar is a drawer from the left (`text-layout--sidebar-open`, backdrop, Esc, swipe left closes via `--TextSidebarDrag`); the "Seiten" toggle sits in the sticky page bar (slot `bar-start` of `TextPageView`, standalone on home/archive), and the page bar has two rows there — Seiten/badges/comments/three-dot menu on top, path/title and mode toggle below (`display: contents` + `order` in `TextPageView.scss`, `--TextBarHeight: 5rem` on phones so sticky things below still fit).
- **Notizen-Totem: Rechte je Seitentyp, Pläne, Archiv**: rights are per page-type group (`OrgPermissions::NOTES_GROUPS`: documents incl. notebooks, scripts, sheets, boards (label „Boards & Lagepläne“; the old `siteplans` group was merged into it), seating — each `TEXT_<GROUP>_VIEW` and `_EDIT`, edit implies view; `TextPageType::permissionGroup()`; unknown types — like the former `siteplan` — can't be created or converted to). `TextAccess` computes `viewGroups`/`editGroups`; `canView()` = role visibility (`canViewPath()`) + type, `canEditPage()` checks the type's edit right, `canEdit` = any edit group (trash, import), `canEditType()` for creating/converting. The totem shows up only with at least one view right (`isMember`, `MemberExtension::getEnabledTotems()`). A page whose type one can't see but that has visible descendants appears in the tree as a placeholder (`Hidden: true`, not openable). `NOTES_EDIT` and `MAPS_MANAGE_*` are legacy: `TextPermissionMigration` (dev/build, after `ScriptMigration`) converts them and once per org (`Organization.TextPermissionsMigrated`) gives every role all view rights, so nobody loses access. **Pläne im Notizen-Totem**: Boards (incl. site plans) and Sitzpläne are page types `board`/`seating` (`Types/PlanType`): `TextPage.Map` holds the `Map`, whose own editors and `api/v1/maps` endpoints stay. `TextPlanPages` links them: every new Map gets a page (`Map::onAfterWrite()` → `ensure()`; org plans under the top-level page "Pläne", event plans in the event's notebook, created if missing), a plan page created in the notes totem creates its Map (`afterCreate()`; below a notebook with exactly one event it becomes that event's plan), titles sync both ways, `maps/deletemap` moves the page to the trash, purging it deletes the Map. Map read/write rights in `MapsApiController` (`canViewMap()`/`canManageMap()`) go through the page (visibility, type rights, lock; event plans also editable by event managers). `components/text/types/TextPlanPage.vue` embeds `views/Board`/`SeatingPlan` with props `mapId`, `embedded`, `editable` (= page mode edit); the page gets `text-page--plan` (full height, no children list, "Verlauf" without version preview). Title and icon of the current page are edited in the top bar (last breadcrumb, `startRename('bar')`, icon picker below the bar) for every type; only document/script/notebook additionally show the big heading (`showHead`). The save state of every page type is one pill bottom left of the editing area (`components/text/TextSaveStatus.vue`: "Live" when the content runs synchronously via Hocuspocus, otherwise "Automatisch gespeichert", plus pending/saving/error…); embedded boards and seating plans report theirs via `save-state` and hide their own (`BoardViewControls` `showSave`). Embedded, they have no toolbar strip: board presence/"+ Karte" and the seating plan's seat count and actions float as pills top right (`.is-embedded` in `BoardPage.scss`/`SeatingPlanPage.scss`). Old routes `/map/:id`, `/board/:id`, `/seating/:id` (route names kept) go through `views/PlanRedirect.vue` (`notes/pageForMap`), query included. APIs send `PageHash` with plans for direct links. **Archiv**: notebooks can be closed (`TextPage.ClosedAt`/`ClosedBy`, `notes/close`/`reopen`, by editors; logged as activity); closed notebooks and their pages leave the tree, home and recent list (`TextAccess::isArchived()`), stay openable by link (`InArchive` banner) and are listed by `notes/archive` in the main area (`components/text/TextArchive.vue`, sidebar "Archiv" above "Papierkorb", `/notes?view=archive`).
- **Notizen-Totem: Zeitablauf** (Seitentyp `timeline`, Rechte-Gruppe `timelines` = `NOTES_TIMELINES_VIEW/EDIT`, Plan: `docs/plan-zeitablauf.md`): eine festgelegte Zeitspanne mit Ebenen (meist Räume) und Punkten in der Zeit (Effekte). Inhalt ist eigenes JSON wie bei der Tabelle (`Text/TextTimeline` = `utils/timelineModel.js`): `{duration, startTime?, startNote, endNote, layers:[{id,title,roomId}], points:[{id,layerId,time,title,note,color}], clips:[{id,layerId,kind,fileId,start,length,title}], characters:[{id,title,color,lineWidth,lineStyle,roleId,tracks:[{id,startArea,startLabel,waypoints:[{time,layerId,area,label}]}]}]}` (`startArea`/`startLabel` = Bereich vom Beginn des Ablaufs bis zum ersten Wegpunkt) — Zeiten immer Sekunden ab Beginn (`startTime` wird nur angezeigt), Farben als Schlüssel der Board-Farben (`timeline-color--<key>` setzt `--TimelineColor`/`--TimelineSurface`; dazu eine zweite Reihe satter Farben nur im Zeitablauf, Schlüssel `vivid-<name>` — `VIVID_COLORS`/`TIMELINE_COLOR_ROWS`, `TextTimeline::COLORS`, Töne in `timeline.scss`). Bereinigt wird beim Speichern: Punkte ohne gültige Ebene fallen weg, Wegpunkte werden sortiert und eingedampft (gleiche Zeit → der spätere, gleiche Ebene hintereinander → einer), erneutes Bereinigen ändert nichts mehr. `TimelineType::apiData()` schickt die Räume der Organisation (wie beim Board, unabhängig vom Inventar-Totem). Bedienung in `components/text/types/TextTimelinePage.vue`: Seite füllt die Fläche ganz (`text-page--full`, deshalb ohne Unterseiten-Liste), Zeilenhöhe wird aus dem Platz gerechnet, Strg/Cmd + Mausrad zoomt um den Zeiger; Punkte zieht man am Strich (die Beschriftung daneben öffnet `TimelinePointModal`), ein Hinweis am Zeiger zeigt den vollen Text (beides nur über dem Strich, nicht über dem Text). Punkte, die näher als `MIN_LABEL_WIDTH` (64px) beieinander liegen, stapeln sich in Spuren innerhalb der Zeile statt sich zu überlagern (`pointsByLayer` vergibt die oberste freie Spur, `rowLayout` die Zeilenhöhen): `LANES_PER_ROW` = 3 passen in die normale Höhe, darüber wächst die Zeile mit; gestapelt steht der Text einzeilig (`.timeline-row.is-stacked`). Weil Zeilen damit verschieden hoch sein können, bekommt `TimelineTracks` `rowTops`/`rowHeights` statt einer Höhe. **Musik und Bilder** sind Clips in einer beliebigen Ebene (keine Ebenen-Typen): `kind` `audio` (ab `start`, so lang wie die Datei — darf über das Ende hinauslaufen) oder `image` (über `length` Sekunden, endet mit dem Ablauf); `fileId` zeigt auf `Text/TextAudio` bzw. `TextImage` der Seite, die Dateien liegen im Bunny-Speicher der Organisation (`notes/audio/$ID` mit `duration` vom Browser — `utils/timelineMedia.js` — bzw. `notes/image/$ID`; die Seite schickt `Audio` wie `Images` mit, `notes/images/$ID` erneuert beide signierten URL-Listen). Vor dem Hochladen wertet der Browser Musik aus (`analyzeAudio()`: Länge und eine grobe Lautstärkekurve aus bis zu `MAX_PEAKS` 400 Werten 0…100; gelingt das Dekodieren nicht, nur die Länge); die Kurve geht als `peaks` mit, liegt in `TextAudio.Peaks` (`cleanPeaks()`) und kommt mit `Audio[id].peaks` zurück — der Balken zeichnet sie als gestrecktes SVG (`waveformPath()`, `timeline-clip_wave`), ohne Kurve bleiben die Streifen. Dieselbe Datei noch einmal hochzuladen trägt einer älteren die Kurve nach. Hochgeladen wird mit Fortschritt über `apiUploadForm()` (XMLHttpRequest, `utils/api.js`); der Dialog zeigt dabei Balken und Statustext (`onStatus` in `addClip`: auswerten → hochladen mit Prozent → im Speicher ablegen). Beim Speichern fallen Clips weg, deren Datei nicht zur Seite gehört (`TextTimeline::sanitize($data, $files)`); Dateien werden nicht gelöscht, solange die Seite lebt (Versionen könnten sie noch brauchen), erst mit der Seite. Was im Inhalt nicht mehr vorkommt, zieht aber ins **Archiv** des Bunny-Speichers um (`Text/TextFileArchive`: `archiv/<Datum der Archivierung>/<bisheriger Pfad>`, damit die Organisation dort von Hand nach Alter aufräumen kann; der Datensatz bleibt und zeigt auf den neuen Pfad, wieder benutzte Dateien ziehen zurück, von Hand gelöschte bleiben einfach leer). Das macht `ArchiveTimelineFilesJob` (je Seite einer, eingeplant in `TextPage::onAfterWrite()` mit `GRACE_SECONDS` 10 min Vorlauf — so lange bleibt auch frisch Hochgeladenes liegen), weil Bunny nicht verschieben kann (`BunnyStorage::move()` = herunterladen, hochladen, löschen); nur Zeitabläufe, Bilder anderer Seitentypen bleiben unberührt. Angelegt wird im `TimelinePointModal` über die Arten Musik/Bild (Datei über `ui/AppFileUpload` — das gemeinsame Upload-Feld: gestrichelte Ablagefläche mit Link statt Button, Bild-Vorschau, bei Audio Symbol und Länge, `disabled` beim Hochladen; Seite lädt über `addClip` hoch); ohne Speicher meldet der Dialog `needs-storage` und `BoardImageStorageModal.openDirect()` zeigt das Einrichten (mit `ORG_MANAGE_SETTINGS`) bzw. den Hinweis. Gezeichnet als Balken in einem Band oben in der Zeile (`clipLanes()`, je Spur `CLIP_LANE` 32px, `rowLayout.clipBands`): ziehen verschiebt (auch in eine andere Ebene), Bilder haben Ziehkanten für Anfang/Ende, Musik einen Abspielknopf, ein Klick auf ein Bild zeigt es groß; Rechtsklick/langes Drücken: Abspielen/Ansehen, Umbenennen, Entfernen. Im Bearbeiten-Modus hat jeder Balken zusätzlich ein X zum Entfernen. Neben den Zoom-Knöpfen öffnet „Anzeige" (`timeline-show`) ein kleines Fenster mit Schaltern für Punkte, Verläufe, Musik und Bilder (`show`, je Gerät in localStorage `toteam_timeline_show`; ein Punkt am Knopf zeigt, dass etwas ausgeblendet ist): Ausgeblendetes wird nicht gezeichnet und braucht keinen Platz (`shownPoints`/`shownCharacters`/`shownClips` speisen Layout und Linien), bleibt aber im Inhalt; legt man etwas einer ausgeblendeten Art an, wird sie wieder eingeblendet. Die Wiedergabe ist ein kleiner Player mit **Mix**: mehrere Musik-Clips lassen sich zusammenschalten (`mixIds`, je Clip ein Audio-Element in `players`) und hängen an einer gemeinsamen Uhr — `playhead` = Stelle im Ablauf, weitergestellt aus `performance.now()` (`followPlayback`); `syncPlayers()` lässt jedes Stück genau dann spielen, wenn die Nadel in seinem Balken steht, und gleicht Abweichungen > 0,35 s an. Der Knopf am Balken startet die erste Musik an ihrem Anfang, schaltet jede weitere dazu und nimmt sie beim zweiten Klick wieder heraus (`togglePlay`); Abspielen/Pausieren, „Zum Anfang", Titel/Zeit und Schließen stehen in der Leiste (`timeline-player`). Die Nadel (`timeline-playhead`, `mixRange` = vom frühesten Anfang bis zum spätesten Ende der zugeschalteten Stücke) steht über die ganze Höhe der Zeilen, bleibt beim Pausieren stehen und hält sich beim Abspielen im sichtbaren Bereich; springen (`seekTo()`, begrenzt auf `mixRange`) geht am Griff oben an der Nadel (←/→, mit Umschalt 10 s) oder per Klick/Ziehen in der Zeitachse. Die Linie selbst lässt Klicks durch, und ein Klick in eine Zeile höchstens 8px neben der Nadel legt den neuen Eintrag genau auf ihre Zeit; der Lautstärkeregler in der Leiste (nur mit Musik im Ablauf) gilt für alle Musik und wird in localStorage `toteam_timeline_volume` gemerkt. Strichstärke und Strichart eines Verlaufs (`lineWidth` thin/normal/thick, `lineStyle` solid/dashed/dotted — `LINE_WIDTHS`/`LINE_STYLES`, `lineAttrs()`; gewählt im `TimelineCharacterModal`) gehören zum Charakter. Gezogen wird mit `preventDefault()` auf `pointerdown` und `user-select: none` auf der Fläche — sonst zöge der Browser eine Textmarkierung statt des Punkts (pointercancel). Die Verläufe liegen in eigenen Spuren je Ebene (`trackLayout()` in `utils/timelineModel.js`: „Aufenthalte" eines Charakters in einer Ebene, die sich zeitlich überschneiden, bekommen verschiedene Spuren mit `TRACK_GAP` 20px Abstand; nacheinander teilen sie sich eine) — jede Spur über die erste hinaus macht die Zeile um `TRACK_GAP` höher (`rowLayout.heights`, die Punkte behalten `pointHeights`). Während ein Wegpunkt gezogen wird, bleibt die Aufteilung eingefroren, damit die Zeilen unter dem Zeiger nicht springen. Im Bearbeiten-Modus lassen sich Punkte und Verläufe zusammen bearbeiten (kein Werkzeug-Umschalter mehr): ein Klick in eine Zeile öffnet `TimelinePointModal` als „Eintrag hinzufügen" mit der Wahl Punkt/Verlauf/Musik/Bild (`save` bzw. `save-waypoint` mit Charakter = neuer Verlauf; zuletzt gewählte Art und ein gewählter Charakter sind vorbelegt); Die Skript-Seite nennt umgekehrt oben ihre Zeitabläufe mit Link (`Timelines` in `ScriptType::apiData()`, nur sichtbare, nicht im Papierkorb). Die Chip-Leiste der Charaktere über dem Zeitablauf gibt es nicht mehr: Farbe, Strichstärke und Strichart eines Verlaufs (`TimelineCharacterModal`) erreicht man im Modus „Rollen" — bei eigenen Charakteren über den Stift, bei Rollen eines Skripts über den Paletten-Knopf daneben (der Stift ändert dort die Rolle im Skript). Einen „+ Neu"-Button hat der Zeitablauf nicht mehr: Ebenen entstehen über „+ Ebene" unter den Zeilen, Charaktere im Modus „Rollen". Die Rollenlisten von Skript (`skript/ScriptRolesView`) und Zeitablauf (`TimelineRolesView`) haben oben eine `AppSearchBar` (Name, Beschreibung, Besetzung — `utils/roleSearch.js`) mit „+ Neu": das öffnet `ScriptRoleEditModal.openNew(pageId)` (legt eine Rolle des Skripts an) bzw. ohne Skript den `TimelineCharacterModal`. **Ebenen** haben keine Farbe (ein altes `color` fällt beim Speichern weg; Punkte ohne eigene Farbe sind `default`) und werden direkt in der Namensspalte bedient (`--TimelineHeadWidth` 250px, auf dem Handy 150px): „+ Ebene" in der Fußzeile unter den Zeilen (`timeline-rows_foot`) legt eine an und öffnet gleich das Namensfeld, ein Klick auf den Namen benennt um (Enter/Verlassen speichert, Esc verwirft), Rechtsklick oder langes Drücken (`v-context-menu.pointer`) öffnet ein `ContextMenu` mit Umbenennen, „Raum zuordnen…" (`TimelineLayerModal`, nur noch Name + Raum) und Löschen. Löschen (`removeLayer`) nimmt die Punkte und die Wegpunkte der Ebene mit; Verläufe mit Wegpunkten in anderen Ebenen bleiben, lag einer nur dort, verschwindet seine Linie (der Charakter bleibt). Die senkrechten Zeitlinien sind eine Fläche (`timeline-rows_grid`) über alle Zeilen bis zum unteren Rand des Scrollbereichs (`timeline-board` ist mindestens so hoch wie dieser). Zeilen werden nie flacher als `MIN_ROW_HEIGHT` 60px (drei Spuren à 20px), darüber hinaus wird gescrollt. **Mehrere Verläufe je Charakter**: ein Charakter hat beliebig viele Linien (`tracks`, höchstens `MAX_TRACKS` 20, IDs über den ganzen Ablauf eindeutig; Farbe und Strich gehören dem Charakter; alter Inhalt mit `waypoints` am Charakter wird beim Lesen zu einem Verlauf, leere Verläufe fallen weg — `cleanTracks()` in PHP und JS, `trackLines()` macht daraus die Linien für `trackLayout()`/`TimelineTracks`, Spuren und Auswahl hängen an der Verlaufs-ID: `activeTrackId`, `selectedWaypoint` = `{trackId, index}`). Ein Klick in eine freie Fläche mit der Art „Verlauf“ legt **immer einen neuen Verlauf** an (`saveWaypoint`, auch wenn der Charakter schon einen hat; keine Auswahl des Verlaufs im Dialog) — Punkte auf einem vorhandenen setzt man auf seiner Linie: erster Klick wählt ihn (heller Schein, `timeline-track_glow`), der nächste setzt den Punkt in der Ebene unter dem Zeiger. Rechtsklick/langes Drücken auf eine Linie (`v-context-menu.pointer` an der Trefferfläche → `line-menu` → `openLineMenu`): Strecke unter dem Zeiger als **Bereich** (`area` am Wegpunkt davor, gilt bis zum nächsten bzw. beim letzten bis zum Ende; breiter Balken `timeline-track_area` in der Farbe des Charakters; `label` ≤ `MAX_AREA_LABEL` 40 über `promptDialog`, angezeigt nur waagerecht und wenn der Text hineinpasst — schräge Bereiche sind erlaubt, aber ohne Text, z.B. Pause mit Raumwechsel), „Stil…“ (öffnet `TimelineCharacterModal` der Rolle), „Verlauf duplizieren“ (Kopie um ein Zwanzigstel des Ablaufs später) und „Verlauf löschen“. Der letzte entfernte Wegpunkt nimmt seinen Verlauf mit; `TimelineCharacterModal` listet die Wegpunkte je Verlauf, `TimelineRolesView` nennt die Zahl der Verläufe. CSV: Verläufe eines Charakters nummeriert („Zuschauer (2)“), Spalte „Bereich“. **Rollen-Player** (`text/timeline/TimelineRolePlayer.vue`, Play-Knopf `timeline-track_play` vor dem Namen jeder Linie — auch in der Ansicht — und „Abspielen“ im Linien-Menü; `open(character, track)`): Vorschau eines Verlaufs über die Zeit in einem breiten Modal. Maßgeblich ist die Ebene, in der die Linie gerade ist (`positionAt()` → Ebenen mit Gewicht; auf einer schrägen Strecke zwei, linear über die Dauer des Übergangs): oben die Bilder der Ebene (`scenes`, mehrere gleichzeitig als Raster mit ⌈√n⌉ Spalten, letzte Reihe mittig; ohne Bild der Ebenenname), beim Wechsel per Deckkraft überblendet; die Musik der Ebene spielt (`audible`, je Clip ein Audio-Element, Lautstärke = Regler × Gewicht, an die eigene Uhr angeglichen wie beim Mix), Punkte der überwiegenden Ebene werden `CUE_SECONDS` 5 s eingeblendet; darunter Ebene („A → B“ beim Wechsel), Bereich-Beschriftung und Musiktitel, Abspielen/Pause, Zum Anfang, Lautstärke (geteilt mit der Seite, `v-model:volume`) und eine Zeitleiste nur dieses Verlaufs (`segments`: Stationen, schraffierte Übergänge, Bereiche in voller Farbe mit ihrer Beschriftung; `marks` = Punkte, die der Verlauf miterlebt; Klick/Ziehen und ←/→ springen, Leertaste spielt). Der Mix der Seite pausiert beim Öffnen. **Durchläufe und Zeitmarken im Skript**: die Verläufe eines Charakters stehen in der Reihenfolge ihrer Nummer — nach der Ebene ihres Starts von oben nach unten, in derselben Ebene der frühere zuerst (`trackOrder()` / `TextTimeline::cleanTracks()`, neu sortiert in `emitChange`); bei mehreren heißt die Linie „Zuschauer 2“. Im Skript gibt es die **Zeitmarke** (`timecode`, Inline-Atom im gemeinsamen Schema `hocuspocus/shared/textSchema.js` — nach Schema-Änderungen den Hocuspocus-Container neu starten —, Allowlist `TextContent::NODES`; Attribute `time` = Sekunden ab Beginn des Ablaufs, `run` = nur dieser Durchlauf, 0/fehlend = alle): klein und blass im Text (`.text-timecode`, zählt nicht zum Text), eingefügt über „Zeitmarke“ in der Leiste `script-timing` über dem Skript (`ScriptTimecodeModal`), durch Tippen von `[1:30]` (Eingaberegel nur in Skripten, `ScriptTimecodeNode`) oder im **Mitklopf-Modus** „Takten“ (`skript/ScriptTimingBar`: die Uhr eines zugeordneten Zeitablaufs läuft samt dessen Musik — `ScriptType::timingData()` schickt je Zeitablauf `Duration`, `Runs` = meiste Verläufe eines Charakters und `Music` mit signierten URLs —, Alt+M bzw. „Marke setzen“ setzt die Marke am Cursor, gedacht für Abschnitte und wichtige Sätze; Durchlauf wählbar, „10 Sekunden zurück“); ein Klick auf eine Marke ändert Zeit/Durchlauf oder löscht sie. Der Schalter „Zeitmarken“ blendet sie je Gerät aus (localStorage `toteam_script_timecodes`), im Lernmodus und Druck sind sie immer weg. Der Zeitablauf bekommt das Skript als `ScriptCues` (`TextContent::timecodeTokens()`: Marken und Textstücke je Block mit Rollen/Regieanweisung, leer ohne Marken); der Rollen-Player bildet daraus die Abschnitte seiner Rolle (`utils/scriptPassages.js`). **Zeitmarken gelten je Rolle**: eine Marke zählt nur im Player der Rolle(n), in deren Absatz sie steht (Marken-Token tragen `roles`/`block`; Charaktere ohne `roleId` und Marken in Absätzen ohne Rolle ergeben keinen eigenen Abschnitt) — davon die für alle Durchläufe und die des eigenen. Ein Abschnitt reicht im Skript von einer eigenen Marke bis zur nächsten eigenen; Text anderer Rollen dazwischen wird mitgezeigt, außer er hat eine eigene Marke, deren Zeit nicht in den Abschnitt fällt (dann endet der Abschnitt dort), und an einer Überschrift endet er ebenfalls; Text vor der ersten eigenen Marke gehört zu keinem und zeigt den aktuellen zum Mitsprechen — eigener Text (`roleId` des Charakters) groß und dunkel, der anderer Rollen zum Mitlesen mit Rollennamen, Regieanweisungen kursiv —, die Zeit bis zum nächsten Abschnitt mit Balken und blass die Vorschau auf ihn. **Ablauf-Player** („Ganzer Ablauf“, `text/timeline/TimelineShowPlayer.vue`, Knopf „Ablauf“ `timeline-show-button` oben links in der Ecke über der Namensspalte, auch in der Ansicht): die ganze Show in einem breiten Modal — oben das Skript in der Reihenfolge der Zeit (`entries`: die Abschnitte jeder Rolle aus `scriptPassages()`, eigener Text groß, nur Mitgelesenes einmal bei der frühesten Stelle; dazwischen die Punkte als kleine Einträge; der aktuelle ist hervorgehoben und läuft in der Mitte mit, ein Klick springt hin), darunter die Verläufe aller Charaktere als Zeilen mit gemeinsamer Nadel (Klick/Ziehen, ←/→, Leertaste). „Durchlauf n von m“: der **Durchlauf einer Zeitmarke meint die ganze Show** (z.B. die n-te Gästegruppe), nicht den n-ten Verlauf der Rolle — gezeigt werden bei jeder Rolle (auch mit nur einem Verlauf) die Marken für alle Durchläufe und die für den gewählten, dazu je Charakter sein n-ter Verlauf (hat er weniger, sein letzter); m = meiste Verläufe einer Rolle bzw. höchster Durchlauf einer Marke. Getakteter Text in Absätzen ohne Rolle erscheint als „Ohne Rolle“/„Regie“ (`scriptPassages(…, 0, …)`). Der Rollen-Player nimmt bei Rollen mit mehreren Verläufen die Marken des eigenen Durchlaufs, bei nur einem Verlauf die aller Durchläufe (`run = null`). Die Musik des Ablaufs läuft mit (`audioLayer`): Standard `auto` = „Musik der aktuellen Stelle“ — die Ebene, in der die Rolle der zuletzt begonnenen Skriptstelle gerade ist, vor der ersten die der nächsten (`followLayer`, ohne Skripttext alle) —, sonst alle Ebenen, eine bestimmte oder keine. Öffnet pausiert am Anfang. Bei den Verläufen sind die Wegpunkte eines Verlaufs die **Stützpunkte seiner Linie**: dazwischen läuft sie geradlinig von Zeile zu Zeile (die Strecke ist der Übergang), vor dem ersten und nach dem letzten waagerecht bis zum Rand, der Name steht links bei 0:00. Zwei Wegpunkte in derselben Ebene bleiben deshalb erhalten (`cleanWaypoints` dampft nur gleiche Zeiten ein). Punkte zieht man in eine andere Ebene, ein kleines X über dem gewählten (oder Entf) entfernt sie. Während eines Zugs bekommt `TimelineTracks` `is-dragging`, damit die unsichtbaren Trefferflächen der Linien (`timeline-track_hit`) die Zeile unter dem Zeiger nicht verdecken. Unten bleibt Platz für das schwebende Menüband und die Speicher-Pille. Die Charakterlinien zeichnet `components/text/timeline/TimelineTracks.vue` als eine SVG über allen Zeilen. Einem Zeitablauf lässt sich ein **Skript** zuordnen (`TextPage.TimelineScript`, Seite vom Typ `script` derselben Organisation; `PUT text/update/$ID {ScriptPageID}`, 0 = lösen, im Verlauf als `timeline_script_link`/`_unlink`): dann sind die Charaktere dessen Rollen (`roleId`). `TextTimeline::withRoles()` gleicht ab — jede Rolle wird zum Charakter (Name folgt der Rolle), ein gleichnamiger freier Charakter übernimmt die Rolle statt doppelt zu erscheinen, eigene Charaktere ohne Rolle bleiben, und eine gelöschte Rolle macht ihren Charakter wieder zu einem eigenen (Weg bleibt, über den Namen findet er zurück). Das läuft beim Speichern der Seite (`TimelineType::sanitizeContent()`) und bei jeder Rollenänderung (`ScriptRole::onAfterWrite()`/`onAfterDelete()` → `TimelineType::syncForScript()`, schreibt direkt in die Tabelle, damit Umbenennen keine neue Version erzeugt). Zur Auswahl stehen nur Skripte aus **demselben Notizbuch** (`TimelineType::selectableScripts()`, prüft auch `applyBody`); zugeordnet wird in `TimelineScriptModal` („Skript zuordnen" im Werkzeug „Verläufe" und über der Rollenliste, direkt gespeichert), die Kopfzeile verlinkt das Skript. Der gewählte Modus wird pro Gerät gemerkt (`toteam_text_mode`), **Rollen** eingeschlossen — er bleibt also zwischen Skripten und Zeitabläufen erhalten und fällt auf anderen Seitentypen auf Ansicht zurück, ohne den Wunsch zu vergessen (`hasRolesMode()` in `TextPageView`). Der Zeitablauf hat immer den Modus **Rollen** (`text/timeline/TimelineRolesView`): dort stehen seine Charaktere als Liste — ohne Skript die eigenen (anlegen/bearbeiten/löschen über den Inhalt, Bearbeiten öffnet `TimelineCharacterModal`), mit Skript dessen Rollen samt Beschreibung und Besetzung, genau wie auf der Skript-Seite (`skript/ScriptRolesView`; beide teilen sich die Klassen aus `scss/components/skript/script-roles.scss` und die Bausteine `ScriptRoleEditModal`/`ScriptRoleEventCasting`). `TimelineType::apiData()` schickt dafür `Roles`/`CanManageRoles` des Skripts in derselben Form; Rollen anlegen und löschen geht ins Skript, und danach lädt `textStore.reloadPage()` die Seite samt Inhalt neu, weil der Server die Charaktere mitzieht. Export nur JSON und CSV (die Grafik lässt sich nicht als Text ausgeben), Kommentare und Umwandeln gibt es nicht. Neue Rechte-Gruppen erben einmal je Organisation aus einer bestehenden (`TextPermissionMigration::inheritGroup()`, Merker `Organization.TimelinePermissionsMigrated`), sonst sähe den neuen Typ zunächst niemand.
- **Controllers** in `Controllers/`:
  - `ApiController.php` — base for all REST endpoints (`Controllers/Api/*Controller.php`). Sets CORS headers and JSON content-type in `init()`; provides `jsonResponse`/`successResponse`/`errorResponse` helpers producing `{success, data}` / `{success: false, error}`; `requireAuth()` returns `Security::getCurrentUser()` or null; `hasPermissionInAnyOrg()` for org-permission checks.
  - `Controllers/Api/*Controller.php` — domain-specific REST controllers (inherit `ApiController`): Announcements, Auth, Calendar, Dashboard, Feedback, Food, Inventory, Links, Maps, Money, OrgRoles, Organizations, Profile, Register, SchedulingPoll, Settings, Tasks. Each self-declares `$url_segment = 'api/v1/<name>'`, and `app/_config/routes.yml` maps the matching `api/v1/<name>//$Action/$ID` routes to it.
  - `VueAppController.php` — serves the SPA shell (`url_segment = 'app'`, catches `$Action/$ID/$OtherID`, renders the `VueApp` template).
  - `ICSController.php` extends `Controller` directly; the old server-rendered pages (Dashboard/Calendar/Food/Links/Profile/… controllers, their `BaseController` and the `app/templates/App` and `Includes` templates) were removed — only `Landing.ss`, `VueApp.ss` and `Layout/Security.ss` remain.
  - There is no `Page`/`PageController` any more: they went with the landing-page rework, and `silverstripe/cms` is not installed — the app is headless.
- **Extensions** in `Extensions/` (e.g., `MemberExtension`) add fields/methods to core SS classes
- API is mounted at `/api/v1/` (see `app/_config/routes.yml`). All API responses use `{ success: bool, data: {} }` or `{ authenticated: bool, user: {} }`
- Run `ddev sake dev/build flush=1` after any model or `_config/*.yml` change

### Frontend (Vue 3 — `app/client/src/vue/`)

- **`app.js`** — creates and mounts the Vue app with router and Pinia
- **`router/index.js`** — a single flat route array (Dashboard, Calendar, Food, Announcements, Profile, Map, Links, Organizations, Tasks, Money, Login, Register, plus detail/create/edit variants), history mode `createWebHistory('/app')`. The global `beforeEach` guard: lazily calls `authStore.checkAuth()` if the user isn't loaded yet, redirects unauthenticated users away from `meta: { requiresAuth: true }` routes to Login (preserving a `redirect` query param), redirects authenticated users away from Login/Register to Dashboard, and blocks routes whose `meta.totem` is disabled for the user's org (via `authStore.hasTotem(totemKey)`).
- **`stores/`** — Pinia stores (Composition API style, `defineStore('name', () => {...})`): `auth.js`, `announcements.js`, `dashboard.js`, `events.js`, `inventory.js`, `money.js`, `notifications.js`, `orgRoles.js`, `organizations.js`, `pageHeader.js`, `tasks.js`, `ui.js`
- **`utils/api.js`** — API helpers `apiGet`, `apiPost`, `apiPut`, `apiDelete`, `apiPostForm` (multipart uploads), `clearCache`/`clearCacheForEndpoint`. API base is hardcoded as `/api/v1` (no env var). Uses **localforage** (store name `toteam`/`api_cache`) for client-side caching with a 5-minute TTL (`CACHE_DURATION`); falls back to stale cached data on network errors.
- **`views/`** — page-level route components
- **Kontextmenüs**: alles, was per Rechtsklick ein `ui/ContextMenu` öffnet, hängt an der Direktive `v-context-menu` aus `utils/contextMenu.js` (Rechtsklick, langes Drücken 500 ms auf Touch-Geräten — iOS schickt kein `contextmenu` —, Menütaste/Umschalt+F10; Wert `null` = kein Menü) statt an `@contextmenu`. `.pointer` lässt tabindex/ARIA/Tasten weg (Tabellenzellen in `TextSheetPage`, Ebenen im Zeitablauf). Eigene Messung haben nur `TextTreeNode` und `AppMenu`.
- **Toasts**: small confirmations bottom right — `toast.success/info/warning/error(title, { text, action: { label, onClick }, duration, key })` from `utils/toast.js` (works in stores and components), state in `stores/toasts.js`, rendered by `layout/AppToasts.vue` (mounted once in `App.vue`). They stack (max. 4, newest at the bottom), pause on hover, `duration: 0` stays until closed, a toast with the same `key` replaces the older one. Placed above the app menu, higher on phones when an `AppTabNav` pill is on the page, at the very bottom for guests. Use them for feedback after deliberate actions (create/save/delete), not for autosaves or polling, and instead of `alert()`.
- **Bestätigungen**: `await confirmDialog({ title, text, confirmLabel, cancelLabel, danger })` from `utils/confirm.js` (→ true/false; `text` paragraphs split by blank lines) instead of `confirm()`, shown by `ui/AppConfirmModal` (mounted once in `App.vue`; focus starts on "Abbrechen"). Used everywhere — there are no native `alert()`/`confirm()`/`prompt()` calls left (errors go to `toast.error`). For a single text input use `await promptDialog({ title, label, value, text, placeholder, confirmLabel, maxlength, inputmode })` from `utils/prompt.js` (→ the string, also empty, or `null` when cancelled; Enter confirms, the prefilled value is selected), shown by `ui/AppPromptModal` (also mounted once in `App.vue`; used for the text editor's link address and image description). Phrase the question as `title` (with „…“ quotes for names), details as `text`, give a specific `confirmLabel` ("Löschen", "Entfernen", "Stornieren", …) and `danger: true` for destructive actions; without `text` the modal shows only title and buttons.
- **Lade-, Fehler- und Leerzustände**: `ui/AppState` (`kind` = `loading` with spinner and `role="status"`, `error` with icon and `role="alert"` — `@retry` adds "Erneut versuchen" —, or `empty` by default; extra buttons/links in `#actions`). A card on gray pages, plain inside modals and the notes totem. Detail pages tell a load error (thrown by `apiGet`, e.g. network/500 → error with retry) from "nicht gefunden" (API answered without the object). Small hints inside lists, dropdowns or columns stay plain text.
- **Suchleisten & Anlegen**: every search field is `ui/AppSearchBar` (also in modals — no outer margin there; extra attributes like `@keydown`/`autocomplete` go to the input, `loading` shows a spinner, `focus()`/`select()` exposed); `photos/PhotoSearchBar` mirrors it. Icon buttons next to it and in its filter row are rounded squares in the field's height. Field, icon buttons and "+ Neu" share height and `--BorderRadiusMedium`; on gray pages the field has a transparent border (a light-gray one would vanish and make it look 2px lower), inside modals and on white cards (class `app-search-bar--framed`, e.g. subtasks, bookings, check-in list) it gets a visible `--ColorLightGray` border. Creating goes through `create-label` + `@create`: "+ Neu" on desktop (class `app-create-button`, hidden ≤700px), and on phones the floating plus button `ui/AppFab` instead (only ≤700px; moves above a bottom `AppTabNav` and the PWA banner, toasts move above it). Every create button is labelled "+ Neu" (with an `aria-label` naming the action, e.g. "Ausleihe anfragen"), also in section headings (Budgets, Preisklassen); with several kinds it opens a `ui/ContextMenu` choice anchored below it (`open({ anchor: event.currentTarget }, items)`, e.g. "Organisation verwalten" → Person einladen/Gast anlegen, bookings page → Vorstellung/Sitzplan). Pages without a search bar use `AppFab` + an `app-create-button` directly (e.g. `MoneyBudgetDetail`). Contextual calls to action inside empty states and inline add rows ("+ Option hinzufügen") keep their specific wording. Modals that only show or collect things close with "Fertig" (not "Schließen").
- **Aufklappbereiche**: `ui/AppDisclosure` is the only collapsible (money budgets/debts, task groups, storage, script roles, feed composer, archives, help texts): button with `aria-expanded`/`aria-controls`, content as `region` that is `inert` while closed, optional `heading-level` (2–4) wraps the button in a heading, `title` prop or `#title` slot, `#summary` next to it, `v-model:open` or `default-open`, `disabled`, emits `opened` after the animation (content no longer clipped then). Honors reduced motion. By default it has no padding of its own (it sits inside cards); class `app-disclosure--card` makes it a white card with padding (bordered inside modals) — used for the archives on the food and rentals pages and the Bunny help.
- **Direkt speichern**: modals that only change an existing thing's selection save every change at once — `useDirectSave(save, { delay })` from `utils/useDirectSave.js` (`schedule()` on each change, debounced 400 ms, one follow-up save if one is running; `save` throws an Error with a readable message; `flush()` on "Fertig" and in the modal's `@close`; `reset()` on open) plus `ui/AppSaveState` on the left of `#actions` ("Speichert…"/"Gespeichert"/error, `hint` when idle) and a single "Fertig" button, no "Abbrechen" and no toast. Used by `OrgMemberRolesModal`, `TaskRoomsModal`, `TaskSupportersModal`, `TaskOwnerModal` (800 ms, arrow keys browse the radios), `TextVisibilityModal` ("Nur bestimmte Rollen" without a role saves nothing), the notebook's event picker (`TextNotebookPage`) and `AppBarCustomizeModal`. Create modals and larger forms with required fields/validation (profile, org settings, Bunny storage, task/event edit, account, budget), `OrgRolesEditModal` (drafts saved together) and `TextLockModal` keep "Speichern".
- **Mehrfachauswahl**: pick lists (rooms of a task, roles of a member, page visibility, events of a notebook) are `ui/AppChipSelect` chips, not checkbox lists.
- **Formatierung**: dates, times, money and numbers are displayed only via `utils/format.js` — `formatDate(value, style)` (styles in `DATE_STYLES`: `date` 30.10.2026 default, `short` 30.10.26, `weekday` Fr., 30.10.26, `weekdayShort` Fr., 30.10., `long`, `written`, `full`, `dayMonthLong`, `monthYear`; or Intl options for special cases), `formatDateTime`, `formatTime` ("18:00" from "18:00:00" or a date), `formatDay` (Heute/Morgen/Gestern, else the date), `formatRelative` ("vor 5 Min.", "gestern", after a week the date), `formatCurrency` (`{ whole }`), `formatNumber`, `formatFileSize`, `toIsoDate` (local "YYYY-MM-DD", default today). `parseDate()` reads every API format ("2026-10-30" as a local day, "2026-10-30 18:00:00", ISO). No local `Intl.DateTimeFormat`/`toLocaleDateString` copies in components.
- **Organization links**: the username is optional, so link to an org page with `orgPath(org, suffix?)` from `utils/orgLinks.js` (username, else `OrgID`/`ID`); `organizations/detail?username=` resolves an all-digit value that isn't a username as the ID.
- **App shell**: `layout/AppHeader` = notifications on the left (`AppNotifications` slides in from the left), page title in the middle with the info (?) button right behind it, profile menu on the right (`layout/AppProfileMenu`: avatar → dropdown teleported to `<body>` with profile, Organisationen, developer feedback (`FeedbackModal`), `SettingsModal` with an animated light/dark switch (sun/moon, `role="switch"`) in the same row, logout and next to it the version "ToTeam vX.Y.Z", which opens `layout/ChangelogModal`; ↑/↓/Esc, closes on route change). Both only when logged in. There is no back button in the header. The bottom bar (`layout/AppMenu`) shows Dashboard, the user's own picks and Mehr as equal-width columns (64px high — floating elements sit at ~88px from the bottom, so don't make it much higher; max. `--WidthMedium` wide, the "Mehr" panel aligns with its right edge), each with a small label (`.nav_title`) under the icon; the active one gets a pill behind its icon (`.nav_icon::before`). **Appbar anpassen** (`layout/AppBarCustomizeModal`, opened by right-clicking or long-pressing the bar (500 ms, measured in `AppMenu` because iOS sends no `contextmenu`; the following click is swallowed, Android's extra `contextmenu` ignored; the bar sets `-webkit-touch-callout: none`) or the button in `SettingsModal` via `uiStore.requestAppBarCustomize()`): every person picks up to `APP_BAR_MAX` = 5 items between Dashboard and Mehr (both fixed; every change is saved directly and shows up in the bar at once) by dragging (own small pointer drag — `usePointerDrag`'s ghost would sit below the top-layer dialog), tapping or Enter/←/→. Stored per member in `Member.AppBarConfig` (JSON; `getAppBarKeys()`/`setAppBarKeys()`, cleaned by `MemberExtension::cleanAppBarKeys()` against `APP_BAR_ITEMS`; empty = `APP_BAR_DEFAULT` Feed/Notizen/Kalender, `[]` = deliberately empty, `null` resets), read/written via `settings` as `AppBarItems` and sent with the user (`serializeMember()`). The items live once in `utils/appBar.js` (label, short label, route names, icons, totem, badge) — new totems go there and into `MemberExtension::APP_BAR_ITEMS`; AppMenu renders both the bar and the "Mehr" menu (= everything available that isn't pinned) from it, items whose totem the user lacks are skipped. With more than five entries the bar gets `primary_menu--dense`. In dark mode inactive icons (`nav_image--inactive`, single-color gray PNGs with transparent insides) are turned white with a CSS filter — exactly what white PNG variants would look like; the "Weitere Bereiche" menu no longer contains Organisationen.
- **Changelog**: `CHANGELOG.md` in the repo root is shown in the app (`utils/changelog.js` imports it with `?raw` and parses the small subset documented at the top of the file — no HTML, no v-html). Its topmost `## x.y.z – Datum` heading is the app version shown in the profile menu (`APP_VERSION`; keep `version` in `package.json` and `composer.json` in step). Only larger, user-visible changes go in, written for members (German, no bugfixes/refactorings); add them under a new version heading when such a feature ships.
- **Menu badges**: `AppMenu` shows a red count (`.nav_badge`) directly on the menu entry where something needs doing — not on the "Weitere Bereiche" toggle. Currently: Inventar = open rental requests the user may decide on (`inventory/pendingCount`, `inventoryStore.pendingRentals`), Geld = unapproved entries in accounts where the user has `MONEY_APPROVE_ENTRIES` (`money/pendingCount`, `moneyStore.pendingEntries`), Organisationen = open applications in orgs where the user has `ORG_MANAGE_MEMBERS` (`organizations/pendingCount`, `organizationsStore.pendingApplicants`, refreshed after accept/reject in `ApplicantsModal`) — Organisationen lives in the profile menu, so the count sits on that entry and the avatar only gets a red dot. Refreshed together with the notification inbox via `refreshBadges()` in `App.vue` (login, app becoming visible, foreground push) and after every rental/entry change in the stores.
- **`components/`** — grouped by folder: `ui/` for generic building blocks (`App*`, `OrganizationPicker`, `MemberPicker`, `AppFileUpload`, `AppDisclosure`, `AppState`, `AppFab`, …), `layout/` for the app shell (header, menu, notifications, settings/feedback modals), and one folder per domain (`tasks/`, `money/`, `food/`, `calendar/` incl. `calendar/event-dialog/`, `skript/`, `marketing/`, `maps/`, `organizations/`, `rooms/`, `profile/`, `history/`, `announcements/`, `inventory/`). Import via `@components/<folder>/<Name>.vue`. `ui/OrganizationPicker` in single mode collapses to the chosen org (shown in place of search + list, ✕ clears the value to `null`); arrow keys only browse, Enter/Space, a click or leaving the list collapses it. Modals are named `<Object><Action>Modal` (e.g. `TaskCreateModal`, `FoodSuggestModal`); their root CSS class is the kebab-case name (`task-create-modal`). There are exactly two modal widths, both set in `AppModal.scss`: 480px (default) and `app-modal--wide` (1000px, only for two-column content — roles, text search, item types); default max height 90dvh (calendar dialogs with class `event-modal` 98dvh). Individual modals set no width of their own. Detail modals follow one layout: edit as a primary `AppIconButton` with Lucide `PencilIcon` at the top right of the content, delete as a danger `AppIconButton` with Lucide `Trash2Icon` on the left of the `#actions` bar, and rarely needed actions (e.g. "Zur Aufgabe machen", or deleting where it is rare, as in the feedback detail modal — then with `danger: true`) in the three-dot menu next to the close X — `AppModal`'s `menu` prop (`{ label, onClick, danger? }[]`, falsy entries skipped, no button without entries), rendered by `ui/AppModalMenu` on top of `ui/ContextMenu` (`open({ anchor }, items)` places it below a button).

### Styles (`app/client/src/scss/`)

- `main.scss` / `editor.scss` are the entry points; `main.scss` lists every partial explicitly and its order is the cascade order.
- `base/` — variables, fonts, normalize, typography, `forms.scss` (the shared `.modalform`/`.field` form system), `dialog.scss` (base `<dialog>` styles), `icon-mask.scss`.
- `components/` mirrors `vue/components/` 1:1: `components/tasks/TaskCreateModal.vue` → `scss/components/tasks/TaskCreateModal.scss`. PascalCase files belong to exactly one component; kebab-case files are shared partials (e.g. `money/money-modals.scss`).
- `pages/` — styles scoped to a view (`.section--<Name>Page`), `landingpage/` — the public landing page.
- Dark mode: `body.theme--dark` redefines only the color variables in `base/variables.scss` (names keep their role: `--ColorWhite` = card surface, `--ColorBlack` = text, `--ColorPrimary` turns light blue). State lives in `utils/theme.js` (localStorage `theme`), applied in `app.js` before mount; `useDarkMode()` is a writable computed over one shared ref, so the switches in the profile menu and `SettingsModal` always agree. Use variables instead of hex colors (status text on the `--ColorStatus*Accent` surfaces uses `--ColorStatusGoodText`/`WarningText`/`BadText`, which turn light in dark mode), and `icon-mask` instead of `<img>` for single-color SVG icons so they follow the theme. New UI icons come from Lucide (`@lucide/vue`, import the `…Icon` names, e.g. `MapIcon`, to avoid shadowing globals like `Map`); they draw with `currentColor`, so they follow the theme too. All UI icons are Lucide now (the old `icons/actions/` SVGs are gone). A Lucide icon that replaced an old mask keeps the class `icon-mask` so existing size rules still apply (`svg.icon-mask` in `base/icon-mask.scss` drops the mask/fill). Status icons with a color live in `utils/statusIcons.js` (`PARTICIPATION_ICONS`: circle-check/circle-question-mark/circle-x/circle-dashed, `FOOD_PREFERENCE_ICONS`: vegan/circle-letter-v; `statusIconClass()` → `status-icon status-icon--good|warning|bad|neutral|veggie` from `base/status-icon.scss`). Inventory states: octagon-x = defective, wrench = in repair. `ui/AppTabNav` and `ui/AppViewToggle` take Lucide components (`tab.icon`) or keys mapped to them. Icons inside `AppIconButton` are always 18px (set in `AppIconButton.scss` for `.icon-mask` and inline SVGs/Lucide icons alike, overriding their `width`/`size`) — don't override the size per component; if an icon looks too big, its SVG lacks inner padding (fix its `viewBox`).
- Layout widths only use the four tokens from `base/variables.scss`: `--WidthNarrow` (400px, compact cards/forms), `--WidthMedium` (600px, single-column content like the calendar sheet), `--WidthWide` (1200px, default page width of every `.section` and the header) and `--WidthFull` (100%, edge-to-edge views like the map). Set them on the element that needs the limit, not per page. Modals and floating elements (menu, banners, popups) keep their own sizes.

**Data flow:** Vue component → Pinia action → `utils/api.js` helper → fetch with session cookie → `Api*Controller` (extends `ApiController`) → JSON response → Pinia store → reactive component update

### Whiteboards

Whiteboards are page type `board` in the notes totem (see "Pläne im Notizen-Totem"; formerly the "Pläne & Boards" totem). `Map.Type = board` and
`Map.BoardContent` stores organization- or event-owned boards as JSON
(`{items, connections}`; a bare array is the older items-only shape and is still
read). The map API applies the existing map/event management rights.

An item is always `{id, type, text, x, y, width, height, color, radius,
borderWidth, borderStyle, borderColor, rotation}` (images add `imageId` and
`crop`). `borderColor` is `auto` (the border tone of the fill color, the old
behavior), a board color key (its `…Border` tone) or `dark`
(`BORDER_COLORS`; class `board-item--border-<key>` overrides `--BoardItemBorder`),
picked as rings in the toolbar's border panel; connections keep coloring their
line through `color`. The shape lives solely in `type` (`text` =
the default card, `sticky`, `rect`, `ellipse`, `diamond`, `triangle`, `heart`,
`cloud`, `image`) — a new type needs an entry in `utils/boardItems.js`
(`BOARD_ITEM_TYPES`, with `radius: false` where a corner radius is meaningless,
`group` = where the sidebar shows it, `text: false` if it carries no text), a
branch in `shapeGeometry()` (free-form shapes go into `UNIT_PATHS` as a path in
the unit square, mapped onto the inner box so the stroke never scales; if the
shape doesn't touch a bounding-box side, add it to `SIDE_INSETS` in
`utils/boardConnections.js` so connections attach to the outline) and the
allowlist in `MapsApiController::BOARD_ITEM_TYPES`; unknown types/colors/border styles fall
back to the default on save instead of rejecting the board, so old boards (text
areas without `type`) keep working. Colors are stored as a key (`yellow`), never
as hex: the tones are `--Board<Name>`/`--Board<Name>Border` in
`base/variables.scss` (listed in the `$board-colors` map), so dark mode gets its
own. `normalizeItem()` fills in everything a stored item is missing.

Only the visible shape is clickable: `.board-item` itself is
`pointer-events: none`, the SVG shape, the textarea and the handles are not — so
the empty corners of an ellipse or diamond stay transparent to clicks, which is
also what makes `document.elementFromPoint()` a reliable drop test when
connecting. Fill and border are drawn as an SVG inside the item (`shapeGeometry()` returns
the element kind and its measurements; the viewBox matches the item's pixel size
exactly, so nothing is scaled), not as a CSS `border`: only that way can the
dash lengths of `BORDER_STYLES` (`solid`/`dashed`/`longdashed`, dashes grow with
the stroke) be set at all, and the diamond needs no clipped helper surfaces.
Border width comes from `BORDER_WIDTH_STEPS` (0 = none) and is capped at a third
of the shorter side so a thick border cannot eat the shape.

Every type can hold text, so every item has `alignX`/`alignY`
(left/center/right, top/middle/bottom; everything centers by default, only
sticky notes start at left/top). Horizontal alignment is `text-align`, vertical is the item's own
flexbox. A `<textarea>` cannot align its content vertically, so while editing
it is only as tall as its text (`fitTextarea()` in `BoardItem.vue`, capped at the
shape and scrolling beyond) and the same flexbox places it — the text already
sits where it will end up. A click on the rest of the shape keeps the focus in
the text instead of ending the edit.

`views/Board.vue` owns all geometry (pan, zoom, move, resize, rotate) and the
autosave. Navigation: the mouse wheel zooms at the pointer, a trackpad's two-finger
swipe (and Shift+wheel) pans, a pinch (`ctrlKey` wheel) zooms — `isMouseWheel()`
tells wheel from trackpad by heuristics (line mode, or whole, large steps without
`deltaX`). Tools like the seating editor: "Auswählen" (`V`, default — dragging empty canvas draws a selection box, Shift/Ctrl adds; Shift/Ctrl-click toggles an item; with two or more items `groupIds` holds a multi-selection that moves, deletes (Entf), duplicates (Strg+D) and reorders together, without handles or toolbar; Strg+A selects all) and "Verschieben" (`H`, Esc back; also while Space is held, and always on touch/without edit rights) as the first two sidebar buttons; the middle button pans everywhere, even
over items, via a capture-phase `pointerdown` on the viewport (and keeps the
selection). There is no save button: `components/board/BoardViewControls.vue`
sits in the bottom right of the canvas and shows the autosave state
(`saveState`: idle/pending/saving/error as a coloured dot plus label) next to
the zoom buttons and "Alles anzeigen", which zooms out via `fitToContent()`
until every item and connection fits (never magnifying past 100%). Because the
canvas runs behind the floating menu bar and the floating element sidebar,
`visibleRect()` subtracts both strips (the sidebar's measured from its rail, so
it is 0 where there is none) and returns the centre of what is left; centring, fitting and the "+ Karte" button all place content against it
instead of the raw viewport. The other components only report intent. The bar above the canvas holds the
title, who else is on the board and (below 1000px) "+ Karte" — going back is the
app-wide header button's job.

**Working on a board together** runs on polling, not WebSockets. `Map.BoardVersion`
counts up on every save; `maps/boardsync/$ID` is one POST that refreshes the
caller's own `Maps/BoardPresence` row (member + cursor in world coordinates +
`LastSeen`), returns everyone else's (active = seen within
`BoardPresence::ACTIVE_SECONDS`, rows pruned after `PRUNE_SECONDS`) and adds
items/connections **only** when the caller's version differs — two endpoints
would double the request rate for nothing. `Board.vue` reschedules the next call
after each response instead of using an interval (no pile-up on a slow line),
polls faster while a cursor is over the canvas, pauses while the tab is hidden
and sends `leave: true` on unmount. `saveboard` takes the client's `version` and
answers 409 with the current document if someone else saved in between; the
client merges and retries once. Merging is per item (`utils/boardSync.js`):
whatever was touched locally since the last successful save (`pendingIds` /
`deletedIds`) wins, everything else comes from the server, and existing objects
are mutated rather than replaced so the selection and a running pointer action
keep pointing at them. So two people on the same card still overwrite each
other, two people on different cards no longer do. Avatars live in
`BoardPresenceBar.vue` (with the toggle for the others' cursors, remembered in
localStorage `toteam_board_cursors`), the cursors themselves in
`BoardCursors.vue`, which eases each one towards its last reported position per
animation frame — positions arrive about once a second, so without that they
would jump. `components/board/BoardSidebar.vue`
is the desktop-only element palette: a floating icon rail (Lucide icons) with
Textkarte, Haftnotiz, "Formen" (opens a second column with every `group: 'shape'`
type, previewed by `BoardShapeIcon` from the same `shapeGeometry()`) and "Bild".
An entry is dragged onto the canvas with pointer events (dropping outside
cancels) or clicked to place it in the middle; below 1000px the "+ Karte" button
in the header takes over.

**Images on a board** (`type: 'image'` + `imageId`) live in the board
organization's own Bunny storage — the same `PhotoStorageConfig` as the photo
totem; ToTeam stores only `Maps/BoardImage` (path, hash, size). They come in via
"Bild" (file picker), dropping files onto the canvas or Ctrl+V
(`utils/boardImages.js` scales to ≤2560px, JPEG stays JPEG, everything else
becomes WebP to keep transparency) → `maps/boardimage/$ID` (needs board edit
rights; same file twice on one board is stored once). Without storage the API
answers 409 `needsStorage` and `board/BoardImageStorageModal` explains why
(ToTeam offers no storage beyond its normal features) and lets people with
`ORG_MANAGE_SETTINGS` set it up via `PhotoStorageSettingsModal` (its
`organizations` prop, because the org may not use the photo totem). The item is
shown at once from a local object URL but kept out of `saveboard` until the
upload is done (`uploadingIds` in `Board.vue`, re-added to `pendingIds` after each
save so the merge doesn't drop it). URLs are signed and expire, so `view`,
`boardsync` (with items) and the 409 conflict answer send `images`
(`BoardImage::urlsForBoard()`), and an `<img>` error refetches them via
`maps/boardimages/$ID` (at most once a minute). `saveboard` drops image items
whose `imageId` isn't an image of that board and prunes images no item uses after
`BoardImage::UNUSED_GRACE_SECONDS` (another client may not have seen a fresh
upload yet); deleting the board deletes them, files at Bunny included. Corner
handles keep an image's aspect ratio, edge handles stretch it; the toolbar hides
color and text alignment for images.

Cropping and zooming never touch the file: `crop` = `{x, y, w, h}` as fractions
of the original (`FULL_CROP`, `normalizeCrop()`, `MIN_CROP` = max zoom; the server
clamps the same way in `cleanCrop()`), and the item shows that region stretched
to its box (`cropImageStyle()` sizes the `<img>` like the whole original inside an
`overflow: hidden` frame). Crop mode (`croppingId` in `Board.vue`; toolbar button,
double click or Enter on an image; Esc/Enter/"Fertig"/click elsewhere ends it)
keeps the image fixed in space: the whole original shows faded around the item,
dragging pans it (`crop-pan`), the blue handles move the crop edges
(`crop-resize` → `cropAxis()`, which also resizes the item via the shared
`placeResized()`, limited by the image edge), and +/−, the wheel over the image
(`zoomCrop()`, around the crop center, never past the whole image) and "Ganzes
Bild" (back to the original aspect, width and center kept) are in the crop
toolbar. Everything is computed in the item's own rotated frame like resizing. Clicking an item
selects it (double click edits the text, Esc/Entf/Strg+D work on the selection)
and opens `components/board/BoardItemToolbar.vue` above it: background color,
corner radius, border (style plus width) and duplicate/delete, the sliders
running over the detents of `RADIUS_STEPS`/`BORDER_WIDTH_STEPS` rather than over
pixels. The toolbar is positioned in screen space from `itemBounds()`, not
inside the stage, so it neither scales nor rotates with the item.

Selected items get eight resize handles plus a rotation handle below them — that
is the whole selection feedback, there is deliberately no extra frame around the
item (it would compete with the item's own border). The handles are
counter-scaled by `1 / zoom` and centered with negative margins (percentage
translates would scale with the stage). Resizing is computed in the item's own
rotated frame with the opposite corner pinned, so it works at any angle.

A selected item also gets four connection points, sitting outside the shape so
they do not collide with the edge resize handles (the rotation handle moved
further down for the same reason). Dragging one onto another item creates a
`connection` — `{id, fromId, fromSide, toId, toSide, color, borderWidth,
borderStyle, shape, arrowStart, arrowEnd, offset, offsetAxis}` in
`utils/boardConnections.js`. A connection stores sides, not coordinates, so it
survives any move and is re-routed on every render. `connectionGeometry()` is
the single entry point and returns path, points, segments, midpoint and both
arrow heads for either `shape`: `elbow` leaves each anchor perpendicular, puts a
knee in between and rounds the corners, `curved` is a cubic bezier whose control
points sit on the same outward normals. For rotated items that outward direction
is snapped to the nearest axis so elbow routing stays orthogonal. The source
side is the dot you dragged from, the target side is the one nearest the drop
point.

Where an elbow route has an interior segment (both ends leaving along the same
axis), that segment can be dragged sideways to route around other items. Its
position is stored as `offset` plus the `offsetAxis` it refers to — an offset
whose axis no longer matches the current route (e.g. after rotating an item) is
discarded, falling back to automatic routing, as is a reset from the toolbar.
Outer segments are deliberately not draggable: they are anchored to a fixed
connection point. The drag snaps to the same grid as everything else (Alt for
free).

`components/board/BoardConnections.vue` draws them all in one SVG below the
items — sized to the bounding box of all routes with a matching viewBox — with
one transparent wide "hit" path per segment, because a 2px line is otherwise
almost impossible to click and the segments need to be grabbable individually.
Connections share `color`/`borderWidth`/`borderStyle` with items and therefore
the same toolbar (`kind="connection"` hides the radius and duplicate buttons,
drops width 0 which would make a line invisible, and adds the shape, arrow-side
and routing-reset controls). A new connection starts with the settings of the
last one created or edited (`connectionStyle()`, remembered per device in
localStorage `toteam_board_connection`; the routing offset is explicitly not
part of that). Deleting an item deletes its connections, and `saveboard`
silently drops connections whose endpoints are gone instead of rejecting the
save.

**Layers** (`utils/boardLayers.js`, plan: `docs/plan-board-lageplan.md`): `BoardContent.layers`
= `[{id, title, color, hidden, locked}]`, order = stacking order (first = bottom); every item
has a `layerId` (missing/unknown → bottom layer, `assignLayers()`; without stored layers there
is one `default` layer). `Board.vue` draws `sortByLayer()` of the visible items, connections
only when both ends are visible; items of `locked` layers are drawn but click-through
(`.is-locked`) and skipped by marquee/Strg+A. `hidden` is the board's default; everyone
toggles visibility for themselves (localStorage `toteam_board_layers_<id>`). New items go
onto the active layer (`activeLayerId`, topmost after loading). Layers are merged like items
(`pendingIds`/`deletedIds`, the shared `orderVersion`); `saveboard` cleans them
(`cleanBoardLayers()`, max. 50) and keeps the stored ones when `layers` is missing. The panel
sits on the right of the text page: `TextPageView` provides `textPlanPanel`, Board registers
its `layersPanel` interface there, and the topbar button "Ebenen" (localStorage
`toteam_board_layers_panel`) opens `components/text/TextBoardLayersPanel.vue` — rows like the
page tree (drag handle to reorder, color dot, rename by double click, count, move selection
here, lock, eye, menu with default visibility and delete), expandable to the layer's items;
it shares the right-hand slot with comments and versions (mutually exclusive).

**Plan elements** (former site plan features, group `plan` in `BOARD_ITEM_TYPES`; color may be
`layer` = the layer's color, `resolvedColor()`): `marker` (`markerText` ≤4, `description`,
`roomId` = room of the board's org; drawn as a pin in constant screen size whose tip is the
bottom center of its 40×40 box, `markerTip()`; no resize/rotate/connect — capability flags
`resize`/`rotate`/`connect`/`border` on the type, `supports()`) and `area` (room as polygon:
`points` = fractions of its box, `fitAreaToLocalPoints()` refits the box after a vertex moves;
vertex handles, edge-midpoint handles insert, double click removes; tool "Raum zeichnen" `R` —
clicks set corners also over items, first point/Enter finishes, Backspace undoes, Esc cancels,
then the name is typed inline). Details via `board/BoardPlanItemModal` (toolbar "Details",
double click on a marker; viewers click — without edit rights a left drag pans everywhere and a
click opens marker/room/object). `saveboard` cleans them (`cleanPlanItemFields()`) and keeps an
index row per area in `MapPOI` (`Board` + `BoardItemID`, `MapPOI::syncBoardAreas()`), so photos
can tag rooms of event boards (`PhotosApiController::eventAreas()`). `view` sends the org's
`rooms` and for event boards `event`/`items`/`eventPlans`: rented objects are the virtual top
layer "Objekte" (`board/BoardEventItem`, positions in `OrgEventItemPlacement` as board pixels
"x,y", saved immediately via `eventPlacementSave`, listed and placeable in the layers panel).

**Event context** (like several shows on one seating plan — plans are shared, not copied):
`OrgEvent.Plans` (many_many Map, `Map.LinkedEvents`) = boards an event uses besides its own
(`Map.Event`); linked/unlinked on the event page (`OrgEventSitePlanCreateModal` mode "Vorhandenen
verwenden" → `maps/eventPlanLink`/`eventPlanUnlink`; unlinking unplaces the event's objects, the
event's layers stay hidden in the board). Layers may carry `eventId` (`cleanBoardLayers()` keeps
only events using the board): the base plan = layers without `eventId`, valid for every event.
`view` takes `?event=ID` (0 = base plan, default = the board's own event) and sends
`linkedEvents` (with `CanManage`) plus `event`/`items`/`eventPlans` of that context; the board
puts the context in the URL (`setContext()`, switcher in the toolbar) and draws
`layersInContext()` = base layers, then the context event's layers (other events' layers are
neither drawn nor selectable). Full rights (`canManageMap`) edit everything; people who only
manage a linked event (`canManageEventPlans(…, TYPE_BOARD)`) may save only changes to that
event's layers and the items/connections on them — `saveboard` diffs against the stored content
(`eventOnlyChangeError()`, loose JSON comparison, base order must stay) and answers 403
otherwise. Client side `canEditBase`/`canEditEvent`/`canEditLayer()`: base layers act locked for
them, the first new item creates a layer named after the event, title and "Verorten" need base
rights, and "Event-Ebenen bearbeiten" in the board toolbar enables editing without the page's
edit mode. The layers panel splits into "<Event>" and "Grundplan" sections (`move(id, targetId,
above)` only within a section) and lists the basemap as the bottom row "Umgebungskarte" (eye =
`toggleBasemap`). Photos can tag areas of all boards their events use (`Board.LinkedEvents.ID`).

**Migration of old site plans** (`Maps/SitePlanBoardMigration`, run on dev/build from
`TextPage::requireDefaultRecords()`, idempotent): every `Map` that is neither board nor seating
becomes a board (the old background is placed at 2000 px on its longer side — only the scale for converting positions, the board itself stays unbounded): background → locked image on the bottom
layer "Plan", each `MapLayer` → layer `layer-<ID>` (hex → nearest board color, `colorKey()`) with
its image, POIs → `poi-<ID>` markers / `area-<ID>` areas (the area's `MapPOI` row is re-hung as the
board index, same ID, so photo tags stay), inactive markers onto the hidden layer "Ausgeblendete
Marker", real corners → affine `geo` with 4 points, placements → board pixels "x,y", role codes
`NOTES_SITEPLANS_*` → `NOTES_BOARDS_*`, `Map.Type`/`TextPage.Type` → board. Images are not uploaded
then: a `BoardImage` with `LegacyFile` (local `Image`) is served from ToTeam until
`MoveLegacyBoardImagesJob` (queued on every dev/build and when photo storage settings are saved)
moves them into the org's Bunny storage (`BoardImage::moveLegacyFiles()`); `view` sends
`legacyImageCount`, and editors see a hint with "Speicher einrichten" while the org has none. The
event page's "Hinzufügen → Board" (`OrgEventSitePlanCreateModal`: link an existing board or create
an empty one, no copies) opens the new board's text page with `?edit=1`. Afterwards
`removeLegacyLayers()` deletes the old `MapLayer` rows (also orphans of deleted maps) with their
marker rows. `MapLayer`, the `Map` fields `BackgroundImage`/`Coordinates*`/`ShortText` and
`MapPOI.Parent`/`Shape` are kept only as legacy data for this migration. Once a legacy image is
in Bunny, `BoardImage::releaseLegacyFile()` deletes the local file (if no other board image uses it).

**Geo-referencing** (`utils/boardGeo.js`, tool "Verorten" `G`, `board/BoardGeoPanel`):
`BoardContent.geo` = `{mode: similarity|affine|projective, points: [{id, x, y, lat, lng}]}`
(control points board px ↔ lat/lng; items always stay in board px, so re-referencing moves
nothing). `createGeoTransform()` fits one 3×3 matrix in Web Mercator (y down) by least squares,
falls back to a simpler mode with too few points (2/3/4), and reports residuals in meters and
warnings (collinear, close, large residuals). `saveboard` takes `geo` only when the key is sent
(`null` removes it; `cleanBoardGeo()`); the client sends it only after a local change
(`geoVersion`/`savedGeoVersion`) and otherwise takes the remote one. In the tool a click on the
board (also over items) sets a point, a click on the panel's small MapLibre map (or pasted
"lat, lng") locates it; points are draggable on both. `view` sends `tiles` (tile config with
`BBox`) and `geoHint` (event address). With ≥2 points and the points' centroid inside the
tiles, `board/BoardGeoBasemap` draws a north-up MapLibre map under the stage and fits it with a
CSS `matrix3d` homography from the viewport's four corners (toggle in `BoardViewControls`,
localStorage `toteam_board_basemap`; while the tool is open the stage gets the opacity slider).
`BoardGeoIndicators` shows north arrow and scale bar; "Mein Standort" (`watchPosition`) draws a
dot with accuracy circle and centers on the first fix if inside the content.

**Touch** (`Board.vue`): one finger behaves like the mouse (pan on empty canvas, tap opens/selects,
slop 10px instead of 4); a second finger (`trackTouchStart()` in the capture handler) aborts the
running action without click effects (`abortPointerAction()`) and pinch-zooms around the fingers'
midpoint; after a pinch nothing happens until all fingers are lifted. Double tap zooms in ×2.
Constant-screen-size elements (marker pins, event objects) counter-scale via the stage's CSS
variable `--BoardInverseZoom`, and only the selected `BoardItem` receives `zoom` (for its
handles) — so zooming doesn't re-render every item.

The position in `items` is the stacking order (last = on top). The toolbar's
"Anordnen" menu and Strg+]/Strg+[ (with Umschalt: all the way) move the selection
via `reorderItems()` in `utils/zOrder.js` (only within the item's layer); "Eine Ebene" only moves past elements
that overlap it, and moving/resizing/rotating never changes the order. A local
reorder counts as unsaved until a save including it succeeds
(`orderVersion`/`savedOrderVersion`); until then `mergeCollection(…, keepLocalOrder)`
keeps the local order, otherwise the server's order wins, so others' reorders
arrive too. The seating editor has the same commands for the whole selection
(undoable); floor-plan images only reorder among themselves and stay below
everything, walls have no order.

Positions and sizes snap to the background dot grid (`GRID`, 20 world px):
moving snaps the item's upper left corner, resizing snaps the moved edge onto
the grid points (rotated items, where "horizontal" no longer is, snap the edge
length instead), and `createItem()` already places new items on the grid. Alt
moves, resizes and rotates freely; rotation otherwise snaps to 15° (24 steps,
which includes 45° and 90°). The grid itself is a `background-image` on the viewport, so
`Board.vue` has to move it along by hand (`gridStyle`: `background-position` =
stage offset, `background-size` = `GRID * zoom`) — otherwise the dots would not
sit on the world coordinates that the snapping uses. Unlike the other full-page
views, the board reaches to the bottom of the window and runs behind the
floating menu bar (which is a rounded pill with air around it); only the element
sidebar keeps a bottom padding so its last entry stays reachable. It starts at
`--AppHeaderHeight` (the variable `AppHeader` sizes itself with, so the two
cannot drift) and sets an explicit `height` instead of `bottom`: the more
specific global rule `body .area_content .section:last-of-type` adds a
`margin-bottom: 100px`, which would shorten a fixed box that has both `top` and
`bottom` — with a height set, `bottom` and therefore the margin are ignored.

### Sitzpläne & Tickets

Page type `seating` in the notes totem (formerly the third kind in "Pläne & Boards"): `Map.Type = seating` (`Map::TYPE_*`, helpers
`isBoard()`/`isSeating()`/`isSitePlan()`/`apiType()`; `utils/mapLinks.js`
`planRoute()` picks the route). Like boards, a seating plan belongs to an
organization (a reusable template, e.g. a hall — needs
`NOTES_SEATING_EDIT`) or to an `OrgEvent` (`Map.Event`, edited by whoever can
manage the event's plans, `canManageEventPlans`); only event plans can be booked
(`TicketShow.SeatingPlan` must be one of the event's `SitePlans`).
`maps/createseating` takes `eventId` or `organizationId` and optionally
`sourceId` = copy of any seating plan of the user's orgs
(`SeatingPlanContent::copy()`: seat ids kept, floor plan images copied as new
files into the target org's Bunny storage — never shared, so deleting a copy
can't remove the template's file; without storage they are dropped and the
answer reports `droppedImages`, shown as a notice in the editor via
`?droppedImages=`). Entry points: the event page's "Hinzufügen → Sitzplan" and
the bookings page (`events/OrgEventSeatingCreateModal`, templates from
`copySources` in `tickets/overview`), and "Kopieren"/"Für Event kopieren" in the
editor (`seating/SeatingPlanCopyModal`, targets from `maps/managedorgs`). The
route has `meta.remountOnParams`, so `App.vue` keys the page by path and opening
the copy rebuilds the editor. Content is JSON in
`Map.BoardContent`: `{items, walls, settings:{lockImages}}`, cleaned server-side
by `Maps/SeatingPlanContent` (`clean()`, limits, unknown types/shapes fall back,
images must belong to the plan) and saved by `maps/saveseating` with the same
`BoardVersion`/409/merge scheme as boards (`utils/boardSync.js`).
- Items (`utils/seatingItems.js`, `normalizeItem()`): `{id, type, x, y, width,
  height, rotation}` with rotation around the center; `seat` (`shape`
  round/square, `row`, `label`; faces up = towards the stage, backrest at +y,
  rows run along local x), `table` (round/oval/rect + `radius`, `label`),
  `label` (text area, `color` = `none` or a board color key, `fontSize`) and
  `image` (floor plan in the org's Bunny storage via the board image endpoints
  `maps/boardimage`/`boardimages`, `opacity`; can be locked). Walls are
  `{id, points:[[x,y]…], thickness}`. A seat's display name is
  `seatDisplay(row, label)` (PHP and JS): rows ≤3 chars → "Reihe A, Platz 3",
  longer rows are used as is ("Tisch 4, Platz 2").
- `views/SeatingPlan.vue` is the editor. Left-dragging empty canvas draws a
  selection box (Shift/Ctrl adds to the selection); the view is panned with the
  middle button, a held Space, the hand tool (`tool = 'pan'`, `H`, back with `V`/
  Esc; sidebar buttons "Auswählen"/"Verschieben") or one finger on touch devices,
  and always for viewers without edit rights. Also: zoom, snap
  to `GRID` 10, resize/rotate handles, wall tool `W`, clipboard/undo, image
  upload/drop/paste, autosave). `SeatingGenerateModal` builds seat blocks,
  chairs around a table or renumbers. Everything is drawn by
  `components/seating/SeatingItemShape.vue` (editor, booking page, admin,
  previews), colored by state via the `--Seat*` tokens.
  `components/seating/SeatingViewer.vue` is the read-only, tappable view.
- Tickets (`app/src/Tickets/`): `TicketShow` = one bookable performance of an
  event (date/time, `SeatingPlan`, `BookingOpen`, `MaxSeatsPerBooking`);
  bookable = open + not past + has plan + event `IsPublic`
  (`OrgEvent.TicketsAvailable` drives the "Tickets buchen" button).
  `TicketBooking` (`Code` XXXX-XXXX, secret `Token` for `/app/tickets/:token`,
  `Source` public/manual, `Status` confirmed/cancelled) has
  `TicketBookingSeat`s; the unique index (ShowID, SeatID) plus the transaction
  in `TicketBooking::place()` make double bookings impossible
  (`SeatsTakenException` → 409 with the taken seats). Cancelling deletes the
  seat rows. Mails via `TicketMailer` (confirmation incl. ticket link,
  cancellation). Public booking needs no login: honeypot `website`, max. 10
  public bookings per IP hash and hour.
- API `TicketsApiController` (`api/v1/tickets`): public `event`, `show`, `book`,
  `ticket`, `cancel`; internal `overview` (event page card
  `events/OrgEventTickets`); with the org permission `TICKETS_MANAGE`
  (default role Moderator, admins via wildcard) `showStore/Update/Delete`,
  `bookings`, `manualBooking` (block seats by hand, optional name/email/ticket
  mail), `bookingUpdate`, `bookingCancel`, `bookingResend`. Seats deleted from a
  plan while booked are reported as `orphanedSeats`; a show's plan can't be
  swapped once seats are booked; deleting a plan closes its shows.
- Pages: `views/TicketBooking.vue` (`/app/events/:segment/tickets?show=`,
  public), `views/TicketPublic.vue` (ticket with QR code of the booking code,
  cancel), `views/TicketAdmin.vue` (`/app/events/:segment/bookings`: shows,
  seat map with taken/manual/selected states, bookings list,
  `components/tickets/*Modal`). Event deletion deletes its shows and bookings.
- Guest pages (booking via event page or link, ticket page) have `meta.guestBare`:
  while nobody is logged in, `App.vue` hides the header and the PWA install banner
  (and suppresses the browser's own install prompt), `main--guest` sets
  `--AppHeaderHeight: 0`; instead `tickets/TicketPoweredBy` shows "Buchung über
  ToTeam · toteam.de".
- Preisklassen: `TicketPriceClass` (per event: Title, optional price —
  `HasPrice`, color key from `COLORS`, tokens `--PriceClass<Name>`) and
  `TicketSeatPriceClass` (Plan + SeatID unique → class), so the assignment holds
  for every show on that plan. Listed/added in a card above the bookings list
  (`TicketPriceClassModal`, `priceClassStore/Update/Delete`). The admin plan is one
  view: `SeatingViewer` with `box-select` (dragging draws a selection rectangle →
  `select-box`, adds to the selection; panning with two fingers, middle button or
  Shift+wheel), tapping a free seat toggles it, a booked one opens its booking. The
  selection bar sets the class via one dropdown (`priceClassAssign/{planId}`,
  "Ohne Klasse/Bereich" = 0) and blocks the free seats of the selection.
  `planData()` sends `priceClasses` + `seatClasses`
  everywhere a plan goes; `seat-classes` (`seatClassColors()` in
  `utils/priceClasses.js`) colors only the seat's outline (`--SeatClassStroke`
  via `has-class-<key>` in `SeatingItemShape`; `none` = gray for seats without a class
  when the event has classes) — fill and backrest stay the state. A booking snapshots its seats per
  class in `TicketBooking.PriceGroups` (JSON, `priceGroupsFor()`) + `TotalPrice`, so
  later changes don't alter tickets; APIs send `PriceGroups`/`TotalPrice`, shown by
  `tickets/TicketPriceGroups` (booking details step, ticket, admin detail) and in the
  mail. No online payment — with prices the texts say it's paid at the organizer.
- Who may book is per show (`TicketShow.BookingAccess`): `all` = everyone — via
  the event page if the event is public, otherwise only via the event's secret
  booking link `/app/book/<OrgEvent.TicketLinkToken>` (route `TicketLinkBooking`,
  same `TicketBooking.vue`; the token travels as `link` to `show/`/`book/`, created
  lazily, `overview` → `BookingLink` for `TICKETS_MANAGE`, `linkReset` renews it);
  `members` = only logged-in org members (never via the link, never on the event
  page; outsiders get `membersOnlyHidden` and a login hint). `isOpenForBooking()`
  = open + upcoming + plan, `isBookable()` = publicly listed, `isBookableFor($member,
  $viaLink)` decides the rest.
- The public booking page is a step flow for phones, the step in the URL
  (`?show=&step=seats|details`, browser back = one step back): pick a show
  (skipped with only one) → seat plan in a fixed full-height frame → name/email;
  a bar at the bottom has "‹ Vorstellung/Plätze" and "… buchen ›" (`.has-menu`
  lifts it above the app menu when logged in).
- Live updates without WebSockets: `show/`, `bookings/` and `ticketPlan/` accept
  `?fp=<fingerprint>` (md5 of the live part of the answer, sent with every
  response) and then answer without the plan, or only `{unchanged: true}`.
  Booking page polls every 3 s, admin 4 s, ticket plan 4 s, check-in 2 s.
- Seat labels are shown grouped (`TicketBooking::groupSeatLabels()` = JS
  `utils/seatLabels.js`): consecutive trailing numbers with the same prefix merge
  to "Reihe 2, Platz 5–6"; gaps stay separate entries (`SeatGroups` in the APIs,
  used on the ticket, in mails, admin and check-in lists).
- Ticket page: "Sitzplan anzeigen" (`ticketPlan/{token}`) shows the own seats
  (`own`) and greys out the rest — free (`muted-free`) lighter than taken by
  others (`muted-taken`).
- Einlasskontrolle (`views/TicketCheckIn.vue`, `/app/events/:segment/checkin?show=`,
  permission `TICKETS_CHECKIN` or `TICKETS_MANAGE`; linked from the event card and
  the bookings page): `TicketCheckIn` (Show + SeatID unique, CheckedInBy, Booking)
  = a ticked seat, independent of bookings, so free seating works too; deleted with
  the show, kept when a booking is cancelled. A ticked seat counts as taken
  everywhere (`TicketShow::takenSeatIDs()` = booked ∪ checked in): the booking page
  greys it out live and `place()` rejects it; the admin page shows unbooked ones
  as `checked` (`checkedInUnbooked`), not selectable. Seats are "frei" (green), "gebucht"
  (blue, `booked`, nobody there yet) or "besetzt" (red, `checked`, ticked — with or
  without booking). Tabs Sitzplan / Liste (bookings,
  no emails) / Scannen. `checkinSet` sets instead of toggling (two devices can't
  fight), changes show optimistically (`pending`) with undo. `checkinScan` takes
  the QR content (booking code, with or without dash, or a ticket link with token)
  and ticks all seats of the booking; answers `ok`/`already`/`unknown`/`wrongShow`/
  `cancelled`. `components/tickets/TicketQrScanner.vue` uses `BarcodeDetector`,
  else `jsqr` (lazy); camera needs HTTPS.

### Event-Karte & Job-Queue

The event page (`views/EventDetail.vue` → `components/events/OrgEventMap.vue`) shows a MapLibre map from **self-hosted** vector tiles — no third-party requests from the browser (GDPR), so no consent dialog.
- `OrgEvent::geocode()` (on write, only when the address changed) fills `Latitude`/`Longitude` server-side via Nominatim (`App\Maps\Geocoder`, max 1 req/s). `GeocodeOrgEventsTask` backfills old events.
- Tiles: a Protomaps/OSM extract as one `.pmtiles` file plus fonts/sprites in `public/tiles/` (gitignored, served directly by the webserver via range requests). Additionally a world-wide overview up to zoom `MapTilesSettings::$overview_max_zoom` (default 6, ≈45 MB; 0 = off) as `overview.pmtiles` (`OverviewURL` in the client config): `utils/map.js` draws it between background and detail layers without labels, so zooming out beyond the extract shows coarse land/water instead of gray with hard tile edges. `UpdateMapTilesJob` (silverstripe-queuedjobs) downloads it; it runs the download as a detached `setsid` process and polls it in short steps, because the queue restarts jobs whose step count stalls.
- CMS section "Kartendaten" (`Admins/MapTilesAdmin` + singleton `Maps/MapTilesSettings`): status, bbox/zoom/interval, "jetzt aktualisieren". Defaults in `app/_config/maps.yml` (live: Germany, dev: Schleswig-Holstein + Hamburg). The job reschedules itself after each run.
- The API only sends `event.Map` if tiles exist and the event lies inside the downloaded bbox.
- The queue needs a runner: on servers a cron `* * * * * php vendor/bin/sake tasks:ProcessJobQueueTask`; in DDEV the `job-queue` daemon in `.ddev/config.queuedjobs.yaml`. Requires `exec`/`shell_exec`, the `posix` extension, `curl`, `tar` and `setsid` on the server.

### Firebase

Push notifications use Firebase Cloud Messaging. Config keys come from `.env` (`VITE_FIREBASE_*`). A service worker handles background messages.
- Backend: `PushNotificationService` sends data-only messages via the FCM v1 API, authenticated with `firebase-service-account.json` in the repo root (gitignored; path overridable via `FIREBASE_SERVICE_ACCOUNT_PATH`). Tokens FCM reports as invalid are deleted from `NotificationToken`.
- All notifications go through `PushNotificationService::deliver($memberIDs, $orgIDs, $type, …)`: the `notify*()` methods only pick the affected people and the organization(s) the thing belongs to. `deliver()` then keeps only members (`Role` = `member`) of those orgs whose setting `Notify<Type>` (`TYPE_SETTINGS`) is on, and gives each of them an inbox entry (`SavedNotification`) **and** a push to all their devices. The setting is the only switch; `$orgIDs = null` only for personal things without an org (privately lent equipment).
- `NotificationApiController` is mounted at `api/v1/notifications` (Bearer JWT) and the legacy `api/notifications` (session). `inbox` only returns **unread** notifications — marking one as read removes it from the sidebar (`AppNotifications`).
- Frontend: `utils/push.js` (Firebase loaded lazily, no Analytics). `App.vue` registers the device token after login when permission is already granted; permission is requested from the "Aktivieren" button in `SettingsModal` (needs a user gesture; on iOS only as installed PWA). Logout removes the device token.
- `ProcessPendingNotificationsTask` sends the deferred notifications (appointments, polls, feed posts via `PendingNotificationJob`) and needs its own cron on the server.

## Environment Variables

Copy `.env.example` to `.env`. Key variables:
- `SS_DATABASE_*` — MariaDB connection (matches DDEV defaults)
- `SS_ENVIRONMENT_TYPE`, `SS_DEFAULT_ADMIN_USERNAME`/`PASSWORD`, `SS_BASE_URL`
- `VITE_DEV_SERVER_URL` — Vite dev server origin
- `VITE_MANIFEST_PATH`, `VITE_OUTPUT_DIR` — Vite build integration paths for SilverStripe templates
- `VITE_FIREBASE_*` — Firebase project config (API_KEY, AUTH_DOMAIN, PROJECT_ID, STORAGE_BUCKET, MESSAGING_SENDER_ID, APP_ID, MEASUREMENT_ID, VAPID_KEY)
- `MAILER_DSN` — outgoing mail transport
- `NOMINATIM_EMAIL` — optional contact address sent with geocoding requests

There is no `VITE_API_BASE` variable — the frontend API base path (`/api/v1`) is hardcoded in `app/client/src/vue/utils/api.js`.
