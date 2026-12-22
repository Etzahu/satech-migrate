<?php

namespace Tests\Feature;

use App\Filament\Purchases\Resources\PurchaseProviderResource\Pages\CreatePurchaseProvider;
use App\Filament\Purchases\Resources\PurchaseProviderResource\Pages\EditPurchaseProvider;
use App\Models\PurchaseProvider;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El Catálogo deja la CLABE opcional porque los proveedores extranjeros no
 * tienen, pero la columna no admite NULL: el alta y la edición tronaban.
 */
class ProviderWithoutClabeTest extends TestCase
{
    use DatabaseTransactions;

    private const RFC = 'PRUEBA-SIN-CLABE';

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $manager = User::withRole('gerente_compras')->where('active', 1)->first();
        $this->assertNotNull($manager, 'No hay un gerente de compras activo.');

        Filament::setCurrentPanel('compras');
        $this->actingAs($manager);
    }

    /**
     * @param  array<string, ?string>  $bankData
     */
    private function createProvider(array $bankData): PurchaseProvider
    {
        Livewire::test(CreatePurchaseProvider::class)
            ->fillForm([
                'rfc' => self::RFC,
                'company_name' => 'Proveedor extranjero de prueba sin CLABE',
                'street' => 'Avenue J',
                'number' => '100',
                'neighborhood' => 'NA',
                'municipality' => 'San Leon',
                'state' => 'Texas',
                'country' => 'USA',
                'cp' => '77539',
                'approval_chain' => 'normal',
                ...$bankData,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        return PurchaseProvider::query()->where('rfc', self::RFC)->sole();
    }

    public function test_se_da_de_alta_un_proveedor_sin_datos_bancarios(): void
    {
        $provider = $this->createProvider([]);

        $this->assertSame('', $provider->bank_account_number);
        $this->assertSame('aprobado', $provider->status);
    }

    public function test_se_da_de_alta_un_proveedor_con_cuenta_pero_sin_clabe(): void
    {
        $provider = $this->createProvider(['bank' => 'NO APLICA', 'bank_account' => 'SWIFT TEST']);

        $this->assertSame('SWIFT TEST', $provider->bank_account);
        $this->assertSame('', $provider->bank_account_number);
    }

    public function test_la_clabe_capturada_se_guarda_y_se_puede_borrar_al_editar(): void
    {
        $provider = $this->createProvider(['bank_account_number' => '012180000000000015']);
        $this->assertSame('012180000000000015', $provider->bank_account_number);

        Livewire::test(EditPurchaseProvider::class, ['record' => $provider->getRouteKey()])
            ->fillForm(['bank_account_number' => ''])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('', $provider->refresh()->bank_account_number);
    }
}
