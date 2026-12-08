<?php

namespace App\Text\Types;

use App\Text\TextAccess;
use App\Text\TextPage;
use App\Text\TextProtocol;

/**
 * Freies Dokument (Notion-artiger Editor). Optional mit einem Termin
 * verknüpft — dann ist es ein Protokoll mit Datum und Anwesenheit
 * ({@see TextProtocol}, unter `TypeData.Protocol`).
 */
class DocumentType extends TextPageType
{
    public function key(): string
    {
        return 'document';
    }

    public function label(): string
    {
        return 'Dokument';
    }

    public function apiData(TextPage $page, TextAccess $access): array
    {
        return ['Protocol' => TextProtocol::apiData($page)];
    }
}
