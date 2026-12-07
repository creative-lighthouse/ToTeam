<?php

namespace App\Maps;

use App\Photos\PhotoStorageConfig;
use SilverStripe\ORM\DataObject;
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
            $images[(string) $image->ID] = [
                'url' => $storage ? $storage->publicURL($image->StoragePath) : null,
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
}
