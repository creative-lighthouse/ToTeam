<?php

namespace App\Maps;

use SilverStripe\Assets\Image;
use SilverStripe\ORM\DataObject;

/**
 * Ebene eines alten Lageplans — nur noch Altdaten: {@see SitePlanBoardMigration} liest sie
 * und macht daraus Ebenen des Boards (`BoardContent.layers`). Neue Ebenen entstehen nicht mehr.
 *
 * @property ?string $Title
 * @property ?string $Description
 * @property bool $Active
 * @property ?string $LayerColor
 * @property int $SortOrder
 * @property int $ParentID
 * @property int $ImageID
 * @method \App\Maps\Map Parent()
 * @method \SilverStripe\Assets\Image Image()
 * @method \SilverStripe\ORM\DataList|\App\Maps\MapPOI[] POIs()
 */
class MapLayer extends DataObject
{
    private static $db = [
        "Title" => "Varchar(255)",
        "Description" => "Text",
        "Active" => "Boolean",
        "LayerColor" => "Varchar(7)",
        "SortOrder" => "Int",
    ];

    private static $has_one = [
        "Parent" => Map::class,
        "Image" => Image::class,
    ];

    private static $has_many = [
        "POIs" => MapPOI::class,
    ];

    private static $cascade_deletes = [
        'POIs',
    ];

    private static $defaults = [
        "Active" => true,
    ];

    private static $default_sort = 'SortOrder ASC, ID ASC';

    private static $table_name = 'MapLayer';
    private static $singular_name = "Lageplan-Ebene (alt)";
    private static $plural_name = "Lageplan-Ebenen (alt)";
}
