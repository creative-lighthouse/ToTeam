<?php

namespace App\Maps;

use App\Photos\PhotoStorageConfig;
use SilverStripe\Assets\File;
use SilverStripe\Assets\Image;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

/**
 * Ein Bild auf einem Whiteboard. Die Datei liegt — wie die Fotos des
 * Foto-Totems — im Bunny-Speicher der Organisation, der das Board gehört
 * ({@see PhotoStorageConfig}); ToTeam selbst speichert nur diese Metadaten.
 *
 * Board-Elemente vom Typ `image` verweisen über `imageId` hierauf. Mehrere
 * Elemente dürfen dasselbe Bild nutzen (Duplizieren). Bilder, auf die kein
 * Element mehr zeigt, räumt `saveboard` nach einer Karenzzeit weg
 * ({@see self::pruneUnused()}); mit dem Board verschwinden alle.
 *
 * @property string $StoragePath
 * @property string $Hash
 * @property int $Width
 * @property int $Height
 * @property int $FileSize
 * @property int $MapID
 * @property int $UploadedByID
 * @method \App\Maps\Map Map()
 * @method \SilverStripe\Security\Member UploadedBy()
 */
class BoardImage extends DataObject
{
    /**
     * So lange bleibt ein Bild ohne Verweis liegen. Dazwischen kann ein anderer
     * Client gespeichert haben, der das gerade hochgeladene Element noch nicht
     * kannte — das Bild darf dann nicht schon weg sein.
     */
    public const UNUSED_GRACE_SECONDS = 3600;

    private static $table_name = 'BoardImage';

    private static $singular_name = 'Board-Bild';

    private static $plural_name = 'Board-Bilder';

    private static $db = [
        'StoragePath' => 'Varchar(255)',
        // SHA1 — dasselbe Bild zweimal auf einem Board wird nur einmal gespeichert
        'Hash' => 'Varchar(40)',
        'Width' => 'Int',
        'Height' => 'Int',
        'FileSize' => 'Int',
    ];

    private static $has_one = [
        'Map' => Map::class,
        'UploadedBy' => Member::class,
        // Aus einem alten Lageplan übernommen und noch nicht in den Bunny-Speicher umgezogen
        // (SitePlanBoardMigration / MoveLegacyBoardImagesJob): zeigt auf die lokale Datei
        'LegacyFile' => Image::class,
    ];

    private static $indexes = [
        'MapHash' => ['type' => 'index', 'columns' => ['MapID', 'Hash']],
    ];

    /** Für die Clients: id => {url, width, height}; ohne Speicher (mehr) ohne URL */
    public static function urlsForBoard(Map $board): array
    {
        $config = PhotoStorageConfig::forOrganization((int) $board->ParentID);
        $storage = $config && $config->isComplete() ? $config->client() : null;
        $images = [];
        foreach (self::get()->filter('MapID', $board->ID) as $image) {
            $legacy = $image->LegacyFileID ? $image->LegacyFile() : null;
            $images[(string) $image->ID] = [
                'url' => $legacy && $legacy->exists()
                    ? $legacy->getAbsoluteURL()
                    : ($storage && $image->StoragePath ? $storage->publicURL($image->StoragePath) : null),
                'width' => (int) $image->Width,
                'height' => (int) $image->Height,
            ];
        }
        return $images;
    }

    /**
     * Bilder eines Boards löschen, auf die kein Element mehr zeigt und die älter
     * als die Karenzzeit sind.
     *
     * @param array<int, int> $usedIDs
     */
    public static function pruneUnused(Map $board, array $usedIDs): void
    {
        $unused = self::get()->filter([
            'MapID' => $board->ID,
            'Created:LessThan' => date('Y-m-d H:i:s', time() - self::UNUSED_GRACE_SECONDS),
        ]);
        if ($usedIDs) {
            $unused = $unused->exclude('ID', $usedIDs);
        }
        foreach ($unused as $image) {
            $image->delete();
        }
    }

    /**
     * Lokale Altdateien in den Bunny-Speicher der Organisation umziehen (nur Organisationen
     * mit eingerichtetem Speicher). Danach wird die lokale Datei gelöscht, sobald kein
     * anderes Board-Bild sie mehr braucht ({@see releaseLegacyFile()}). Liefert die Zahl
     * umgezogener Bilder; Fehler lassen das Bild lokal für den nächsten Versuch.
     */
    public static function moveLegacyFiles(?int $organizationID = null, int $limit = 200): int
    {
        $moved = 0;
        $images = self::get()->filter('LegacyFileID:GreaterThan', 0)->limit($limit);
        foreach ($images as $image) {
            $map = $image->Map();
            if (!$map || !$map->exists() || ($organizationID && (int) $map->ParentID !== $organizationID)) {
                continue;
            }
            $config = PhotoStorageConfig::forOrganization((int) $map->ParentID);
            $file = $image->LegacyFile();
            if (!$config || !$config->isComplete() || !$file || !$file->exists()) {
                continue;
            }
            $contents = $file->getString();
            $temp = tempnam(sys_get_temp_dir(), 'board');
            if ($contents === null || $temp === false || file_put_contents($temp, $contents) === false) {
                continue;
            }
            try {
                $extension = strtolower(pathinfo((string) $file->getFilename(), PATHINFO_EXTENSION)) ?: 'jpg';
                $path = sprintf('boards/%d/%d/%s.%s', $map->ParentID, $map->ID, bin2hex(random_bytes(16)), $extension);
                $config->client()->upload($temp, $path, (string) ($file->getMimeType() ?: 'image/jpeg'));
                $image->StoragePath = $path;
                $image->Hash = sha1($contents);
                $fileID = (int) $image->LegacyFileID;
                $image->LegacyFileID = 0;
                $image->write();
                self::releaseLegacyFile($fileID);
                $moved++;
            } catch (\RuntimeException) {
                // Nächster Versuch beim nächsten Lauf
            } finally {
                @unlink($temp);
            }
        }
        return $moved;
    }

    /**
     * Lokale Altdatei löschen, wenn kein Board-Bild sie mehr braucht (früher kopierte
     * Event-Pläne teilten sich Bilder). Verweise der alten Lageplan-Felder werden geleert.
     */
    public static function releaseLegacyFile(int $fileID): void
    {
        if (!$fileID || self::get()->filter('LegacyFileID', $fileID)->exists()) {
            return;
        }
        DB::prepared_query('UPDATE "Map" SET "BackgroundImageID" = 0 WHERE "BackgroundImageID" = ?', [$fileID]);
        DB::prepared_query('UPDATE "MapLayer" SET "ImageID" = 0 WHERE "ImageID" = ?', [$fileID]);
        $file = File::get()->byID($fileID);
        if ($file && $file->exists()) {
            $file->deleteFile();
            $file->doArchive();
        }
    }

    /** Die Datei bei Bunny geht mit — fehlt sie schon oder ist Bunny weg, bleibt es beim Datensatz */
    protected function onBeforeDelete()
    {
        parent::onBeforeDelete();
        $map = $this->Map();
        $config = $map && $map->exists() ? PhotoStorageConfig::forOrganization((int) $map->ParentID) : null;
        if ($config && $config->isComplete() && $this->StoragePath) {
            try {
                $config->client()->delete($this->StoragePath);
            } catch (\RuntimeException) {
                // Verwaiste Datei bei Bunny ist kein Grund, das Löschen abzubrechen
            }
        }
    }

    protected function onAfterDelete()
    {
        parent::onAfterDelete();
        // Noch nicht umgezogenes Altbild: die lokale Datei geht mit
        self::releaseLegacyFile((int) $this->LegacyFileID);
    }
}
