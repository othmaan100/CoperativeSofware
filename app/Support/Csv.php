<?php

namespace App\Support;

class Csv
{
    /**
     * Read the header row as lowercase, trimmed column names. Strips the
     * UTF-8 byte-order mark Excel adds when saving as "CSV UTF-8", which
     * would otherwise glue itself to the first column name.
     */
    public static function readHeader($handle): array
    {
        $header = fgetcsv($handle) ?: [];

        if (isset($header[0])) {
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
        }

        return array_map(fn ($h) => strtolower(trim((string) $h)), $header);
    }

    /**
     * A number that must stay as typed when the CSV is opened in Excel.
     * Account numbers like 0123456789 would otherwise lose the leading zero
     * (or show as 1.23E+09), so all-digit values are written as
     * ="0123456789", which Excel shows as text. Anything else is unchanged.
     */
    public static function text(?string $value): string
    {
        $value = trim((string) $value);

        return $value !== '' && ctype_digit($value) ? '="'.$value.'"' : $value;
    }

    /**
     * Parse an uploaded date into Y-m-d, or null if it isn't a real date.
     * Slashed dates are read day-first (01/07/2025 = 1 July 2025), as written
     * in Nigeria — PHP's own parsing would read that as 7 January.
     */
    public static function parseDate(string $value, string $order = 'dmy'): ?string
    {
        $value = trim($value);
        // Excel often adds a time of day: "15/03/1985 00:00" or "1985-03-15 0:00:00".
        $value = trim(preg_replace('/[ T]\d{1,2}:\d{2}(:\d{2})?(\s*[AaPp][Mm])?$/', '', $value));

        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})$/', $value, $m)) {
            [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{2}|\d{4})$#', $value, $m)) {
            [$first, $second, $year] = [(int) $m[1], (int) $m[2], self::fullYear($m[3])];
            [$day, $month] = $order === 'mdy' ? [$second, $first] : [$first, $second];
        } elseif (preg_match('/^(\d{1,2})[\s\/.-]*([A-Za-z]{3,9})\.?[\s\/.,-]*(\d{2}|\d{4})$/', $value, $m)) {
            // 15-Mar-1985, 15 March 1985, 15-Mar-85
            [$day, $month, $year] = [(int) $m[1], self::monthNumber($m[2]), self::fullYear($m[3])];
        } elseif (preg_match('/^([A-Za-z]{3,9})\.?[\s\/.-]*(\d{1,2})(?:st|nd|rd|th)?[\s,\/.-]+(\d{4})$/', $value, $m)) {
            // March 15, 1985 / Mar 15 1985
            [$day, $month, $year] = [(int) $m[2], self::monthNumber($m[1]), (int) $m[3]];
        } elseif (preg_match('/^\d{5}$/', $value) && (int) $value >= 10000 && (int) $value <= 80000) {
            // An Excel date serial number (days since 30/12/1899), from a cell formatted as a number.
            return \Illuminate\Support\Carbon::create(1899, 12, 30)->addDays((int) $value)->toDateString();
        } else {
            return null;
        }

        return $month !== null && checkdate($month, $day, $year) ? sprintf('%04d-%02d-%02d', $year, $month, $day) : null;
    }

    /**
     * Work out whether a file writes dates day-first (15/03/1985) or, as Excel
     * does on a US-set computer, month-first (3/15/1985). Any value whose first
     * number is over 12 proves day-first; second number over 12 proves
     * month-first. Returns 'dmy', 'mdy', 'mixed' (both seen) or null when every
     * date could be either.
     */
    public static function detectDateOrder(iterable $values): ?string
    {
        $dayFirst = $monthFirst = false;

        foreach ($values as $value) {
            if (preg_match('#^\s*(\d{1,2})[/.-](\d{1,2})[/.-](\d{2}|\d{4})\b#', (string) $value, $m)) {
                $dayFirst = $dayFirst || (int) $m[1] > 12;
                $monthFirst = $monthFirst || (int) $m[2] > 12;
            }
        }

        return match (true) {
            $dayFirst && $monthFirst => 'mixed',
            $dayFirst => 'dmy',
            $monthFirst => 'mdy',
            default => null,
        };
    }

    /** A two-digit year as a full year: up to this year means 20xx, otherwise 19xx. */
    protected static function fullYear(string $year): int
    {
        if (strlen($year) === 4) {
            return (int) $year;
        }

        return (int) $year <= (int) now()->format('y') ? 2000 + (int) $year : 1900 + (int) $year;
    }

    protected static function monthNumber(string $name): ?int
    {
        $index = array_search(strtolower(substr($name, 0, 3)), ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'], true);

        return $index === false ? null : $index + 1;
    }
}
