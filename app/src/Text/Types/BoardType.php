<?php

namespace App\Text\Types;

use App\Maps\Map;

/** Board als Seite im Notizen-Totem (Inhalt in einer Map, siehe PlanType) */
class BoardType extends PlanType
{
    public function key(): string
    {
        return 'board';
    }

    public function label(): string
    {
        return 'Board';
    }

    public function defaultIcon(): string
    {
        return 'presentation';
    }

    public function permissionGroup(): string
    {
        return 'boards';
    }

    public function mapType(): string
    {
        return Map::TYPE_BOARD;
    }
}
