<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use App\Models\BankFile;
use App\Services\PaymentHistory;
class IndexPaymentHistory extends Command {
    protected $signature='payments:index-history';
    protected $description='Non-destructively derive conservative response identities for existing files';
    public function handle():int { $count=0;BankFile::chunkById(100,function($files)use(&$count){foreach($files as $file){PaymentHistory::indexFile($file);$count++;}});$this->info("Indexed $count files. No response rows were deleted.");return self::SUCCESS; }
}
