<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class BankAccountMapping extends Model
{
    protected $guarded = ['id'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Users with `data.all` (ADMIN, SUPERUSER, authorized CORPORATE) share the organization's
     * bank account master; own-data users stay restricted to their own mappings.
     */
    public function scopeVisible($query, User $user)
    {
        return $query->when(! $user->canViewAllData(), fn ($q) => $q->where('user_id', $user->id));
    }

    /**
     * Canonical comparison key that ignores case, repeated whitespace, and optional spaces
     * strictly around `-`, `,`, and `/` without merging distinct bank/branch names.
     */
    public static function normalizeLedgerKey(?string $value): string
    {
        $upper = mb_strtoupper(preg_replace('/\s+/u', ' ', trim((string) $value)));

        return (string) preg_replace('/\s*([,\-\/])\s*/u', '$1', $upper);
    }

    /**
     * @return array{exact: array<string, self>, norm: array<string, self>, conflicts: array<string, bool>}
     */
    public static function lookupMapsForUser(User $user, bool $lock = false): array
    {
        /** @var Collection<int, self> $rows */
        $rows = static::visible($user)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->orderByRaw('CASE WHEN user_id = ? THEN 0 ELSE 1 END', [$user->id])
            ->orderBy('id')
            ->get();

        $exact = [];
        $norm = [];
        $conflicts = [];

        foreach ($rows as $row) {
            $eKey = (string) $row->erp_bank_name;
            if (! isset($exact[$eKey])) {
                $exact[$eKey] = $row;
            }

            $nKey = static::normalizeLedgerKey($eKey);
            if ($nKey === '') {
                continue;
            }
            if (! isset($norm[$nKey])) {
                $norm[$nKey] = $row;
            } elseif ($norm[$nKey]->bank_type !== $row->bank_type || $norm[$nKey]->account_number !== $row->account_number) {
                $conflicts[$nKey] = true;
            }
        }

        return ['exact' => $exact, 'norm' => $norm, 'conflicts' => $conflicts];
    }

    /**
     * Resolve a mapping visible to `$user` by exact name first, then punctuation-space normalized key.
     * Fails closed (returns null) if two conflicting bank accounts share the normalized key.
     */
    public static function findForUser(User $user, ?string $erpBankName, bool $lock = false): ?self
    {
        $name = trim((string) $erpBankName);
        if ($name === '') {
            return null;
        }

        $maps = static::lookupMapsForUser($user, $lock);
        if (isset($maps['exact'][$name])) {
            $nKey = static::normalizeLedgerKey($name);

            return empty($maps['conflicts'][$nKey]) ? $maps['exact'][$name] : null;
        }

        $upper = mb_strtoupper(preg_replace('/\s+/u', ' ', $name));
        if (isset($maps['exact'][$upper])) {
            $nKey = static::normalizeLedgerKey($upper);

            return empty($maps['conflicts'][$nKey]) ? $maps['exact'][$upper] : null;
        }

        $nKey = static::normalizeLedgerKey($name);
        if ($nKey !== '' && isset($maps['norm'][$nKey]) && empty($maps['conflicts'][$nKey])) {
            return $maps['norm'][$nKey];
        }

        return null;
    }

    public static function findForBook(ErpCashBook $book, bool $lock = false): ?self
    {
        $owner = User::find($book->user_id);
        if ($owner) {
            return static::findForUser($owner, $book->erp_bank_name, $lock);
        }

        return static::where('user_id', $book->user_id)
            ->where('erp_bank_name', $book->erp_bank_name)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first();
    }
}
