<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Http\Request;
use Symfony\Component\Process\Process;

final class IntegrationController
{
    public function dashboard(Request $request)
    {
        abort_unless(Scope::admin() && config('devInvoice.mode') === 'MOCK', 404);
        $org = self::org($request);
        $date = now('Asia/Kolkata')->toDateString();
        $data = self::read($org, 'read_dashboard.py', compact('date'));
        $units = Scope::units()->where('org_id', $org)->get();
        $jobs = JobMaster::jobs($units)->pluck('code')->unique();
        $path = config('devInvoice.storage').'/erp-test/forms-summary.json';
        $forms = is_readable($path) ? json_decode(file_get_contents($path), true) : null;
        $setupPath = dirname($path).'/setup-summary.json';
        $setup = is_readable($setupPath) ? json_decode(file_get_contents($setupPath), true) : null;
        $covered = $jobs->intersect($data['jobs'] ?? [])->count();
        $states = Scope::invoices()->where('mode', 'MOCK')->where('org_id', $org)->selectRaw('status,count(*) as n')->groupBy('status')->pluck('n', 'status');

        return view('devInvoice::dashboard', compact('data', 'date', 'org', 'units', 'jobs', 'covered', 'states', 'forms', 'setup'));
    }

    public function index(Request $request)
    {
        abort_unless(Scope::admin() && config('devInvoice.mode') === 'MOCK', 404);
        $org = self::org($request);
        $params = $request->validate(['q' => 'nullable|string|max:100', 'vendor' => 'nullable|integer|min:1|max:999999999999999']);
        $data = self::read($org, 'read_snapshot.py', $params);

        return view('devInvoice::integration', ['org' => $org, 'snapshot' => $data, 'term' => $params['q'] ?? '', 'vendor' => $params['vendor'] ?? null]);
    }

    public function accounting(Request $request)
    {
        abort_unless(Scope::admin() && config('devInvoice.mode') === 'MOCK', 404);
        $org = self::org($request);
        $check = $request->isMethod('post');
        $id = 'integer|min:1|max:999999999999999';
        $money = ['required', 'regex:/^-?[0-9]{1,13}(?:[.][0-9]{1,2})?$/D', 'numeric', 'not_regex:/^-?0+(?:[.]0+)?$/D'];
        $rules = ['date' => ($check ? 'required' : 'nullable').'|date_format:Y-m-d', 'supplier' => ($check ? 'required' : 'nullable').'|string|max:30'];
        $input = $request->validate($rules + ($check ? [
            'unit' => 'required|'.$id, 'site' => 'required|'.$id, 'amount' => [...$money, 'gt:0'],
            'lines' => 'required|array|list|min:1|max:30', 'lines.*.amount' => [...$money, 'gt:0'],
            'lines.*.splits' => 'required|array|list|min:1|max:30',
            'lines.*.splits.*.ccid' => 'required|'.$id, 'lines.*.splits.*.amount' => $money,
        ] : ['job' => 'nullable|alpha_num:ascii|max:6', 'account' => 'nullable|alpha_num:ascii|max:5', 'ccid' => 'nullable|'.$id]));
        $input['date'] ??= now('Asia/Kolkata')->toDateString();
        $params = $input;
        if ($check) {
            $params['ids'] = array_values(array_unique(array_column(array_merge(...array_column($input['lines'], 'splits')), 'ccid')));
            Entry::check(count($params['ids']) <= 100, 'Use at most 100 distinct accounts per check.');
            unset($params['lines']);
        }
        $units = Scope::units()->where('org_id', $org)->orderBy('label')->get();
        $jobMap = JobMaster::jobs($units)->groupBy('code')->toArray();
        $params['mapped'] = array_map('strval', array_keys($jobMap));
        $data = self::read($org, 'read_accounting.py', $params);
        $issues = $check ? TestAccounting::validate($data ?? [], $input, $jobMap) : null;

        return view('devInvoice::accounting', compact('org', 'data', 'units', 'input', 'jobMap', 'issues'));
    }

    private static function org(Request $request): int
    {
        $id = $request->input('org', $request->isMethod('post') ? null : 105);
        abort_unless((is_int($id) || is_string($id)) && in_array((string) $id, ['103', '104', '105'], true), 404);

        return (int) $id;
    }

    public static function read(int $org, string $file, array $params): ?array
    {
        abort_unless(Scope::admin() && config('devInvoice.mode') === 'MOCK' && isset(Chart::UNITS[$org]), 404);
        $params['org'] = $org;
        $reader = new Process(['/usr/bin/python3', '-IB', __DIR__.'/Integration/'.$file, config('devInvoice.storage').'/erp-test'.($org === 105 ? '' : '/'.$org)]);
        $reader->setInput(json_encode((object) $params, JSON_THROW_ON_ERROR)."\n");
        $reader->setTimeout(10);
        try {
            $reader->run();
            $data = $reader->isSuccessful() ? json_decode($reader->getOutput(), true, 12, JSON_THROW_ON_ERROR) : null;
        } catch (\Throwable) {
            $data = null;
        }

        return $data;
    }
}
