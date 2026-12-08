<?php

namespace App\Text;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Gespeicherter Stand einer Text-Seite (Titel + Inhalt). Angelegt von
 * {@see TextPage::snapshot()}; Wiederherstellen schreibt den Stand als neue
 * Änderung in die Seite (und damit als neue Version), überschreibt also nichts.
 *
 * @property string $Title
 * @property ?string $Content
 * @property int $PageVersion
 * @property int $PageID
 * @property int $AuthorID
 * @method TextPage Page()
 * @method Member Author()
 */
class TextPageVersion extends DataObject
{
    private static $table_name = 'TextPageVersion';
    private static $singular_name = 'Seitenversion';
    private static $plural_name = 'Seitenversionen';

    private static $db = [
        'Title'       => 'Varchar(255)',
        'Content'     => 'Text',
        // TextPage.Version zum Zeitpunkt des (letzten) Speicherns
        'PageVersion' => 'Int',
    ];

    private static $has_one = [
        'Page'   => TextPage::class,
        'Author' => Member::class,
    ];

    private static $default_sort = '"ID" DESC';

    public function toApi(bool $withContent = false): array
    {
        $author = $this->Author();
        $data = [
            'ID'          => (int) $this->ID,
            'Title'       => $this->Title,
            'PageVersion' => (int) $this->PageVersion,
            'Created'     => $this->Created,
            'LastEdited'  => $this->LastEdited,
            'Author'      => $author && $author->exists() ? [
                'ID'     => (int) $author->ID,
                'Name'   => $author->getDisplayName(),
                'Avatar' => $author->RenderProfileImage(),
            ] : null,
        ];
        if ($withContent) {
            $page = $this->Page();
            $data['Content'] = $page && $page->exists() ? $page->pageType()->decodeContent($this->Content) : TextContent::decode($this->Content);
        }
        return $data;
    }
}
