<?php

namespace App\Services\ProductSimilarity;

use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * De dónde salen los productos a comparar. Hoy es todo el catálogo de la
 * empresa; un buscador externo (Meilisearch) sería otra fuente más.
 */
interface ProductCandidateSource
{
    /**
     * Productos aprobados o pendientes de la empresa que podrían parecerse.
     *
     * @return Collection<int, Product>
     */
    public function candidates(string $description, int $companyId): Collection;
}
