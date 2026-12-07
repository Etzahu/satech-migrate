<?php

namespace App\Services\ProductSimilarity;

use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * Todo el catálogo de la empresa más sus solicitudes pendientes. Las
 * rechazadas no cuentan: nunca entraron al catálogo.
 */
class CompanyCatalogCandidateSource implements ProductCandidateSource
{
    /**
     * Se resuelve por petición (scoped), así que la carga se reutiliza entre
     * los campos de un mismo formulario sin acumularse en Octane.
     *
     * @var array<int, Collection<int, Product>>
     */
    private array $catalogByCompany = [];

    public function candidates(string $description, int $companyId): Collection
    {
        return $this->catalogByCompany[$companyId] ??= Product::query()
            ->where('company_id', $companyId)
            ->whereIn('status', ['aprobado', 'pendiente'])
            ->get(['id', 'name', 'code', 'status', 'company_id']);
    }
}
