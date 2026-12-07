<?php

namespace Tests\Feature;

use App\Livewire\Members\MemberDirectory;
use App\Models\Member;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Livewire\Livewire;
use Tests\TestCase;

class SerialNumberTest extends TestCase
{
    use RefreshDatabase;

    public function test_serial_numbers_count_rows_and_continue_across_pages(): void
    {
        $plain = Blade::render('@foreach ($items as $item)[@serial($items)]@endforeach', ['items' => collect(['a', 'b', 'c'])]);
        $this->assertSame('[1][2][3]', $plain);

        $noArgument = Blade::render('@foreach ($items as $item)[@serial()]@endforeach', ['items' => ['a', 'b']]);
        $this->assertSame('[1][2]', $noArgument);

        $page2 = new \Illuminate\Pagination\LengthAwarePaginator(['p', 'q'], 17, 15, 2);
        $paged = Blade::render('@foreach ($items as $item)[@serial($items)]@endforeach', ['items' => $page2]);
        $this->assertSame('[16][17]', $paged, 'Page 2 of a 15-per-page list starts at 16.');
    }

    public function test_the_member_directory_shows_an_s_n_column(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(SettingsSeeder::class);

        $secretary = User::factory()->create();
        $secretary->assignRole('secretary');

        foreach (['Aisha Bello', 'Bala Musa'] as $name) {
            $user = User::factory()->create();
            $user->assignRole('member');
            Member::factory()->create(['user_id' => $user->id, 'full_name' => $name, 'status' => 'active']);
        }

        Livewire::actingAs($secretary)
            ->test(MemberDirectory::class)
            ->assertSeeInOrder(['S/N', 'Name', '1', 'Aisha Bello', '2', 'Bala Musa']);
    }
}
