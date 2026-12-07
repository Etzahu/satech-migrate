<?php

namespace App\Services\ProductSimilarity;

use App\Models\Product;

/**
 * Un producto del catálogo parecido a la descripción capturada.
 */
final readonly class SimilarProduct
{
    public function __construct(
        public Product $product,
        public float $score,
        public bool $measuresDiffer,
    ) {}

    public function percentage(): int
    {
        return (int) round($this->score * 100);
    }
}
