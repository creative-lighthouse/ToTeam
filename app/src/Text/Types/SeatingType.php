<?php

namespace App\Text\Types;

use App\Maps\Map;

/** Sitzplan als Seite im Notizen-Totem (Inhalt in einer Map, siehe PlanType) */
class SeatingType extends PlanType
{
    public function key(): string
    {
        return 'seating';
    }

    public function label(): string
    {
        return 'Sitzplan';
    }

    public function defaultIcon(): string
    {
        return 'armchair';
    }

    public function permissionGroup(): string
    {
        return 'seating';
    }

    public function mapType(): string
    {
        return Map::TYPE_SEATING;
    }
}
