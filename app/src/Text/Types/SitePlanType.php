<?php

namespace App\Text\Types;

use App\Maps\Map;

/** Lageplan als Seite im Text-Totem (Inhalt in einer Map, siehe PlanType) */
class SitePlanType extends PlanType
{
    public function key(): string
    {
        return 'siteplan';
    }

    public function label(): string
    {
        return 'Lageplan';
    }

    public function defaultIcon(): string
    {
        return 'map';
    }

    public function permissionGroup(): string
    {
        return 'siteplans';
    }

    public function mapType(): string
    {
        return Map::TYPE_MAP;
    }
}
