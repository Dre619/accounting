<?php

namespace App\Services\Vsdc;

use App\Models\ZraCode;

/**
 * Reads ZRA's standard codes (fetched from the VSDC into zra_codes) by meaning
 * rather than by class number: each list is found by its code class (config/services.php,
 * zra.code_classes: the numbers in ZRA's VSDC API documentation) or, when that class
 * is not among the fetched codes, by words in the class name.
 * Until the codes have been fetched, the built-in fallbacks below are used.
 */
class ZraCodeBook
{
    /** list => words one of which the code class name contains */
    private const CLASS_NAMES = [
        'refund_reason' => ['refund', 'credit note'],
        'payment_type'  => ['payment type', 'payment method'],
        'quantity_unit' => ['quantity unit', 'unit of quantity'],
        'packing_unit'  => ['packing unit', 'packaging unit', 'package unit'],
        'country'       => ['country', 'nation'],
    ];

    /**
     * Fallback refund reasons (rfdRsnCd, code class 32), from ZRA's VSDC API documentation
     * v1.0.2, section 4.16. ZRA's own list replaces these once fetched.
     */
    public const REFUND_REASONS = [
        '01' => 'Missing quantity',
        '02' => 'Missing item',
        '03' => 'Damaged',
        '04' => 'Wasted',
        '05' => 'Raw material shortage',
        '06' => 'Refund',
        '07' => 'Wrong customer TPIN',
        '08' => 'Wrong customer name',
        '09' => 'Wrong amount/price',
        '10' => 'Wrong quantity',
        '11' => 'Wrong item(s)',
        '12' => 'Wrong tax type',
        '13' => 'Other reason',
    ];

    /** Fallback payment types (pmtTyCd, code class 07), from the same documentation, section 4.10. */
    public const PAYMENT_TYPES = [
        '01' => 'Cash',
        '02' => 'Credit',
        '03' => 'Cash/Credit',
        '04' => 'Bank cheque',
        '05' => 'Debit & credit card',
        '06' => 'Mobile money',
        '07' => 'Other',
    ];

    /** @var array<string, array<string, string>> */
    private array $cache = [];

    /** @return array<string, string> code => name, ZRA's list when fetched, else the fallback */
    public function refundReasons(): array
    {
        return $this->codes('refund_reason') ?: self::REFUND_REASONS;
    }

    /** @return array<string, string> */
    public function paymentTypes(): array
    {
        return $this->codes('payment_type') ?: self::PAYMENT_TYPES;
    }

    /** @return array<string, string> ZRA quantity units; empty until fetched */
    public function quantityUnits(): array
    {
        return $this->codes('quantity_unit');
    }

    /** @return array<string, string> ZRA packing units; empty until fetched */
    public function packingUnits(): array
    {
        return $this->codes('packing_unit');
    }

    /** Whether the list comes from ZRA rather than a built-in fallback. */
    public function fromZra(string $list): bool
    {
        return $this->codes($list) !== [];
    }

    /**
     * ZRA's two-letter code for a country given as a code ("KE") or a name ("Kenya"),
     * or null when it cannot be told (country codes not fetched, or no match).
     */
    public function countryCode(?string $country): ?string
    {
        $country = trim((string) $country);
        if ($country === '') {
            return null;
        }

        $codes = $this->codes('country');
        if ($codes === []) {
            return null;
        }

        if (isset($codes[strtoupper($country)])) {
            return strtoupper($country);
        }

        foreach ($codes as $code => $name) {
            if (strcasecmp(trim($name), $country) === 0) {
                return (string) $code;
            }
        }

        return null;
    }

    /** @return array<string, string> code => name for one list, [] when ZRA's codes are not fetched */
    public function codes(string $list): array
    {
        if (isset($this->cache[$list])) {
            return $this->cache[$list];
        }

        $read = fn (?string $class) => $class
            ? ZraCode::inClass($class)->pluck('cd_nm', 'cd')->mapWithKeys(fn ($nm, $cd) => [(string) $cd => (string) $nm])->all()
            : [];

        $codes = $read(config("services.zra.code_classes.{$list}"))
            ?: $read($this->findClass(self::CLASS_NAMES[$list] ?? []));

        return $this->cache[$list] = $codes;
    }

    /** Forget what was read, e.g. after the code lists were refreshed. */
    public function flush(): void
    {
        $this->cache = [];
    }

    /** @param  list<string>  $words */
    private function findClass(array $words): ?string
    {
        if ($words === []) {
            return null;
        }

        return ZraCode::query()
            ->where(function ($q) use ($words) {
                foreach ($words as $word) {
                    $q->orWhere('cd_cls_nm', 'like', "%{$word}%");
                }
            })
            ->orderBy('cd_cls')
            ->value('cd_cls');
    }
}
