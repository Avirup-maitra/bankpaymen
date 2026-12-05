<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\JobCashFlow\Services\JobSbuMappingImport;
use Illuminate\Console\Command;

class ImportJobSbuCommand extends Command
{
    protected $signature = 'cash-flow:import-sbu {path : Path to JOB & SBU .xls/.xlsx/.csv workbook} {--user= : Optional user email for audit attribution}';

    protected $description = 'Import master Job Code -> SBU / Location / Client mapping from Excel or CSV';

    public function handle(JobSbuMappingImport $importer): int
    {
        $path = (string) $this->argument('path');
        $email = $this->option('user');
        $user = $email
            ? User::where('email', $email)->where('is_active', true)->first()
            : User::where('role', 'ADMIN')->where('is_active', true)->orderBy('id')->first();

        $res = $importer->importFromPath($user, $path);
        $this->info("Imported {$res['upserted']} job(s) across {$res['sbu_count']} SBU(s) (duplicates skipped: {$res['duplicates_skipped']}).");

        return self::SUCCESS;
    }
}
