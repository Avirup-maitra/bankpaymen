<?php

namespace App\Services;

use App\Models\BankAccountMapping;
use App\Models\ErpCashBook;
use App\Models\ErpCashBookEntry;
use App\Models\ExpectedPayment;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Shared ERP Bank Account Master & Dual-Sided ERP Cash/Bank Book Importer.
 * Captures full-fidelity ERP Cash Books (Opening/Closing Balances, BOTH DR & CR,
 * Invoice Num, Description, shared Check Numbers) for Direct Two-Book BRS, while
 * preserving ExpectedPayment synchronization for H2H response matching.
 */
class ErpCashBookImportService
{
    public function importMappings(User $owner, array $rows): int
    {
        $headers = array_map(fn ($v) => strtolower(trim((string) $v)), array_shift($rows) ?? []);
        if ($headers !== ['erp_bank_name', 'bank_type', 'account_number']) {
            throw new \RuntimeException('Master columns must be erp_bank_name, bank_type, account_number.');
        }
        $count = 0;
        foreach ($rows as $i => $row) {
            if (! array_filter($row, fn ($v) => $v !== null && $v !== '')) {
                continue;
            }
            if (count($row) !== 3) {
                throw new \RuntimeException('Master row '.($i + 2).': expected three columns.');
            }
            $name = ErpWorkbook::name($row[0]);
            $bank = strtoupper(trim((string) $row[1]));
            $account = ErpWorkbook::account($row[2]);
            if (! $name || mb_strlen($name) > 190 || ! in_array($bank, ['ICICI', 'SBI'], true)) {
                throw new \RuntimeException('Master row '.($i + 2).': invalid bank name or bank type.');
            }
            $existing = BankAccountMapping::findForUser($owner, $name);
            if ($existing && ($existing->account_number !== $account || $existing->bank_type !== $bank)) {
                throw new \RuntimeException('Conflicting mapping for '.$name.'. Existing account mapping was not replaced.');
            }
            if (! $existing) {
                BankAccountMapping::firstOrCreate(['user_id' => $owner->id, 'erp_bank_name' => $name], ['bank_type' => $bank, 'account_number' => $account]);
            }
            $this->backfillMappingToExistingRecords($owner->id, $existing?->erp_bank_name ?? $name, $bank, $account, $owner->canViewAllData());
            $count++;
        }

        return $count;
    }

    public function backfillMappingToExistingRecords(int $ownerId, string $erpBankName, string $bankType, string $accountNumber, bool $shareOrg = false): void
    {
        $targetKey = BankAccountMapping::normalizeLedgerKey($erpBankName);
        ErpCashBook::when(! $shareOrg, fn ($q) => $q->where('user_id', $ownerId))
            ->where(fn ($q) => $q->whereIn('bank_type', ['', 'UNMAPPED'])->orWhere('account_number', ''))
            ->get()
            ->filter(fn (ErpCashBook $cb) => BankAccountMapping::normalizeLedgerKey($cb->erp_bank_name) === $targetKey)
            ->each(function (ErpCashBook $cb) use ($bankType, $accountNumber) {
                $cb->update([
                    'bank_type' => $bankType,
                    'account_number' => $accountNumber,
                    'controls' => array_replace($cb->controls ?? [], ['account_source' => 'account_master']),
                ]);
            });

        ExpectedPayment::when(! $shareOrg, fn ($q) => $q->where('user_id', $ownerId))
            ->where(fn ($q) => $q->where('status', 'missing_mapping')->orWhereIn('bank_type', ['', 'UNMAPPED'])->orWhere('debit_account_no', ''))
            ->get()
            ->filter(fn (ExpectedPayment $ep) => BankAccountMapping::normalizeLedgerKey($ep->erp_bank_name) === $targetKey)
            ->each(function (ExpectedPayment $ep) use ($bankType, $accountNumber) {
                $ep->update([
                    'bank_type' => $bankType,
                    'debit_account_no' => $accountNumber,
                    'status' => $ep->status === 'missing_mapping' ? 'unmatched' : $ep->status,
                    'match_explanation' => $ep->status === 'missing_mapping' ? 'Account master mapping applied. Run reconciliation to match.' : $ep->match_explanation,
                ]);
            });
    }

    public function importCashBook(
        User $owner,
        array $rows,
        string $batch,
        string $filename,
        string $side = 'debit',
        bool $skipDuplicateReferences = false,
        ?string $fileHash = null,
        string $sourceType = 'MANUAL',
        bool $strictLegacyMode = true
    ): int {
        $result = $this->importCashBookDetailed(
            $owner,
            $rows,
            $batch,
            $filename,
            $side,
            $skipDuplicateReferences,
            $fileHash,
            $sourceType,
            $strictLegacyMode
        );

        return $result['count'];
    }

    /**
     * Import ERP Cash Book returning both row count and the persisted ErpCashBook header.
     *
     * @return array{count: int, cash_book: ErpCashBook}
     */
    public function importCashBookDetailed(
        User $owner,
        array $rows,
        string $batch,
        string $filename,
        string $side = 'debit',
        bool $skipDuplicateReferences = false,
        ?string $fileHash = null,
        string $sourceType = 'MANUAL',
        bool $strictLegacyMode = true,
        ?string $suppliedAccount = null
    ): array {
        return DB::transaction(fn () => $this->persistCashBook($owner, $rows, $batch, $filename, $side,
            $skipDuplicateReferences, $fileHash, $sourceType, $strictLegacyMode, $suppliedAccount));
    }

    private function persistCashBook(User $owner, array $rows, string $batch, string $filename, string $side,
        bool $skipDuplicateReferences, ?string $fileHash, string $sourceType, bool $strictLegacyMode, ?string $suppliedAccount): array
    {
        $headers = null;
        $headerIndex = null;
        $reportBank = '';
        $report = false;
        if (! in_array($side, ['debit', 'credit'], true)) {
            throw new \RuntimeException('Choose which ERP column contains outgoing payments.');
        }
        $openingBalance = null;
        $closingBalance = null;
        $declaredFrom = null;
        $declaredTo = null;

        $reportBank = ErpWorkbook::extractBankName($rows);
        foreach (array_slice($rows, 0, 50, true) as $i => $row) {
            $cells = array_values($row);
            foreach ($cells as $j => $cell) {
                $cellText = trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $cell));
                if (preg_match('/CASH\s*BOOK\s+FOR\s+PERIOD\s+FROM\s+(.+?)\s+TO\s+(.+)$/i', $cellText, $period)) {
                    $declaredFrom = ErpWorkbook::date(trim($period[1]));
                    $declaredTo = ErpWorkbook::date(trim($period[2]));
                    if ($declaredFrom > $declaredTo) {
                        throw new \RuntimeException('ERP report period is reversed.');
                    }
                }
                if ($openingBalance === null && preg_match('/^OPENING\s+BALANCE\s*:?(.*)$/i', $cellText, $m)) {
                    $candidate = trim($m[1]) !== '' ? trim($m[1]) : ErpWorkbook::nextNonEmptyCell($cells, $j);
                    $openingBalance = $this->parseSignedMoney($candidate);
                }
            }
            $names = array_map(fn ($v) => strtolower(trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $v))), $row);
            if (in_array('erp_bank_name', $names, true) && in_array('reference', $names, true)) {
                $headers = $names;
                $headerIndex = $i;
                break;
            }
            if (in_array('invoice num', $names, true) && in_array('check number', $names, true)) {
                $headers = $names;
                $headerIndex = $i;
                $report = true;
                break;
            }
        }
        if (! $headers) {
            throw new \RuntimeException('Cash-book header not found. Use the template or the Invoice Num / Invoice Date / Vendor Name / Check Number / Debit / Credit report.');
        }

        $required = $report
            ? ['invoice num', 'invoice date', 'vendor name', 'check number']
            : ['erp_bank_name', 'reference', 'expected_date', 'amount', 'beneficiary_name', 'beneficiary_account_no'];
        foreach ($required as $key) {
            if (! in_array($key, $headers, true)) {
                throw new \RuntimeException('Missing cash-book column: '.$key);
            }
        }
        if ($report && ! in_array($side, $headers, true)) {
            throw new \RuntimeException('Missing cash-book column: '.$side);
        }

        $mappingMaps = BankAccountMapping::lookupMapsForUser($owner);
        $hash = $fileHash ?: hash('sha256', json_encode($rows));
        $existingBook = ErpCashBook::visible($owner)->where('file_hash', $hash)->first();
        if ($existingBook && $existingBook->payment_side !== $side) {
            throw new \RuntimeException('This file was imported with a different outgoing-payment column. Reuse its original column; do not silently reverse an existing book.');
        }

        $references = [];
        $referenceColumn = array_search($report ? 'check number' : 'reference', $headers, true);
        foreach (array_slice($rows, $headerIndex + 1) as $row) {
            $reference = trim((string) ($row[$referenceColumn] ?? ''));
            if ($reference !== '' && $reference !== '-') {
                $references[$reference] = true;
            }
        }
        $existingLegacy = [];
        foreach (array_chunk(array_keys($references), 500) as $chunk) {
            foreach (ExpectedPayment::where('user_id', $owner->id)->whereIn('reference', $chunk)->get(['reference', 'erp_bank_name', 'bank_type']) as $known) {
                $existingLegacy[$known->reference][] = [$known->erp_bank_name, $known->bank_type];
            }
        }
        $entriesBuffer = [];
        $legacyBuffer = [];
        $seenLegacyKeys = [];
        $debitPaiseTotal = 0;
        $creditPaiseTotal = 0;
        $dates = [];
        $primaryBankName = '';
        $primaryMapping = null;
        $selectedSideCount = 0;

        foreach (array_slice($rows, $headerIndex + 1, null, true) as $i => $row) {
            if (! array_filter($row, fn ($v) => $v !== null && $v !== '')) {
                continue;
            }
            $data = [];
            foreach ($headers as $col => $header) {
                if ($header !== '') {
                    $data[$header] = $row[$col] ?? null;
                }
            }

            if ($report) {
                $c0 = trim((string) ($row[0] ?? ''));
                $c1 = trim((string) ($data['invoice num'] ?? ($row[1] ?? '')));
                if (preg_match('/^(?:CLOSING BALANCE|OPENING BALANCE|GRAND TOTAL|TOTAL)\b/i', $c0)
                    || (trim((string) ($data['invoice num'] ?? '')) === '' && preg_match('/^(?:CLOSING BALANCE|OPENING BALANCE|GRAND TOTAL|TOTAL)\b/i', $c1))) {
                    if ($closingBalance === null && preg_match('/CLOSING\s+BALANCE/i', $c0.' '.$c1)) {
                        for ($ck = 1; $ck <= 5; $ck++) {
                            $parsedClose = $this->parseSignedMoney($row[$ck] ?? null);
                            if ($parsedClose !== null) {
                                $closingBalance = $parsedClose;
                                break;
                            }
                        }
                    }

                    continue;
                }
            }

            if ($report) {
                $drVal = trim((string) ($data['debit'] ?? ''));
                $crVal = trim((string) ($data['credit'] ?? ''));
                $drAmt = $drVal !== '' ? Money::parse($data['debit']) : null;
                $crAmt = $crVal !== '' ? Money::parse($data['credit']) : null;

                $drPaise = $drAmt ? BankStatementParser::paise($drAmt) : 0;
                $crPaise = $crAmt ? BankStatementParser::paise($crAmt) : 0;

                if ($drVal !== '' && (! $drAmt || $drPaise < 0)) {
                    throw new \RuntimeException('Cash-book row '.($i + 1).': invalid Debit amount.');
                }
                if ($crVal !== '' && (! $crAmt || $crPaise < 0)) {
                    throw new \RuntimeException('Cash-book row '.($i + 1).': invalid Credit amount.');
                }

                // Determine row direction & positive amount; skip pure zero/summary lines cleanly
                if ($drPaise > 0 && $crPaise > 0) {
                    throw new \RuntimeException('Cash-book row '.($i + 1).': row cannot contain both non-zero Debit and Credit.');
                }
                if ($drPaise === 0 && $crPaise === 0) {
                    continue;
                }

                $erpDirection = $drPaise > 0 ? 'DR' : 'CR';
                $amount = $drPaise > 0 ? $drAmt : $crAmt;
                $paise = $drPaise > 0 ? $drPaise : $crPaise;

                // Polarity mapping: if payment_side === 'debit', ERP DR is Bank DR (outgoing), ERP CR is Bank CR (inflow).
                $bankDirection = $side === 'debit' ? $erpDirection : ($erpDirection === 'DR' ? 'CR' : 'DR');
            } else {
                $amount = Money::parse($data['amount'] ?? null);
                $dirRaw = strtoupper(trim((string) ($data['direction'] ?? $data['cr/dr'] ?? $data['dr_cr'] ?? 'DR')));
                $erpDirection = in_array($dirRaw, ['CR', 'CREDIT'], true) ? 'CR' : 'DR';
                $bankDirection = $side === 'debit' ? $erpDirection : ($erpDirection === 'DR' ? 'CR' : 'DR');
                $paise = $amount ? BankStatementParser::paise($amount) : 0;
            }

            $name = ErpWorkbook::name($report ? $reportBank : ($data['erp_bank_name'] ?? ''));
            $reference = trim((string) ($report ? ($data['check number'] ?? '') : ($data['reference'] ?? '')));
            $invoiceNum = trim((string) ($data['invoice num'] ?? ''));
            $description = trim((string) ($data['description'] ?? ''));
            if (mb_strlen($invoiceNum) > 120 || mb_strlen($reference) > 120) {
                throw new \RuntimeException('Cash-book row '.($i + 1).': invoice or check reference exceeds 120 characters; identifiers cannot be truncated.');
            }
            $beneficiary = trim((string) ($report ? ($data['vendor name'] ?? '') : ($data['beneficiary_name'] ?? '')));
            $dateRaw = $report ? ($data['invoice date'] ?? null) : ($data['expected_date'] ?? null);

            $onSelectedSide = ! $report || strtolower($erpDirection) === ($side === 'debit' ? 'dr' : 'cr');

            if ($onSelectedSide && $strictLegacyMode) {
                if (! $name || mb_strlen($name) > 190 || ! $reference || strlen($reference) > 100 || str_starts_with($reference, '=') || ! $amount || str_starts_with($amount, '-') || $amount === '0.00') {
                    throw new \RuntimeException('Cash-book row '.($i + 1).': invalid bank name, reference or positive amount.');
                }
            } elseif (! $name || mb_strlen($name) > 190 || ! $amount || str_starts_with($amount, '-') || $amount === '0.00') {
                throw new \RuntimeException('Cash-book row '.($i + 1).': invalid bank name or amount.');
            }

            if (mb_strlen($beneficiary) > 255) {
                throw new \RuntimeException('Beneficiary name exceeds 255 characters on row '.($i + 1));
            }

            $parsedDate = ErpWorkbook::date($dateRaw);
            $dates[] = $parsedDate;
            $normName = BankAccountMapping::normalizeLedgerKey($name);
            $mapping = empty($mappingMaps['conflicts'][$normName])
                ? ($mappingMaps['exact'][$name] ?? $mappingMaps['norm'][$normName] ?? null)
                : null;
            if ($primaryBankName === '') {
                $primaryBankName = $name;
                $primaryMapping = $mapping;
            } elseif (! $strictLegacyMode && $primaryBankName !== $name) {
                throw new \RuntimeException('Use one ERP bank ledger per two-book cash-book upload.');
            }

            if ($erpDirection === 'DR') {
                $debitPaiseTotal += $paise;
            } else {
                $creditPaiseTotal += $paise;
            }

            $jobCode = trim((string) ($data['job_code'] ?? $data['job code'] ?? ''));
            $jobCode = $jobCode !== '' ? mb_substr($jobCode, 0, 60) : null;

            // Extract structured bank references from reference + description so 001918654466 / UTR / INFT / GIB match cleanly
            $refExtractSource = trim($reference.' '.$description.' '.$invoiceNum);
            $extractedRefs = StatementReferences::extract($refExtractSource);
            if ($reference !== '' && $reference !== '-' && preg_match('/^[A-Za-z0-9]{5,35}$/', $reference)) {
                $upperRef = strtoupper($reference);
                $hasRef = false;
                foreach ($extractedRefs as $er) {
                    if ($er['value'] === $upperRef) {
                        $hasRef = true;
                        break;
                    }
                }
                if (! $hasRef) {
                    $extractedRefs[] = ['type' => 'CHECK', 'value' => $upperRef];
                }
            }

            $entriesBuffer[] = [
                'user_id' => $owner->id,
                'source_row' => $i + 1,
                'entry_date' => $parsedDate,
                'invoice_num' => $invoiceNum !== '' ? mb_substr($invoiceNum, 0, 120) : null,
                'vendor_name' => $beneficiary !== '' ? $beneficiary : null,
                'reference' => $reference !== '' && $reference !== '-' ? mb_substr($reference, 0, 120) : null,
                'erp_direction' => $erpDirection,
                'bank_direction' => $bankDirection,
                'amount' => $amount,
                'description' => $description !== '' ? $description : null,
                'job_code' => $jobCode,
                'references' => $extractedRefs,
                'brs_status' => 'ready',
            ];

            if ($onSelectedSide && $reference !== '' && $reference !== '-') {
                $account = $report || empty($data['beneficiary_account_no']) ? '' : ErpWorkbook::account($data['beneficiary_account_no']);
                $legacyBankType = $mapping?->bank_type ?? 'UNMAPPED';
                $legacyKey = $legacyBankType.'|'.$reference;
                $legacyExists = isset($seenLegacyKeys[$legacyKey]);
                foreach ($existingLegacy[$reference] ?? [] as [$knownName, $knownBank]) {
                    $legacyExists = $legacyExists || $knownName === $name || $knownBank === $legacyBankType;
                }
                if ($legacyExists) {
                    if ($strictLegacyMode && ! $skipDuplicateReferences) {
                        throw new \RuntimeException('Duplicate cash-book reference on row '.($i + 1));
                    }
                } else {
                    $seenLegacyKeys[$legacyKey] = true;
                    $legacyBuffer[] = [
                        'user_id' => $owner->id,
                        'batch_id' => $batch,
                        'erp_bank_name' => $name,
                        'bank_type' => $legacyBankType,
                        'reference' => $reference,
                        'amount' => $amount,
                        'debit_account_no' => $mapping?->account_number ?? ($suppliedAccount ?: ''),
                        'beneficiary_account_no' => $account,
                        'beneficiary_name' => $beneficiary,
                        'job_code' => $jobCode,
                        'expected_date' => $parsedDate,
                        'source_filename' => $filename,
                        'source_row' => $i + 1,
                        'status' => $mapping ? 'unmatched' : 'missing_mapping',
                        'match_explanation' => $mapping ? null : 'Upload an ERP bank master mapping for this bank name.',
                    ];
                    $selectedSideCount++;
                }
            }

            if (count($entriesBuffer) > 10000) {
                throw new \RuntimeException('Maximum 10,000 rows per cash-book file.');
            }
        }

        if (! $entriesBuffer) {
            throw new \RuntimeException('No transactional Debit or Credit rows found in the ERP Cash Book.');
        }

        $stamp = now();
        foreach (array_chunk($legacyBuffer, 500) as $chunk) {
            ExpectedPayment::insert(array_map(fn ($row) => $row + ['created_at' => $stamp, 'updated_at' => $stamp], $chunk));
        }

        // Reuse or create ErpCashBook ledger header cleanly
        if ($existingBook) {
            $cashBook = $existingBook;
            $updates = ['controls' => array_replace($cashBook->controls ?? [], [
                'parser_version' => 3,
                'declared_from' => $declaredFrom,
                'declared_to' => $declaredTo,
                'account_source' => $primaryMapping ? 'account_master' : ($cashBook->controls['account_source'] ?? 'missing'),
            ])];
            if ($primaryMapping && (in_array($cashBook->bank_type, ['', 'UNMAPPED'], true) || $cashBook->account_number === '')) {
                $updates['bank_type'] = $primaryMapping->bank_type;
                $updates['account_number'] = $primaryMapping->account_number;
                $this->backfillMappingToExistingRecords($owner->id, $primaryBankName, $primaryMapping->bank_type, $primaryMapping->account_number);
            }
            $cashBook->update($updates);
        } else {
            $accountNumber = $primaryMapping?->account_number ?: ($suppliedAccount ?: '');
            $controls = ['parser_version' => 3, 'declared_from' => $declaredFrom, 'declared_to' => $declaredTo,
                'account_source' => $primaryMapping ? 'account_master' : ($suppliedAccount ? 'unverified_supplied' : 'missing')];
            if ($openingBalance !== null && $closingBalance !== null) {
                $openP = BankStatementParser::paise($openingBalance);
                $closeP = BankStatementParser::paise($closingBalance);
                // Oracle Cash Book AP polarity often subtracts DR (payments) and adds CR, OR adds DR and subtracts CR
                $diffDrMinusCr = $closeP - ($openP + $debitPaiseTotal - $creditPaiseTotal);
                $diffCrMinusDr = $closeP - ($openP - $debitPaiseTotal + $creditPaiseTotal);
                $controls['erp_balance_check_dr_adds'] = BankStatementParser::decimal($diffDrMinusCr);
                $controls['erp_balance_check_cr_adds'] = BankStatementParser::decimal($diffCrMinusDr);
            }

            $cashBook = ErpCashBook::create([
                'user_id' => $owner->id,
                'batch_id' => $batch,
                'erp_bank_name' => $primaryBankName,
                'bank_type' => $primaryMapping?->bank_type ?? 'UNMAPPED',
                'account_number' => $accountNumber,
                'original_filename' => basename($filename),
                'file_hash' => $hash,
                'source_type' => $sourceType,
                'date_from' => min($dates),
                'date_to' => max($dates),
                'payment_side' => $side,
                'opening_balance' => $openingBalance,
                'closing_balance' => $closingBalance,
                'debit_total' => BankStatementParser::decimal($debitPaiseTotal),
                'credit_total' => BankStatementParser::decimal($creditPaiseTotal),
                'row_count' => count($entriesBuffer),
                'controls' => $controls,
                'status' => 'imported',
            ]);

            foreach (array_chunk($entriesBuffer, 500) as $chunk) {
                ErpCashBookEntry::insert(array_map(function ($row) use ($cashBook, $stamp) {
                    $row['references'] = json_encode($row['references'], JSON_THROW_ON_ERROR);

                    return $row + ['erp_cash_book_id' => $cashBook->id, 'created_at' => $stamp, 'updated_at' => $stamp];
                }, $chunk));
            }
        }

        $returnCount = $strictLegacyMode ? max($selectedSideCount, count($entriesBuffer)) : count($entriesBuffer);
        if ($strictLegacyMode && $selectedSideCount > 0) {
            $returnCount = $selectedSideCount;
        }

        return ['count' => $returnCount, 'cash_book' => $cashBook];
    }

    private function parseSignedMoney($value): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }
        $raw = trim((string) $value);
        $negative = false;
        if (preg_match('/^\((.+)\)$/', $raw, $m)) {
            $raw = trim($m[1]);
            $negative = true;
        }
        if (preg_match('/^(.*?)\s*(DR|CR)\s*$/i', $raw, $m)) {
            $raw = trim($m[1]);
            if (strtoupper($m[2]) === 'DR') {
                // Keep exact numeric value unless already negative
            }
        }
        $parsed = Money::parse($raw);
        if ($parsed === null) {
            return null;
        }
        if ($negative && ! str_starts_with($parsed, '-')) {
            return '-'.$parsed;
        }

        return $parsed;
    }
}
