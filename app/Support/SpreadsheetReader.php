<?php

namespace App\Support;

use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Reads an uploaded CSV or Excel (.xlsx) file into plain rows of cell text.
 * Only the first worksheet of a workbook is read. Uses PHP's own zip and
 * XML extensions, so no spreadsheet library is needed on the server.
 */
class SpreadsheetReader
{
    /** @return array<int, array<int, string>> */
    public static function rows(string $path): array
    {
        return self::isXlsx($path) ? self::xlsxRows($path) : self::csvRows($path);
    }

    /** An .xlsx file is a zip archive; a CSV is plain text. */
    public static function isXlsx(string $path): bool
    {
        $handle = fopen($path, 'rb');
        $signature = $handle ? fread($handle, 4) : '';
        if ($handle) {
            fclose($handle);
        }

        return $signature === "PK\x03\x04";
    }

    protected static function csvRows(string $path): array
    {
        $rows = [];
        $handle = fopen($path, 'r');

        while (($line = fgetcsv($handle)) !== false) {
            $rows[] = array_map(fn ($cell) => (string) $cell, $line);
        }
        fclose($handle);

        // Excel's "CSV UTF-8" adds a byte-order mark to the first cell.
        if (isset($rows[0][0])) {
            $rows[0][0] = preg_replace('/^\xEF\xBB\xBF/', '', $rows[0][0]);
        }

        return $rows;
    }

    protected static function xlsxRows(string $path): array
    {
        if (! class_exists(ZipArchive::class)) {
            throw new RuntimeException('Excel files cannot be read on this server (the PHP zip extension is missing). Please save the file as CSV and upload that instead.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException('The Excel file could not be opened. It may be damaged, or saved in the older .xls format — please save it as .xlsx or CSV.');
        }

        try {
            $sharedStrings = self::sharedStrings($zip);
            $sheetXml = $zip->getFromName(self::firstSheetPath($zip));

            if ($sheetXml === false) {
                throw new RuntimeException('The Excel file has no worksheet to read.');
            }

            return self::sheetRows($sheetXml, $sharedStrings);
        } finally {
            $zip->close();
        }
    }

    /** The workbook's first sheet, as listed in the workbook (not by file name). */
    protected static function firstSheetPath(ZipArchive $zip): string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');

        if ($workbook && $rels
            && preg_match('/<(?:\w+:)?sheet\b[^>]*\br:id="([^"]+)"/', $workbook, $sheet)
            && preg_match('/<Relationship\b[^>]*\bId="'.preg_quote($sheet[1], '/').'"[^>]*>/', $rels, $relationship)
            && preg_match('/\bTarget="([^"]+)"/', $relationship[0], $target)) {
            $file = ltrim($target[1], '/');

            return str_starts_with($file, 'xl/') ? $file : 'xl/'.$file;
        }

        return 'xl/worksheets/sheet1.xml';
    }

    protected static function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }

        $strings = [];
        $reader = new XMLReader;
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT);

        $current = null;
        $inPhonetic = false;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                if ($reader->localName === 'si') {
                    $current = '';
                } elseif ($reader->localName === 'rPh') {
                    $inPhonetic = ! $reader->isEmptyElement;
                } elseif ($reader->localName === 't' && $current !== null && ! $inPhonetic) {
                    $current .= $reader->readString();
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->localName === 'rPh') {
                    $inPhonetic = false;
                } elseif ($reader->localName === 'si') {
                    $strings[] = $current;
                    $current = null;
                }
            }
        }
        $reader->close();

        return $strings;
    }

    protected static function sheetRows(string $xml, array $sharedStrings): array
    {
        $rows = [];
        $reader = new XMLReader;
        $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);

        $row = null;
        $rowNumber = 0;
        $cellColumn = 0;
        $cellType = '';
        $cellValue = '';
        $inCell = false;

        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT) {
                switch ($reader->localName) {
                    case 'row':
                        $rowNumber = (int) ($reader->getAttribute('r') ?: $rowNumber + 1);
                        $row = [];
                        $cellColumn = -1;
                        if ($reader->isEmptyElement) {
                            $rows[$rowNumber] = [];
                            $row = null;
                        }
                        break;
                    case 'c':
                        $reference = (string) $reader->getAttribute('r');
                        $cellColumn = $reference !== '' ? self::columnIndex($reference) : $cellColumn + 1;
                        $cellType = (string) $reader->getAttribute('t');
                        $cellValue = '';
                        $inCell = ! $reader->isEmptyElement;
                        break;
                    case 'v':
                        if ($inCell) {
                            $cellValue = $reader->readString();
                        }
                        break;
                    case 't':
                        if ($inCell && $cellType === 'inlineStr') {
                            $cellValue .= $reader->readString();
                        }
                        break;
                }
            } elseif ($reader->nodeType === XMLReader::END_ELEMENT) {
                if ($reader->localName === 'c' && $inCell && $row !== null) {
                    $row[$cellColumn] = self::cellText($cellType, $cellValue, $sharedStrings);
                    $inCell = false;
                } elseif ($reader->localName === 'row' && $row !== null) {
                    $rows[$rowNumber] = $row;
                    $row = null;
                }
            }
        }
        $reader->close();

        // Fill skipped cells and rows so positions line up like a CSV.
        $result = [];
        $lastRow = $rows === [] ? 0 : max(array_keys($rows));
        for ($r = 1; $r <= $lastRow; $r++) {
            $cells = $rows[$r] ?? [];
            $line = [];
            $lastColumn = $cells === [] ? -1 : max(array_keys($cells));
            for ($c = 0; $c <= $lastColumn; $c++) {
                $line[] = $cells[$c] ?? '';
            }
            $result[] = $line;
        }

        return $result;
    }

    protected static function cellText(string $type, string $value, array $sharedStrings): string
    {
        return match ($type) {
            's' => (string) ($sharedStrings[(int) $value] ?? ''),
            'b' => $value === '1' ? 'TRUE' : 'FALSE',
            'inlineStr', 'str', 'e' => $value,
            // Numbers are stored unformatted; tidy floating-point noise such
            // as 29999.999999999996 so amounts read as typed.
            default => is_numeric($value) && str_contains(strtolower($value), 'e') === false && str_contains($value, '.')
                ? rtrim(rtrim(number_format(round((float) $value, 6), 6, '.', ''), '0'), '.')
                : $value,
        };
    }

    /** "A1" → 0, "E7" → 4, "AA3" → 26. */
    protected static function columnIndex(string $reference): int
    {
        $letters = strtoupper(preg_replace('/[^A-Za-z]/', '', $reference));
        $index = 0;
        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }
}
