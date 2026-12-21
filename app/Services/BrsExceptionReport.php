<?php

namespace App\Services;

use App\Models\BankStatement;
use App\Support\SafeCsv;

final class BrsExceptionReport
{
    /** No amounts for posting, account identifiers or certification fields. */
    public function write(BankStatement $statement, string $outbox, array $findings): string
    {
        $dir = rtrim($outbox, '/\\').'/exceptions';
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot create BRS exception directory.');
        }
        $path = $dir.'/brs-exceptions-id'.$statement->id.'.csv';
        $temp = tempnam($dir, '.report-');
        if (!$temp) {
            throw new \RuntimeException('Cannot create BRS exception file.');
        }
        try {
            $handle = fopen($temp, 'wb');
            try {
                SafeCsv::write($handle, ['Status', 'Statement ID', 'Bank', 'From', 'To', 'Finding']);
                foreach ($findings as $finding) {
                    SafeCsv::write($handle, ['CERTIFICATION WITHHELD', $statement->id, $statement->bank_type,
                        $statement->date_from->toDateString(), $statement->date_to->toDateString(), $finding]);
                }
                if (!fflush($handle)) {
                    throw new \RuntimeException('Cannot flush BRS exception report.');
                }
            } finally {
                fclose($handle);
            }
            if (!rename($temp, $path)) {
                throw new \RuntimeException('Cannot publish BRS exception report.');
            }
            return $path;
        } finally {
            if (is_file($temp)) {
                unlink($temp);
            }
        }
    }
}
