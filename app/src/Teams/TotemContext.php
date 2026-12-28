<?php

namespace App\Teams;

use SilverStripe\Security\Member;

/**
 * Totem der laufenden API-Anfrage. Ein Controller gehört zu einem Totem
 * (`private static $totem` in {@see \App\Controllers\ApiController}); solange er
 * läuft, zählen die zentralen Prüfungen in MemberExtension (Mitgliedschaft, Rechte,
 * Organisationsliste) nur Organisationen, in denen die Person dieses Totem hat —
 * ist es dort aus (für die Organisation oder durch alle ihre Rollen), wird sie wie
 * eine Außenstehende behandelt. Öffentliche Inhalte bleiben so erreichbar.
 */
class TotemContext
{
    private static ?string $key = null;

    /** @var array<string, bool> "memberID-orgID" => erlaubt */
    private static array $cache = [];

    public static function current(): ?string
    {
        return self::$key;
    }

    /**
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public static function run(?string $key, callable $callback): mixed
    {
        $previous = [self::$key, self::$cache];
        self::$key = $key;
        self::$cache = [];
        try {
            return $callback();
        } finally {
            [self::$key, self::$cache] = $previous;
        }
    }

    /** Ob das aktuelle Totem in dieser Organisation für die Person freigegeben ist (ohne Kontext immer) */
    public static function allows(Member $member, int $orgID): bool
    {
        if (self::$key === null) {
            return true;
        }
        $cacheKey = $member->ID . '-' . $orgID;
        if (!array_key_exists($cacheKey, self::$cache)) {
            $org = Organization::get()->byID($orgID);
            self::$cache[$cacheKey] = $org && $member->hasTotemInOrg($org, self::$key);
        }
        return self::$cache[$cacheKey];
    }
}
