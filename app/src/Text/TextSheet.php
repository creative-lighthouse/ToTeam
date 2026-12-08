<?php

namespace App\Text;

/**
 * Inhalt einer Tabellen-Seite (Seitentyp `sheet`, angelehnt an Google
 * Tabellen) als JSON:
 *
 *   {
 *     "type": "sheet",
 *     "rows": 100, "cols": 26,                 // Größe des Rasters
 *     "colWidths": {"0": 140},                 // Spaltenindex => Breite in px
 *     "freezeRows": 1, "freezeCols": 0,        // fixierte Zeilen/Spalten
 *     "cells": {
 *       "A1": {
 *         "v": "Text, Zahl oder =FORMEL",       // Eingabe
 *         "c": "42",                             // berechnete Anzeige (nur Formeln, vom Client)
 *         "s": {"b":1,"i":1,"u":1,"st":1,"al":"center","c":"#aa0000","bg":"#ffee00","f":"currency","wr":1}
 *       }
 *     }
 *   }
 *
 * Formeln rechnet der Browser (utils/sheetFormula.js) und schickt das Ergebnis
 * als `c` mit — der Server nutzt es nur als Text für Suche und Export.
 */
class TextSheet
{
    public const MAX_ROWS = 10000;
    public const MAX_COLS = 200;
    public const MAX_CELLS = 100000;
    public const MAX_VALUE = 10000;
    public const DEFAULT_ROWS = 100;
    public const DEFAULT_COLS = 26;

    public const ALIGNS = ['left', 'center', 'right'];
    public const FORMATS = ['text', 'number', 'currency', 'percent', 'date'];

    public static function empty(): array
    {
        return [
            'type'       => 'sheet',
            'rows'       => self::DEFAULT_ROWS,
            'cols'       => self::DEFAULT_COLS,
            'colWidths'  => (object) [],
            'freezeRows' => 0,
            'freezeCols' => 0,
            'cells'      => (object) [],
        ];
    }

    public static function decode(?string $json): array
    {
        $data = $json ? json_decode($json, true) : null;
        return is_array($data) && ($data['type'] ?? null) === 'sheet' ? self::sanitize($data) : self::empty();
    }

    /** Allowlist-Bereinigung; Ungültiges fällt weg, was gar keine Tabelle ist, wird zur leeren */
    public static function sanitize(array|string|null $data): array
    {
        if (is_string($data)) {
            $data = strlen($data) <= TextContent::MAX_BYTES ? json_decode($data, true) : null;
        }
        if (!is_array($data) || ($data['type'] ?? null) !== 'sheet') {
            return self::empty();
        }

        $rows = max(1, min(self::MAX_ROWS, (int) ($data['rows'] ?? self::DEFAULT_ROWS)));
        $cols = max(1, min(self::MAX_COLS, (int) ($data['cols'] ?? self::DEFAULT_COLS)));

        $widths = [];
        foreach ((array) ($data['colWidths'] ?? []) as $index => $width) {
            if (is_numeric($index) && (int) $index >= 0 && (int) $index < $cols && is_numeric($width)) {
                $widths[(string) (int) $index] = max(30, min(1000, (int) $width));
            }
        }

        $cells = [];
        foreach ((array) ($data['cells'] ?? []) as $ref => $cell) {
            if (count($cells) >= self::MAX_CELLS) {
                break;
            }
            $pos = self::parseRef((string) $ref);
            if (!$pos || $pos[0] >= $rows || $pos[1] >= $cols || !is_array($cell)) {
                continue;
            }
            $clean = [];
            $value = $cell['v'] ?? null;
            if (is_int($value) || is_float($value)) {
                $value = (string) $value;
            }
            if (is_string($value) && $value !== '') {
                $clean['v'] = mb_substr(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '', 0, self::MAX_VALUE);
                if (str_starts_with($clean['v'], '=') && isset($cell['c']) && is_scalar($cell['c'])) {
                    $clean['c'] = mb_substr((string) $cell['c'], 0, self::MAX_VALUE);
                }
            }
            $style = self::cleanStyle($cell['s'] ?? null);
            if ($style) {
                $clean['s'] = $style;
            }
            if ($clean) {
                $cells[self::ref($pos[0], $pos[1])] = $clean;
            }
        }

        return [
            'type'       => 'sheet',
            'rows'       => $rows,
            'cols'       => $cols,
            'colWidths'  => (object) $widths,
            'freezeRows' => max(0, min(10, (int) ($data['freezeRows'] ?? 0), $rows)),
            'freezeCols' => max(0, min(5, (int) ($data['freezeCols'] ?? 0), $cols)),
            'cells'      => (object) $cells,
        ];
    }

    private static function cleanStyle(mixed $style): array
    {
        if (!is_array($style)) {
            return [];
        }
        $clean = [];
        foreach (['b', 'i', 'u', 'st', 'wr'] as $flag) {
            if (!empty($style[$flag])) {
                $clean[$flag] = 1;
            }
        }
        if (in_array($style['al'] ?? null, self::ALIGNS, true)) {
            $clean['al'] = $style['al'];
        }
        if (in_array($style['f'] ?? null, self::FORMATS, true) && $style['f'] !== 'text') {
            $clean['f'] = $style['f'];
        }
        foreach (['c', 'bg'] as $color) {
            if (is_string($style[$color] ?? null) && preg_match('/^#[0-9a-f]{6}$/i', $style[$color])) {
                $clean[$color] = strtolower($style[$color]);
            }
        }
        return $clean;
    }

    // ── Zellbezüge ──────────────────────────────────────────────────────

    /** Spaltenindex (0-basiert) → Buchstaben (0 = A, 26 = AA) */
    public static function colName(int $index): string
    {
        $name = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $name = chr(65 + ($n - 1) % 26) . $name;
        }
        return $name;
    }

    public static function ref(int $row, int $col): string
    {
        return self::colName($col) . ($row + 1);
    }

    /** "B3" → [2, 1] (Zeile, Spalte; 0-basiert) */
    public static function parseRef(string $ref): ?array
    {
        if (!preg_match('/^([A-Z]{1,3})([1-9][0-9]{0,5})$/', strtoupper($ref), $m)) {
            return null;
        }
        $col = 0;
        foreach (str_split($m[1]) as $char) {
            $col = $col * 26 + (ord($char) - 64);
        }
        return [(int) $m[2] - 1, $col - 1];
    }

    // ── Auswertung ──────────────────────────────────────────────────────

    /** Anzeigewert einer Zelle (berechnet bei Formeln) */
    public static function display(array $cell): string
    {
        $value = (string) ($cell['v'] ?? '');
        return str_starts_with($value, '=') ? (string) ($cell['c'] ?? '') : $value;
    }

    /**
     * Genutzter Bereich als 2D-Array von Anzeigewerten (bis zur letzten
     * gefüllten Zeile/Spalte) — für Export und Suche.
     * @return array<int, array<int, string>>
     */
    public static function toRows(array $sheet): array
    {
        $maxRow = -1;
        $maxCol = -1;
        $cells = (array) ($sheet['cells'] ?? []);
        foreach ($cells as $ref => $cell) {
            $pos = self::parseRef((string) $ref);
            if ($pos && self::display((array) $cell) !== '') {
                $maxRow = max($maxRow, $pos[0]);
                $maxCol = max($maxCol, $pos[1]);
            }
        }
        $rows = [];
        for ($r = 0; $r <= $maxRow; $r++) {
            $row = [];
            for ($c = 0; $c <= $maxCol; $c++) {
                $cell = $cells[self::ref($r, $c)] ?? null;
                $row[] = $cell ? self::display((array) $cell) : '';
            }
            $rows[] = $row;
        }
        return $rows;
    }

    public static function plainText(array $sheet): string
    {
        return implode("\n", array_map(fn ($row) => rtrim(implode("\t", $row)), self::toRows($sheet)));
    }

    /** Tabelle aus Zeilen (z.B. CSV-Import); die erste Zeile wird fixiert und fett */
    public static function fromRows(array $rows, bool $header = true): array
    {
        $sheet = self::empty();
        $cells = [];
        $maxCols = 0;
        foreach (array_values($rows) as $r => $row) {
            if ($r >= self::MAX_ROWS) {
                break;
            }
            foreach (array_values((array) $row) as $c => $value) {
                if ($c >= self::MAX_COLS) {
                    break;
                }
                $maxCols = max($maxCols, $c + 1);
                $value = trim((string) $value);
                if ($value === '' && !($header && $r === 0)) {
                    continue;
                }
                $cell = $value !== '' ? ['v' => $value] : [];
                if ($header && $r === 0) {
                    $cell['s'] = ['b' => 1];
                }
                $cells[self::ref($r, $c)] = $cell;
            }
        }
        $sheet['rows'] = max(self::DEFAULT_ROWS, count($rows) + 20);
        $sheet['cols'] = max(self::DEFAULT_COLS, $maxCols);
        $sheet['freezeRows'] = $header && $rows ? 1 : 0;
        $sheet['cells'] = $cells;
        return self::sanitize($sheet);
    }
}
