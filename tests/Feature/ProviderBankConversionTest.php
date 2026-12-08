<?php

namespace Tests\Feature;

use App\Enums\Bank;
use App\Filament\Purchases\Resources\PurchaseProviderResource\Pages\CreatePurchaseProvider as CatalogCreateProvider;
use App\Filament\Purchases\Resources\RequestIncorporation\PurchaseProviderResource\Pages\CreatePurchaseProvider as RequestCreateProvider;
use App\Models\User;
use App\Services\ProviderBankConversionService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El banco del proveedor se guarda por nombre, y los que quedaron guardados
 * como número se traducen con la lista que estaba vigente cuando se eligieron.
 *
 * Hasta dic-2026 se guardaba la posición en la lista, que cambió en el
 * Catálogo (17-oct-2025) y en la Solicitud (10-ago-2026): el 6 que en la lista
 * original era BBVA se veía como AUTOFIN o AZTECA. Los proveedores de prueba
 * se insertan directo en la tabla para fijar su fecha de alta y su formulario.
 */
class ProviderBankConversionTest extends TestCase
{
    use DatabaseTransactions;

    private const BBVA_CLABE = '012180000000000015';

    private const BBVA_CLABE_WITH_TYPO = '012180000000000016';

    private int $userId;

    /** @var list<string> */
    private array $reportsBefore;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userId = (int) User::query()->value('id');
        $this->reportsBefore = $this->reports();
    }

    protected function tearDown(): void
    {
        File::delete(array_diff($this->reports(), $this->reportsBefore));

        parent::tearDown();
    }

    /**
     * @return list<string>
     */
    private function reports(): array
    {
        return File::glob(storage_path('app/reportes/bancos-proveedores-*.xlsx')) ?: [];
    }

    /**
     * Inserta un proveedor dado de alta por el Catálogo (quien pide y quien
     * aprueba es la misma persona) o por la Solicitud (sin aprobador).
     */
    private function provider(string $bank, string $clabe, string $createdAt, bool $fromCatalog): int
    {
        $key = uniqid('BANCO-');

        return DB::table('purchase_providers')->insertGetId([
            'rfc' => $key,
            'company_name' => "Proveedor de prueba {$key}",
            'street' => 'Calle',
            'number' => '1',
            'neighborhood' => 'Centro',
            'municipality' => 'Querétaro',
            'state' => 'Querétaro',
            'country' => 'México',
            'bank' => $bank,
            'bank_account' => '0',
            'bank_account_number' => $clabe,
            'status' => 'aprobado',
            'user_request_id' => $this->userId,
            'user_approve_id' => $fromCatalog ? $this->userId : null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function planFor(int $providerId): ?array
    {
        return collect(app(ProviderBankConversionService::class)->plan())->firstWhere('id', $providerId);
    }

    private function storedBank(int $providerId): ?string
    {
        return DB::table('purchase_providers')->where('id', $providerId)->value('bank');
    }

    public function test_las_opciones_guardan_el_nombre_del_banco(): void
    {
        $options = Bank::options();

        $this->assertSame(array_keys($options), array_values($options));
        $this->assertArrayHasKey('KPTL México Bank, S.A', $options);
        $this->assertArrayHasKey('NO APLICA', $options);
        $this->assertArrayNotHasKey('NO APLICA', Bank::options(withNotApplicable: false));
    }

    public function test_todo_banco_de_las_listas_viejas_existe_en_la_lista_nueva(): void
    {
        $historical = array_merge(
            ProviderBankConversionService::ORIGINAL_LIST,
            ProviderBankConversionService::CATALOG_LIST,
            ProviderBankConversionService::REQUEST_LIST,
        );

        foreach (array_unique($historical) as $name) {
            $this->assertNotNull(Bank::tryFrom($name), "{$name} no está en App\\Enums\\Bank");
        }
    }

    public function test_la_clabe_identifica_al_banco_solo_si_su_digito_verificador_cuadra(): void
    {
        // Ejemplo público de CLABE de IXE.
        $this->assertSame(Bank::Ixe, Bank::fromClabe('032180000118359719'));
        $this->assertSame(Bank::BbvaBancomer, Bank::fromClabe(self::BBVA_CLABE));
        $this->assertSame(Bank::Banorte, Bank::fromClabe('072-180-00000000002-6'));

        $this->assertNull(Bank::fromClabe(self::BBVA_CLABE_WITH_TYPO));
        $this->assertNull(Bank::fromClabe('0121800000000000'));
        $this->assertNull(Bank::fromClabe(null));
    }

    public function test_la_clabe_decide_el_banco_aunque_el_numero_se_haya_elegido_con_otra_lista(): void
    {
        // 6 en la lista original es BBVA; hoy el Catálogo lo muestra como AUTOFIN.
        $original = $this->provider('6', self::BBVA_CLABE, '2025-05-06 10:00:00', fromCatalog: false);
        // 25 en la lista de la Solicitud es BBVA; se editó desde ahí después del cambio.
        $editedLater = $this->provider('25', self::BBVA_CLABE, '2025-01-08 10:00:00', fromCatalog: true);

        foreach ([$original, $editedLater] as $providerId) {
            $row = $this->planFor($providerId);

            $this->assertSame('BBVA BANCOMER', $row['bank']);
            $this->assertSame('CLABE', $row['source']);
            $this->assertNull($row['review']);
        }

        $this->assertSame('AUTOFIN', $this->planFor($original)['shown_in_catalog']);
        $this->assertSame('AZTECA', $this->planFor($original)['shown_in_request']);
    }

    public function test_sin_clabe_usa_la_lista_del_formulario_vigente_en_la_fecha_de_alta(): void
    {
        $catalogBefore = $this->provider('6', '0', '2025-10-17 22:00:00', fromCatalog: true);
        $catalogAfter = $this->provider('6', '0', '2025-10-17 22:30:00', fromCatalog: true);
        $requestBefore = $this->provider('59', '', '2026-08-10 11:44:02', fromCatalog: false);
        $requestAfter = $this->provider('59', '', '2026-08-10 13:08:13', fromCatalog: false);

        $this->assertSame('BBVA BANCOMER', $this->planFor($catalogBefore)['bank']);
        $this->assertSame('Lista original (ene-2025)', $this->planFor($catalogBefore)['source']);
        $this->assertSame('AUTOFIN', $this->planFor($catalogAfter)['bank']);
        $this->assertSame('Lista del Catálogo (oct-2025)', $this->planFor($catalogAfter)['source']);
        $this->assertSame('WAL-MART', $this->planFor($requestBefore)['bank']);
        $this->assertSame('JP MORGAN', $this->planFor($requestAfter)['bank']);
        $this->assertSame('Lista de la Solicitud (ago-2026)', $this->planFor($requestAfter)['source']);

        $this->assertSame('Sin CLABE para confirmar el banco.', $this->planFor($requestAfter)['review']);
    }

    public function test_marca_para_revisar_lo_que_la_clabe_no_confirma(): void
    {
        // En el Catálogo nuevo el 1 es ABC CAPITAL, en ninguna lista es BBVA.
        $contradicted = $this->provider('1', self::BBVA_CLABE, '2025-12-16 10:00:00', fromCatalog: true);
        $typo = $this->provider('26', self::BBVA_CLABE_WITH_TYPO, '2025-12-16 10:00:00', fromCatalog: true);
        $outOfList = $this->provider('99', '0', '2025-12-16 10:00:00', fromCatalog: true);

        $this->assertSame('BBVA BANCOMER', $this->planFor($contradicted)['bank']);
        $this->assertSame('La CLABE es de BBVA BANCOMER, pero se había elegido ABC CAPITAL.', $this->planFor($contradicted)['review']);

        $this->assertSame('BBVA BANCOMER', $this->planFor($typo)['bank']);
        $this->assertStringContainsString('dígito verificador', $this->planFor($typo)['review']);

        $this->assertNull($this->planFor($outOfList)['bank']);
        $this->assertStringContainsString('no existe', $this->planFor($outOfList)['review']);
    }

    public function test_solo_toma_los_bancos_guardados_como_numero(): void
    {
        $byName = $this->provider('SANTANDER', self::BBVA_CLABE, '2025-12-16 10:00:00', fromCatalog: true);
        $empty = $this->provider('', '0', '2025-12-16 10:00:00', fromCatalog: true);

        $this->assertNull($this->planFor($byName));
        $this->assertNull($this->planFor($empty));
    }

    public function test_en_prueba_en_seco_no_cambia_nada_y_deja_el_reporte(): void
    {
        $providerId = $this->provider('6', self::BBVA_CLABE, '2025-05-06 10:00:00', fromCatalog: false);

        $this->artisan('purchases:convert-provider-banks --dry-run')
            ->expectsOutputToContain('Modo de prueba: no se cambió ningún proveedor')
            ->assertSuccessful();

        $this->assertSame('6', $this->storedBank($providerId));
        $this->assertCount(1, array_diff($this->reports(), $this->reportsBefore));
    }

    public function test_convierte_el_numero_en_nombre_sin_tocar_la_fecha_de_edicion(): void
    {
        $converted = $this->provider('6', self::BBVA_CLABE, '2025-05-06 10:00:00', fromCatalog: false);
        $outOfList = $this->provider('99', '0', '2025-12-16 10:00:00', fromCatalog: true);
        $byName = $this->provider('SANTANDER', '0', '2025-12-16 10:00:00', fromCatalog: true);

        $this->artisan('purchases:convert-provider-banks')
            ->expectsOutputToContain('Se convirtieron')
            ->assertSuccessful();

        $this->assertSame('BBVA BANCOMER', $this->storedBank($converted));
        $this->assertSame('2025-05-06 10:00:00', DB::table('purchase_providers')->where('id', $converted)->value('updated_at'));
        $this->assertSame('99', $this->storedBank($outOfList));
        $this->assertSame('SANTANDER', $this->storedBank($byName));

        // Una segunda corrida ya no encuentra a ese proveedor.
        $this->assertNull($this->planFor($converted));
    }

    public function test_la_solicitud_acepta_el_nombre_del_banco_y_rechaza_el_numero_y_no_aplica(): void
    {
        $buyer = User::role('comprador')->where('active', 1)->first();
        $this->assertNotNull($buyer, 'No hay un comprador activo.');

        Filament::setCurrentPanel('compras');
        $this->actingAs($buyer);

        Livewire::test(RequestCreateProvider::class)
            ->fillForm(['bank' => 'KPTL México Bank, S.A'])
            ->call('create')
            ->assertHasNoFormErrors(['bank']);

        foreach (['6', 'NO APLICA'] as $invalid) {
            Livewire::test(RequestCreateProvider::class)
                ->fillForm(['bank' => $invalid])
                ->call('create')
                ->assertHasFormErrors(['bank']);
        }
    }

    public function test_el_catalogo_acepta_no_aplica_y_no_lo_preselecciona(): void
    {
        $manager = User::withRole('gerente_compras')->where('active', 1)->first();
        $this->assertNotNull($manager, 'No hay un gerente de compras activo.');

        Filament::setCurrentPanel('compras');
        $this->actingAs($manager);

        Livewire::test(CatalogCreateProvider::class)
            ->assertFormSet(['bank' => null])
            ->fillForm(['bank' => 'NO APLICA'])
            ->call('create')
            ->assertHasNoFormErrors(['bank']);
    }
}
