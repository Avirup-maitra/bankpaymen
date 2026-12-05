<?php

namespace App\Modules\JobCashFlow\Services;

use App\Models\AuditLog;
use App\Models\User;
use App\Modules\JobCashFlow\Models\CashFlowReport;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CashFlowImport
{
    public function import(User $user, UploadedFile $file, ?string $expectedJob = null, bool $syncLinks = true): CashFlowReport
    {
        abort_unless($user->hasAccess('cash-flow.import'), 403);
        $lock = Cache::lock('cash-flow-import-'.$user->id, 120);
        if (! $lock->get()) {
            throw new \RuntimeException('Another cash-flow import is running for your account. Please wait.');
        }
        $path = null;
        try {
            $hash = hash_file('sha256', $file->getRealPath());
            $existing = CashFlowReport::where('user_id', $user->id)->where('is_consolidated', false)->where('file_hash', $hash)->first();
            if ($existing) {
                if ($expectedJob !== null && $existing->job_code !== $expectedJob) {
                    throw new \RuntimeException('This workbook belongs to job '.$existing->job_code.'. Upload the cash-flow report for job '.$expectedJob.'.');
                }
                $merged = app(CashFlowTimelineMerger::class)->syncJob($user->id, $existing->job_code, $syncLinks);
                if (! $merged && $syncLinks) {
                    app(\App\Services\JobModuleLinkService::class)->syncOwner($user->id, $existing);
                }

                return $existing;
            }
            $data = app(CashFlowParser::class)->parse($file);
            if ($expectedJob !== null && $data['job_code'] !== $expectedJob) {
                throw new \RuntimeException('This workbook belongs to job '.$data['job_code'].'. Upload the cash-flow report for job '.$expectedJob.'.');
            }

            $report = DB::transaction(function () use ($user, $file, $hash, $data, &$path) {
                $path = $file->store('job-cash-flow/'.$user->id, 'local');
                if (! $path) {
                    throw new \RuntimeException('Could not save the original workbook.');
                }
                $lines = $data['lines'];
                $months = $data['months'];
                unset($data['lines'],$data['months']);
                $report = CashFlowReport::create($data + ['user_id' => $user->id, 'original_filename' => basename($file->getClientOriginalName()), 'stored_path' => $path, 'file_hash' => $hash]);
                foreach (array_chunk($lines, 500) as $chunk) {
                    $report->lines()->insert(array_map(fn ($line) => $line + ['report_id' => $report->id], $chunk));
                }
                $report->months()->insert(array_map(fn ($month) => $month + ['report_id' => $report->id], $months));
                AuditLog::create(['user_id' => $user->id, 'action' => 'cash_flow_imported', 'entity_type' => 'job_cash_flow_report', 'entity_id' => $report->id,
                    'metadata' => ['file_hash' => $hash, 'job_code' => $report->job_code, 'lines' => $report->line_count, 'status' => $report->status, 'parser_version' => CashFlowParser::VERSION]]);

                return $report;
            });
            $merged = app(CashFlowTimelineMerger::class)->syncJob($user->id, $report->job_code, false);
            if ($syncLinks) {
                app(\App\Services\JobModuleLinkService::class)->syncOwner($user->id, $merged ?: $report);
            }

            return $report;
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        } finally {
            $lock->release();
        }
    }
}
