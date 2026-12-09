<?php

namespace App\Services;

/** Finance-authorized reconciliation adjustment; never changes either source ledger. */
class BrsAmountTolerance
{
    public static function limit(): int
    {
        $paise = BankStatementParser::paise((string) config('bankfiles.brs_rounding_tolerance', '1.00'));
        if ($paise < 0 || $paise > 100) {
            throw new \InvalidArgumentException('BRS rounding tolerance must be between INR 0.00 and INR 1.00.');
        }
        return $paise;
    }

    public static function accepts(int $erp, int $bank, int $limit): bool
    {
        return $erp !== 0 && $bank !== 0 && ($erp > 0) === ($bank > 0) && abs($bank - $erp) <= $limit;
    }
}
