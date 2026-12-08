<?php

namespace App\Services;

use App\Enums\Bank;
use App\Models\PurchaseProvider;
use Illuminate\Support\Carbon;

/**
 * Traduce a nombre el banco de los proveedores que todavía lo tienen guardado
 * como número.
 *
 * Hasta dic-2026 los formularios guardaban la posición del banco en su lista,
 * y esa lista cambió dos veces sin convertir lo ya guardado:
 *
 * - Original (a493705 / ccdcd51, ene–feb 2025): la usaban ambos formularios.
 * - Catálogo (43915b2, 17-oct-2025): "NO APLICA" primero y casi alfabética.
 * - Solicitud de alta (0c1e810, 10-ago-2026): alfabética, sin "NO APLICA" y
 *   con "CHASE BANK".
 *
 * Así, el mismo número significa un banco distinto según el formulario y la
 * fecha en que se eligió. La fuente más confiable es la CLABE, cuyos tres
 * primeros dígitos identifican al banco; si no hay una CLABE válida, se usa la
 * lista que tenía el formulario cuando se dio de alta el proveedor.
 */
class ProviderBankConversionService
{
    /**
     * Lista que usaban los dos formularios hasta que cambiaron.
     *
     * @var list<string>
     */
    public const ORIGINAL_LIST = [
        'BANAMEX', 'SERFIN', 'ATLÁNTICO', 'CITIBANK', 'UNIÓN', 'CONFÍA',
        'BBVA BANCOMER', 'INDUSTRIAL', 'SANTANDER', 'INTERBANCO', 'BBVA SERVICIOS', 'HSBC',
        'GE MONEY', 'SURESTE', 'CAPITAL', 'BAJÍO', 'IXE', 'INBURSA',
        'INTERACCIONES', 'MIFEL', 'SCOTIABANK INVERLAT', 'PRONORTE', 'QUADRUM', 'BANREGIO',
        'INVEX', 'BANSI', 'AFIRME', 'ANÁHUAC', 'PROMEX', 'BANPAÍS',
        'BANORTE/IXE', 'ORIENTE', 'BANCEN', 'CREMI', 'INVESTA BANK', 'AMERICAN EXPRESS',
        'SANTANDER', 'BAMSA', 'BOSTON', 'TOKYO', 'BNP', 'JP MORGAN',
        'MONEX', 'VE POR MÁS', 'BANK ONE', 'FUJI', 'ING', 'NATIONSBANK',
        'REPUBLIC NY', 'SOCIÉTÉ', 'DEUTSCHE', 'Credit Suisse First Boston', 'AZTECA', 'AUTOFIN',
        'BARCLAYS', 'COMPARTAMOS', 'BANCO FAMSA', 'BANCO MULTIVA', 'BM ACTINVER', 'WAL-MART',
        'INTERCAM BANCO', 'BANCOPPEL', 'ABC CAPITAL', 'UBS BANK', 'CONSUBANCO', 'VOLKSWAGEN',
        'CIBANCO', 'BANK NEW YORK', 'BM BASE', 'BICENTENARIO', 'BANKAOOL', 'PAGATODO',
        'FORJADORES', 'INMOBILIARIO', 'DONDÉ', 'BANCREA', 'CHIHUAHUA', 'FINTERRA',
        'BANK OF CHINA', 'Bancrecer, S.A.', 'OBRERO',
    ];

    /**
     * Lista del Catálogo de proveedores desde el 17-oct-2025.
     *
     * @var list<string>
     */
    public const CATALOG_LIST = [
        'NO APLICA', 'ABC CAPITAL', 'AFIRME', 'AMERICAN EXPRESS', 'ANÁHUAC', 'ATLÁNTICO',
        'AUTOFIN', 'AZTECA', 'BAJÍO', 'BAMSA', 'BANAMEX', 'BANCEN',
        'BANCO FAMSA', 'BANCO MULTIVA', 'BANCOPPEL', 'BANCREA', 'Bancrecer, S.A.', 'BANKAOOL',
        'BANORTE/IXE', 'BANPAÍS', 'BANREGIO', 'BANSI', 'BANK NEW YORK', 'BANK OF CHINA',
        'BANK ONE', 'BARCLAYS', 'BBVA BANCOMER', 'BBVA SERVICIOS', 'BICENTENARIO', 'BM ACTINVER',
        'BM BASE', 'BNP', 'BOSTON', 'CAPITAL', 'CHIHUAHUA', 'CIBANCO',
        'CITIBANK', 'COMPARTAMOS', 'CONFÍA', 'CONSUBANCO', 'Credit Suisse First Boston', 'CREMI',
        'DEUTSCHE', 'DONDÉ', 'FINTERRA', 'FORJADORES', 'FUJI', 'GE MONEY',
        'HSBC', 'INBURSA', 'INDUSTRIAL', 'ING', 'INMOBILIARIO', 'INTERBANCO',
        'INTERACCIONES', 'INTERCAM BANCO', 'INVESTA BANK', 'INVEX', 'IXE', 'JP MORGAN',
        'MIFEL', 'MONEX', 'NATIONSBANK', 'OBRERO', 'ORIENTE', 'PAGATODO',
        'PROMEX', 'PRONORTE', 'QUADRUM', 'REPUBLIC NY', 'SANTANDER', 'SCOTIABANK INVERLAT',
        'SERFIN', 'SOCIÉTÉ', 'SURESTE', 'TOKYO', 'UBS BANK', 'UNIÓN',
        'VE POR MÁS', 'VOLKSWAGEN', 'WAL-MART', 'KPTL México Bank, S.A',
    ];

    /**
     * Lista de la Solicitud de alta desde el 10-ago-2026.
     *
     * @var list<string>
     */
    public const REQUEST_LIST = [
        'ABC CAPITAL', 'AFIRME', 'AMERICAN EXPRESS', 'ANÁHUAC', 'ATLÁNTICO', 'AUTOFIN',
        'AZTECA', 'BAJÍO', 'BAMSA', 'BANAMEX', 'BANCEN', 'BANCO FAMSA',
        'BANCO MULTIVA', 'BANCOPPEL', 'BANCREA', 'Bancrecer, S.A.', 'BANK NEW YORK', 'BANK OF CHINA',
        'BANK ONE', 'BANKAOOL', 'BANORTE/IXE', 'BANPAÍS', 'BANREGIO', 'BANSI',
        'BARCLAYS', 'BBVA BANCOMER', 'BBVA SERVICIOS', 'BICENTENARIO', 'BM ACTINVER', 'BM BASE',
        'BNP', 'BOSTON', 'CAPITAL', 'CHASE BANK', 'CHIHUAHUA', 'CIBANCO',
        'CITIBANK', 'COMPARTAMOS', 'CONFÍA', 'CONSUBANCO', 'Credit Suisse First Boston', 'CREMI',
        'DEUTSCHE', 'DONDÉ', 'FINTERRA', 'FORJADORES', 'FUJI', 'GE MONEY',
        'HSBC', 'INBURSA', 'INDUSTRIAL', 'ING', 'INMOBILIARIO', 'INTERACCIONES',
        'INTERBANCO', 'INTERCAM BANCO', 'INVESTA BANK', 'INVEX', 'IXE', 'JP MORGAN',
        'MIFEL', 'MONEX', 'NATIONSBANK', 'OBRERO', 'ORIENTE', 'PAGATODO',
        'PROMEX', 'PRONORTE', 'QUADRUM', 'REPUBLIC NY', 'SANTANDER', 'SCOTIABANK INVERLAT',
        'SERFIN', 'SOCIÉTÉ', 'SURESTE', 'TOKYO', 'UBS BANK', 'UNIÓN',
        'VE POR MÁS', 'VOLKSWAGEN', 'WAL-MART', 'KPTL México Bank, S.A',
    ];

    /**
     * Desde cuándo cada formulario usa su lista nueva: la hora del commit, en
     * hora de México como created_at. El cambio se publicó casi enseguida: el
     * 10-ago-2026 la alta de las 11:44 todavía usó la original (lo confirma su
     * CLABE) y la de las 13:08, una empresa de EE. UU., eligió el 59: JP MORGAN
     * en la nueva, WAL-MART en la original.
     */
    public const CATALOG_LIST_SINCE = '2025-10-17 22:11:28';

    public const REQUEST_LIST_SINCE = '2026-08-10 13:01:31';

    /**
     * Qué banco le corresponde a cada proveedor que guarda un número.
     *
     * `bank` es null cuando no hay con qué decidir; ese proveedor se queda
     * como está. `review` explica por qué conviene que Compras lo confirme.
     *
     * @return list<array{id: int, company_name: string, rfc: string, stored: string, shown_in_catalog: ?string, shown_in_request: ?string, bank: ?string, source: string, review: ?string, clabe: string}>
     */
    public function plan(): array
    {
        return PurchaseProvider::query()
            ->whereNotNull('bank')
            ->where('bank', '<>', '')
            ->orderBy('id')
            ->get(['id', 'company_name', 'rfc', 'bank', 'bank_account_number', 'user_request_id', 'user_approve_id', 'created_at'])
            ->filter(fn (PurchaseProvider $provider): bool => ctype_digit((string) $provider->bank))
            ->map(fn (PurchaseProvider $provider): array => $this->resolve($provider))
            ->values()
            ->all();
    }

    /**
     * @return array{id: int, company_name: string, rfc: string, stored: string, shown_in_catalog: ?string, shown_in_request: ?string, bank: ?string, source: string, review: ?string, clabe: string}
     */
    private function resolve(PurchaseProvider $provider): array
    {
        $position = (int) $provider->bank;
        [$listName, $list] = $this->listInUseWhenCreated($provider);
        $captured = $list[$position] ?? null;
        $clabe = trim((string) $provider->bank_account_number);
        $clabeBank = Bank::fromClabe($clabe);

        $row = [
            'id' => $provider->id,
            'company_name' => $provider->company_name,
            'rfc' => (string) $provider->rfc,
            'stored' => (string) $provider->bank,
            'shown_in_catalog' => self::CATALOG_LIST[$position] ?? null,
            'shown_in_request' => self::REQUEST_LIST[$position] ?? null,
            'clabe' => $clabe,
        ];

        if ($clabeBank !== null) {
            return $row + [
                'bank' => $clabeBank->value,
                'source' => 'CLABE',
                'review' => $this->anyListHas($position, $clabeBank->value)
                    ? null
                    : "La CLABE es de {$clabeBank->value}, pero se había elegido ".($captured ?? "el número {$position}").'.',
            ];
        }

        if ($captured === null) {
            return $row + [
                'bank' => null,
                'source' => $listName,
                'review' => "El número {$position} no existe en esa lista; se deja como está.",
            ];
        }

        return $row + [
            'bank' => $captured,
            'source' => $listName,
            'review' => $this->whyClabeDoesNotConfirm($clabe),
        ];
    }

    /**
     * El Catálogo da de alta y aprueba en un paso, así que guarda a la misma
     * persona como quien pide y quien aprueba; las altas por Solicitud dejan
     * vacío quién aprobó.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function listInUseWhenCreated(PurchaseProvider $provider): array
    {
        $createdAt = Carbon::parse($provider->created_at);
        $fromCatalog = $provider->user_approve_id !== null
            && (int) $provider->user_approve_id === (int) $provider->user_request_id;

        if ($fromCatalog && $createdAt->gte(self::CATALOG_LIST_SINCE)) {
            return ['Lista del Catálogo (oct-2025)', self::CATALOG_LIST];
        }

        if (! $fromCatalog && $createdAt->gte(self::REQUEST_LIST_SINCE)) {
            return ['Lista de la Solicitud (ago-2026)', self::REQUEST_LIST];
        }

        return ['Lista original (ene-2025)', self::ORIGINAL_LIST];
    }

    /**
     * Si alguna de las tres listas tenía ese banco en esa posición, la CLABE
     * explica el número: se eligió con otra lista, por ejemplo al editarlo
     * después del cambio.
     */
    private function anyListHas(int $position, string $bank): bool
    {
        return collect([self::ORIGINAL_LIST, self::CATALOG_LIST, self::REQUEST_LIST])
            ->contains(fn (array $list): bool => ($list[$position] ?? null) === $bank);
    }

    private function whyClabeDoesNotConfirm(string $clabe): string
    {
        $digits = preg_replace('/\D/', '', $clabe);

        if ($digits === '' || (int) $digits === 0) {
            return 'Sin CLABE para confirmar el banco.';
        }

        if (strlen($digits) !== 18) {
            return 'La CLABE no tiene 18 dígitos; no confirma el banco.';
        }

        if (! Bank::hasValidCheckDigit($digits)) {
            return 'La CLABE tiene el dígito verificador incorrecto; conviene revisarla.';
        }

        return 'El código '.substr($digits, 0, 3).' de la CLABE no es de un banco de la lista.';
    }
}
