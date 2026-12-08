<?php

namespace App\Text\Types;

/** Freies Dokument (Notion-artiger Editor) */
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
}
