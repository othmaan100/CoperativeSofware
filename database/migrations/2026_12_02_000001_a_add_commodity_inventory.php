<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Commodity cycles priced up front by the Store Officer, plus a store
 * inventory ledger.
 *
 * - `commodity_cycles.uses_inventory`: cycles on the new flow (prices set
 *   while open, stock tracked by the ledger, no separate stock-count step).
 *   Cycles still open or awaiting pricing move to the new flow; cycles
 *   already past pricing finish on the old one.
 * - `commodity_cycle_prices.unit`: a price is for one unit of an item
 *   (e.g. "Full bag" and "Half bag" priced separately). Null on old rows,
 *   which priced the item whatever the unit.
 * - `commodity_stock_movements`: every receipt, damage, release, adjustment,
 *   write-off and carry-over, per cycle, item and unit.
 *
 * Live server: database/sql/2026_12_02_commodity_inventory.sql does the same.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commodity_cycles', function (Blueprint $table) {
            $table->boolean('uses_inventory')->default(false)->after('status');
        });

        DB::table('commodity_cycles')->whereIn('status', ['open', 'requests_closed'])->update(['uses_inventory' => true]);

        Schema::table('commodity_cycle_prices', function (Blueprint $table) {
            $table->string('unit')->nullable()->after('commodity_item_id');
        });

        Schema::create('commodity_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commodity_cycle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('commodity_item_id')->constrained('commodity_items');
            $table->string('unit');
            $table->string('type');
            // Signed: + adds to good stock in the store, − takes it out.
            $table->decimal('quantity', 10, 2);
            $table->decimal('unit_cost', 14, 2)->nullable();
            $table->string('reference')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('commodity_request_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('related_cycle_id')->nullable()->constrained('commodity_cycles')->nullOnDelete();
            $table->date('occurred_on');
            $table->foreignId('recorded_by')->constrained('users');
            $table->timestamps();

            $table->index(['commodity_cycle_id', 'commodity_item_id', 'unit'], 'csm_cycle_item_unit_idx');
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $grants = [
            'manage_commodity_inventory' => ['store_officer', 'super_admin'],
            'view_commodity_inventory' => ['store_officer', 'chairman', 'secretary', 'super_admin'],
            'price_commodity_cycle' => ['store_officer'],
            'manage_commodity_catalogue' => ['store_officer'],
        ];
        foreach ($grants as $permissionName => $roles) {
            $permission = Permission::findOrCreate($permissionName, 'web');
            foreach ($roles as $roleName) {
                Role::query()->where('name', $roleName)->where('guard_name', 'web')->first()?->givePermissionTo($permission);
            }
        }

        // Pricing moves from the Secretary to the Store Officer.
        Role::query()->where('name', 'secretary')->where('guard_name', 'web')->first()?->revokePermissionTo('price_commodity_cycle');

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::query()->whereIn('name', ['manage_commodity_inventory', 'view_commodity_inventory'])->delete();
        Role::query()->where('name', 'store_officer')->first()?->revokePermissionTo(['price_commodity_cycle', 'manage_commodity_catalogue']);
        Role::query()->where('name', 'secretary')->first()?->givePermissionTo('price_commodity_cycle');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::dropIfExists('commodity_stock_movements');
        Schema::table('commodity_cycle_prices', fn (Blueprint $table) => $table->dropColumn('unit'));
        Schema::table('commodity_cycles', fn (Blueprint $table) => $table->dropColumn('uses_inventory'));
    }
};
