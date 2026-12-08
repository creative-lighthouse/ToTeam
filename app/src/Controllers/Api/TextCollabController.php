<?php

namespace App\Controllers\Api;

use App\Auth\JwtHelper;
use App\Controllers\ApiController;
use App\Text\TextAccess;
use App\Text\TextCollab;
use App\Text\TextPage;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Security\Member;

/**
 * Interne API für den Hocuspocus-Dienst (`api/v1/textcollab`), nicht für Browser:
 * jede Anfrage braucht den Header `X-Collab-Secret` (TEXT_COLLAB_SECRET).
 *
 *  - auth   {token, pageId}            → wer verbindet sich, darf er lesen/bearbeiten?
 *  - access {pageId, memberIds}        → Rechte nachprüfen (laufende Verbindungen)
 *  - load   {pageId}                   → Yjs-Stand oder (einmalig) das JSON zum Umwandeln
 *  - store  {pageId, state, content, memberId} → Yjs-Stand + JSON speichern
 */
class TextCollabController extends ApiController
{
    private static $url_segment = 'api/v1/textcollab';

    private static $allowed_actions = [
        'auth',
        'access',
        'load',
        'store',
    ];

    /** Geheimnis prüfen; null = ok, sonst Fehlerantwort */
    private function guard(HTTPRequest $request): ?HTTPResponse
    {
        if ($request->httpMethod() !== 'POST') {
            return $this->errorResponse('Method not allowed', 405);
        }
        $secret = TextCollab::secret();
        $given = (string) $request->getHeader('X-Collab-Secret');
        if (!$secret || !hash_equals($secret, $given)) {
            return $this->errorResponse('Forbidden', 403);
        }
        return null;
    }

    private function page(array $body): ?TextPage
    {
        $page = TextPage::get()->byID((int) ($body['pageId'] ?? 0));
        return $page && !$page->isTrashed() ? $page : null;
    }

    /** POST auth — Access-Token des Browsers prüfen */
    public function auth(HTTPRequest $request): HTTPResponse
    {
        if ($error = $this->guard($request)) {
            return $error;
        }
        $body = $this->getJsonBody();
        $memberID = JwtHelper::verifyAccessToken((string) ($body['token'] ?? ''));
        $member = $memberID ? Member::get()->byID($memberID) : null;
        $page = $this->page($body);
        $access = $member && $page ? TextAccess::for($member, (int) $page->OrganizationID) : null;
        if (!$access || !$access->canView($page)) {
            return $this->jsonResponse(['ok' => false], 403);
        }
        return $this->jsonResponse([
            'ok'      => true,
            'canEdit' => $access->canEditPage($page),
            'type'    => $page->Type,
            'user'    => TextCollab::user($member),
        ]);
    }

    /** POST access — für jede Person: darf sie (noch) sehen/bearbeiten? */
    public function access(HTTPRequest $request): HTTPResponse
    {
        if ($error = $this->guard($request)) {
            return $error;
        }
        $body = $this->getJsonBody();
        $page = $this->page($body);
        $result = [];
        foreach (array_unique(array_map('intval', (array) ($body['memberIds'] ?? []))) as $memberID) {
            $member = Member::get()->byID($memberID);
            $access = $member && $page ? TextAccess::for($member, (int) $page->OrganizationID) : null;
            $result[(string) $memberID] = [
                'canView' => (bool) ($access && $access->canView($page)),
                'canEdit' => (bool) ($access && $access->canEditPage($page)),
            ];
        }
        return $this->jsonResponse(['access' => (object) $result]);
    }

    /** POST load — Yjs-Stand, sonst der JSON-Inhalt (Hocuspocus wandelt ihn einmalig um) */
    public function load(HTTPRequest $request): HTTPResponse
    {
        if ($error = $this->guard($request)) {
            return $error;
        }
        $page = $this->page($this->getJsonBody());
        if (!$page) {
            return $this->errorResponse('Seite nicht gefunden', 404);
        }
        $live = in_array($page->Type, TextCollab::LIVE_TYPES, true);
        return $this->jsonResponse([
            'type'    => $page->Type,
            'live'    => $live,
            'state'   => $live && $page->YjsState ? $page->YjsState : null,
            'content' => $live && !$page->YjsState ? $page->contentDoc() : null,
        ]);
    }

    /**
     * POST store — Yjs-Stand speichern und das JSON wie beim normalen Speichern
     * bereinigen, Suchtext/Version/Versionen pflegen. Bei Tabellen und anderen
     * nicht-live Typen passiert nichts.
     */
    public function store(HTTPRequest $request): HTTPResponse
    {
        if ($error = $this->guard($request)) {
            return $error;
        }
        $body = $this->getJsonBody();
        $page = $this->page($body);
        if (!$page) {
            return $this->errorResponse('Seite nicht gefunden', 404);
        }
        if (!in_array($page->Type, TextCollab::LIVE_TYPES, true)) {
            return $this->jsonResponse(['ok' => true, 'skipped' => true]);
        }
        $state = (string) ($body['state'] ?? '');
        if ($state === '' || base64_decode($state, true) === false) {
            return $this->errorResponse('Ungültiger Zustand', 400);
        }

        $before = $page->Content;
        $page->YjsState = $state;
        $page->setContentDoc($body['content'] ?? null);
        $changed = $page->Content !== $before;
        $editor = (int) ($body['memberId'] ?? 0) ? Member::get()->byID((int) $body['memberId']) : null;
        if ($changed) {
            $page->Version = (int) $page->Version + 1;
            if ($editor) {
                $page->LastEditedByID = $editor->ID;
            }
        }
        $page->write();
        if ($changed) {
            $page->snapshot($editor);
        }

        return $this->jsonResponse(['ok' => true, 'changed' => $changed, 'version' => (int) $page->Version]);
    }
}
