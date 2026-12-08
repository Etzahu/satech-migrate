<?php

namespace App\Console\Commands;

use App\Models\PurchaseProvider;
use App\Services\ProviderBankConversionService;
use App\Services\SpreadsheetExporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Cambia el número de banco de los proveedores por el nombre del banco. Se
 * corre una vez, al publicar los formularios que ya guardan el nombre; volver
 * a correrlo solo toca lo que siga siendo número.
 *
 * Siempre deja un Excel con el antes y el después en storage/app/reportes;
 * con --dry-run solo genera ese Excel, para que Compras lo revise antes.
 */
class ConvertProviderBanks extends Command
{
    protected $signature = 'purchases:convert-provider-banks
                            {--dry-run : Genera el reporte sin cambiar ningún proveedor}';

    protected $description = 'Cambia el número de banco guardado en los proveedores por el nombre del banco';

    public function handle(ProviderBankConversionService $service): int
    {
        $plan = collect($service->plan());

        if ($plan->isEmpty()) {
            $this->info('Ningún proveedor tiene el banco guardado como número.');

            return self::SUCCESS;
        }

        $toConvert = $plan->whereNotNull('bank');
        $toReview = $plan->whereNotNull('review');

        $this->table(['De dónde sale el banco', 'Proveedores'], $toConvert->countBy('source')->sortDesc()->map(
            fn (int $count, string $source): array => [$source, $count]
        )->values()->all());

        if ($toReview->isNotEmpty()) {
            $this->warn("{$toReview->count()} para que Compras confirme:");
            $this->table(['ID', 'Proveedor', 'Número', 'Banco correcto', 'Motivo'], $toReview->map(fn (array $row): array => [
                $row['id'],
                $row['company_name'],
                $row['stored'],
                $row['bank'] ?? '(se queda igual)',
                $row['review'],
            ])->all());
        }

        $report = $this->writeReport($plan->all());
        $this->line("Reporte: {$report}");

        if ($this->option('dry-run')) {
            $this->comment("Modo de prueba: no se cambió ningún proveedor ({$toConvert->count()} se convertirían).");

            return self::SUCCESS;
        }

        // Sin tocar updated_at: la fecha de la última edición real sirve para
        // saber con qué lista se eligió el banco, y el Excel queda de bitácora.
        $converted = DB::transaction(fn (): int => $toConvert->sum(
            fn (array $row): int => PurchaseProvider::query()
                ->whereKey($row['id'])
                ->where('bank', $row['stored'])
                ->toBase()
                ->update(['bank' => $row['bank']])
        ));

        $this->info("Se convirtieron {$converted} proveedores.");

        return self::SUCCESS;
    }

    /**
     * @param  list<array{id: int, company_name: string, rfc: string, stored: string, shown_in_catalog: ?string, shown_in_request: ?string, bank: ?string, source: string, review: ?string, clabe: string}>  $plan
     */
    private function writeReport(array $plan): string
    {
        $path = storage_path('app/reportes/bancos-proveedores-'.now()->format('Ymd-His').'.xlsx');

        File::ensureDirectoryExists(dirname($path));

        SpreadsheetExporter::make(collect($plan)->map(fn (array $row): array => [
            'ID' => $row['id'],
            'Proveedor' => $row['company_name'],
            'RFC' => $row['rfc'],
            'Número guardado' => $row['stored'],
            'Se veía en Catálogo' => $row['shown_in_catalog'] ?? '',
            'Se veía en Solicitud' => $row['shown_in_request'] ?? '',
            'Banco correcto' => $row['bank'] ?? '(se queda igual)',
            'De dónde sale' => $row['source'],
            'CLABE' => $row['clabe'],
            'Revisar' => $row['review'] ?? '',
        ]))->export($path);

        return $path;
    }
}
