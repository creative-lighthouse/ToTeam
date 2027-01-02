<?php

namespace App\Text;

use App\Photos\BunnyStorage;
use App\Photos\PhotoStorageConfig;

/**
 * Archiv für Musik und Bilder eines Zeitablaufs, die dort nicht mehr vorkommen.
 *
 * Gelöscht werden sie nicht — eine ältere Version der Seite könnte sie noch
 * brauchen. Stattdessen zieht die Datei im Bunny-Speicher der Organisation nach
 * `archiv/<Datum der Archivierung>/<bisheriger Pfad>` um, damit sich dort von
 * Hand nach Alter aufräumen lässt. Der Datensatz bleibt und zeigt auf den neuen
 * Pfad; kommt die Datei wieder in den Inhalt (Version wiederhergestellt, dieselbe
 * Datei erneut hochgeladen), zieht sie zurück. Wurde sie im Archiv von Hand
 * gelöscht, zeigt ein alter Stand an der Stelle eben nichts mehr.
 *
 * Verschoben wird nicht beim Speichern, sondern im {@see ArchiveTimelineFilesJob}
 * (Bunny kann nicht verschieben: herunter- und wieder hochladen).
 */
class TextFileArchive
{
    public const PREFIX = 'archiv';

    /**
     * So lange bleibt eine Datei nach dem Hochladen unangetastet: ihr Clip ist
     * dann womöglich noch nicht gespeichert.
     */
    public const GRACE_SECONDS = 600;

    public static function isArchived(string $path): bool
    {
        return (bool) preg_match('#^' . self::PREFIX . '/\d{4}-\d{2}-\d{2}/.+#', $path);
    }

    public static function archivePath(string $path, ?int $now = null): string
    {
        return sprintf('%s/%s/%s', self::PREFIX, date('Y-m-d', $now ?? time()), ltrim(self::originalPath($path), '/'));
    }

    public static function originalPath(string $path): string
    {
        return self::isArchived($path) ? (string) preg_replace('#^' . self::PREFIX . '/\d{4}-\d{2}-\d{2}/#', '', $path) : $path;
    }

    /**
     * Was für eine Seite zu tun ist.
     *
     * @return array{archive: array<TextAudio|TextImage>, restore: array<TextAudio|TextImage>, waiting: bool}
     *         `waiting`: es gibt unbenutzte Dateien, die noch in der Schonfrist sind
     */
    public static function plan(TextPage $page, ?int $now = null): array
    {
        $plan = ['archive' => [], 'restore' => [], 'waiting' => false];
        if ($page->Type !== 'timeline' || !$page->ID) {
            return $plan;
        }
        $now ??= time();
        $used = ['audio' => [], 'image' => []];
        foreach (TextTimeline::decode($page->Content)['clips'] ?? [] as $clip) {
            $used[$clip['kind']][(int) $clip['fileId']] = true;
        }
        foreach (['audio' => TextAudio::class, 'image' => TextImage::class] as $kind => $class) {
            foreach ($class::get()->filter('PageID', $page->ID) as $file) {
                if (!$file->StoragePath) {
                    continue;
                }
                $archived = self::isArchived((string) $file->StoragePath);
                $inUse = isset($used[$kind][(int) $file->ID]);
                if ($inUse && $archived) {
                    $plan['restore'][] = $file;
                } elseif (!$inUse && !$archived) {
                    if (strtotime((string) $file->Created) > $now - self::GRACE_SECONDS) {
                        $plan['waiting'] = true;
                    } else {
                        $plan['archive'][] = $file;
                    }
                }
            }
        }
        return $plan;
    }

    private static function storageFor(TextPage $page): ?BunnyStorage
    {
        $config = PhotoStorageConfig::forOrganization((int) $page->OrganizationID);
        return $config && $config->isComplete() ? $config->client() : null;
    }

    /** Nach dem Speichern: den Job einplanen, wenn es etwas zu verschieben gibt */
    public static function schedule(TextPage $page): void
    {
        if ($page->Type !== 'timeline' || !self::storageFor($page)) {
            return;
        }
        $plan = self::plan($page);
        if ($plan['archive'] || $plan['restore'] || $plan['waiting']) {
            ArchiveTimelineFilesJob::queueFor((int) $page->ID);
        }
    }

    /**
     * Verschiebt, was {@see self::plan()} nennt.
     *
     * @return array{archived: int, restored: int, failed: int, waiting: bool}
     */
    public static function run(TextPage $page, ?BunnyStorage $storage = null): array
    {
        $result = ['archived' => 0, 'restored' => 0, 'failed' => 0, 'waiting' => false];
        $storage ??= self::storageFor($page);
        if (!$storage) {
            return $result;
        }
        $plan = self::plan($page);
        $result['waiting'] = $plan['waiting'];
        foreach (['archive' => 'archived', 'restore' => 'restored'] as $what => $counter) {
            foreach ($plan[$what] as $file) {
                $from = (string) $file->StoragePath;
                $to = $what === 'archive' ? self::archivePath($from) : self::originalPath($from);
                try {
                    $storage->move($from, $to, self::contentType($file));
                } catch (\RuntimeException) {
                    // Datei fehlt (im Archiv von Hand gelöscht) oder Bunny nicht erreichbar:
                    // der Datensatz bleibt, wie er ist
                    $result['failed']++;
                    continue;
                }
                $file->StoragePath = $to;
                $file->write();
                $result[$counter]++;
            }
        }
        return $result;
    }

    private static function contentType(TextAudio|TextImage $file): string
    {
        $extension = strtolower(pathinfo((string) $file->StoragePath, PATHINFO_EXTENSION));
        if ($file instanceof TextAudio) {
            return TextAudio::CONTENT_TYPES[$extension] ?? 'application/octet-stream';
        }
        return array_search($extension, TextImage::TYPES, true) ?: 'application/octet-stream';
    }
}
