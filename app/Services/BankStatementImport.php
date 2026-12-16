<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\BankStatement;
use App\Models\BankStatementLine;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class BankStatementImport
{
    public function import(User $user, array $files, string $bank, ?string $account = null, ?int $replaceId = null, ?array $preParsed = null): array
    {
        $lock = Cache::lock('statement-reconciliation-'.$user->id, 3660);
        if (! $lock->get()) {
            throw new \RuntimeException('Statement work is already running for this owner. Please wait.');
        }
        $paths = [];
        try {
            return DB::transaction(function () use ($user, $files, $bank, $account, $replaceId, $preParsed, &$paths) {
                $replacement = $replaceId ? BankStatement::where('user_id', $user->id)->lockForUpdate()->findOrFail($replaceId) : null;
                if ($replacement && (count($files) !== 1 || in_array($replacement->status, ['queued', 'running', 'superseded'], true))) {
                    throw new \RuntimeException('Replace one inactive statement at a time. Wait for its current run to finish.');
                }
                $statements = [];
                foreach ($files as $idx => $file) {
                    $hash = hash_file('sha256', $file->getRealPath());
                    $existing = BankStatement::where('user_id', $user->id)
                        ->where('bank_type', $bank)
                        ->where('file_hash', $hash)
                        ->where('status', '<>', 'superseded')
                        ->first();
                    if ($existing) {
                        if ($replacement) {
                            throw new \RuntimeException('The replacement must be a new, corrected file. The original is unchanged.');
                        }
                        if ($account && ! DirectBrsPaymentBridge::accountNumbersMatch($bank, $account, $existing->account_number)) {
                            throw new \RuntimeException('This file is already imported with a different account number.');
                        }
                        $statements[] = $existing;

                        continue;
                    }
                    try {
                        $parsed = ($idx === 0 && $preParsed !== null)
                            ? $preParsed
                            : app(BankStatementParser::class)->parse($file, $account);
                    } catch (\RuntimeException $e) {
                        throw new \RuntimeException($file->getClientOriginalName().': '.$e->getMessage(), 0, $e);
                    }
                    $detectedBank = $parsed['controls']['detected_bank_type'] ?? null;
                    if ($detectedBank && $detectedBank !== $bank) {
                        throw new \RuntimeException(
                            $file->getClientOriginalName().': Statement header carries '.($parsed['controls']['detected_ifsc'] ?? $detectedBank)
                            .' ('.$detectedBank.'), but you selected '.$bank.'. Choose Bank = '.$detectedBank.' before importing.'
                        );
                    }
                    if ($replacement) {
                        if ($replacement->bank_type !== $bank || ! DirectBrsPaymentBridge::accountNumbersMatch($bank, $replacement->account_number, $parsed['account_number'])
                            || $parsed['date_from'] !== $replacement->date_from->toDateString() || $parsed['date_to'] !== $replacement->date_to->toDateString()) {
                            throw new \RuntimeException('A corrected statement must cover the same bank, account and full date period.');
                        }
                        if ($parsed['controls']['balance_break_rows']) {
                            throw new \RuntimeException('The replacement still has balance differences. The original is unchanged.');
                        }
                        $replacement->update(['status' => 'superseded']);
                        DB::table('statement_payment_claims')->whereIn('bank_statement_line_id', $replacement->lines()->select('id'))->delete();
                        AuditLog::create([
                            'user_id' => $user->id,
                            'action' => 'statement_superseded',
                            'entity_type' => 'bank_statement',
                            'entity_id' => $replacement->id,
                            'metadata' => ['reason' => 'replaced_by_upload', 'replacement_hash' => $hash],
                            'ip_address' => request()?->ip(),
                        ]);
                    }
                    $path = $file->store('bank-statements/'.$user->id, 'local');
                    if (! $path) {
                        throw new \RuntimeException('Could not store statement. No entries were imported.');
                    }
                    $paths[] = $path;
                    $lines = $parsed['lines'];
                    unset($parsed['lines']);
                    $statement = BankStatement::create($parsed + ['user_id' => $user->id, 'bank_type' => $bank, 'supersedes_id' => $replacement?->id,
                        'original_filename' => basename($file->getClientOriginalName()), 'stored_path' => $path, 'file_hash' => $hash]);
                    $known = BankStatementLine::whereHas('statement', fn ($q) => $q->where('user_id', $user->id)->where('bank_type', $bank)->where('account_number', $statement->account_number)->where('status', '<>', 'superseded'))
                        ->whereNull('duplicate_of_id')->whereBetween('value_date', [$statement->date_from, $statement->date_to])->orderBy('id')->get(['id', 'identity_hash'])->unique('identity_hash')->pluck('id', 'identity_hash')->all();
                    foreach ($lines as $line) {
                        $identity = hash('sha256', json_encode([$user->id, $bank, $statement->account_number, $line['statement_transaction_id'], $line['value_date'],
                            preg_replace('/\s+/', ' ', $line['posted_at_text'] ?? ''), preg_replace('/\s+/', ' ', $line['narration']), $line['direction'], $line['amount'], $line['balance']]));
                        // Without a bank ID and running balance, identical-looking postings remain ambiguous.
                        if (! $line['statement_transaction_id'] || $line['balance'] === null) {
                            $identity = hash('sha256', $identity.'|'.$statement->id.'|'.$line['source_row']);
                        }
                        $duplicate = $known[$identity] ?? null;
                        if ($duplicate) {
                            $line['status'] = 'duplicate';
                        }
                        $entry = $statement->lines()->create($line + ['identity_hash' => $identity, 'duplicate_of_id' => $duplicate]);
                        $known[$identity] ??= $entry->id;
                    }
                    AuditLog::create(['user_id' => $user->id, 'action' => 'statement_imported', 'entity_type' => 'bank_statement', 'entity_id' => $statement->id,
                        'metadata' => ['supersedes_id' => $replacement?->id, 'file_hash' => $hash, 'rows' => $statement->row_count, 'debit_total' => $statement->debit_total, 'credit_total' => $statement->credit_total],
                        'ip_address' => request()?->ip()]);
                    $statements[] = $statement;
                }

                return $statements;
            });
        } catch (\Throwable $e) {
            foreach ($paths as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }
}
