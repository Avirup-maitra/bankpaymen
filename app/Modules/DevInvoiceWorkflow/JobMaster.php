<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class JobMaster
{
    public static function groups(): Collection
    {
        return DB::table('job_sbu_mappings')->select('sbu_name')->selectRaw('count(*) as jobs')
            ->groupBy('sbu_name')->orderBy('sbu_name')->get();
    }

    public static function link($unit, string $source, string $actor): void
    {
        Entry::check((int) $unit->org_id !== 104 && ((int) $unit->org_id !== 103 || $source === 'Addl. GM(WORKS) / HEAD (SBU-III)'), 'Use job 88888 for Howrah and direct job 99999 for Corporate.');
        $name = DB::table('job_sbu_mappings')->where('sbu_name', $source)->value('sbu_name');
        Entry::check($name !== null && $name === $source, 'Select an exact SBU name from the job master.');
        $previous = DB::table('dev_inv_job_sources')->where('unit_id', $unit->id)->first();
        Entry::check(! $previous || ! DB::table('dev_inv_invoices')->where('org_id', $unit->org_id)->where('sbu', $unit->label)->exists(),
            'This SBU already has vouchers. Its master link cannot be replaced.');
        DB::table('dev_inv_job_sources')->updateOrInsert(['unit_id' => $unit->id],
            ['org_id' => $unit->org_id, 'sbu_name' => $name, 'linked_by' => $actor, 'linked_at' => now('UTC')]);
    }

    public static function jobs(Collection $units): Collection
    {
        $links = DB::table('dev_inv_job_sources')->whereIn('unit_id', $units->pluck('id'))->get()->keyBy('unit_id');
        $jobs = DB::table('job_sbu_mappings')->whereIn('sbu_name', $links->pluck('sbu_name'))
            ->orderBy('job_code')->get(['job_code', 'sbu_name'])->groupBy('sbu_name');
        $result = collect();
        foreach ($units as $unit) {
            if ((int) $unit->org_id === 104) {
                if ($unit->label === 'CORPORATE') {
                    $result->push(['unit_id' => $unit->id, 'org_id' => 104, 'code' => '99999', 'source' => 'Corporate · no SBU']);
                }

                continue;
            }
            $source = $links->get($unit->id);
            if (! $source || $source->org_id != $unit->org_id) {
                continue;
            }
            foreach ($jobs->get($source->sbu_name, []) as $job) {
                if ((int) $unit->org_id === 103 && ($job->job_code != '88888' || $source->sbu_name !== 'Addl. GM(WORKS) / HEAD (SBU-III)')) {
                    continue;
                }
                if ((int) $unit->org_id !== 103 && in_array((string) $job->job_code, ['88888', '99999'], true)) {
                    continue;
                }
                $result->push(['unit_id' => $unit->id, 'org_id' => $unit->org_id, 'code' => (string) $job->job_code, 'source' => $source->sbu_name]);
            }
        }

        return $result;
    }

    public static function project(string $segments): string
    {
        $position = array_search('project', config('devInvoice.segments'), true);

        return $position === false ? '' : (explode('-', $segments)[$position] ?? '');
    }

    // Filter before rendering or validating. An OU may contain multiple independent SBUs.
    public static function accounts(Collection $units, ?Collection $jobs = null): Collection
    {
        $byKey = ($jobs ?? self::jobs($units))->groupBy(fn ($j) => $j['org_id'].'|'.$j['code']);
        $accounts = Entry::lookup('gl_combinations')->whereIn('org_id', $units->pluck('org_id'))->get();
        $result = collect();
        foreach ($accounts as $account) {
            $key = $account->org_id.'|'.self::project($account->label);
            $matches = $byKey->get($key);
            if (! Chart::valid($account->label) || ! $matches || $matches->count() !== 1) {
                continue;
            }
            $account->unit_id = $matches->first()['unit_id'];
            Chart::describe($account);
            $result->push($account);
        }

        return $result;
    }
}
