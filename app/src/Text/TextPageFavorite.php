<?php

namespace App\Text;

use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;

/**
 * Persönlicher Favorit: eine Person hat eine Text-Seite mit dem Stern markiert.
 * Erscheint im Abschnitt "Favoriten" der Seitenleiste (mit Unterseiten).
 *
 * @property int $SortOrder
 * @property int $PageID
 * @property int $MemberID
 * @method TextPage Page()
 * @method Member Member()
 */
class TextPageFavorite extends DataObject
{
    private static $table_name = 'TextPageFavorite';
    private static $singular_name = 'Favorit';
    private static $plural_name = 'Favoriten';

    private static $db = [
        'SortOrder' => 'Int',
    ];

    private static $has_one = [
        'Page'   => TextPage::class,
        'Member' => Member::class,
    ];

    private static $indexes = [
        'PageMember' => ['type' => 'unique', 'columns' => ['PageID', 'MemberID']],
    ];

    private static $default_sort = '"SortOrder" ASC, "ID" ASC';
}
