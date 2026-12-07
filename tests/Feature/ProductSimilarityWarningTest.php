<?php

namespace Tests\Feature;

use App\Filament\Purchases\Resources\ProductResource\Pages\EditProduct;
use App\Filament\Purchases\Resources\ProductResource\Pages\ListProducts as CatalogListProducts;
use App\Filament\Purchases\Resources\RequestIncorporation\CatalogResource\Pages\CreateProduct;
use App\Models\Company;
use App\Models\MeasureUnit;
use App\Models\Product;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Quien captura una solicitud de alta ve los productos/servicios parecidos y
 * confirma que lo suyo es diferente; quien la revisa ve los mismos parecidos y
 * cuáles vio el solicitante.
 */
class ProductSimilarityWarningTest extends TestCase
{
    use DatabaseTransactions;

    private const SIMILAR_NAME = 'Tornillo zafirino 1/8';

    private const NEW_NAME = 'Tornillo zafirino cabeza hexagonal de 1/8';

    private User $requester;

    private User $purchasingManager;

    private Product $existing;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Filament::setCurrentPanel('compras');

        $purchasingManager = User::withRole('gerente_compras')->where('active', 1)->first();
        $requester = User::role('solicita_requisicion_compra')
            ->where('active', 1)
            ->where('id', '!=', $purchasingManager?->id)
            ->first();

        $this->assertNotNull($purchasingManager, 'No hay un gerente de compras activo.');
        $this->assertNotNull($requester, 'No hay un solicitante activo.');

        $this->purchasingManager = $purchasingManager;
        $this->requester = $requester;

        session([
            'company_id' => Company::query()->orderBy('id')->value('id'),
            'company_name' => 'test',
            'company_acronym' => 'T',
        ]);

        $this->existing = Product::create([
            'name' => self::SIMILAR_NAME,
            'code' => 'TEST-SIM',
            'status' => 'aprobado',
            'type_purchase' => 'proveeduria',
            'company_id' => session('company_id'),
            'unit_id' => MeasureUnit::query()->value('id'),
            'requester_id' => $requester->id,
        ]);
    }

    public function test_requester_sees_the_similar_products_after_writing_the_description(): void
    {
        $this->actingAs($this->requester);

        Livewire::test(CreateProduct::class)
            ->assertDontSee(self::SIMILAR_NAME)
            ->fillForm(['name' => self::NEW_NAME])
            ->assertSee('Encontramos 1 producto/servicio similar')
            ->assertSee(self::SIMILAR_NAME)
            ->assertSee('TEST-SIM')
            ->assertFormFieldVisible('acknowledge_similar_products');
    }

    public function test_requester_must_confirm_before_continuing_with_similar_products(): void
    {
        $this->actingAs($this->requester);

        Livewire::test(CreateProduct::class)
            ->fillForm($this->requestData())
            ->call('create')
            ->assertHasFormErrors(['acknowledge_similar_products' => 'accepted']);

        $this->assertFalse(Product::query()->where('name', mb_strtolower(self::NEW_NAME))->exists());
    }

    public function test_confirming_saves_what_the_requester_saw(): void
    {
        $this->actingAs($this->requester);

        Livewire::test(CreateProduct::class)
            ->fillForm([...$this->requestData(), 'acknowledge_similar_products' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $request = Product::query()->where('name', mb_strtolower(self::NEW_NAME))->firstOrFail();

        $this->assertSame('pendiente', $request->status);
        $this->assertContains($this->existing->id, $request->acknowledgedSimilarProductIds());
    }

    public function test_without_similar_products_no_confirmation_is_asked(): void
    {
        $this->actingAs($this->requester);
        $name = 'Quimerita bivalvular extraordinaria '.uniqid();

        Livewire::test(CreateProduct::class)
            ->assertSee('Al terminar de escribir la descripción verás aquí')
            ->fillForm([...$this->requestData(), 'name' => $name])
            ->assertDontSee('Al terminar de escribir la descripción verás aquí')
            ->assertSee('Sin productos/servicios similares')
            ->assertFormFieldHidden('acknowledge_similar_products')
            ->call('create')
            ->assertHasNoFormErrors();

        $request = Product::query()->where('name', mb_strtolower($name))->firstOrFail();

        $this->assertNull($request->acknowledged_similar_products);
    }

    public function test_reviewer_sees_the_similar_products_and_which_ones_the_requester_saw(): void
    {
        $request = $this->pendingRequest(self::NEW_NAME, acknowledged: [['id' => $this->existing->id, 'score' => 0.7]]);

        $this->actingAs($this->purchasingManager);

        Livewire::test(EditProduct::class, ['record' => $request->getRouteKey()])
            ->assertSee('Hay 1 producto/servicio similar en el catálogo')
            ->assertSee(self::SIMILAR_NAME)
            ->assertSee('El solicitante la vio')
            ->assertSee('el solicitante vio 1 similar y confirmó');
    }

    public function test_reviewer_is_told_when_nothing_similar_was_found(): void
    {
        $request = $this->pendingRequest('Quimerita bivalvular extraordinaria '.uniqid());

        $this->actingAs($this->purchasingManager);

        Livewire::test(EditProduct::class, ['record' => $request->getRouteKey()])
            ->assertSee('Sin productos/servicios similares en el catálogo')
            ->assertDontSee('El solicitante la vio');
    }

    public function test_reviewer_list_counts_the_similar_products_of_pending_requests(): void
    {
        $request = $this->pendingRequest(self::NEW_NAME);

        $this->actingAs($this->purchasingManager);

        Livewire::test(CatalogListProducts::class)
            ->assertTableColumnHidden('similar_products')
            ->set('activeTab', 'pendiente')
            ->assertTableColumnVisible('similar_products')
            ->assertTableColumnStateSet('similar_products', 1, $request);
    }

    /**
     * @return array<string, mixed>
     */
    private function requestData(): array
    {
        return [
            'name' => self::NEW_NAME,
            'unit_id' => MeasureUnit::query()->value('id'),
            'type_purchase' => 'proveeduria',
        ];
    }

    /**
     * @param  list<array{id: int, score: float}>|null  $acknowledged
     */
    private function pendingRequest(string $name, ?array $acknowledged = null): Product
    {
        return Product::create([
            'name' => $name,
            'code' => 'Sin código asignado',
            'type_purchase' => 'proveeduria',
            'company_id' => session('company_id'),
            'unit_id' => MeasureUnit::query()->value('id'),
            'requester_id' => $this->requester->id,
            'acknowledged_similar_products' => $acknowledged,
        ]);
    }
}
