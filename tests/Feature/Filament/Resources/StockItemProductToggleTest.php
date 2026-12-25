<?php

use App\Filament\Resources\StockItemResource\Pages\ListStockItems;
use App\Filament\Resources\StockItemResource\Pages\ViewStockItem;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function () {
    foreach ([
        'view_stock_levels_product',
        'update_product',
        'view_product',
    ] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }

    Brand::factory()->create(['is_active' => true]);
    Category::factory()->create(['is_active' => true]);
});

it('allows authorized users to toggle product is_active inline on ListStockItems', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['view_stock_levels_product', 'update_product']);
    $this->actingAs($user);

    $product = Product::factory()->create(['is_active' => true]);

    livewire(ListStockItems::class)
        ->assertSuccessful()
        ->assertTableColumnExists('is_active')
        ->call('updateTableColumnState', 'is_active', (string) $product->getKey(), false)
        ->assertSuccessful();

    expect((bool) $product->fresh()->is_active)->toBeFalse();

    livewire(ListStockItems::class)
        ->call('updateTableColumnState', 'is_active', (string) $product->getKey(), true)
        ->assertSuccessful();

    expect((bool) $product->fresh()->is_active)->toBeTrue();
});

it('prevents users without update_product from toggling or seeing bulk toggle actions', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['view_stock_levels_product']);
    $this->actingAs($user);

    $product = Product::factory()->create(['is_active' => true]);

    $component = livewire(ListStockItems::class)
        ->assertSuccessful()
        ->assertTableBulkActionHidden('activateProducts')
        ->assertTableBulkActionHidden('deactivateProducts')
        ->call('updateTableColumnState', 'is_active', (string) $product->getKey(), false)
        ->assertReturned(null);

    $column = $component->instance()->getTable()->getColumn('is_active');
    expect($column->record($product)->isDisabled())->toBeTrue()
        ->and((bool) $product->fresh()->is_active)->toBeTrue();
});

it('filters open and closed products using the is_active TernaryFilter', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['view_stock_levels_product', 'update_product']);
    $this->actingAs($user);

    $openProduct = Product::factory()->create(['is_active' => true]);
    $closedProduct = Product::factory()->create(['is_active' => false]);

    livewire(ListStockItems::class)
        ->assertSuccessful()
        ->assertCanSeeTableRecords([$openProduct, $closedProduct])
        ->filterTable('is_active', true)
        ->assertCanSeeTableRecords([$openProduct])
        ->assertCanNotSeeTableRecords([$closedProduct])
        ->filterTable('is_active', false)
        ->assertCanSeeTableRecords([$closedProduct])
        ->assertCanNotSeeTableRecords([$openProduct]);
});

it('opens and closes selected products via bulk actions', function () {
    $user = User::factory()->create();
    $user->givePermissionTo(['view_stock_levels_product', 'update_product']);
    $this->actingAs($user);

    $first = Product::factory()->create(['is_active' => true]);
    $second = Product::factory()->create(['is_active' => true]);

    livewire(ListStockItems::class)
        ->callTableBulkAction('deactivateProducts', [$first, $second])
        ->assertHasNoTableBulkActionErrors();

    expect((bool) $first->fresh()->is_active)->toBeFalse()
        ->and((bool) $second->fresh()->is_active)->toBeFalse();

    livewire(ListStockItems::class)
        ->callTableBulkAction('activateProducts', [$first, $second])
        ->assertHasNoTableBulkActionErrors();

    expect((bool) $first->fresh()->is_active)->toBeTrue()
        ->and((bool) $second->fresh()->is_active)->toBeTrue();
});

it('toggles product status via ViewStockItem header action only for authorized users', function () {
    $editor = User::factory()->create();
    $editor->givePermissionTo(['view_stock_levels_product', 'update_product']);

    $viewer = User::factory()->create();
    $viewer->givePermissionTo(['view_stock_levels_product']);

    $product = Product::factory()->create(['is_active' => true]);

    $this->actingAs($editor);
    livewire(ViewStockItem::class, ['record' => $product->getRouteKey()])
        ->assertSuccessful()
        ->assertActionVisible('toggleActive')
        ->callAction('toggleActive');

    expect((bool) $product->fresh()->is_active)->toBeFalse();

    livewire(ViewStockItem::class, ['record' => $product->getRouteKey()])
        ->callAction('toggleActive');

    expect((bool) $product->fresh()->is_active)->toBeTrue();

    $this->actingAs($viewer);
    livewire(ViewStockItem::class, ['record' => $product->getRouteKey()])
        ->assertSuccessful()
        ->assertActionHidden('toggleActive');
});
