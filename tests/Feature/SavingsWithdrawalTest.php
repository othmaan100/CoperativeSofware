<?php

namespace Tests\Feature;

use App\Livewire\Chairman\WithdrawalsAuthorization;
use App\Livewire\Savings\MySavings;
use App\Livewire\Savings\RequestCompleteWithdrawal;
use App\Livewire\Savings\RequestWithdrawal;
use App\Livewire\Savings\ReversalsBoard;
use App\Livewire\Savings\SavingsStatement;
use App\Livewire\Treasurer\ContributionBatches;
use App\Livewire\Treasurer\ContributionBatchShow;
use App\Livewire\Treasurer\InitiateDeceasedDisbursement;
use App\Livewire\Treasurer\PendingApplications;
use App\Livewire\Treasurer\VoluntaryDeposits;
use App\Livewire\Treasurer\WithdrawalsReview;
use App\Livewire\Savings\WithdrawalConditionsManager;
use App\Models\Member;
use App\Models\SavingsAccount;
use App\Models\SavingsProduct;
use App\Models\SavingsTransaction;
use App\Models\Setting;
use App\Models\User;
use App\Models\WithdrawalRequest;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SavingsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\TestCase;

class SavingsWithdrawalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(SettingsSeeder::class);
        $this->seed(SavingsSeeder::class);
    }

    protected function makeActiveMember(array $overrides = []): Member
    {
        $user = User::factory()->create();
        $user->assignRole('member');

        return Member::factory()->create(array_merge([
            'user_id' => $user->id,
            'status' => 'active',
        ], $overrides));
    }

    public function test_member_approval_auto_opens_a_regular_savings_account(): void
    {
        $applicantUser = User::factory()->create();
        $applicantUser->assignRole('applicant');

        $member = Member::factory()->create([
            'user_id' => $applicantUser->id,
            'status' => 'pending',
            'approved_at' => null,
            'membership_no' => null,
        ]);

        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        Livewire::actingAs($treasurer)
            ->test(PendingApplications::class)
            ->call('openApprove', $member->id)
            ->set('approved_monthly_contribution', (string) $member->preferred_monthly_contribution)
            ->set('application_fee_paid', true)
            ->set('fee_override_note', 'Test override.')
            ->call('approve');

        $account = SavingsAccount::query()->where('member_id', $member->id)->first();

        $this->assertNotNull($account, 'Approving a member must auto-open a Regular Savings account.');
        $this->assertSame('0.00', (string) $account->balance);
    }

    public function test_contribution_batch_upload_validate_and_post_flow(): void
    {
        $matched = $this->makeActiveMember(['staff_id' => 'FCET-2001']);
        $unmatchedStaffId = 'FCET-9999';

        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        $csv = "staff_id,amount\nFCET-2001,6000\n{$unmatchedStaffId},4000\n";
        $file = UploadedFile::fake()->createWithContent('contributions.csv', $csv);

        $component = Livewire::actingAs($treasurer)
            ->test(ContributionBatches::class)
            ->set('period', '2026-09')
            ->set('file', $file)
            ->call('processUpload');

        $batch = \App\Models\ContributionBatch::firstOrFail();
        $this->assertSame('validated', $batch->status);
        $this->assertSame(2, $batch->total_records);
        $this->assertEquals(6000, (float) $batch->total_amount, 'Only the matched row should count toward total_amount.');
        $this->assertCount(1, $batch->flaggedRows());

        Livewire::actingAs($treasurer)
            ->test(ContributionBatchShow::class, ['batch' => $batch])
            ->call('post');

        $batch->refresh();
        $this->assertSame('posted', $batch->status);

        $account = SavingsAccount::query()->where('member_id', $matched->id)->first();
        $this->assertEquals(6000, (float) $account->balance);
        $this->assertSame(1, $account->transactions()->count());
        $this->assertSame('contribution_deduction', $account->transactions()->first()->type);
    }

    public function test_contribution_csv_saved_by_excel_with_a_byte_order_mark_still_matches(): void
    {
        $this->makeActiveMember(['staff_id' => 'FCET-2201']);
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        $file = UploadedFile::fake()->createWithContent('contributions.csv', "\xEF\xBB\xBFstaff_id,amount\nFCET-2201,6000\n");
        Livewire::actingAs($treasurer)->test(ContributionBatches::class)
            ->set('period', '2026-09')->set('file', $file)->call('processUpload');

        $this->assertCount(1, \App\Models\ContributionBatch::firstOrFail()->matchedRows());
    }

    public function test_posting_without_a_regular_savings_product_shows_an_error_instead_of_a_404(): void
    {
        $this->makeActiveMember(['staff_id' => 'FCET-2101']);
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        $file = UploadedFile::fake()->createWithContent('contributions.csv', "staff_id,amount\nFCET-2101,6000\n");
        Livewire::actingAs($treasurer)->test(ContributionBatches::class)
            ->set('period', '2026-09')->set('file', $file)->call('processUpload');

        $batch = \App\Models\ContributionBatch::firstOrFail();
        SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->update(['code' => 'missing']);

        Livewire::actingAs($treasurer)
            ->test(ContributionBatchShow::class, ['batch' => $batch])
            ->call('post')
            ->assertOk()
            ->assertSee('Regular Savings product is not set up');

        $this->assertSame('validated', $batch->fresh()->status, 'The batch must stay unposted so it can be retried.');
    }

    public function test_contribution_template_lists_only_active_members_with_their_approved_amount(): void
    {
        $active = $this->makeActiveMember(['staff_id' => 'FCET-4001', 'approved_monthly_contribution' => 7500, 'ippis_number' => 'IPPIS-55501']);

        $pendingUser = User::factory()->create();
        $pendingUser->assignRole('applicant');
        Member::factory()->create(['user_id' => $pendingUser->id, 'staff_id' => 'FCET-4002', 'status' => 'pending']);

        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        $this->actingAs($treasurer);

        $response = (new ContributionBatches())->downloadTemplate();
        ob_start();
        $response->sendContent();
        $content = ob_get_clean();

        $this->assertStringContainsString('FCET-4001', $content);
        $this->assertStringContainsString('"7,500.00"', $content);
        $this->assertStringContainsString('IPPIS-55501', $content, 'The template should include each member\'s IPPIS Number.');
        $this->assertStringContainsString(strtoupper($active->full_name), $content);
        $this->assertStringNotContainsString('FCET-4002', $content, 'Pending (non-active) members must not appear in the template.');

        // The payroll schedule layout: S/NO, STAFF NO., IPPIS NO., FULL NAME, savings — with a grand-total line.
        $lines = array_values(array_filter(explode("\n", trim($content))));
        $this->assertSame(['S/NO', 'STAFF NO.', 'IPPIS NO.', 'FULL NAME', 'STAFF COOPERATIVE SOCIETY LIMITED-CONTRIBUTORY SAVINGS'], str_getcsv($lines[0]));
        $this->assertSame('1', str_getcsv($lines[1])[0]);
        $this->assertSame(['', '', '', '', '7,500.00'], str_getcsv(end($lines)));
    }

    public function test_the_payroll_savings_schedule_uploads_as_sent_by_the_bursary(): void
    {
        $byStaffNo = $this->makeActiveMember(['staff_id' => 'FCE100141', 'ippis_number' => 'TI53653']);
        $byIppis = $this->makeActiveMember(['staff_id' => 'FCE101029', 'ippis_number' => 'TI54017']);
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        // As exported from the payroll spreadsheet: spaced, comma-formatted
        // amounts, padded cells, a Staff No. typo matched by IPPIS No., a
        // duplicate, an unknown member, and the grand-total line.
        $csv = "\xEF\xBB\xBFS/NO,STAFF NO.,IPPIS NO.,FULL NAME,STAFF COOPERATIVE SOCIETY LIMITED-CONTRIBUTORY SAVINGS\n"
            ."1,FCE100141,TI53653,DR YUNUSA MOHAMMED MADU,\" 30,000.00 \"\n"
            ."2,FCE1001029, TI54017 , AJIYA ABUBAKAR BABA ,\" 100,000.00 \"\n"
            ."3,FCE100141,TI53653,DR YUNUSA MOHAMMED MADU,\" 30,000.00 \"\n"
            ."4,FCE999999,TI00000,UNKNOWN PERSON,\" 5,000.00 \"\n"
            .",,,,\" 165,000.00 \"\n";

        Livewire::actingAs($treasurer)->test(ContributionBatches::class)
            ->set('period', '2026-10')
            ->set('file', UploadedFile::fake()->createWithContent('017-Saving.csv', $csv))
            ->call('processUpload')
            ->assertHasNoErrors();

        $batch = \App\Models\ContributionBatch::firstOrFail();
        $rows = $batch->rows;

        $this->assertSame(4, $batch->total_records, 'The grand-total line must be skipped.');
        $this->assertEquals(130000, (float) $batch->total_amount);

        $this->assertTrue($rows[0]['matched']);
        $this->assertSame($byStaffNo->id, $rows[0]['member_id']);
        $this->assertEquals(30000, $rows[0]['amount']);

        $this->assertTrue($rows[1]['matched'], 'A Staff No. not on record is matched by IPPIS No.');
        $this->assertSame($byIppis->id, $rows[1]['member_id']);
        $this->assertStringContainsString('FCE101029', $rows[1]['note']);
        $this->assertSame('AJIYA ABUBAKAR BABA', $rows[1]['file_name']);

        $this->assertFalse($rows[2]['matched'], 'A member listed twice must not be credited twice.');
        $this->assertStringContainsString('row 1', $rows[2]['error']);

        $this->assertFalse($rows[3]['matched']);
        $this->assertSame('UNKNOWN PERSON', $rows[3]['file_name']);

        Livewire::actingAs($treasurer)
            ->test(ContributionBatchShow::class, ['batch' => $batch])
            ->assertSee('UNKNOWN PERSON')
            ->assertSee("Matched by IPPIS No. — the member's Staff No. on record is FCE101029.")
            ->call('post');

        $this->assertEquals(100000, (float) SavingsAccount::where('member_id', $byIppis->id)->value('balance'));
        $this->assertEquals(30000, (float) SavingsAccount::where('member_id', $byStaffNo->id)->value('balance'));
    }

    public function test_a_schedule_with_only_ippis_numbers_is_matched_by_ippis(): void
    {
        $yunusa = $this->makeActiveMember(['staff_id' => 'FCE100141', 'ippis_number' => 'TI53653']);
        $bundi = $this->makeActiveMember(['staff_id' => 'FCE100142', 'ippis_number' => 'TI146876']);
        $this->makeActiveMember(['staff_id' => 'FCE100150', 'ippis_number' => 'TI77777']);
        $this->makeActiveMember(['staff_id' => 'FCE100151', 'ippis_number' => 'TI77777']);
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        // As the December 2026 schedule was sent: a title line, an empty
        // STAFF NO. column, an "IPPIS/NIN NO." heading and an AMOUNT column.
        $csv = "STAFF COOPERATIVE SOCIETY LIMITED-CONTRIBUTORY SAVINGS - DECEMBER 2026,,,,\n"
            ."S/N,STAFF NO.,IPPIS/NIN NO.,FULL NAME,AMOUNT\n"
            ."1,,TI53653,DR YUNUSA MOHAMMED MADU,\" 100,000.00 \"\n"
            ."2,,ti146876,BUNDI ALHAJI GAMBO,\" 50,000.00 \"\n"
            ."3,,TI99999,NOT A MEMBER,\" 10,000.00 \"\n"
            ."4,,TI77777,TWO MEMBERS SHARE THIS,\" 5,000.00 \"\n"
            .",,,,\" 165,000.00 \"\n";

        Livewire::actingAs($treasurer)->test(ContributionBatches::class)
            ->set('period', '2026-12')
            ->set('file', UploadedFile::fake()->createWithContent('Contribution Savings December 2026.csv', $csv))
            ->call('processUpload')
            ->assertHasNoErrors();

        $batch = \App\Models\ContributionBatch::firstOrFail();
        $rows = $batch->rows;

        $this->assertSame(4, $batch->total_records, 'The title and grand-total lines must be skipped.');
        $this->assertTrue($rows[0]['matched']);
        $this->assertSame($yunusa->id, $rows[0]['member_id']);
        $this->assertSame('FCE100141', $rows[0]['staff_id'], 'The Staff No. on record is shown when the file has none.');
        $this->assertEquals(100000, $rows[0]['amount']);
        $this->assertTrue($rows[1]['matched'], 'IPPIS numbers match whatever their letter case.');
        $this->assertSame($bundi->id, $rows[1]['member_id']);
        $this->assertFalse($rows[2]['matched']);
        $this->assertStringContainsString('No active member has IPPIS No. TI99999', $rows[2]['error']);
        $this->assertFalse($rows[3]['matched']);
        $this->assertStringContainsString('More than one active member', $rows[3]['error']);

        Livewire::actingAs($treasurer)
            ->test(ContributionBatchShow::class, ['batch' => $batch])
            ->assertSee('Matched by IPPIS No. — Staff No. FCE100141.')
            ->call('post');

        $this->assertEquals(100000, (float) SavingsAccount::where('member_id', $yunusa->id)->value('balance'));
        $this->assertEquals(50000, (float) SavingsAccount::where('member_id', $bundi->id)->value('balance'));
    }

    public function test_repeated_ippis_and_staff_numbers_are_pointed_out(): void
    {
        $yunusa = $this->makeActiveMember(['staff_id' => 'FCE100141', 'ippis_number' => 'TI53653', 'full_name' => 'DR YUNUSA MOHAMMED MADU']);
        $ajiya = $this->makeActiveMember(['staff_id' => 'FCE101029', 'ippis_number' => 'TI54017', 'full_name' => 'AJIYA ABUBAKAR BABA']);
        $bundi = $this->makeActiveMember(['staff_id' => 'FCE100142', 'ippis_number' => 'TI146876']);
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        $csv = "S/NO,STAFF NO.,IPPIS NO.,FULL NAME,STAFF COOPERATIVE SOCIETY LIMITED-CONTRIBUTORY SAVINGS\n"
            ."1,FCE100141,TI53653,DR YUNUSA MOHAMMED MADU,\" 30,000.00 \"\n"
            // Ajiya's Staff No. mistyped as Yunusa's; her IPPIS No. is right.
            ."2,FCE100141,TI54017,AJIYA ABUBAKAR BABA,\" 100,000.00 \"\n"
            // Bundi's IPPIS No. mistyped as Yunusa's; his Staff No. is right.
            ."3,FCE100142,ti53653,BUNDI ALHAJI GAMBO,\" 50,000.00 \"\n";

        Livewire::actingAs($treasurer)->test(ContributionBatches::class)
            ->set('period', '2026-12')
            ->set('file', UploadedFile::fake()->createWithContent('schedule.csv', $csv))
            ->call('processUpload')
            ->assertHasNoErrors();

        $batch = \App\Models\ContributionBatch::firstOrFail();
        $rows = $batch->rows;

        $this->assertTrue($rows[0]['matched']);
        $this->assertSame($yunusa->id, $rows[0]['member_id']);
        $this->assertSame(['IPPIS No. TI53653 also appears on row 3.'], $rows[0]['warnings']);

        $this->assertFalse($rows[1]['matched'], 'The row is still held back for the Treasurer to fix.');
        $this->assertSame('Staff No. FCE100141 is already on row 1. IPPIS No. TI54017 on this row belongs to AJIYA ABUBAKAR BABA (FCE101029); the Staff No. may be wrong.', $rows[1]['error']);

        $this->assertTrue($rows[2]['matched'], 'Matched by its own Staff No.');
        $this->assertSame($bundi->id, $rows[2]['member_id']);
        $this->assertSame(['IPPIS No. ti53653 also appears on row 1.'], $rows[2]['warnings']);

        Livewire::actingAs($treasurer)->test(ContributionBatchShow::class, ['batch' => $batch])
            ->assertSee('IPPIS No. TI53653 also appears on row 3.')
            ->assertSee('the Staff No. may be wrong.')
            ->call('post');

        $this->assertEquals(30000, (float) SavingsAccount::where('member_id', $yunusa->id)->value('balance'));
        $this->assertEquals(50000, (float) SavingsAccount::where('member_id', $bundi->id)->value('balance'));
        $this->assertEquals(0, (float) SavingsAccount::where('member_id', $ajiya->id)->value('balance'));
    }

    public function test_a_file_without_the_schedule_headings_is_rejected_with_a_clear_message(): void
    {
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        Livewire::actingAs($treasurer)->test(ContributionBatches::class)
            ->set('period', '2026-10')
            ->set('file', UploadedFile::fake()->createWithContent('wrong.csv', "NAME,VALUE\nA,1\n"))
            ->call('processUpload')
            ->assertHasErrors('file');

        $this->assertSame(0, \App\Models\ContributionBatch::count());
    }

    /**
     * Build an .xlsx the way Excel writes one: text in shared strings (one
     * as rich text), numbers as raw values, the sheet linked from the
     * workbook through a relationship id, and empty cells left out.
     */
    protected function makeXlsx(array $rows): string
    {
        $strings = [];
        $sheetRows = '';
        foreach ($rows as $r => $cells) {
            $xmlCells = '';
            foreach ($cells as $c => $value) {
                if ($value === null || $value === '') {
                    continue; // Excel omits empty cells.
                }
                $ref = chr(65 + $c).($r + 1);
                if (is_int($value) || is_float($value)) {
                    $xmlCells .= "<c r=\"{$ref}\"><v>{$value}</v></c>";
                } else {
                    $index = array_search($value, $strings, true);
                    if ($index === false) {
                        $strings[] = $value;
                        $index = count($strings) - 1;
                    }
                    $xmlCells .= "<c r=\"{$ref}\" t=\"s\"><v>{$index}</v></c>";
                }
            }
            $sheetRows .= '<row r="'.($r + 1).'">'.$xmlCells.'</row>';
        }

        $si = '';
        foreach ($strings as $i => $string) {
            $escaped = htmlspecialchars($string, ENT_XML1);
            // Store the first heading as rich text (two formatted runs).
            $si .= $i === 0 && mb_strlen($string) > 2
                ? '<si><r><rPr><b/></rPr><t>'.htmlspecialchars(mb_substr($string, 0, 2), ENT_XML1).'</t></r><r><t xml:space="preserve">'.htmlspecialchars(mb_substr($string, 2), ENT_XML1).'</t></r></si>'
                : "<si><t xml:space=\"preserve\">{$escaped}</t></si>";
        }

        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Savings" sheetId="1" r:id="rId3"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/><Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/savings.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?><sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.$si.'</sst>');
        $zip->addFromString('xl/worksheets/savings.xml', '<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>'.$sheetRows.'</sheetData></worksheet>');
        $zip->close();

        $content = file_get_contents($path);
        unlink($path);

        return $content;
    }

    public function test_the_payroll_savings_schedule_uploads_directly_as_an_excel_file(): void
    {
        $first = $this->makeActiveMember(['staff_id' => 'FCE100141', 'ippis_number' => 'TI53653']);
        $second = $this->makeActiveMember(['staff_id' => 'FCE100625', 'ippis_number' => 'TI53768']);
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        $xlsx = $this->makeXlsx([
            ['Saving Staff Cooperative Society Limited – October 2026'], // title row above the headings
            [],
            ['S/NO', "STAFF NO.", "IPPIS NO.", 'FULL NAME', "STAFF\nCOOPERATIVE\nSOCIETY\nLIMITED-\nCONTRIBUTOR\nY SAVINGS"],
            [1, 'FCE100141', 'TI53653', 'DR YUNUSA MOHAMMED MADU', 30000],
            [2, 'FCE100625', ' TI53768 ', ' NANGERE MOHAMMED GARBA ', 149999.99999999997],
            [3, 'FCE999999', null, 'UNKNOWN PERSON', 5000], // IPPIS cell left empty
            [null, null, null, null, 184999.99999999997], // grand total
        ]);

        Livewire::actingAs($treasurer)->test(ContributionBatches::class)
            ->set('period', '2026-10')
            ->set('file', UploadedFile::fake()->createWithContent('017-Saving October 2026.xlsx', $xlsx))
            ->call('processUpload')
            ->assertHasNoErrors();

        $batch = \App\Models\ContributionBatch::firstOrFail();
        $rows = $batch->rows;

        $this->assertSame(3, $batch->total_records, 'The title rows, heading row and grand-total line must be skipped.');
        $this->assertEquals(180000, (float) $batch->total_amount);
        $this->assertSame($first->id, $rows[0]['member_id']);
        $this->assertEquals(30000, $rows[0]['amount']);
        $this->assertSame($second->id, $rows[1]['member_id']);
        $this->assertEquals(150000, $rows[1]['amount'], 'Floating-point noise in Excel numbers must be tidied.');
        $this->assertSame('NANGERE MOHAMMED GARBA', $rows[1]['file_name']);
        $this->assertSame('TI53768', $rows[1]['file_ippis']);
        $this->assertFalse($rows[2]['matched']);
        $this->assertNull($rows[2]['file_ippis']);

        // A corrected Excel file can replace it on the review page too.
        $corrected = $this->makeXlsx([
            ['S/NO', 'STAFF NO.', 'IPPIS NO.', 'FULL NAME', 'STAFF COOPERATIVE SOCIETY LIMITED-CONTRIBUTORY SAVINGS'],
            [1, 'FCE100141', 'TI53653', 'DR YUNUSA MOHAMMED MADU', 30000],
            [2, 'FCE100625', 'TI53768', 'NANGERE MOHAMMED GARBA', 150000],
        ]);

        Livewire::actingAs($treasurer)
            ->test(ContributionBatchShow::class, ['batch' => $batch])
            ->set('replacementFile', UploadedFile::fake()->createWithContent('corrected.xlsx', $corrected))
            ->call('reupload')
            ->assertHasNoErrors()
            ->call('post');

        $this->assertEquals(150000, (float) SavingsAccount::where('member_id', $second->id)->value('balance'));
        $this->assertSame('posted', $batch->fresh()->status);
    }

    public function test_a_damaged_or_old_format_excel_file_is_rejected_with_a_clear_message(): void
    {
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        Livewire::actingAs($treasurer)->test(ContributionBatches::class)
            ->set('period', '2026-10')
            ->set('file', UploadedFile::fake()->createWithContent('broken.xlsx', "PK\x03\x04not really a zip"))
            ->call('processUpload')
            ->assertHasErrors('file');

        $this->assertSame(0, \App\Models\ContributionBatch::count());
    }

    public function test_ippis_number_is_shown_on_the_batch_review_page_but_not_required_in_the_upload(): void
    {
        $member = $this->makeActiveMember(['staff_id' => 'FCET-4101', 'ippis_number' => 'IPPIS-77701']);
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        // The uploaded CSV itself carries no ippis_number column at all.
        $csv = "staff_id,amount\nFCET-4101,5000\n";
        $file = UploadedFile::fake()->createWithContent('contributions.csv', $csv);

        Livewire::actingAs($treasurer)
            ->test(ContributionBatches::class)
            ->set('period', '2026-09')
            ->set('file', $file)
            ->call('processUpload');

        $batch = \App\Models\ContributionBatch::firstOrFail();
        $this->assertSame('IPPIS-77701', $batch->rows[0]['ippis_number'], 'IPPIS Number should be looked up from the matched member record.');

        Livewire::actingAs($treasurer)
            ->test(ContributionBatchShow::class, ['batch' => $batch])
            ->assertSee('IPPIS-77701');
    }

    public function test_posted_batch_cannot_be_reposted(): void
    {
        $member = $this->makeActiveMember(['staff_id' => 'FCET-3001']);
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        $csv = "staff_id,amount\nFCET-3001,5000\n";
        $file = UploadedFile::fake()->createWithContent('contributions.csv', $csv);

        Livewire::actingAs($treasurer)->test(ContributionBatches::class)
            ->set('period', '2026-09')->set('file', $file)->call('processUpload');

        $batch = \App\Models\ContributionBatch::firstOrFail();
        Livewire::actingAs($treasurer)->test(ContributionBatchShow::class, ['batch' => $batch])->call('post');

        $accountBalanceAfterFirstPost = SavingsAccount::query()->where('member_id', $member->id)->first()->balance;

        try {
            Livewire::actingAs($treasurer)->test(ContributionBatchShow::class, ['batch' => $batch->fresh()])->call('post');
            $this->fail('Expected re-posting an already-posted batch to be blocked.');
        } catch (\Throwable $e) {
            // Expected: abort_unless() in post() refuses a non-validated batch.
        }

        $this->assertEquals(
            $accountBalanceAfterFirstPost,
            SavingsAccount::query()->where('member_id', $member->id)->first()->balance,
            'Re-posting must never double-credit the account.'
        );
    }

    public function test_voluntary_deposit_intent_and_confirmation_flow(): void
    {
        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        SavingsAccount::openFor($member, $regular);

        Livewire::actingAs($member->user)
            ->test(MySavings::class)
            ->call('openDepositModal', $member->regularSavingsAccount()->id)
            ->set('deposit_amount', '2000')
            ->set('deposit_note', 'Cash deposit at bank')
            ->call('submitDeposit');

        $account = $member->regularSavingsAccount();
        $this->assertEquals(0, (float) $account->balance, 'Balance must not change until Treasurer confirms.');

        $intent = \App\Models\VoluntaryDepositIntent::where('member_id', $member->id)->first();
        $this->assertSame('pending', $intent->status);

        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        Livewire::actingAs($treasurer)
            ->test(VoluntaryDeposits::class)
            ->call('confirm', $intent->id);

        $this->assertEquals(2000, (float) $account->fresh()->balance);
        $this->assertSame('confirmed', $intent->fresh()->status);
        $this->assertSame('voluntary_deposit', $account->fresh()->transactions()->first()->type);
    }

    public function test_voluntary_deposit_receipt_is_uploaded_and_downloadable_only_by_owner_and_treasurer(): void
    {
        $member = $this->makeActiveMember();
        $stranger = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        SavingsAccount::openFor($member, $regular);

        $receipt = UploadedFile::fake()->create('slip.pdf', 200, 'application/pdf');

        Livewire::actingAs($member->user)
            ->test(MySavings::class)
            ->call('openDepositModal', $member->regularSavingsAccount()->id)
            ->set('deposit_amount', '2000')
            ->set('deposit_receipt', $receipt)
            ->call('submitDeposit');

        $intent = \App\Models\VoluntaryDepositIntent::where('member_id', $member->id)->firstOrFail();
        $this->assertNotNull($intent->receipt_path);
        $this->assertSame('slip.pdf', $intent->receipt_original_filename);
        \Illuminate\Support\Facades\Storage::disk('local')->assertExists($intent->receipt_path);

        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        $this->actingAs($treasurer)->get(route('voluntary-deposits.receipt', $intent))->assertOk();
        $this->actingAs($member->user)->get(route('voluntary-deposits.receipt', $intent))->assertOk();
        $this->actingAs($stranger->user)->get(route('voluntary-deposits.receipt', $intent))->assertForbidden();
    }

    public function test_full_withdrawal_lifecycle_with_minimum_balance_enforcement(): void
    {
        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        $account = SavingsAccount::openFor($member, $regular);
        $account->recordTransaction('contribution_deduction', 10000, 'Opening contribution', null);

        // Minimum balance rule seeded at 5000 for Regular Savings.
        Livewire::actingAs($member->user)
            ->test(RequestWithdrawal::class)
            ->set('savings_account_id', (string) $account->id)
            ->set('requested_amount', '8000') // would leave 2000, below the 5000 floor
            ->set('bank_name', 'First Bank')
            ->set('account_number', '0123456789')
            ->call('submit');

        $withdrawal = WithdrawalRequest::firstOrFail();
        $this->assertSame('pending', $withdrawal->status);

        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        // Treasurer tries to approve the full 8000 — must be blocked by the minimum-balance rule.
        Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->assertSee('Staff No.')
            ->assertSee($member->staff_id)
            ->call('openReview', $withdrawal->id)
            ->set('approved_amount', '8000')
            ->call('approve');

        $this->assertSame('pending', $withdrawal->fresh()->status, 'Approval breaching the minimum balance must be blocked.');

        // Treasurer reduces to a compliant amount and endorses.
        Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->call('openReview', $withdrawal->id)
            ->set('approved_amount', '5000') // leaves exactly 5000
            ->call('approve');

        $withdrawal->refresh();
        $this->assertSame('treasurer_approved', $withdrawal->status);
        $this->assertEquals(5000, (float) $withdrawal->approved_amount);

        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');

        Livewire::actingAs($chairman)
            ->test(WithdrawalsAuthorization::class)
            ->assertSee('Staff No.')
            ->assertSee($member->staff_id)
            ->call('openAuthorize', $withdrawal->id)
            ->assertSee("(Staff No. {$member->staff_id})")
            ->call('authorize_');

        $this->assertSame('chairman_authorized', $withdrawal->fresh()->status);

        Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->set('tab', 'disbursement')
            ->call('disburse', $withdrawal->id);

        $withdrawal->refresh();
        $this->assertSame('disbursed', $withdrawal->status);
        $this->assertEquals(5000, (float) $account->fresh()->balance);
        $this->assertSame('withdrawal', $account->fresh()->transactions()->first()->type);

        // Every stage's date (and who acted) is shown on the History tab for record keeping.
        Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->call('setTab', 'history')
            ->assertSeeText('Requested: '.$withdrawal->requested_at->format('d M Y, g:i a'))
            ->assertSeeText('Endorsed: '.$withdrawal->treasurer_reviewed_at->format('d M Y, g:i a'))
            ->assertSeeText('Authorized: '.$withdrawal->chairman_reviewed_at->format('d M Y, g:i a'))
            ->assertSeeText('Disbursed: '.$withdrawal->disbursed_at->format('d M Y, g:i a'))
            // Date filter on History matches the disbursement date.
            ->set('dateFrom', $withdrawal->disbursed_at->format('Y-m-d'))
            ->set('dateTo', $withdrawal->disbursed_at->format('Y-m-d'))
            ->assertViewHas('requests', fn ($r) => $r->total() === 1)
            ->set('dateTo', $withdrawal->disbursed_at->copy()->subDay()->format('Y-m-d'))
            ->assertViewHas('requests', fn ($r) => $r->total() === 0)
            ->call('clearDates')
            ->assertViewHas('requests', fn ($r) => $r->total() === 1);

        // The Chairman's History tab shows the same dates and supports the same filter.
        Livewire::actingAs($chairman)
            ->test(\App\Livewire\Chairman\WithdrawalsAuthorization::class)
            ->call('setTab', 'history')
            ->assertSeeText('Requested: '.$withdrawal->requested_at->format('d M Y, g:i a'))
            ->assertSeeText('Endorsed: '.$withdrawal->treasurer_reviewed_at->format('d M Y, g:i a'))
            ->assertSeeText('Authorized: '.$withdrawal->chairman_reviewed_at->format('d M Y, g:i a').' — '.$chairman->name)
            ->assertSeeText('Disbursed: '.$withdrawal->disbursed_at->format('d M Y, g:i a'))
            ->set('dateFrom', $withdrawal->disbursed_at->copy()->addDay()->format('Y-m-d'))
            ->assertViewHas('requests', fn ($r) => $r->total() === 0)
            ->call('clearDates')
            ->assertViewHas('requests', fn ($r) => $r->total() === 1);
    }

    public function test_a_recent_voluntary_deposit_cannot_be_withdrawn_within_the_lock_period(): void
    {
        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        $account = SavingsAccount::openFor($member, $regular);
        $account->recordTransaction('contribution_deduction', 10000, 'Compulsory contribution', null);
        $account->recordTransaction('voluntary_deposit', 5000, 'Voluntary top-up', null);

        // Balance is 15000, but 5000 of it is a voluntary deposit made moments
        // ago — only the 10000 compulsory portion should be withdrawable.
        $this->assertEquals(5000, $account->fresh()->lockedVoluntaryDepositTotal());
        $this->assertEquals(10000, $account->fresh()->withdrawableBalance());

        Livewire::actingAs($member->user)
            ->test(RequestWithdrawal::class)
            ->set('savings_account_id', (string) $account->id)
            ->set('requested_amount', '12000') // exceeds the 10000 withdrawable ceiling
            ->set('bank_name', 'First Bank')
            ->set('account_number', '0123456789')
            ->call('submit')
            ->assertHasErrors(['requested_amount']);

        $this->assertSame(0, WithdrawalRequest::count(), 'The still-locked voluntary deposit must hard-block the request, not just warn.');

        Livewire::actingAs($member->user)
            ->test(RequestWithdrawal::class)
            ->set('savings_account_id', (string) $account->id)
            ->set('requested_amount', '10000') // exactly the compulsory (unlocked) portion
            ->set('bank_name', 'First Bank')
            ->set('account_number', '0123456789')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame(1, WithdrawalRequest::count(), 'Withdrawing only the unlocked compulsory portion must be allowed.');
    }

    public function test_a_voluntary_deposit_becomes_withdrawable_once_it_matures(): void
    {
        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        $account = SavingsAccount::openFor($member, $regular);
        $account->recordTransaction('contribution_deduction', 10000, 'Compulsory contribution', null);
        $account->recordTransaction('voluntary_deposit', 5000, 'Voluntary top-up', null);

        // Backdate the voluntary deposit past the default 3-month hold.
        SavingsTransaction::where('savings_account_id', $account->id)
            ->where('type', 'voluntary_deposit')
            ->update(['posted_at' => now()->subMonths(4)]);

        $this->assertEquals(0, $account->fresh()->lockedVoluntaryDepositTotal());
        $this->assertEquals(15000, $account->fresh()->withdrawableBalance());

        Livewire::actingAs($member->user)
            ->test(RequestWithdrawal::class)
            ->set('savings_account_id', (string) $account->id)
            ->set('requested_amount', '15000')
            ->set('bank_name', 'First Bank')
            ->set('account_number', '0123456789')
            ->call('submit')
            ->assertHasNoErrors();

        $this->assertSame(1, WithdrawalRequest::count());
    }

    public function test_complete_withdrawal_excludes_locked_voluntary_deposits(): void
    {
        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        $account = SavingsAccount::openFor($member, $regular);
        $account->recordTransaction('contribution_deduction', 20000, 'Compulsory contribution', null);
        $account->recordTransaction('voluntary_deposit', 5000, 'Voluntary top-up', null);

        // Balance 25000, minimum balance floor seeded at 5000, 5000 voluntary-locked
        // => payable = 25000 - 5000 - 5000 = 15000.
        Livewire::actingAs($member->user)
            ->test(RequestCompleteWithdrawal::class)
            ->set('savings_account_id', (string) $account->id)
            ->set('bank_name', 'First Bank')
            ->set('account_number', '0123456789')
            ->set('acknowledge', true)
            ->call('submit');

        $withdrawal = WithdrawalRequest::firstOrFail();
        $this->assertEquals(15000, (float) $withdrawal->requested_amount);
    }

    public function test_deposit_modal_and_confirmation_message_disclose_the_lock_rule(): void
    {
        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        SavingsAccount::openFor($member, $regular);

        Livewire::actingAs($member->user)
            ->test(MySavings::class)
            ->call('openDepositModal', $member->regularSavingsAccount()->id)
            ->assertSee('must remain in your account')
            ->assertSee('3 months')
            ->set('deposit_amount', '2000')
            ->call('submitDeposit')
            ->assertSee('at least 3 months');
    }

    public function test_treasurer_can_configure_the_voluntary_deposit_lock_period(): void
    {
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');

        Livewire::actingAs($treasurer)
            ->test(WithdrawalConditionsManager::class)
            ->set('voluntary_deposit_lock_months', '6')
            ->call('saveVoluntaryDepositLockMonths')
            ->assertHasNoErrors();

        $this->assertEquals(6, (int) Setting::get('voluntary_deposit_lock_months'));

        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        $account = SavingsAccount::openFor($member, $regular);
        $account->recordTransaction('voluntary_deposit', 3000, 'Voluntary top-up', null);

        // 4 months old: mature under the old 3-month rule, still locked under the new 6-month rule.
        SavingsTransaction::where('savings_account_id', $account->id)->update(['posted_at' => now()->subMonths(4)]);

        $this->assertEquals(3000, $account->fresh()->lockedVoluntaryDepositTotal());
    }

    public function test_committed_but_undisbursed_withdrawals_reduce_available_balance_for_new_requests(): void
    {
        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        $account = SavingsAccount::openFor($member, $regular);
        $account->recordTransaction('contribution_deduction', 10000, 'Opening contribution', null);

        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');

        // First withdrawal: 4000, leaves 6000 — comfortably above the 5000 floor.
        $first = WithdrawalRequest::create([
            'member_id' => $member->id,
            'savings_account_id' => $account->id,
            'requested_amount' => 4000,
            'bank_name' => 'First Bank',
            'account_number' => '0000000001',
            'account_name' => $member->full_name,
            'status' => 'pending',
            'requested_at' => now(),
        ]);

        Livewire::actingAs($treasurer)->test(WithdrawalsReview::class)
            ->call('openReview', $first->id)->set('approved_amount', '4000')->call('approve');
        $this->assertSame('treasurer_approved', $first->fresh()->status);

        // The account's raw balance hasn't moved yet — nothing is disbursed.
        $this->assertEquals(10000, (float) $account->fresh()->balance);
        // But the committed amount is now tracked, and available balance reflects it.
        $this->assertEquals(4000, $account->fresh()->committedWithdrawalsTotal());
        $this->assertEquals(6000, $account->fresh()->availableBalance());

        // Second withdrawal: 4000 more. In isolation this looks fine against the
        // raw balance (10000 - 4000 = 6000 >= 5000), but combined with the first
        // commitment it would breach the floor (10000 - 4000 - 4000 = 2000 < 5000).
        $second = WithdrawalRequest::create([
            'member_id' => $member->id,
            'savings_account_id' => $account->id,
            'requested_amount' => 4000,
            'bank_name' => 'First Bank',
            'account_number' => '0000000002',
            'account_name' => $member->full_name,
            'status' => 'pending',
            'requested_at' => now(),
        ]);

        Livewire::actingAs($treasurer)->test(WithdrawalsReview::class)
            ->call('openReview', $second->id)->set('approved_amount', '4000')->call('approve');

        $this->assertSame('pending', $second->fresh()->status, 'Must be blocked: combined with the first commitment it breaches the minimum balance.');

        // The Chairman authorizing the first request must not double-count its own
        // already-committed amount against itself.
        Livewire::actingAs($chairman)->test(WithdrawalsAuthorization::class)
            ->call('openAuthorize', $first->id)->call('authorize_');

        $this->assertSame('chairman_authorized', $first->fresh()->status, 'Authorizing a request must not be blocked by its own prior commitment.');
    }

    public function test_reversal_workflow_corrects_a_wrongly_posted_transaction(): void
    {
        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        $account = SavingsAccount::openFor($member, $regular);

        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');

        // Wrongly posted a contribution of 6000 instead of 5000.
        $wrongTxn = $account->recordTransaction('contribution_deduction', 6000, 'Contribution for 2026-09', $treasurer->id);
        $this->assertEquals(6000, (float) $account->fresh()->balance);

        Livewire::actingAs($treasurer)
            ->test(ReversalsBoard::class)
            ->set('original_transaction_id', (string) $wrongTxn->id)
            ->set('reason', 'Posted 6000 instead of 5000, reversing to correct.')
            ->call('initiate');

        $reversal = \App\Models\ReversalRequest::firstOrFail();
        $this->assertSame('pending', $reversal->status);
        $this->assertEquals(6000, (float) $account->fresh()->balance, 'Balance must not move until Chairman authorizes.');

        Livewire::actingAs($chairman)
            ->test(ReversalsBoard::class)
            ->call('openAuthorize', $reversal->id)
            ->call('authorize_');

        $reversal->refresh();
        $this->assertSame('applied', $reversal->status);
        $this->assertEquals(0, (float) $account->fresh()->balance, 'The full original amount must be reversed out.');

        $correcting = $account->fresh()->transactions()->first();
        $this->assertSame('reversal_debit', $correcting->type);
        $this->assertSame($wrongTxn->id, $correcting->reversed_transaction_id);
        $this->assertTrue($wrongTxn->fresh()->isReversed());

        // Post the correct amount as a fresh transaction (per spec: reverse in full, then re-post correct).
        $account->fresh()->recordTransaction('contribution_deduction', 5000, 'Corrected contribution for 2026-09', $treasurer->id);
        $this->assertEquals(5000, (float) $account->fresh()->balance);
    }

    public function test_statement_pdf_downloads_even_though_account_no_contains_slashes(): void
    {
        // account_no is derived from membership_no, which is formatted like
        // FCET/CSL/<StaffID> — those slashes previously broke the download's
        // Content-Disposition header (Symfony rejects "/" in filenames).
        $member = $this->makeActiveMember(['staff_id' => 'FCET-6001', 'membership_no' => 'FCET/CSL/FCET-6001']);
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        $account = SavingsAccount::openFor($member, $regular);
        $this->assertStringContainsString('/', $account->account_no);

        $account->recordTransaction('contribution_deduction', 5000, 'Test contribution', null);

        $this->actingAs($member->user);

        $component = new SavingsStatement();
        $component->mount($account);
        $response = $component->downloadPdf();

        $disposition = $response->headers->get('Content-Disposition');
        $this->assertNotNull($disposition);
        $this->assertStringNotContainsString('FCET/CSL', $disposition, 'The raw slashed account number must not leak into the filename header.');
    }

    public function test_statement_pdf_template_uses_a_font_that_supports_the_naira_sign(): void
    {
        // dompdf's default PDF base fonts (Helvetica/Arial substitutes) have no
        // glyph for ₦ and silently render it as "?" — DejaVu Sans (bundled with
        // dompdf) does. This guards against that font declaration being dropped.
        $templateSource = file_get_contents(resource_path('views/pdf/savings-statement.blade.php'));

        $this->assertStringContainsString('DejaVu Sans', $templateSource);
    }

    public function test_complete_withdrawal_lifecycle_leaves_minimum_balance_and_suspends_member(): void
    {
        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        $account = SavingsAccount::openFor($member, $regular);
        $account->recordTransaction('contribution_deduction', 20000, 'Opening contribution', null);

        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');

        // Minimum balance rule seeded at 5000 — the payout must be capped at 15000.
        Livewire::actingAs($member->user)
            ->test(RequestCompleteWithdrawal::class)
            ->set('savings_account_id', (string) $account->id)
            ->set('bank_name', 'First Bank')
            ->set('account_number', '0123456789')
            ->set('acknowledge', true)
            ->call('submit');

        $withdrawal = WithdrawalRequest::firstOrFail();
        $this->assertSame('pending', $withdrawal->status);
        $this->assertTrue($withdrawal->isComplete());
        $this->assertEquals(15000, (float) $withdrawal->requested_amount, 'Complete withdrawal must be capped at balance minus the minimum-balance floor.');

        // A second complete withdrawal request must be blocked while one is in progress.
        try {
            Livewire::actingAs($member->user)->test(RequestCompleteWithdrawal::class);
            $this->fail('Expected a second complete withdrawal request to be blocked.');
        } catch (\Throwable $e) {
            // Expected.
        }

        Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->call('openReview', $withdrawal->id)
            ->call('approve');

        $this->assertSame('treasurer_approved', $withdrawal->fresh()->status);

        Livewire::actingAs($chairman)
            ->test(WithdrawalsAuthorization::class)
            ->call('openAuthorize', $withdrawal->id)
            ->call('authorize_');

        $this->assertSame('chairman_authorized', $withdrawal->fresh()->status);
        $this->assertSame('active', $member->fresh()->status, 'Member must remain active until funds are actually disbursed.');

        Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->set('tab', 'disbursement')
            ->call('disburse', $withdrawal->id);

        $withdrawal->refresh();
        $this->assertSame('disbursed', $withdrawal->status);
        $this->assertEquals(5000, (float) $account->fresh()->balance, 'The minimum balance must remain in the account.');
        $this->assertSame('suspended', $member->fresh()->status, 'The member must be suspended after a complete withdrawal is disbursed.');
    }

    public function test_deceased_member_disbursement_to_next_of_kin_skips_treasurer_review_stage(): void
    {
        $member = $this->makeActiveMember();
        $regular = SavingsProduct::query()->where('code', SavingsProduct::REGULAR)->first();
        $account = SavingsAccount::openFor($member, $regular);
        $account->recordTransaction('contribution_deduction', 30000, 'Opening contribution', null);

        $superAdmin = User::factory()->create();
        $superAdmin->assignRole('super_admin');
        $member->transitionTo('deceased', $superAdmin->id, 'Reported deceased.');

        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');

        Livewire::actingAs($treasurer)
            ->test(InitiateDeceasedDisbursement::class, ['member' => $member])
            ->set('savings_account_id', (string) $account->id)
            ->set('bank_name', 'Zenith Bank')
            ->set('account_number', '9988776655')
            ->set('account_name', 'Next of Kin Name')
            ->call('submit');

        $withdrawal = WithdrawalRequest::firstOrFail();
        // Treasurer-initiated deceased disbursements start already endorsed —
        // there is no separate "review" step since the Treasurer set the terms.
        $this->assertSame('treasurer_approved', $withdrawal->status);
        $this->assertTrue($withdrawal->isComplete());
        $this->assertTrue($withdrawal->isForNextOfKin());
        $this->assertEquals(25000, (float) $withdrawal->approved_amount, 'Payout must respect the minimum-balance floor even for a deceased member.');
        $this->assertSame('Next of Kin Name', $withdrawal->account_name);

        Livewire::actingAs($chairman)
            ->test(WithdrawalsAuthorization::class)
            ->call('openAuthorize', $withdrawal->id)
            ->call('authorize_');

        $this->assertSame('chairman_authorized', $withdrawal->fresh()->status);

        Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->set('tab', 'disbursement')
            ->call('disburse', $withdrawal->id);

        $withdrawal->refresh();
        $this->assertSame('disbursed', $withdrawal->status);
        $this->assertEquals(5000, (float) $account->fresh()->balance);
        $this->assertSame('deceased', $member->fresh()->status, 'A deceased member\'s status must not be changed by disbursement.');
    }

    public function test_chairman_sees_the_total_amount_requested_awaiting_and_in_history(): void
    {
        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');
        $regular = SavingsProduct::where('code', SavingsProduct::REGULAR)->firstOrFail();

        $make = function (string $status, float $requested, ?float $approved, int $daysAgo = 0) use ($regular) {
            $member = $this->makeActiveMember();
            $account = SavingsAccount::openFor($member, $regular);

            return WithdrawalRequest::create([
                'member_id' => $member->id,
                'savings_account_id' => $account->id,
                'requested_amount' => $requested,
                'approved_amount' => $approved,
                'bank_name' => 'Bank',
                'account_number' => '0123456789',
                'account_name' => $member->full_name,
                'status' => $status,
                'requested_at' => now()->subDays($daysAgo),
                'treasurer_reviewed_at' => now()->subDays($daysAgo),
                'chairman_reviewed_at' => in_array($status, ['chairman_authorized', 'chairman_declined', 'disbursed']) ? now()->subDays($daysAgo) : null,
                'disbursed_at' => $status === 'disbursed' ? now()->subDays($daysAgo) : null,
            ]);
        };

        // Awaiting the Chairman: ₦50,000 + ₦30,000 requested; the Treasurer cut one to ₦20,000.
        $make('treasurer_approved', 50000, 50000);
        $make('treasurer_approved', 30000, 20000);
        // Still with the Treasurer: not counted.
        $make('pending', 99000, null);
        // History.
        $make('disbursed', 40000, 40000, 3);
        $make('chairman_authorized', 15000, 15000, 2);
        $make('chairman_declined', 25000, 25000, 1);

        Livewire::actingAs($chairman)
            ->test(WithdrawalsAuthorization::class)
            ->assertSee('Awaiting Your Authorization')
            ->assertSee('2 requests')
            ->assertSeeInOrder(['Total Requested by Members', '₦80,000.00'])
            ->assertSeeInOrder(['Total Approved by Treasurer', '₦70,000.00'])
            ->assertSee('Bank Details')
            ->assertSee('0123456789')
            ->assertSee('The Treasurer adjusted some amounts')
            ->call('setTab', 'history')
            ->assertSeeInOrder(['Requests', '3'])
            ->assertSeeInOrder(['Total Authorized', '55,000.00', '2 requests'])
            ->assertSeeInOrder(['Authorized, Not Yet Paid', '15,000.00'])
            ->assertSeeInOrder(['Total Declined', '25,000.00', '1 request'])
            // The totals follow the date filter.
            ->set('dateFrom', now()->subDays(1)->format('Y-m-d'))
            ->assertSeeInOrder(['Total Authorized', '0.00'])
            ->assertSeeInOrder(['Total Declined', '25,000.00']);
    }

    public function test_treasurer_withdrawal_list_shows_the_bank_details_given_by_the_member(): void
    {
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        $member = $this->makeActiveMember(['staff_id' => 'FCE100141']);
        $account = SavingsAccount::openFor($member, SavingsProduct::where('code', SavingsProduct::REGULAR)->firstOrFail());

        WithdrawalRequest::create([
            'member_id' => $member->id,
            'savings_account_id' => $account->id,
            'requested_amount' => 20000,
            'bank_name' => 'First Bank of Nigeria',
            'account_number' => '3012345678',
            'account_name' => 'YUNUSA MOHAMMED MADU',
            'status' => 'pending',
            'requested_at' => now(),
        ]);

        Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->assertSee('Bank Details')
            ->assertSeeInOrder(['FCE100141', 'Regular Savings', 'First Bank of Nigeria', '3012345678', 'YUNUSA MOHAMMED MADU', '20,000.00']);
    }

    public function test_treasurer_exports_the_withdrawals_list_with_bank_details(): void
    {
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        $regular = SavingsProduct::where('code', SavingsProduct::REGULAR)->firstOrFail();

        foreach ([['FCE100141', 'pending', '0123456789', 20000], ['FCE100142', 'chairman_authorized', '3012345678', 35000]] as [$staffId, $status, $accountNo, $amount]) {
            $member = $this->makeActiveMember(['staff_id' => $staffId]);
            WithdrawalRequest::create([
                'member_id' => $member->id,
                'savings_account_id' => SavingsAccount::openFor($member, $regular)->id,
                'requested_amount' => $amount,
                'approved_amount' => $status === 'pending' ? null : $amount,
                'bank_name' => 'First Bank of Nigeria',
                'account_number' => $accountNo,
                'account_name' => "HOLDER {$staffId}",
                'status' => $status,
                'requested_at' => now(),
            ]);
        }

        $download = function (string $tab) use ($treasurer) {
            $this->actingAs($treasurer);
            $component = new WithdrawalsReview();
            $component->tab = $tab;
            ob_start();
            $component->export()->sendContent();

            return array_map('str_getcsv', array_values(array_filter(explode("\n", ob_get_clean()))));
        };

        $pending = $download('pending');
        $this->assertSame(['S/N', 'Member', 'Staff No.', 'Type', 'Savings Account', 'Bank Name', 'Account Number', 'Account Name'], array_slice($pending[0], 0, 8));
        $this->assertCount(3, $pending, 'Header, the one pending request, and the total line.');
        $this->assertSame(['FCE100141', 'Partial', 'Regular Savings', 'First Bank of Nigeria', '="0123456789"', 'HOLDER FCE100141'], array_slice($pending[1], 2, 6));
        $this->assertSame('TOTAL (1)', $pending[2][1]);

        // The Awaiting Disbursement tab exports only what is ready to pay.
        $toPay = $download('disbursement');
        $this->assertCount(3, $toPay);
        $this->assertSame('FCE100142', $toPay[1][2]);
        $this->assertSame('="3012345678"', $toPay[1][6]);
        $this->assertSame('35000.00', $toPay[2][9]);

        Livewire::actingAs($treasurer)->test(WithdrawalsReview::class)->assertSee('Export CSV');
    }

    public function test_chairman_exports_the_withdrawals_list_with_bank_details(): void
    {
        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');
        $regular = SavingsProduct::where('code', SavingsProduct::REGULAR)->firstOrFail();

        foreach ([['FCE200001', 'treasurer_approved', '0123456789', 20000], ['FCE200002', 'pending', '3012345678', 35000], ['FCE200003', 'disbursed', '2098765432', 15000]] as [$staffId, $status, $accountNo, $amount]) {
            $member = $this->makeActiveMember(['staff_id' => $staffId]);
            WithdrawalRequest::create([
                'member_id' => $member->id,
                'savings_account_id' => SavingsAccount::openFor($member, $regular)->id,
                'requested_amount' => $amount,
                'approved_amount' => $status === 'pending' ? null : $amount,
                'bank_name' => 'Zenith Bank',
                'account_number' => $accountNo,
                'account_name' => "HOLDER {$staffId}",
                'status' => $status,
                'requested_at' => now(),
                'treasurer_reviewed_at' => $status === 'pending' ? null : now(),
                'disbursed_at' => $status === 'disbursed' ? now() : null,
            ]);
        }

        $download = function (string $tab) use ($chairman) {
            $this->actingAs($chairman);
            $component = new WithdrawalsAuthorization();
            $component->tab = $tab;
            ob_start();
            $component->export()->sendContent();

            return array_map('str_getcsv', array_values(array_filter(explode("\n", ob_get_clean()))));
        };

        // Awaiting authorization: only the Treasurer-approved request, with its bank details.
        $awaiting = $download('pending');
        $this->assertSame(['S/N', 'Member', 'Staff No.', 'Type', 'Savings Account', 'Bank Name', 'Account Number', 'Account Name'], array_slice($awaiting[0], 0, 8));
        $this->assertCount(3, $awaiting);
        $this->assertSame(['FCE200001', 'Partial', 'Regular Savings', 'Zenith Bank', '="0123456789"', 'HOLDER FCE200001'], array_slice($awaiting[1], 2, 6));
        $this->assertSame('20000.00', $awaiting[2][9]);

        $history = $download('history');
        $this->assertCount(3, $history);
        $this->assertSame('FCE200003', $history[1][2]);

        Livewire::actingAs($chairman)->test(WithdrawalsAuthorization::class)->assertSee('Export CSV');

        // The Treasurer can't use the Chairman's export.
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        Livewire::actingAs($treasurer)->test(WithdrawalsAuthorization::class)->assertForbidden();
    }

    /** Authorized withdrawals ready to pay, each from a member with ₦100,000 saved. */
    protected function authorizedWithdrawals(array $amounts, array $overrides = []): array
    {
        $regular = SavingsProduct::where('code', SavingsProduct::REGULAR)->firstOrFail();
        $requests = [];

        foreach ($amounts as $i => $amount) {
            $member = $this->makeActiveMember();
            $account = SavingsAccount::openFor($member, $regular);
            $account->recordTransaction(type: 'opening_balance', amount: 100000, description: 'Opening', postedBy: null);

            $requests[] = WithdrawalRequest::create(array_merge([
                'member_id' => $member->id,
                'savings_account_id' => $account->id,
                'requested_amount' => $amount,
                'approved_amount' => $amount,
                'bank_name' => 'Zenith Bank',
                'account_number' => '01234567'.str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                'account_name' => $member->full_name,
                'status' => 'chairman_authorized',
                'requested_at' => now(),
                'treasurer_reviewed_at' => now(),
                'chairman_reviewed_at' => now(),
            ], $overrides[$i] ?? []));
        }

        return $requests;
    }

    public function test_treasurer_disburses_several_withdrawals_at_once(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        [$a, $b, $c] = $this->authorizedWithdrawals([10000, 20000, 30000], [2 => ['type' => 'complete']]);

        $component = Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->call('setTab', 'disbursement')
            ->assertSee('Disburse Selected (0)')
            ->set('selected', [(string) $a->id, (string) $c->id])
            ->assertSee('2</span> selected', false)
            ->assertSee('40,000.00')
            ->call('openBatchDisburse')
            ->assertSet('confirmingBatch', true)
            ->assertSee('Disburse 2 Withdrawals')
            ->assertSee('Complete withdrawal')
            ->call('disburseSelected')
            ->assertSet('selected', [])
            ->assertSee('2 withdrawals disbursed')
            ->assertSee('1 member suspended after a complete withdrawal.');

        $this->assertSame('disbursed', $a->fresh()->status);
        $this->assertSame('disbursed', $c->fresh()->status);
        $this->assertSame('chairman_authorized', $b->fresh()->status, 'Unticked requests are left alone.');
        $this->assertEquals(90000, (float) $a->account->fresh()->balance);
        $this->assertSame(1, SavingsTransaction::where('withdrawal_request_id', $a->id)->count());
        $this->assertSame('suspended', $c->member->fresh()->status);
        \Illuminate\Support\Facades\Notification::assertSentTo($a->member->user, \App\Notifications\SavingsWithdrawalDisbursedNotification::class);
        $this->assertTrue(\App\Models\ActivityLog::where('action', 'savings.withdrawals_batch_disbursed')->exists());

        // A single row can still be disbursed on its own.
        $component->call('disburse', $b->id)->assertSee('Withdrawal marked as disbursed');
        $this->assertSame('disbursed', $b->fresh()->status);
    }

    public function test_select_all_and_a_request_is_never_paid_twice(): void
    {
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        [$a, $b] = $this->authorizedWithdrawals([10000, 20000]);

        $component = Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->call('setTab', 'disbursement')
            ->call('selectAllAwaiting')
            ->assertSet('selected', [(string) $a->id, (string) $b->id]);

        // Someone else pays one of them in the meantime.
        Livewire::actingAs($treasurer)->test(WithdrawalsReview::class)->call('disburse', $a->id);

        $component->call('disburseSelected')
            ->assertSee('1 withdrawal disbursed')
            ->assertSee('1 skipped because it was no longer awaiting disbursement.');

        $this->assertSame(1, SavingsTransaction::where('withdrawal_request_id', $a->id)->count(), 'Paid once only.');
        $this->assertSame(1, SavingsTransaction::where('withdrawal_request_id', $b->id)->count());

        // Ticking the page twice unticks it; changing tab clears the selection.
        $component->call('togglePage', [$a->id, $b->id])
            ->assertSet('selected', [(string) $a->id, (string) $b->id])
            ->call('togglePage', [$a->id, $b->id])
            ->assertSet('selected', [])
            ->set('selected', [(string) $a->id])
            ->call('setTab', 'history')
            ->assertSet('selected', []);
    }

    public function test_batch_disbursement_needs_the_disburse_permission(): void
    {
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        $treasurer->revokePermissionTo('disburse_withdrawal');
        $treasurer->roles->each(fn ($role) => $role->revokePermissionTo('disburse_withdrawal'));
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        [$a] = $this->authorizedWithdrawals([10000]);

        Livewire::actingAs($treasurer->fresh())
            ->test(WithdrawalsReview::class)
            ->call('setTab', 'disbursement')
            ->assertDontSee('Disburse Selected')
            ->set('selected', [(string) $a->id])
            ->call('disburseSelected')
            ->assertForbidden();

        $this->assertSame('chairman_authorized', $a->fresh()->status);
    }

    /** Requests endorsed by the Treasurer and waiting for the Chairman. */
    protected function endorsedWithdrawals(array $amounts): array
    {
        return $this->authorizedWithdrawals($amounts, array_fill(0, count($amounts), ['status' => 'treasurer_approved', 'chairman_reviewed_at' => null]));
    }

    public function test_chairman_authorizes_several_withdrawals_at_once(): void
    {
        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');
        [$a, $b, $c] = $this->endorsedWithdrawals([10000, 20000, 30000]);

        $component = Livewire::actingAs($chairman)
            ->test(WithdrawalsAuthorization::class)
            ->assertSee('Authorize Selected (0)')
            ->set('selected', [(string) $a->id, (string) $c->id])
            ->assertSee('2</span> selected', false)
            ->assertSee('Authorize Selected (2)')
            ->call('openBatchAuthorize')
            ->assertSet('confirmingBatch', true)
            ->assertSee('Authorize 2 Withdrawals')
            ->assertSee($a->account_number)
            ->assertSee($c->account_number)
            ->assertSee('40,000.00')
            ->call('authorizeSelected')
            ->assertSet('confirmingBatch', false)
            ->assertSet('selected', [])
            ->assertSee('2 withdrawals authorized')
            ->assertSee('40,000.00) and sent to the Treasurer for disbursement.');

        foreach ([$a, $c] as $request) {
            $request->refresh();
            $this->assertSame('chairman_authorized', $request->status);
            $this->assertSame($chairman->id, $request->chairman_reviewed_by);
            $this->assertNotNull($request->chairman_reviewed_at);
        }
        $this->assertSame('treasurer_approved', $b->fresh()->status);
        // Authorizing doesn't pay anything out — that is still the Treasurer's step.
        $this->assertEquals(100000, (float) $a->account->fresh()->balance);
        $this->assertSame(2, \App\Models\ActivityLog::where('action', 'savings.withdrawal_authorized')->count());
        $this->assertSame(1, \App\Models\ActivityLog::where('action', 'savings.withdrawals_batch_authorized')->count());

        // The History tab has no checkboxes.
        $component->call('setTab', 'history')->assertDontSee('Authorize Selected');
    }

    public function test_batch_authorization_applies_the_withdrawal_rules(): void
    {
        $regular = SavingsProduct::where('code', SavingsProduct::REGULAR)->firstOrFail();
        \App\Models\WithdrawalCondition::create(['savings_product_id' => $regular->id, 'rule_type' => 'max_withdrawal_pct_of_balance', 'value' => '50', 'is_active' => true]);
        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');
        // Each account holds 100,000: 98,000 leaves less than the 5,000 minimum; 60,000 is over 50%.
        [$ok, $blocked, $warned] = $this->endorsedWithdrawals([10000, 98000, 60000]);

        $component = Livewire::actingAs($chairman)
            ->test(WithdrawalsAuthorization::class)
            ->call('selectAllAwaiting')
            ->assertSee('Authorize Selected (3)')
            ->call('openBatchAuthorize')
            ->assertSee('Will be held back')
            ->assertSee('Rule warning')
            ->call('authorizeSelected');

        $this->assertSame('chairman_authorized', $ok->fresh()->status);
        $this->assertSame('treasurer_approved', $blocked->fresh()->status);
        $this->assertSame('treasurer_approved', $warned->fresh()->status);
        $component->assertSee('2 held back because of a withdrawal rule')->assertSet('selected', [(string) $blocked->id, (string) $warned->id]);

        // With a note, the warned request goes through; the minimum balance never does.
        $component->call('openBatchAuthorize')
            ->set('batch_note', 'Approved by the committee.')
            ->call('authorizeSelected')
            ->assertSet('selected', [(string) $blocked->id]);

        $this->assertSame('chairman_authorized', $warned->fresh()->status);
        $this->assertSame('Approved by the committee.', $warned->fresh()->chairman_note);
        $this->assertSame('treasurer_approved', $blocked->fresh()->status);
    }

    public function test_batch_authorization_skips_a_request_no_longer_awaiting(): void
    {
        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');
        [$a, $b] = $this->endorsedWithdrawals([10000, 20000]);

        $component = Livewire::actingAs($chairman)
            ->test(WithdrawalsAuthorization::class)
            ->set('selected', [(string) $a->id, (string) $b->id])
            ->call('openBatchAuthorize');

        $b->update(['status' => 'chairman_declined', 'chairman_note' => 'Declined elsewhere']);

        $component->call('authorizeSelected');

        $this->assertSame('chairman_authorized', $a->fresh()->status);
        $this->assertSame('chairman_declined', $b->fresh()->status);
        $component->assertSee('1 withdrawal authorized')->assertSee('10,000.00) and sent to the Treasurer');
    }

    public function test_chairman_declines_several_withdrawals_at_once_with_one_reason(): void
    {
        $chairman = User::factory()->create();
        $chairman->assignRole('chairman');
        [$a, $b, $c] = $this->endorsedWithdrawals([10000, 20000, 30000]);

        $component = Livewire::actingAs($chairman)
            ->test(WithdrawalsAuthorization::class)
            ->assertSee('Decline Selected (0)')
            ->set('selected', [(string) $a->id, (string) $c->id])
            ->assertSee('Decline Selected (2)')
            ->call('openBatchDecline')
            ->assertSet('batchAction', 'decline')
            ->assertSee('Decline 2 Withdrawals')
            ->assertSee('Reason for declining (required)')
            ->assertSee($c->account_number)
            ->call('declineSelected')
            ->assertHasErrors('batch_note');

        $this->assertSame('treasurer_approved', $a->fresh()->status, 'Nothing is declined without a reason.');

        // A request authorized in the meantime is left alone.
        $c->update(['status' => 'chairman_authorized']);

        $component->set('batch_note', 'Cooperative funds are low this month.')
            ->call('declineSelected')
            ->assertSet('confirmingBatch', false)
            ->assertSet('selected', [])
            ->assertSee('1 withdrawal declined')
            ->assertSee('10,000.00)');

        $a->refresh();
        $this->assertSame('chairman_declined', $a->status);
        $this->assertSame('Cooperative funds are low this month.', $a->chairman_note);
        $this->assertSame($chairman->id, $a->chairman_reviewed_by);
        $this->assertSame('treasurer_approved', $b->fresh()->status);
        $this->assertSame('chairman_authorized', $c->fresh()->status);
        $this->assertSame(1, \App\Models\ActivityLog::where('action', 'savings.withdrawal_declined')->count());
        $this->assertTrue(\App\Models\ActivityLog::where('action', 'savings.withdrawals_batch_declined')->exists());

        // Single decline still works.
        $component->call('openDecline', $b->id)->set('chairman_note', 'Duplicate request')->call('decline')->assertSee('Withdrawal declined.');
        $this->assertSame('chairman_declined', $b->fresh()->status);
    }

    public function test_treasurer_rejects_several_pending_withdrawals_at_once_with_one_reason(): void
    {
        $treasurer = User::factory()->create();
        $treasurer->assignRole('treasurer');
        [$a, $b, $c] = $this->authorizedWithdrawals([10000, 20000, 30000], array_fill(0, 3, [
            'status' => 'pending', 'approved_amount' => null, 'treasurer_reviewed_at' => null, 'chairman_reviewed_at' => null,
        ]));

        $component = Livewire::actingAs($treasurer)
            ->test(WithdrawalsReview::class)
            ->assertSee('Reject Selected (0)')
            ->assertDontSee('Disburse Selected')
            ->set('selected', [(string) $a->id, (string) $c->id])
            ->assertSee('Reject Selected (2)')
            ->assertSee('40,000.00')
            ->call('openBatchReject')
            ->assertSet('batchAction', 'reject')
            ->assertSee('Reject 2 Withdrawals')
            ->assertSee('Reason for rejecting (required)')
            ->assertSee($c->account_number)
            ->call('rejectSelected')
            ->assertHasErrors('batch_note');

        $this->assertSame('pending', $a->fresh()->status, 'Nothing is rejected without a reason.');

        // A request endorsed in the meantime is left alone.
        $c->update(['status' => 'treasurer_approved', 'approved_amount' => 30000]);

        $component->set('batch_note', 'Your savings are committed to a loan.')
            ->call('rejectSelected')
            ->assertSet('confirmingBatch', false)
            ->assertSet('selected', [])
            ->assertSee('1 withdrawal request rejected');

        $a->refresh();
        $this->assertSame('treasurer_rejected', $a->status);
        $this->assertSame('Your savings are committed to a loan.', $a->treasurer_note);
        $this->assertSame($treasurer->id, $a->treasurer_reviewed_by);
        $this->assertSame('pending', $b->fresh()->status);
        $this->assertSame('treasurer_approved', $c->fresh()->status);
        $this->assertTrue(\App\Models\ActivityLog::where('action', 'savings.withdrawals_batch_rejected')->exists());

        // Select all ticks every pending request; single reject still works.
        $component->call('selectAllAwaiting')->assertSet('selected', [(string) $b->id])
            ->call('openReject', $b->id)->set('treasurer_note', 'Duplicate')->call('reject')
            ->assertSee('Withdrawal request rejected.')
            ->assertSet('selected', []);
        $this->assertSame('treasurer_rejected', $b->fresh()->status);

        // The disbursement tab's batch is untouched by this.
        $component->call('setTab', 'disbursement')->assertDontSee('Reject Selected');
    }
}
