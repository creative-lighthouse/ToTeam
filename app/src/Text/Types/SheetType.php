<?php

namespace App\Text\Types;

use App\Text\TextPage;
use App\Text\TextSheet;

/**
 * Tabelle (angelehnt an Google Tabellen): Raster mit Zellen, Formatierung und
 * Formeln, gespeichert als JSON ({@see TextSheet}) statt als TipTap-Dokument.
 */
class SheetType extends TextPageType
{
    public function key(): string
    {
        return 'sheet';
    }

    public function permissionGroup(): string
    {
        return 'sheets';
    }

    public function label(): string
    {
        return 'Tabelle';
    }

    public function defaultIcon(): string
    {
        return 'sheet';
    }

    public function emptyContent(): array
    {
        return TextSheet::empty();
    }

    public function decodeContent(?string $json): array
    {
        return TextSheet::decode($json);
    }

    public function sanitizeContent(TextPage $page, array|string|null $raw): array
    {
        return TextSheet::sanitize($raw);
    }

    public function plainText(TextPage $page, array $content): string
    {
        return TextSheet::plainText($content);
    }
}
