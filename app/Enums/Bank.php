<?php

namespace App\Enums;

/**
 * Bancos que se pueden elegir para la cuenta de un proveedor.
 *
 * En `purchase_providers.bank` se guarda el valor de cada caso, que es el
 * nombre del banco tal como sale en el formulario y en el PDF de la orden. Por
 * eso el orden de los casos solo decide cómo se ven en la lista y se puede
 * agregar un banco en cualquier lugar.
 *
 * Antes se guardaba la posición en la lista y la lista cambió dos veces; los
 * números viejos los convierte `purchases:convert-provider-banks`.
 */
enum Bank: string
{
    case NotApplicable = 'NO APLICA';
    case AbcCapital = 'ABC CAPITAL';
    case Afirme = 'AFIRME';
    case AmericanExpress = 'AMERICAN EXPRESS';
    case Anahuac = 'ANÁHUAC';
    case Atlantico = 'ATLÁNTICO';
    case Autofin = 'AUTOFIN';
    case Azteca = 'AZTECA';
    case Bajio = 'BAJÍO';
    case Bamsa = 'BAMSA';
    case Banamex = 'BANAMEX';
    case Bancen = 'BANCEN';
    case BancoFamsa = 'BANCO FAMSA';
    case BancoMultiva = 'BANCO MULTIVA';
    case Bancoppel = 'BANCOPPEL';
    case Bancrea = 'BANCREA';
    case Bancrecer = 'Bancrecer, S.A.';
    case BankNewYork = 'BANK NEW YORK';
    case BankOfChina = 'BANK OF CHINA';
    case BankOne = 'BANK ONE';
    case Bankaool = 'BANKAOOL';
    case Banorte = 'BANORTE/IXE';
    case Banpais = 'BANPAÍS';
    case Banregio = 'BANREGIO';
    case Bansi = 'BANSI';
    case Barclays = 'BARCLAYS';
    case BbvaBancomer = 'BBVA BANCOMER';
    case BbvaServicios = 'BBVA SERVICIOS';
    case Bicentenario = 'BICENTENARIO';
    case BmActinver = 'BM ACTINVER';
    case BmBase = 'BM BASE';
    case Bnp = 'BNP';
    case Boston = 'BOSTON';
    case Capital = 'CAPITAL';
    case ChaseBank = 'CHASE BANK';
    case Chihuahua = 'CHIHUAHUA';
    case Cibanco = 'CIBANCO';
    case Citibank = 'CITIBANK';
    case Compartamos = 'COMPARTAMOS';
    case Confia = 'CONFÍA';
    case Consubanco = 'CONSUBANCO';
    case CreditSuisse = 'Credit Suisse First Boston';
    case Cremi = 'CREMI';
    case Deutsche = 'DEUTSCHE';
    case Donde = 'DONDÉ';
    case Finterra = 'FINTERRA';
    case Forjadores = 'FORJADORES';
    case Fuji = 'FUJI';
    case GeMoney = 'GE MONEY';
    case Hsbc = 'HSBC';
    case Inbursa = 'INBURSA';
    case Industrial = 'INDUSTRIAL';
    case Ing = 'ING';
    case Inmobiliario = 'INMOBILIARIO';
    case Interacciones = 'INTERACCIONES';
    case Interbanco = 'INTERBANCO';
    case IntercamBanco = 'INTERCAM BANCO';
    case InvestaBank = 'INVESTA BANK';
    case Invex = 'INVEX';
    case Ixe = 'IXE';
    case JpMorgan = 'JP MORGAN';
    case KptlMexicoBank = 'KPTL México Bank, S.A';
    case Mifel = 'MIFEL';
    case Monex = 'MONEX';
    case Nationsbank = 'NATIONSBANK';
    case Obrero = 'OBRERO';
    case Oriente = 'ORIENTE';
    case Pagatodo = 'PAGATODO';
    case Promex = 'PROMEX';
    case Pronorte = 'PRONORTE';
    case Quadrum = 'QUADRUM';
    case RepublicNy = 'REPUBLIC NY';
    case Santander = 'SANTANDER';
    case Scotiabank = 'SCOTIABANK INVERLAT';
    case Serfin = 'SERFIN';
    case Societe = 'SOCIÉTÉ';
    case Sureste = 'SURESTE';
    case Tokyo = 'TOKYO';
    case UbsBank = 'UBS BANK';
    case Union = 'UNIÓN';
    case VePorMas = 'VE POR MÁS';
    case Volkswagen = 'VOLKSWAGEN';
    case Walmart = 'WAL-MART';

    /**
     * Opciones del Select: el nombre es a la vez lo que se guarda y lo que se ve.
     *
     * @return array<string, string>
     */
    public static function options(bool $withNotApplicable = true): array
    {
        return collect(self::cases())
            ->reject(fn (self $bank): bool => ! $withNotApplicable && $bank === self::NotApplicable)
            ->mapWithKeys(fn (self $bank): array => [$bank->value => $bank->value])
            ->all();
    }

    /**
     * Banco al que pertenece una CLABE, por sus tres primeros dígitos (código
     * de Banxico).
     *
     * Solo responde si la CLABE tiene 18 dígitos y su dígito verificador
     * cuadra: con una cifra mal capturada no hay certeza de que el código del
     * banco sea el correcto.
     */
    public static function fromClabe(?string $clabe): ?self
    {
        $digits = preg_replace('/\D/', '', (string) $clabe);

        if (strlen($digits) !== 18 || ! self::hasValidCheckDigit($digits)) {
            return null;
        }

        return match (substr($digits, 0, 3)) {
            '002' => self::Banamex,
            '012' => self::BbvaBancomer,
            '014' => self::Santander,
            '021' => self::Hsbc,
            '030' => self::Bajio,
            '032' => self::Ixe,
            '036' => self::Inbursa,
            '037' => self::Interacciones,
            '042' => self::Mifel,
            '044' => self::Scotiabank,
            '058' => self::Banregio,
            '059' => self::Invex,
            '060' => self::Bansi,
            '062' => self::Afirme,
            '072' => self::Banorte,
            '103' => self::AmericanExpress,
            '106' => self::Bamsa,
            '108' => self::Tokyo,
            '110' => self::JpMorgan,
            '112' => self::Monex,
            '113' => self::VePorMas,
            '116' => self::Ing,
            '124' => self::Deutsche,
            '126' => self::CreditSuisse,
            '127' => self::Azteca,
            '128' => self::Autofin,
            '129' => self::Barclays,
            '130' => self::Compartamos,
            '131' => self::BancoFamsa,
            '132' => self::BancoMultiva,
            '133' => self::BmActinver,
            '134' => self::Walmart,
            '136' => self::IntercamBanco,
            '137' => self::Bancoppel,
            '138' => self::AbcCapital,
            '139' => self::UbsBank,
            '140' => self::Consubanco,
            '141' => self::Volkswagen,
            '143' => self::Cibanco,
            '145' => self::BmBase,
            '147' => self::Bankaool,
            '148' => self::Pagatodo,
            '150' => self::Inmobiliario,
            '151' => self::Donde,
            '152' => self::Bancrea,
            '154' => self::Finterra,
            '159' => self::BankOfChina,
            default => null,
        };
    }

    /**
     * Dígito verificador de la CLABE: ponderaciones 3, 7, 1 sobre los primeros
     * 17 dígitos, cada producto módulo 10.
     */
    public static function hasValidCheckDigit(string $clabe): bool
    {
        $weights = [3, 7, 1];
        $sum = 0;

        for ($position = 0; $position < 17; $position++) {
            $sum += ((int) $clabe[$position] * $weights[$position % 3]) % 10;
        }

        return (10 - $sum % 10) % 10 === (int) $clabe[17];
    }
}
