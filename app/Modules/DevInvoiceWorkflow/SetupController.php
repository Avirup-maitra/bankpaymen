<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SetupController
{
    public function index(Request $request)
    {
        abort_unless(Scope::admin(), 404);

        $units = Scope::units()->get()->keyBy('id');
        $groups = JobMaster::groups();
        $links = DB::table('dev_inv_job_sources')->whereIn('unit_id', $units->keys())->get()->keyBy('unit_id');
        $jobs = JobMaster::jobs($units);
        $gl = JobMaster::accounts($units, $jobs);
        $byJob = $gl->groupBy(fn ($a) => $a->org_id.'|'.JobMaster::project($a->label));
        $members = DB::table('dev_inv_members')->get();
        $request->validate(['source' => 'nullable|string|max:190', 'q' => 'nullable|string|max:80']);
        $master = DB::table('job_sbu_mappings');
        if ($request->filled('source')) {
            $master->where('sbu_name', $request->input('source'));
        }
        if ($request->filled('q')) {
            $query = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($request->input('q'))).'%';
            $master->where(fn ($q) => $q->whereRaw("job_code like ? escape '!'", [$query])
                ->orWhereRaw("location like ? escape '!'", [$query])->orWhereRaw("client_name like ? escape '!'", [$query]));
        }
        $master = $master->orderBy('job_code')->paginate(20)->withQueryString();

        return view('devInvoice::setup', compact('units', 'members', 'gl', 'groups', 'links', 'jobs', 'master', 'byJob'));
    }

    public function store(Request $r)
    {
        abort_unless(Scope::admin(), 404);
        $r->validate(['operation' => 'required|in:unit,link,assign,revoke,gl']);
        $op = $r->input('operation');
        try {
            DB::transaction(function () use ($op, $r) {
                if ($op === 'unit') {
                    $allowed = config('devInvoice.mode') === 'MOCK' ? '1,103,104,105' : '103,104,105';
                    $data = $r->validate(['unit_id' => 'required|integer|min:1', 'org_id' => 'required|integer|in:'.$allowed, 'sbu' => 'required|regex:/^[A-Z0-9_-]{1,30}$/D']);
                    $allowedOrgs = array_map('intval', config('devInvoice.allowedOrgs', []));
                    if (config('devInvoice.mode') !== 'MOCK' && $allowedOrgs) {
                        Entry::check(in_array((int) $data['org_id'], $allowedOrgs, true), 'Operating unit outside configured EBS scope.');
                    }
                    DB::table('dev_inv_operating_units')->orderBy('id')->lockForUpdate()->get();
                    if (in_array((int) $data['org_id'], [103, 104], true)) {
                        Entry::check(! DB::table('dev_inv_operating_units')->where('org_id', $data['org_id'])->exists(), 'This OU already has a dedicated job scope.');
                        Entry::check((int) $data['org_id'] === 103 ? $r->filled('source') : ($data['sbu'] === 'CORPORATE' && ! $r->filled('source')), 'Howrah requires the Works group. Corporate uses direct job 99999.');
                    }
                    Entry::check(! DB::table('dev_inv_operating_units')->where('label', $data['sbu'])->exists(), 'SBU code already exists.');
                    DB::table('dev_inv_operating_units')->insert(['id' => $data['unit_id'], 'org_id' => $data['org_id'], 'label' => $data['sbu'], 'mock' => config('devInvoice.mode') === 'MOCK']);
                    foreach (Entry::TYPES as $type) {
                        foreach (Entry::PO as $po) {
                            DB::table('dev_inv_approval_matrix')->insert(['sbu_code' => $data['sbu'], 'invoice_type' => $type, 'po_match_type' => $po, 'min_amount' => '0.01', 'max_amount' => '9999999999999999.99', 'roles' => '["REVIEWER","FINANCE_CHECKER","FINAL_APPROVER"]']);
                        }
                    }
                    if ($r->filled('source')) {
                        $data += $r->validate(['source' => 'required|string|max:190']);
                        JobMaster::link(Scope::units()->where('id', $data['unit_id'])->firstOrFail(), $data['source'], Scope::email());
                    }
                } elseif ($op === 'link') {
                    $data = $r->validate(['unit_id' => 'required|integer', 'source' => 'required|string|max:190']);
                    $unit = Scope::units()->where('id', $data['unit_id'])->lockForUpdate()->firstOrFail();
                    JobMaster::link($unit, $data['source'], Scope::email());
                } elseif ($op === 'gl') {
                    $data = $r->validate(['unit_id' => 'required|integer', 'ccid' => 'required|integer|min:1', 'segments' => 'required|string|max:33']);
                    $unit = Scope::units()->where('id', $data['unit_id'])->lockForUpdate()->firstOrFail();
                    Entry::check(Chart::valid($data['segments']), 'Enter all eight COA 101 segments with their correct lengths and formats.');
                    $project = JobMaster::project($data['segments']);
                    Entry::check(JobMaster::jobs(collect([$unit]))->containsStrict('code', $project), 'The GL job is not mapped to this SBU.');
                    Entry::check(! $r->filled('job_code') || $r->input('job_code') === $project, 'The selected job must match the project segment.');
                    Entry::check(! Entry::lookup('gl_combinations')->where(['org_id' => $unit->org_id, 'label' => $data['segments']])->exists(), 'Combination already configured.');
                    DB::table('dev_inv_gl_combinations')->insert(['id' => $data['ccid'], 'label' => $data['segments'], 'org_id' => $unit->org_id, 'mock' => config('devInvoice.mode') === 'MOCK']);
                } elseif ($op === 'assign') {
                    $data = $r->validate(['unit_id' => 'required|integer', 'email' => 'required|email|max:255']);
                    Scope::units()->where('id', $data['unit_id'])->firstOrFail();
                    $email = strtolower(trim($data['email']));
                    $user = DB::table('users')->where('email', $email)->where('is_active', true)->first();
                    Entry::check($user && strtolower(trim($user->email)) === $email && $email !== Access::EMAIL, 'Choose an active portal maker other than the module administrator.');
                    DB::table('dev_inv_members')->insert(['unit_id' => $data['unit_id'], 'user_id' => $user->id, 'email' => $email, 'assigned_at' => now('UTC')]);
                } else {
                    $data = $r->validate(['user_id' => 'required|integer']);
                    DB::table('dev_inv_members')->where('user_id', $data['user_id'])->delete();
                }
                Scope::record($op, $data);
            });
        } catch (UniqueConstraintViolationException) {
            Entry::check(false, 'Identifier, master link or assignment already exists. Check the selected operating unit.');
        }

        return back()->with('invoice_notice', 'Setup saved.');
    }
}
