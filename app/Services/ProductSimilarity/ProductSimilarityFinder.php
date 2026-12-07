<?php

namespace App\Services\ProductSimilarity;

use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Busca en el catálogo de la empresa productos/servicios parecidos a una
 * descripción. Solo avisa: nunca impide capturar ni aprobar.
 *
 * Cada palabra pesa según qué tan rara es en el catálogo de la empresa
 * ("servicio" o "barra" casi no distinguen; "montacargas" sí) y las medidas
 * pesan un poco más. La calificación promedia la contención (cuánto del texto
 * más corto está en el otro, para que "tornillo 1/8" aparezca al capturar
 * "tornillo cabeza hexagonal de 1/8") y Jaccard (qué tanto comparten en total).
 */
class ProductSimilarityFinder
{
    private const MEASURE_MULTIPLIER = 1.5;

    /**
     * Una palabra en a lo más tantos productos puede ser un error de dedo...
     */
    private const RARE_WORD_MAX_PRODUCTS = 3;

    /**
     * ...si la palabra a una letra de distancia aparece al menos tantas veces más.
     */
    private const COMMON_WORD_FACTOR = 10;

    /**
     * Por empresa: palabras de cada producto, en cuántos productos aparece
     * cada palabra y cuántos productos hay.
     *
     * @var array<int, array{products: Collection<int, Product>, tokens: array<int, list<string>>, frequency: array<string, int>, count: int}>
     */
    private array $catalogs = [];

    /**
     * @var array<string, Collection<int, SimilarProduct>>
     */
    private array $results = [];

    /**
     * @param  list<ProductCandidateSource>  $sources
     */
    public function __construct(
        private readonly DescriptionNormalizer $normalizer,
        private readonly array $sources,
    ) {}

    /**
     * @return Collection<int, SimilarProduct>
     */
    public function find(?string $description, int $companyId, ?int $ignoreProductId = null): Collection
    {
        $queryTokens = $this->normalizer->tokens((string) $description);

        if ($queryTokens === []) {
            return collect();
        }

        $key = $companyId.'|'.$ignoreProductId.'|'.implode(' ', $queryTokens);

        return $this->results[$key] ??= $this->rank($queryTokens, $companyId, $ignoreProductId);
    }

    /**
     * @param  list<string>  $queryTokens
     * @return Collection<int, SimilarProduct>
     */
    private function rank(array $queryTokens, int $companyId, ?int $ignoreProductId): Collection
    {
        $catalog = $this->catalog($companyId, implode(' ', $queryTokens));
        $queryTokens = $this->correctTypos($queryTokens, $catalog['frequency']);
        $threshold = (float) config('product_similarity.threshold', 0.5);

        return $catalog['products']
            ->reject(fn (Product $product): bool => $product->id === $ignoreProductId)
            ->map(fn (Product $product): ?SimilarProduct => $this->compare($queryTokens, $product, $catalog))
            ->filter(fn (?SimilarProduct $match): bool => $match !== null && $match->score >= $threshold)
            ->sortByDesc(fn (SimilarProduct $match): float => $match->score)
            ->take((int) config('product_similarity.limit', 10))
            ->values();
    }

    /**
     * @param  list<string>  $queryTokens
     * @param  array{products: Collection<int, Product>, tokens: array<int, list<string>>, frequency: array<string, int>, count: int}  $catalog
     */
    private function compare(array $queryTokens, Product $product, array $catalog): ?SimilarProduct
    {
        $score = $this->score($queryTokens, $catalog['tokens'][$product->id], $catalog);

        if ($score === null) {
            return null;
        }

        return new SimilarProduct(
            product: $product,
            score: $score,
            measuresDiffer: $this->measuresDiffer($queryTokens, $catalog['tokens'][$product->id]),
        );
    }

    /**
     * Compara dos descripciones que todavía no están en el catálogo (dos filas
     * de un mismo Excel), con los pesos del catálogo de la empresa.
     *
     * @return array{score: float, measuresDiffer: bool}|null null si no llegan al mínimo para avisar.
     */
    public function compareDescriptions(string $description, string $otherDescription, int $companyId): ?array
    {
        $tokens = $this->normalizer->tokens($description);
        $otherTokens = $this->normalizer->tokens($otherDescription);

        if ($tokens === [] || $otherTokens === []) {
            return null;
        }

        $catalog = $this->catalog($companyId, implode(' ', $tokens));
        $tokens = $this->correctTypos($tokens, $catalog['frequency']);
        $otherTokens = $this->correctTypos($otherTokens, $catalog['frequency']);
        $score = $this->score($tokens, $otherTokens, $catalog);

        if ($score === null || $score < (float) config('product_similarity.threshold', 0.5)) {
            return null;
        }

        return ['score' => $score, 'measuresDiffer' => $this->measuresDiffer($tokens, $otherTokens)];
    }

    /**
     * @param  list<string>  $queryTokens
     * @param  list<string>  $otherTokens
     * @param  array{products: Collection<int, Product>, tokens: array<int, list<string>>, frequency: array<string, int>, count: int}  $catalog
     */
    private function score(array $queryTokens, array $otherTokens, array $catalog): ?float
    {
        if ($otherTokens === []) {
            return null;
        }

        $shared = array_intersect($queryTokens, $otherTokens);

        // Compartir solo medidas no hace parecidos a dos productos: "lámina de
        // teflón 1/8" no es un "tornillo 1/8".
        $sharesWords = array_filter($shared, fn (string $token): bool => ! $this->normalizer->isMeasure($token)) !== [];
        $queryHasWords = array_filter($queryTokens, fn (string $token): bool => ! $this->normalizer->isMeasure($token)) !== [];

        if ($shared === [] || ($queryHasWords && ! $sharesWords)) {
            return null;
        }

        $matched = $this->totalWeight($shared, $catalog);
        $queryWeight = $this->totalWeight($queryTokens, $catalog);
        $otherWeight = $this->totalWeight($otherTokens, $catalog);

        $containment = $matched / min($queryWeight, $otherWeight);
        $jaccard = $matched / ($queryWeight + $otherWeight - $matched);

        return min(1.0, ($containment + $jaccard) / 2);
    }

    /**
     * Una palabra que está a una letra de otra mucho más usada en el catálogo
     * de la empresa ("tornilo", "exagonal") se lee como esa. Cuenta también si
     * el error ya está en unos pocos productos del catálogo: "exagonal" aparece
     * en 3 y "hexagonal" en 74. Las palabras de uso común nunca se cambian.
     *
     * @param  list<string>  $queryTokens
     * @param  array<string, int>  $frequency
     * @return list<string>
     */
    private function correctTypos(array $queryTokens, array $frequency): array
    {
        return array_values(array_unique(array_map(function (string $token) use ($frequency): string {
            $length = strlen($token);
            $tokenFrequency = $frequency[$token] ?? 0;

            if ($tokenFrequency > self::RARE_WORD_MAX_PRODUCTS || $length < 5 || $this->normalizer->isMeasure($token)) {
                return $token;
            }

            $allowedEdits = $length >= 8 ? 2 : 1;
            $best = $token;
            $bestFrequency = max(1, $tokenFrequency * self::COMMON_WORD_FACTOR) - 1;

            foreach ($frequency as $known => $count) {
                $known = (string) $known;

                if ($count <= $bestFrequency
                    || abs(strlen($known) - $length) > $allowedEdits
                    || $this->normalizer->isMeasure($known)
                    || levenshtein($token, $known) > $allowedEdits) {
                    continue;
                }

                $best = $known;
                $bestFrequency = $count;
            }

            return $best;
        }, $queryTokens)));
    }

    /**
     * Ninguna descripción contiene las medidas de la otra: "tornillo 1/8" y
     * "tornillo 1/4" se parecen, pero no son el mismo producto. Si una solo es
     * más detallada ("válvula 6"" contra "válvula 6" 600") no se marca.
     *
     * @param  list<string>  $queryTokens
     * @param  list<string>  $productTokens
     */
    private function measuresDiffer(array $queryTokens, array $productTokens): bool
    {
        $queryMeasures = array_filter($queryTokens, $this->normalizer->isMeasure(...));
        $productMeasures = array_filter($productTokens, $this->normalizer->isMeasure(...));

        if ($queryMeasures === [] || $productMeasures === []) {
            return false;
        }

        return array_diff($queryMeasures, $productMeasures) !== []
            && array_diff($productMeasures, $queryMeasures) !== [];
    }

    /**
     * Peso por rareza (IDF): una palabra que nadie más usa pesa más que una
     * que aparece en medio catálogo.
     *
     * @param  array<int|string, string>  $tokens
     * @param  array{products: Collection<int, Product>, tokens: array<int, list<string>>, frequency: array<string, int>, count: int}  $catalog
     */
    private function totalWeight(array $tokens, array $catalog): float
    {
        $total = 0.0;

        foreach ($tokens as $token) {
            $weight = log(($catalog['count'] + 1) / (($catalog['frequency'][$token] ?? 0) + 1)) + 1;
            $total += $this->normalizer->isMeasure($token) ? $weight * self::MEASURE_MULTIPLIER : $weight;
        }

        return $total;
    }

    /**
     * @return array{products: Collection<int, Product>, tokens: array<int, list<string>>, frequency: array<string, int>, count: int}
     */
    private function catalog(int $companyId, string $description): array
    {
        if (isset($this->catalogs[$companyId])) {
            return $this->catalogs[$companyId];
        }

        $products = collect($this->sources)
            ->flatMap(fn (ProductCandidateSource $source): Collection => $source->candidates($description, $companyId))
            ->unique('id')
            ->values();

        $tokens = [];
        $frequency = [];

        foreach ($products as $product) {
            $tokens[$product->id] = $this->normalizer->tokens((string) $product->name);

            foreach ($tokens[$product->id] as $token) {
                $frequency[$token] = ($frequency[$token] ?? 0) + 1;
            }
        }

        return $this->catalogs[$companyId] = [
            'products' => $products,
            'tokens' => $tokens,
            'frequency' => $frequency,
            'count' => $products->count(),
        ];
    }
}
