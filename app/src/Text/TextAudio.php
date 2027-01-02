<?php

namespace App\Text;

use App\Photos\PhotoStorageConfig;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Eine Audiodatei in einer Notizen-Seite (Musik-Ebene eines Zeitablaufs). Wie
 * bei {@see TextImage} liegt die Datei im Bunny-Speicher der Organisation
 * ({@see PhotoStorageConfig}) — ToTeam speichert nur diese Metadaten, im Inhalt
 * steht nur die ID, die (signierten, ablaufenden) URLs schickt die API separat.
 *
 * Die Länge (`Duration`, Sekunden) meldet der Browser beim Hochladen: er kann
 * die Datei ohnehin abspielen, der Server müsste sie dafür eigens auslesen.
 *
 * @property string $Title
 * @property string $StoragePath
 * @property string $Hash
 * @property string $MimeType
 * @property float $Duration
 * @property ?string $Peaks
 * @property int $FileSize
 * @property int $PageID
 * @property int $UploadedByID
 * @method TextPage Page()
 * @method Member UploadedBy()
 */
class TextAudio extends DataObject
{
    public const MAX_SIZE = 50 * 1024 * 1024;

    /** Längste Datei, die als Länge angenommen wird (ein Tag, wie TextTimeline::MAX_DURATION) */
    public const MAX_DURATION = 86400;

    /** MIME (wie ihn `mime_content_type` meldet) => Dateiendung */
    public const TYPES = [
        'audio/mpeg'      => 'mp3',
        'audio/mp4'       => 'm4a',
        'audio/x-m4a'     => 'm4a',
        'audio/aac'       => 'aac',
        'audio/x-hx-aac-adts' => 'aac',
        'audio/ogg'       => 'ogg',
        'application/ogg' => 'ogg',
        'audio/wav'       => 'wav',
        'audio/x-wav'     => 'wav',
        'audio/flac'      => 'flac',
        'audio/x-flac'    => 'flac',
    ];

    /** Inhaltstyp, mit dem die Datei ausgeliefert wird (je Endung) */
    public const CONTENT_TYPES = [
        'mp3'  => 'audio/mpeg',
        'm4a'  => 'audio/mp4',
        'aac'  => 'audio/aac',
        'ogg'  => 'audio/ogg',
        'wav'  => 'audio/wav',
        'flac' => 'audio/flac',
    ];

    private static $table_name = 'TextAudio';
    private static $singular_name = 'Seiten-Audiodatei';
    private static $plural_name = 'Seiten-Audiodateien';

    private static $db = [
        'Title'       => 'Varchar(255)',
        'StoragePath' => 'Varchar(255)',
        'Hash'        => 'Varchar(40)',
        'MimeType'    => 'Varchar(50)',
        'Duration'    => 'Float',
        // Grobe Lautstärkekurve als JSON-Liste (0…100), vom Browser beim Hochladen ermittelt
        'Peaks'       => 'Text',
        'FileSize'    => 'Int',
    ];

    private static $has_one = [
        'Page'       => TextPage::class,
        'UploadedBy' => Member::class,
    ];

    private static $indexes = [
        'PageHash' => ['type' => 'index', 'columns' => ['PageID', 'Hash']],
    ];

    public const MAX_PEAKS = 1000;

    /**
     * Lautstärkekurve aus dem Upload bereinigen: ganze Zahlen 0…100, höchstens
     * MAX_PEAKS Werte — oder null, wenn nichts Brauchbares ankam.
     */
    public static function cleanPeaks(mixed $raw): ?string
    {
        $values = is_string($raw) ? json_decode($raw, true) : $raw;
        if (!is_array($values) || !$values) {
            return null;
        }
        $clean = [];
        foreach (array_slice(array_values($values), 0, self::MAX_PEAKS) as $value) {
            if (!is_numeric($value)) {
                return null;
            }
            $clean[] = max(0, min(100, (int) round((float) $value)));
        }
        return json_encode($clean);
    }

    /** Für die API; ohne Speicher ohne URL */
    public function toApi(?\App\Photos\BunnyStorage $storage): array
    {
        return [
            'id'       => (int) $this->ID,
            'url'      => $storage ? $storage->publicURL($this->StoragePath) : null,
            'title'    => (string) $this->Title,
            'duration' => round((float) $this->Duration, 2),
            'peaks'    => $this->Peaks ? (json_decode($this->Peaks, true) ?: null) : null,
            'size'     => (int) $this->FileSize,
        ];
    }

    /** id => {id, url, title, duration, size} aller Audiodateien einer Seite */
    public static function urlsForPage(TextPage $page): array
    {
        $config = PhotoStorageConfig::forOrganization((int) $page->OrganizationID);
        $storage = $config && $config->isComplete() ? $config->client() : null;
        $files = [];
        foreach (self::get()->filter('PageID', $page->ID) as $audio) {
            $files[(string) $audio->ID] = $audio->toApi($storage);
        }
        return $files;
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
