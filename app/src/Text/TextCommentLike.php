<?php

namespace App\Text;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * "Gefällt mir" an einem Kommentar (oder einer Antwort) — einmal pro Person,
 * erneutes Klicken nimmt es zurück.
 *
 * @property int $CommentID
 * @property int $MemberID
 * @method TextComment Comment()
 * @method Member Member()
 */
class TextCommentLike extends DataObject
{
    private static $table_name = 'TextCommentLike';
    private static $singular_name = 'Kommentar-Like';
    private static $plural_name = 'Kommentar-Likes';

    private static $has_one = [
        'Comment' => TextComment::class,
        'Member'  => Member::class,
    ];

    private static $indexes = [
        'CommentMember' => ['type' => 'unique', 'columns' => ['CommentID', 'MemberID']],
    ];
}
