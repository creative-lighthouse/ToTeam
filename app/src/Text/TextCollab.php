<?php

namespace App\Text;

use GuzzleHttp\Client;
use SilverStripe\Core\Environment;
use SilverStripe\Security\Member;

/**
 * Echtzeit-Bearbeitung (Stufe 2) mit Yjs über einen eigenen Hocuspocus-Dienst
 * (Ordner hocuspocus/ im Repo). ToTeam bleibt die Quelle für Rechte und Daten:
 * Hocuspocus fragt über App\Controllers\Api\TextCollabController, wer sich
 * verbinden darf, lädt und speichert den Yjs-Stand (`TextPage.YjsState`) und
 * schickt dabei das TipTap-JSON mit, aus dem ToTeam Suche, Versionen und Export pflegt.
 *
 * Umgebungsvariablen:
 *  - TEXT_COLLAB_URL           öffentliche WebSocket-Adresse für Browser (wss://…); leer = aus
 *  - TEXT_COLLAB_INTERNAL_URL  wie ToTeam Hocuspocus erreicht (http://127.0.0.1:1234)
 *  - TEXT_COLLAB_SECRET        gemeinsames Geheimnis zwischen ToTeam und Hocuspocus
 */
class TextCollab
{
    /** Seitentypen, deren Inhalt live über Yjs läuft (die übrigen nur mit Anwesenheit) */
    public const LIVE_TYPES = ['document', 'script', 'notebook'];

    /** Farben für Cursor und Profilbild-Ringe (gut lesbar auf hell und dunkel) */
    private const COLORS = ['#e8590c', '#1c7ed6', '#2f9e44', '#c2255c', '#7048e8', '#0c8599', '#e67700', '#5c940d', '#d6336c', '#4263eb'];

    public static function publicUrl(): ?string
    {
        $url = trim((string) Environment::getEnv('TEXT_COLLAB_URL'));
        return $url !== '' && self::secret() !== null ? rtrim($url, '/') : null;
    }

    public static function secret(): ?string
    {
        $secret = (string) Environment::getEnv('TEXT_COLLAB_SECRET');
        return strlen($secret) >= 16 ? $secret : null;
    }

    public static function isEnabled(): bool
    {
        return self::publicUrl() !== null;
    }

    public static function documentName(TextPage $page): string
    {
        return 'page-' . $page->ID;
    }

    public static function pageIdFromDocument(string $name): int
    {
        return preg_match('/^page-(\d+)$/', $name, $m) ? (int) $m[1] : 0;
    }

    /** Für die Seiten-API: was der Browser zum Verbinden braucht (null = aus) */
    public static function apiInfo(TextPage $page, Member $member): ?array
    {
        $url = self::publicUrl();
        if (!$url || $page->isTrashed()) {
            return null;
        }
        return [
            'url'      => $url,
            'document' => self::documentName($page),
            'live'     => in_array($page->Type, self::LIVE_TYPES, true),
            'user'     => self::user($member),
        ];
    }

    /** Wie andere einen sehen: Name, Profilbild, feste Farbe pro Person */
    public static function user(Member $member): array
    {
        return [
            'id'     => (int) $member->ID,
            'name'   => $member->getDisplayName(),
            'avatar' => $member->RenderProfileImage(),
            'color'  => self::COLORS[$member->ID % count(self::COLORS)],
        ];
    }

    /**
     * Rechte der offenen Verbindungen sofort nachprüfen lassen (z.B. nach Sperren
     * oder Entsperren) statt erst bei der nächsten Runde (ACCESS_CHECK_SECONDS).
     * Zeitgesteuerte Sperren greifen bei der nächsten Runde.
     */
    public static function recheck(TextPage $page): void
    {
        $internal = trim((string) Environment::getEnv('TEXT_COLLAB_INTERNAL_URL'));
        $secret = self::secret();
        if ($internal === '' || !$secret || !self::isEnabled()) {
            return;
        }
        try {
            (new Client(['timeout' => 3]))->post(rtrim($internal, '/') . '/recheck/' . self::documentName($page), [
                'headers' => ['X-Collab-Secret' => $secret],
            ]);
        } catch (\Throwable $e) {
            // Nicht erreichbar oder älterer Dienst ohne /recheck: dann greift die regelmäßige Prüfung
            error_log('TextCollab::recheck: ' . $e->getMessage());
        }
    }

    /**
     * Inhalt wurde von ToTeam geändert (Version wiederhergestellt, umgewandelt …):
     * Yjs-Stand verwerfen und Hocuspocus anweisen, das Dokument neu zu laden.
     * Verbundene Browser verbinden sich neu und bekommen den neuen Stand.
     * Die Seite muss danach noch geschrieben werden.
     */
    public static function reset(TextPage $page): void
    {
        $hadState = (bool) $page->YjsState;
        $page->YjsState = null;
        if (!$hadState) {
            return;
        }
        $internal = trim((string) Environment::getEnv('TEXT_COLLAB_INTERNAL_URL'));
        $secret = self::secret();
        if ($internal === '' || !$secret) {
            return;
        }
        try {
            (new Client(['timeout' => 3]))->post(rtrim($internal, '/') . '/reset/' . self::documentName($page), [
                'headers' => ['X-Collab-Secret' => $secret],
            ]);
        } catch (\Throwable $e) {
            // Hocuspocus nicht erreichbar: dann hat es das Dokument auch nicht offen
            error_log('TextCollab::reset: ' . $e->getMessage());
        }
    }
}
