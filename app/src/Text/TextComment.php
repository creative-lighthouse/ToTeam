<?php

namespace App\Text;

use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Kommentar an einer Textstelle einer Seite — oder, mit `Parent`, eine Antwort
 * darauf (nur eine Ebene). Wer die Seite sehen kann, darf kommentieren, auch
 * wenn sie gesperrt ist.
 *
 * Die Textstelle steht bewusst nicht im Dokument (keine Markierung im
 * TipTap-/Yjs-Inhalt), sondern als Zitat mit etwas Text davor und danach
 * (`Quote`, `Prefix`, `Suffix`). Der Browser sucht sie im aktuellen Text wieder
 * (utils/textEditor/comments.js). So braucht Kommentieren keine Schreibrechte,
 * ändert keine Version und funktioniert mit und ohne Echtzeit. Ist die Stelle
 * später nicht mehr zu finden, erscheint der Kommentar als "losgelöst".
 *
 * @property string $Content
 * @property ?string $Quote
 * @property ?string $Prefix
 * @property ?string $Suffix
 * @property ?string $EditedAt
 * @property int $PageID
 * @property int $AuthorID
 * @property int $ParentID
 * @method TextPage Page()
 * @method Member Author()
 * @method TextComment Parent()
 * @method DataList|TextComment[] Replies()
 * @method DataList|TextCommentLike[] Likes()
 */
class TextComment extends DataObject
{
    public const MAX_CONTENT = 5000;
    public const MAX_QUOTE = 2000;
    /** Länge des Kontexts vor/nach dem Zitat, mit dem die Stelle wiedergefunden wird */
    public const CONTEXT_LENGTH = 60;

    private static $table_name = 'TextComment';
    private static $singular_name = 'Kommentar';
    private static $plural_name = 'Kommentare';

    private static $db = [
        'Content'  => 'Text',
        'Quote'    => 'Text',
        'Prefix'   => 'Varchar(255)',
        'Suffix'   => 'Varchar(255)',
        'EditedAt' => 'Datetime',
    ];

    private static $has_one = [
        'Page'   => TextPage::class,
        'Author' => Member::class,
        'Parent' => TextComment::class,
    ];

    private static $has_many = [
        'Replies' => TextComment::class . '.Parent',
        'Likes'   => TextCommentLike::class . '.Comment',
    ];

    private static $cascade_deletes = ['Replies', 'Likes'];

    private static $default_sort = '"Created" ASC, "ID" ASC';

    public function canModerate(TextAccess $access): bool
    {
        return (int) $this->AuthorID === (int) $access->member->ID || $access->isAdmin;
    }

    /**
     * @param array<int, int> $likeCounts commentID => Anzahl
     * @param array<int, true> $liked commentID => vom Nutzer geliked
     */
    public function toApi(TextAccess $access, array $likeCounts, array $liked, array $replies = []): array
    {
        $author = $this->Author();
        return [
            'ID'        => (int) $this->ID,
            'ParentID'  => (int) $this->ParentID,
            'Author'    => $author->exists() ? [
                'ID'     => (int) $author->ID,
                'Name'   => $author->getDisplayName(),
                'Avatar' => $author->RenderProfileImage(),
            ] : null,
            'Content'   => (string) $this->Content,
            'Quote'     => $this->ParentID ? null : (string) $this->Quote,
            'Prefix'    => $this->ParentID ? null : (string) $this->Prefix,
            'Suffix'    => $this->ParentID ? null : (string) $this->Suffix,
            'Created'   => date('c', strtotime((string) $this->Created)),
            'EditedAt'  => $this->EditedAt ? date('c', strtotime($this->EditedAt)) : null,
            'LikeCount' => $likeCounts[(int) $this->ID] ?? 0,
            'Liked'     => isset($liked[(int) $this->ID]),
            'CanEdit'   => (int) $this->AuthorID === (int) $access->member->ID,
            'CanDelete' => $this->canModerate($access),
            'Replies'   => $replies,
        ];
    }
}
