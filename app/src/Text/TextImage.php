<?php

namespace App\Text;

use App\Photos\PhotoStorageConfig;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Ein Bild in einer Text-Seite. Die Datei liegt im Bunny-Speicher der
 * Organisation ({@see PhotoStorageConfig}, wie Fotos und Board-Bilder) — ToTeam
 * speichert nur diese Metadaten. Im Inhalt steht nur `imageId`, nie eine URL;
 * die (signierten, ablaufenden) URLs schickt die API separat mit.
 *
 * @property string $StoragePath
 * @property string $Hash
 * @property int $Width
 * @property int $Height
 * @property int $FileSize
 * @property int $PageID
 * @property int $UploadedByID
 * @method TextPage Page()
 * @method Member UploadedBy()
 */
class TextImage extends DataObject
{
    public const MAX_SIZE = 15 * 1024 * 1024;

    /** MIME => Dateiendung */
    public const TYPES = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
        'image/gif'  => 'gif',
    ];

    private static $table_name = 'TextImage';
    private static $singular_name = 'Seitenbild';
    private static $plural_name = 'Seitenbilder';

    private static $db = [
        'StoragePath' => 'Varchar(255)',
        'Hash'        => 'Varchar(40)',
        'Width'       => 'Int',
        'Height'      => 'Int',
        'FileSize'    => 'Int',
    ];

    private static $has_one = [
        'Page'       => TextPage::class,
        'UploadedBy' => Member::class,
    ];

    private static $indexes = [
        'PageHash' => ['type' => 'index', 'columns' => ['PageID', 'Hash']],
    ];

    /** id => {url, width, height} aller Bilder einer Seite; ohne Speicher ohne URL */
    public static function urlsForPage(TextPage $page): array
    {
        $config = PhotoStorageConfig::forOrganization((int) $page->OrganizationID);
        $storage = $config && $config->isComplete() ? $config->client() : null;
        $images = [];
        foreach (self::get()->filter('PageID', $page->ID) as $image) {
            $images[(string) $image->ID] = [
                'url'    => $storage ? $storage->publicURL($image->StoragePath) : null,
                'width'  => (int) $image->Width,
                'height' => (int) $image->Height,
            ];
        }
        return $images;
    }

    /** Die Datei bei Bunny geht mit; ist sie schon weg, bleibt es beim Datensatz */
    protected function onBeforeDelete()
    {
        parent::onBeforeDelete();
        $page = $this->Page();
        $config = $page && $page->exists() ? PhotoStorageConfig::forOrganization((int) $page->OrganizationID) : null;
        if ($config && $config->isComplete() && $this->StoragePath) {
            try {
                $config->client()->delete($this->StoragePath);
            } catch (\RuntimeException) {
                // Verwaiste Datei bei Bunny ist kein Grund, das Löschen abzubrechen
            }
        }
    }
}
