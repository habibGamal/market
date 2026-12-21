<?php

use App\Filament\Resources\VaultTransactionResource\Pages\ListVaultTransactions;
use App\Models\User;
use App\Models\Vault;
use App\Models\VaultTransaction;
use Spatie\Permission\Models\Permission;

use function Pest\Livewire\livewire;

beforeEach(function () {
    foreach ([
        'view_any_vault::transaction',
        'view_vault::transaction',
        'create_vault::transaction',
        'view_any_vault',
        'view_vault',
    ] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
});

it('displays notes, searches notes, and filters vault transactions by from and to vaults', function () {
    $user = User::factory()->create();
    $user->givePermissionTo([
        'view_any_vault::transaction',
        'view_vault::transaction',
        'create_vault::transaction',
        'view_any_vault',
        'view_vault',
    ]);
    $this->actingAs($user);

    $cashVault = Vault::create(['name' => 'الخزينة النقدية', 'balance' => 25000]);
    $bankVault = Vault::create(['name' => 'خزينة البنك الأهلي', 'balance' => 50000]);
    $walletVault = Vault::create(['name' => 'خزينة فودافون كاش', 'balance' => 12000]);

    $txCashToBank = VaultTransaction::create([
        'from_vault_id' => $cashVault->id,
        'to_vault_id' => $bankVault->id,
        'amount' => 5000,
        'description' => 'توريد مبيعات اليوم للبنك',
    ]);

    $txBankToWallet = VaultTransaction::create([
        'from_vault_id' => $bankVault->id,
        'to_vault_id' => $walletVault->id,
        'amount' => 3500,
        'description' => 'تحويل لمحفظة سداد الموردين',
    ]);

    $txWalletToCash = VaultTransaction::create([
        'from_vault_id' => $walletVault->id,
        'to_vault_id' => $cashVault->id,
        'amount' => 1500,
        'description' => 'تغذية الخزينة النقدية للمصروفات',
    ]);

    livewire(ListVaultTransactions::class)
        ->assertSuccessful()
        ->assertTableColumnExists('description')
        ->assertCanSeeTableRecords([$txCashToBank, $txBankToWallet, $txWalletToCash])
        ->assertSee('توريد مبيعات اليوم للبنك')
        ->assertSee('تحويل لمحفظة سداد الموردين')
        ->searchTable('سداد الموردين')
        ->assertCanSeeTableRecords([$txBankToWallet])
        ->assertCanNotSeeTableRecords([$txCashToBank, $txWalletToCash])
        ->searchTable('')
        ->filterTable('from_vault_id', $cashVault->id)
        ->assertCanSeeTableRecords([$txCashToBank])
        ->assertCanNotSeeTableRecords([$txBankToWallet, $txWalletToCash])
        ->removeTableFilters()
        ->filterTable('to_vault_id', $walletVault->id)
        ->assertCanSeeTableRecords([$txBankToWallet])
        ->assertCanNotSeeTableRecords([$txCashToBank, $txWalletToCash]);
});
