<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\MeasureUnit;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductSimilarity\DescriptionNormalizer;
use App\Services\ProductSimilarity\ProductSimilarityFinder;
use App\Services\ProductSimilarity\SimilarProduct;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Al capturar una solicitud de alta se avisa de productos/servicios parecidos
 * del catálogo de la misma empresa. Las descripciones usan palabras inventadas
 * para no depender del catálogo real de la base.
 */
class ProductSimilarityFinderTest extends TestCase
{
    use DatabaseTransactions;

    private int $companyId;

    private int $otherCompanyId;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        [$this->companyId, $this->otherCompanyId] = Company::query()->orderBy('id')->limit(2)->pluck('id')->all();
    }

    public function test_finds_a_shorter_description_inside_a_longer_one(): void
    {
        $existing = $this->product('Tornillo zafirino 1/8');

        $match = $this->findOne('tornillo zafirino cabeza hexagonal de 1/8', $existing);

        $this->assertGreaterThanOrEqual(0.5, $match->score);
        $this->assertFalse($match->measuresDiffer);
    }

    public function test_ignores_plurals_word_order_accents_and_inch_marks(): void
    {
        $existing = $this->product("Válvula zafirina de 3/4''");

        $this->findOne('3/4" VALVULAS ZAFIRINAS', $existing);
    }

    public function test_reads_a_typo_as_the_word_in_the_catalog(): void
    {
        $existing = $this->product('Engrane bivalvular 7/16');

        $this->findOne('engrane bivalbular 7/16', $existing);
    }

    public function test_sharing_only_a_measure_is_not_similar(): void
    {
        $existing = $this->product('Placa quimerita 9/64');

        $this->assertNotContains($existing->id, $this->foundIds('tornillo zafirino 9/64'));
    }

    public function test_flags_when_neither_description_has_the_measures_of_the_other(): void
    {
        $existing = $this->product('Tornillo zafirino 1/8');

        $this->assertTrue($this->findOne('tornillo zafirino 1/4', $existing)->measuresDiffer);
    }

    public function test_a_more_detailed_description_does_not_differ_in_measures(): void
    {
        $existing = $this->product('Válvula zafirina 6" 600');

        $this->assertFalse($this->findOne('valvula zafirina 6"', $existing)->measuresDiffer);
    }

    public function test_compares_only_with_the_same_company(): void
    {
        $existing = $this->product('Tornillo zafirino 1/8', companyId: $this->otherCompanyId);

        $this->assertNotContains($existing->id, $this->foundIds('tornillo zafirino 1/8'));
    }

    public function test_includes_pending_requests_but_not_rejected_ones(): void
    {
        $pending = $this->product('Tornillo zafirino 1/8', status: null);
        $rejected = $this->product('Tornillo zafirino 1/8 cromado', status: null);
        $rejected->status()->transitionTo('rechazado', ['respuesta' => 'Duplicado']);

        $foundIds = $this->foundIds('tornillo zafirino 1/8');

        $this->assertContains($pending->id, $foundIds);
        $this->assertNotContains($rejected->id, $foundIds);
    }

    public function test_a_request_is_not_similar_to_itself(): void
    {
        $request = $this->product('Tornillo zafirino 1/8', status: null);

        $found = app(ProductSimilarityFinder::class)->find($request->name, $this->companyId, $request->id);

        $this->assertNotContains($request->id, $found->map(fn (SimilarProduct $match): int => $match->product->id)->all());
    }

    public function test_an_empty_description_finds_nothing(): void
    {
        $this->assertTrue(app(ProductSimilarityFinder::class)->find('  de la  ', $this->companyId)->isEmpty());
    }

    public function test_normalizes_measures_and_units(): void
    {
        $normalizer = new DescriptionNormalizer;

        $this->assertSame(['esparrag', '7/8', '6.5', '2-1/2', 'astm', '193', 'gr', 'b7'], $normalizer->tokens("Espárragos de 7/8'' x 6.500'' x 2 1/2 ASTM A-193 gr.B7"));
        $this->assertSame(['cabl', '3m', 'diametr', '1'], $normalizer->tokens('Cables de 3 mts Ø 1.000"'));
        $this->assertSame(['tornill', 'acer', 'inoxidabl'], $normalizer->tokens('Perno AC inox'));
    }

    private function findOne(string $description, Product $expected): SimilarProduct
    {
        $match = app(ProductSimilarityFinder::class)
            ->find($description, $this->companyId)
            ->first(fn (SimilarProduct $match): bool => $match->product->id === $expected->id);

        $this->assertNotNull($match, "\"{$description}\" no encontró \"{$expected->name}\".");

        return $match;
    }

    /**
     * @return list<int>
     */
    private function foundIds(string $description): array
    {
        return app(ProductSimilarityFinder::class)
            ->find($description, $this->companyId)
            ->map(fn (SimilarProduct $match): int => $match->product->id)
            ->all();
    }

    private function product(string $name, ?string $status = 'aprobado', ?int $companyId = null): Product
    {
        return Product::create(array_filter([
            'name' => $name,
            'code' => 'TEST-SIM',
            'status' => $status,
            'type_purchase' => 'proveeduria',
            'company_id' => $companyId ?? $this->companyId,
            'unit_id' => MeasureUnit::query()->value('id'),
            'requester_id' => User::query()->value('id'),
        ]));
    }
}
