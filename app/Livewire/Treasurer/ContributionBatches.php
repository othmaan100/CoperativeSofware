<?php

namespace App\Livewire\Treasurer;

use App\Models\ContributionBatch;
use App\Models\Member;
use App\Support\SpreadsheetReader;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ContributionBatches extends Component
{
    use WithFileUploads, WithPagination;

    public string $period = '';

    public $file;

    public function mount(): void
    {
        abort_unless(Auth::user()->can('post_contribution_batch'), 403);
        $this->period = now()->format('Y-m');
    }

    protected function rules(): array
    {
        return [
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'file' => ['required', 'file', 'extensions:csv,txt,xlsx', 'mimes:csv,txt,xlsx,zip', 'max:5120'],
        ];
    }

    /** The payroll schedule's column headings, as the bursary sends them. */
    public const TEMPLATE_HEADERS = ['S/NO', 'STAFF NO.', 'IPPIS NO.', 'FULL NAME', 'STAFF COOPERATIVE SOCIETY LIMITED-CONTRIBUTORY SAVINGS'];

    /**
     * Find each column by its heading. Headings are compared with spaces and
     * punctuation removed, so "STAFF NO.", "Staff No" and "staff_id" all work,
     * and the long savings heading is found by its key word. The older
     * staff_id,amount,shares layout is still read.
     */
    protected static function columnIndexes(array $header): array
    {
        $keys = array_map(fn ($h) => preg_replace('/[^a-z0-9]/', '', strtolower((string) $h)), $header);

        $find = function (callable $test) use ($keys) {
            foreach ($keys as $index => $key) {
                if ($key !== '' && $test($key)) {
                    return $index;
                }
            }

            return false;
        };

        return [
            'staff' => $find(fn ($k) => in_array($k, ['staffno', 'staffnumber', 'staffid'], true)),
            'ippis' => $find(fn ($k) => str_starts_with($k, 'ippis')),
            'name' => $find(fn ($k) => in_array($k, ['fullname', 'name', 'membername'], true)),
            'amount' => $find(fn ($k) => $k === 'amount' || str_contains($k, 'savings') || str_contains($k, 'contribut')),
            'shares' => $find(fn ($k) => $k === 'shares'),
        ];
    }

    /**
     * Why a file can't be read, or null if its headings are fine.
     */
    public static function headerProblem(string $fullPath): ?string
    {
        try {
            [, $columns] = self::locateHeader(SpreadsheetReader::rows($fullPath));
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }

        $missing = array_keys(array_filter([
            'STAFF NO. or IPPIS NO.' => $columns['staff'] === false && $columns['ippis'] === false,
            'STAFF COOPERATIVE SOCIETY LIMITED-CONTRIBUTORY SAVINGS' => $columns['amount'] === false,
        ]));

        return $missing === [] ? null
            : 'The file has no '.implode(' or ', $missing).' column. The sheet must have a heading row with: '.implode(', ', self::TEMPLATE_HEADERS).'.';
    }

    /**
     * The heading row and its columns. The headings are usually the first
     * row, but a payroll sheet may have title lines above them, so the first
     * 20 rows are searched for one naming the amount and the Staff No. or
     * the IPPIS No.
     *
     * @return array{0: int, 1: array}
     */
    protected static function locateHeader(array $sheet): array
    {
        $first = self::columnIndexes($sheet[0] ?? []);

        foreach (array_slice($sheet, 0, 20, true) as $index => $row) {
            $columns = self::columnIndexes($row);
            if (($columns['staff'] !== false || $columns['ippis'] !== false) && $columns['amount'] !== false) {
                return [$index, $columns];
            }
        }

        return [0, $first];
    }

    /** "30,000.00", " ₦30,000 " and "30000" all read as 30000. */
    protected static function cleanAmount(string $value): string
    {
        return preg_replace('/[^0-9.\-]/', '', $value);
    }

    /**
     * Reads the payroll deduction schedule (S/NO, STAFF NO., IPPIS NO., FULL
     * NAME, CONTRIBUTORY SAVINGS) — shared by both the initial upload and a
     * corrected re-upload. Rows with neither a Staff No. nor an IPPIS No.
     * (such as the schedule's grand-total line) are skipped. A row with no
     * Staff No., or one that matches no active member, is matched by its
     * IPPIS No. instead, and says so.
     */
    public static function parseRows(string $fullPath): array
    {
        $rows = [];
        $sheet = SpreadsheetReader::rows($fullPath);
        [$headerIndex, $columns] = self::locateHeader($sheet);
        $seenMembers = [];

        if (($columns['staff'] === false && $columns['ippis'] === false) || $columns['amount'] === false) {
            return [];
        }

        // Non-breaking spaces (common in Excel) are trimmed like ordinary ones.
        $cell = fn (array $line, string $column) => $columns[$column] !== false ? trim(str_replace("\u{00A0}", ' ', (string) ($line[$columns[$column]] ?? ''))) : '';

        foreach (array_slice($sheet, $headerIndex + 1) as $line) {

            $staffId = $cell($line, 'staff');
            $fileIppis = $cell($line, 'ippis');
            if ($staffId === '' && $fileIppis === '') {
                continue;
            }

            $fileName = preg_replace('/\s+/', ' ', $cell($line, 'name'));
            $amount = self::cleanAmount($cell($line, 'amount'));
            $shares = $cell($line, 'shares');

            $member = $staffId !== '' ? Member::query()->where('staff_id', $staffId)->where('status', 'active')->first() : null;
            $note = null;
            $error = null;

            if (! $member && $fileIppis !== '') {
                $byIppis = self::membersWithIppis($fileIppis);
                if ($byIppis->count() > 1) {
                    $error = "More than one active member has IPPIS No. {$fileIppis}. Add the Staff No. to this row.";
                } elseif ($member = $byIppis->first()) {
                    $note = $staffId === ''
                        ? "Matched by IPPIS No. — Staff No. {$member->staff_id}."
                        : "Matched by IPPIS No. — the member's Staff No. on record is {$member->staff_id}.";
                }
            }

            if ($error !== null) {
                // Already explained above.
            } elseif (! $member) {
                $error = $staffId === ''
                    ? "No active member has IPPIS No. {$fileIppis}."
                    : 'No active member found for this Staff No. or IPPIS No.';
            } elseif (isset($seenMembers[$member->id])) {
                $error = "This member already appears on row {$seenMembers[$member->id]} of this file.";

                // Same Staff No. twice: if this row's IPPIS No. belongs to someone
                // else, the Staff No. is probably mistyped. Say who, but leave the
                // row held back for the Treasurer to fix.
                if ($staffId !== '' && $fileIppis !== '') {
                    $other = self::membersWithIppis($fileIppis);
                    if ($other->count() === 1 && $other->first()->id !== $member->id) {
                        $owner = $other->first();
                        $error = "Staff No. {$staffId} is already on row {$seenMembers[$member->id]}. IPPIS No. {$fileIppis} on this row belongs to {$owner->full_name} ({$owner->staff_id}); the Staff No. may be wrong.";
                    }
                }
            } elseif (! is_numeric($amount) || (float) $amount <= 0) {
                $error = 'Amount must be a positive number.';
            } elseif ($shares !== '' && (! ctype_digit($shares) || (int) $shares < 0)) {
                $error = 'Shares must be zero or a positive whole number.';
            }

            if ($member && ! isset($seenMembers[$member->id])) {
                $seenMembers[$member->id] = count($rows) + 1;
            }

            $rows[] = [
                // The schedule may give only the IPPIS No.; then show the matched member's Staff No.
                'staff_id' => $staffId !== '' ? $staffId : ($member?->staff_id ?? ''),
                'file_name' => $fileName !== '' ? $fileName : null,
                'file_ippis' => $fileIppis !== '' ? $fileIppis : null,
                'amount' => is_numeric($amount) ? (float) $amount : null,
                'shares' => $shares !== '' && ctype_digit($shares) ? (int) $shares : 0,
                'member_id' => $member?->id,
                'member_name' => $member?->full_name,
                // From the matched member's own record, so the Treasurer can
                // compare it with the IPPIS No. on the schedule.
                'ippis_number' => $member?->ippis_number,
                'matched' => $error === null,
                'note' => $error === null ? $note : null,
                'error' => $error,
                'warnings' => [],
            ];
        }

        // The same IPPIS No. on more than one row is worth a second look, even
        // when each row matched by its own Staff No.
        $byFileIppis = [];
        foreach ($rows as $index => $row) {
            if ($row['file_ippis'] !== null) {
                $byFileIppis[self::normalizeIppis($row['file_ippis'])][] = $index;
            }
        }
        foreach ($byFileIppis as $indexes) {
            if (count($indexes) < 2) {
                continue;
            }
            foreach ($indexes as $index) {
                $others = array_map(fn ($i) => $i + 1, array_values(array_diff($indexes, [$index])));
                $rows[$index]['warnings'][] = "IPPIS No. {$rows[$index]['file_ippis']} also appears on row".(count($others) > 1 ? 's ' : ' ').implode(', ', $others).'.';
            }
        }

        return $rows;
    }

    /** IPPIS numbers compared ignoring letter case and spaces ("ti 53653" = "TI53653"). */
    protected static function normalizeIppis(string $ippis): string
    {
        return strtoupper(str_replace(' ', '', $ippis));
    }

    /** Up to two active members with this IPPIS No. (two means it is shared). */
    protected static function membersWithIppis(string $ippis): \Illuminate\Support\Collection
    {
        return Member::query()
            ->whereRaw("UPPER(REPLACE(ippis_number, ' ', '')) = ?", [self::normalizeIppis($ippis)])
            ->where('status', 'active')
            ->limit(2)
            ->get();
    }

    public function processUpload(): void
    {
        $validated = $this->validate();

        $storedPath = $this->file->store('contribution-batches', 'local');
        $fullPath = Storage::disk('local')->path($storedPath);

        if ($problem = self::headerProblem($fullPath)) {
            Storage::disk('local')->delete($storedPath);
            $this->addError('file', $problem);

            return;
        }

        $rows = self::parseRows($fullPath);

        $matchedAmount = collect($rows)->where('matched', true)->sum('amount');
        $flaggedCount = collect($rows)->where('matched', false)->count();

        $batch = ContributionBatch::create([
            'period' => $validated['period'],
            'uploaded_by' => Auth::id(),
            'file_path' => $storedPath,
            'total_amount' => $matchedAmount,
            'total_records' => count($rows),
            'status' => 'validated',
            'rows' => $rows,
            'validation_errors' => $flaggedCount > 0 ? ['flagged_count' => $flaggedCount] : null,
        ]);

        $this->reset(['file']);
        $this->redirectRoute('treasurer.contribution-batches.show', $batch, navigate: true);
    }

    public function downloadTemplate(): StreamedResponse
    {
        $members = Member::query()
            ->where('status', 'active')
            ->orderBy('department')
            ->orderBy('full_name')
            ->get(['staff_id', 'full_name', 'approved_monthly_contribution', 'ippis_number']);

        $filename = 'Saving Staff Cooperative Society Limited - '.now()->format('F Y').'.csv';

        return response()->streamDownload(function () use ($members) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, self::TEMPLATE_HEADERS);

            $total = 0.0;
            foreach ($members->values() as $index => $member) {
                $amount = (float) $member->approved_monthly_contribution;
                $total += $amount;

                fputcsv($handle, [
                    $index + 1,
                    $member->staff_id,
                    $member->ippis_number,
                    strtoupper((string) $member->full_name),
                    number_format($amount, 2),
                ]);
            }

            // The schedule's grand-total line; it has no Staff No., so it is
            // skipped when the file is uploaded back.
            fputcsv($handle, ['', '', '', '', number_format($total, 2)]);

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    #[Layout('layouts.app')]
    public function render()
    {
        return view('livewire.treasurer.contribution-batches', [
            'batches' => ContributionBatch::query()->with('uploadedBy')->latest()->paginate(15),
        ]);
    }
}
