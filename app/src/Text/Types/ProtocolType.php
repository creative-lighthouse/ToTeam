<?php

namespace App\Text\Types;

/**
 * Protokoll einer Sitzung: Datum, verknüpfter Termin, Anwesende, Beschlüsse
 * (Block `decision` im Inhalt).
 */
class ProtocolType extends TextPageType
{
    public function key(): string
    {
        return 'protocol';
    }

    public function label(): string
    {
        return 'Protokoll';
    }

    public function defaultIcon(): string
    {
        return 'notebook-pen';
    }
}
