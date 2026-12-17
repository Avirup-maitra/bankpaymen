<?php

namespace App\Services;

use App\Models\BankTransaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class PaymentReport
{
    public const LABELS = ['paid' => 'Successful', 'pending' => 'Pending response', 'rejected' => 'Rejected / returned', 'invalid' => 'Import issues', 'unknown' => 'Unknown status'];

    public const REJECTED = ['REJECTED','REJECT','FAIL','FAILED','FAILURE','RETURNED','RETURN','CANCELLED','CANCELED'];

    public const SCIENTIFIC_NOTATION_REGEX = '/\d(?:\.\d*)?[Ee][+-]?\d+/';

    public static function hasScientificNotation(?string ...$values): bool
    {
        foreach ($values as $value) {
            if ($value !== null && $value !== '' && preg_match(self::SCIENTIFIC_NOTATION_REGEX, $value) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function invalidAccountSql(): string
    {
        $driver = \Illuminate\Support\Facades\DB::connection()->getDriverName();
        $parts = [];
        foreach (['debit_account_no', 'beneficiary_account_no'] as $field) {
            $expr = "UPPER(COALESCE({$field}, ''))";
            if ($driver === 'mysql' || $driver === 'mariadb') {
                $parts[] = "{$expr} REGEXP '[0-9](\\\\.[0-9]*)?[Ee][+-]?[0-9]+'";
            } else {
                // SQLite GLOB avoids false positives on bare "E+" / "E-" tokens while matching 1E12, 1.23E+11, 1E-5.
                $parts[] = "({$expr} GLOB '*[0-9]E[0-9]*' OR {$expr} GLOB '*[0-9]E[+-][0-9]*' OR {$expr} GLOB '*[0-9].[0-9]*E[+-][0-9]*')";
            }
        }

        return '('.implode(' OR ', $parts).')';
    }

    // Reporting interpretation only; retain original statuses and import results.
    public static function outcomeSql(): string
    {
        $status = "UPPER(TRIM(COALESCE(bank_status, '')))";

        $failed = "'".implode("','", self::REJECTED)."'";
        $invalid = self::invalidAccountSql();
        return "CASE
            WHEN $status IN ($failed) THEN 'rejected'
            WHEN $invalid THEN 'invalid'
            WHEN $status IN ('PAID', 'SUCCESS') AND import_status = 'OK' THEN 'paid'
            WHEN $status IN ('PENDING', 'PROCESSING', 'IN PROCESS') THEN 'pending'
            WHEN import_status = 'REJECTED' THEN 'invalid'
            ELSE 'unknown' END";
    }

    public static function dateSql(string $basis): string
    {
        return match ($basis) {
            'transaction' => 'transaction_date',
            'uploaded' => 'bank_transactions.created_at',
            default => 'COALESCE(liquidation_date, transaction_date)',
        };
    }

    public static function reasonSql(): string
    {
        return "COALESCE(NULLIF(reject_reason, ''), NULLIF(utr_bank_remarks, ''), 'Bank did not provide a reason')";
    }

    public static function validate(Request $request): array
    {
        return $request->validate([
            'record_scope' => 'nullable|in:all,latest',
            'data_source' => 'nullable|in:actual,demo',
            'date' => 'nullable|date_format:Y-m-d',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d'.($request->filled('date_from') ? '|after_or_equal:date_from' : ''),
            'date_basis' => 'nullable|in:payment,transaction,uploaded',
            'bank_type' => 'nullable|in:ICICI,SBI',
            'debit_account' => 'nullable|string|max:50',
            'job_code' => 'nullable|string|max:60',
            'vendor_name' => 'nullable|string|max:255',
            'outcome' => 'nullable|in:paid,pending,rejected,invalid,unknown',
            'beneficiary' => 'nullable|string|max:255',
            'rejection_reason' => 'nullable|string|max:2000',
        ]);
    }

    public static function apply(Builder $query, array $filters): void
    {
        if (($filters['record_scope'] ?? 'all') === 'latest') PaymentHistory::latest($query);
        $query->whereHas('file', function ($file) use ($filters) {
            if (($filters['data_source'] ?? 'actual') === 'demo') $file->where('source_type', 'DEMO');
            else $file->where(fn ($q) => $q->whereNull('source_type')->orWhere('source_type', '<>', 'DEMO'));
        });
        $date = self::dateSql($filters['date_basis'] ?? 'transaction');
        if (! empty($filters['date_from'])) {
            $query->whereRaw("$date >= ?", [$filters['date_from']]);
        }
        if (! empty($filters['date_to'])) {
            $query->whereRaw("$date < ?", [Carbon::parse($filters['date_to'])->addDay()->toDateString()]);
        }
        if (! empty($filters['bank_type'])) {
            $query->whereHas('file', fn ($q) => $q->where('bank_type', $filters['bank_type']));
        }
        if (! empty($filters['debit_account'])) {
            $query->where('debit_account_no', $filters['debit_account']);
        }
        if (! empty($filters['job_code'])) {
            $query->where('job_code', $filters['job_code']);
        }
        if (! empty($filters['vendor_name'])) {
            $query->where('beneficiary_name', 'like', '%'.$filters['vendor_name'].'%');
        }
        if (! empty($filters['outcome'])) {
            $query->whereRaw('('.self::outcomeSql().') = ?', [$filters['outcome']]);
        }
        if (! empty($filters['beneficiary'])) {
            $query->whereRaw("COALESCE(NULLIF(beneficiary_name, ''), 'Unnamed beneficiary') = ?", [$filters['beneficiary']]);
        }
        if (! empty($filters['rejection_reason'])) {
            $query->whereRaw(self::reasonSql().' = ?', [$filters['rejection_reason']]);
        }
    }

    public function visible(User $user): Builder
    {
        return BankTransaction::query()->when(! $user->canViewAllData(), fn ($q) => $q->whereHas('file', fn ($f) => $f->where('created_by', $user->id)));
    }

    private function totals(Builder $query): array
    {
        $rows = (clone $query)->selectRaw(self::outcomeSql().' as outcome, COUNT(*) as count, SUM(amount) as amount')->groupBy('outcome')->get()->keyBy('outcome');
        $totals = [];
        foreach (self::LABELS as $key => $label) {
            $totals[$key] = ['label' => $label, 'count' => (int) ($rows[$key]->count ?? 0), 'amount' => $rows[$key]->amount ?? '0.00'];
        }

        return $totals;
    }

    public function build(User $user, array $filters): array
    {
        $base = $this->visible($user);
        $accountOptions = clone $base;
        self::apply($accountOptions, ['data_source' => $filters['data_source'] ?? 'actual']);
        $query = clone $base;
        self::apply($query, $filters);
        $totals = $this->totals($query);
        $count = array_sum(array_column($totals, 'count'));
        $start = Carbon::parse($filters['date_from']);
        $end = Carbon::parse($filters['date_to']);
        $days = (int) $start->diffInDays($end) + 1;
        $previousFilters = array_merge($filters, ['date_from' => $start->copy()->subDays($days)->toDateString(), 'date_to' => $start->copy()->subDay()->toDateString()]);
        $previousQuery = clone $base;
        self::apply($previousQuery, $previousFilters);
        $previous = $this->totals($previousQuery);
        $date = self::dateSql($filters['date_basis']);
        $dailyRows = (clone $query)->selectRaw("DATE($date) as day, ".self::outcomeSql().' as outcome, COUNT(*) as count, SUM(amount) as amount')
            ->groupBy('day','outcome')->get()->groupBy('day');
        $daily = [];
        for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
            $rows = ($dailyRows[$day->toDateString()] ?? collect())->keyBy('outcome');
            $entry = ['date' => $day->toDateString(), 'amount' => (float) ($rows['paid']->amount ?? 0)];
            foreach (self::LABELS as $key => $label) {
                $entry[$key] = (int) ($rows[$key]->count ?? 0);
            }
            $daily[] = $entry;
        }
        $banks = [];
        foreach (['ICICI', 'SBI'] as $bank) {
            $bankTotals = $this->totals((clone $query)->whereHas('file', fn ($q) => $q->where('bank_type', $bank)));
            $bankCount = array_sum(array_column($bankTotals, 'count'));
            $banks[] = ['bank' => $bank, 'count' => $bankCount, 'paid' => $bankTotals['paid']['count'], 'amount' => $bankTotals['paid']['amount'], 'rate' => $bankCount ? round(100 * $bankTotals['paid']['count'] / $bankCount, 1) : null];
        }
        $paid = (clone $query)->whereRaw('('.self::outcomeSql().") = 'paid'");
        $vendors = (clone $paid)->selectRaw("COALESCE(NULLIF(beneficiary_name, ''), 'Unnamed beneficiary') as name, COUNT(*) as count, SUM(amount) as amount")
            ->groupBy('beneficiary_name')->orderByDesc('amount')->limit(6)->get();
        $reasonSql = self::reasonSql();
        $reasons = (clone $query)->whereRaw('('.self::outcomeSql().") = 'rejected'")
            ->selectRaw("$reasonSql as reason, COUNT(*) as count, SUM(amount) as amount")
            ->groupBy('reason')->orderByDesc('count')->limit(6)->get();
        $undatedFilters = $filters;
        unset($undatedFilters['date_from'], $undatedFilters['date_to']);
        $undated = clone $base;
        self::apply($undated, $undatedFilters);

        $ceoOverview = $this->buildCeoOverview($user);

        return compact('filters', 'totals', 'count', 'previous', 'previousFilters', 'daily', 'banks', 'vendors', 'reasons') + [
            'advancedCharts' => app(AdvancedAnalytics::class)->build($user,$filters),
            'savedViews' => \Illuminate\Support\Facades\DB::table('saved_views')->where('user_id',$user->id)->orderBy('name')->get(),
            'rate' => $count ? round(100 * $totals['paid']['count'] / $count, 1) : null,
            'demoCount' => (clone $query)->whereHas('file', fn ($f) => $f->where('source_type', 'DEMO'))->count(),
            'undatedCount' => $undated->whereRaw("$date IS NULL")->count(),
            'accounts' => $accountOptions->whereNotNull('debit_account_no')->where('debit_account_no', '<>', '')->distinct()->orderBy('debit_account_no')->pluck('debit_account_no'),
            'largest' => (clone $paid)->with('file:id,bank_type')->orderByDesc('amount')->limit(5)->get(),
            'ceoOverview' => $ceoOverview,
        ];
    }

    private function buildCeoOverview(User $user): array
    {
        $reports = \App\Modules\JobCashFlow\Models\CashFlowReport::currentJobs($user)->orderBy('job_code')->get();
        $ceoPortfolio = $reports->isNotEmpty()
            ? app(\App\Modules\JobCashFlow\Services\CashFlowAnalytics::class)->buildCeoPortfolioExecutive($user, $reports)
            : null;

        $statements = \App\Models\BankStatement::visible($user)->where('status', '<>', 'superseded')->get();
        $matchedLinesCount = 0;
        $matchedPaise = 0;
        if ($statements->isNotEmpty()) {
            $stmtLines = \App\Models\BankStatementLine::whereIn('bank_statement_id', $statements->pluck('id'))
                ->where('status', 'matched')
                ->select(['amount'])
                ->cursor();
            foreach ($stmtLines as $sl) {
                $matchedLinesCount++;
                $matchedPaise += BankStatementParser::paise($sl->amount);
            }
        }

        return [
            'portfolio' => $ceoPortfolio,
            'statement_count' => $statements->count(),
            'brs_matched_count' => $matchedLinesCount,
            'brs_matched_amount' => BankStatementParser::decimal($matchedPaise),
        ];
    }
}
