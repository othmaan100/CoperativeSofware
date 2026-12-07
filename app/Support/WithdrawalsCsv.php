<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The withdrawal-requests CSV shared by the Treasurer's and Chairman's
 * pages: who, the bank details the member gave, amounts, status and dates,
 * with a total line.
 */
class WithdrawalsCsv
{
    public static function download(Collection $requests, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($requests) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['S/N', 'Member', 'Staff No.', 'Type', 'Savings Account', 'Bank Name', 'Account Number', 'Account Name',
                'Requested', 'Approved', 'Status', 'Requested At', 'Disbursed At']);

            foreach ($requests->values() as $index => $request) {
                fputcsv($handle, [
                    $index + 1,
                    $request->member->full_name,
                    $request->member->staff_id,
                    $request->isComplete() ? 'Complete' : 'Partial',
                    $request->account?->product?->name,
                    $request->bank_name,
                    Csv::text($request->account_number),
                    $request->account_name,
                    number_format((float) $request->requested_amount, 2, '.', ''),
                    $request->approved_amount !== null ? number_format((float) $request->approved_amount, 2, '.', '') : '',
                    ucwords(str_replace('_', ' ', $request->status)),
                    $request->requested_at?->format('Y-m-d H:i'),
                    $request->disbursed_at?->format('Y-m-d H:i'),
                ]);
            }

            $total = $requests->sum(fn ($r) => (float) ($r->approved_amount ?? $r->requested_amount));
            fputcsv($handle, ['', 'TOTAL ('.$requests->count().')', '', '', '', '', '', '', '', number_format($total, 2, '.', ''), '', '', '']);

            fclose($handle);
        }, $filename, ['Content-Type' => 'text/csv']);
    }
}
