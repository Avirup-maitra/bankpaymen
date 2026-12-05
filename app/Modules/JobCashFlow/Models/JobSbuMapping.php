<?php

namespace App\Modules\JobCashFlow\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class JobSbuMapping extends Model
{
    protected $table = 'job_sbu_mappings';

    protected $guarded = ['id'];

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * Resolve authoritative SBU map keyed by job_code for a list of job codes.
     *
     * @param  iterable<int, string>  $jobCodes
     * @return array<string, self>
     */
    public static function forJobCodes(iterable $jobCodes): array
    {
        $codes = array_values(array_unique(array_filter(is_array($jobCodes) ? $jobCodes : iterator_to_array($jobCodes))));
        if ($codes === []) {
            return [];
        }

        return self::whereIn('job_code', $codes)->get()->keyBy('job_code')->all();
    }
}
