<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
class CreateBackup extends Command {
    protected $signature='backup:create';
    protected $description='Create a portable database/storage backup with a checksum manifest';
    public function handle(): int {
        $root=storage_path('app/backups/'.now()->format('Ymd_His').'_'.bin2hex(random_bytes(4)));if(!is_dir($root))mkdir($root,0700,true);
        $credentials=null;
        try {
            if(config('filesystems.default')!=='local')throw new \RuntimeException('This backup command supports local storage only.');
            $driver=DB::getDriverName();$database=$driver==='sqlite'?'database.sqlite':'database.sql';$path=$root.'/'.$database;
            if($driver==='sqlite') DB::statement('VACUUM INTO ?',[$path]);
            elseif($driver==='mysql') {
                $db=config('database.connections.mysql');$credentials=tempnam($root,'client-');chmod($credentials,0600);
                $quote=fn($v)=>'"'.str_replace(["\\","\"","\r","\n"],["\\\\","\\\"","\\r","\\n"],(string)$v).'"';
                file_put_contents($credentials,"[client]\nhost=".$quote($db['host'])."\nport=".(int)$db['port']."\nuser=".$quote($db['username'])."\npassword=".$quote($db['password'])."\n");
                $process=new Process(['mysqldump','--defaults-extra-file='.$credentials,'--single-transaction','--routines','--triggers','--no-tablespaces','--result-file='.$path,$db['database']]);$process->setTimeout(1800);$process->run();
                if(!$process->isSuccessful())throw new \RuntimeException('mysqldump failed. Check executable availability and database privileges; no successful backup was recorded.');
            }else throw new \RuntimeException('Only MySQL and SQLite backups are supported.');
            $zip=new \ZipArchive();if($zip->open($root.'/storage.zip',\ZipArchive::CREATE)!==true)throw new \RuntimeException('Cannot create storage archive.');
            $source=storage_path('app');$manifestFiles=[];
            foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($source,\FilesystemIterator::SKIP_DOTS)) as $file){
                if(!$file->isFile() || $file->isLink())continue;
                $relative=str_replace('\\','/',substr($file->getPathname(),strlen($source)+1));if(str_starts_with($relative,'backups/'))continue;
                if(!$zip->addFile($file->getPathname(),$relative))throw new \RuntimeException('Cannot archive a storage file.');$manifestFiles[$relative]=hash_file('sha256',$file->getPathname());
            }
            if (!$manifestFiles) { $zip->addFromString('__empty_storage.txt','Storage was empty.'); $manifestFiles['__empty_storage.txt']=hash('sha256','Storage was empty.'); }
            if(!$zip->close())throw new \RuntimeException('Storage archive finalization failed.');
            file_put_contents($root.'/manifest.json',json_encode(['version'=>1,'created_at'=>now()->toIso8601String(),'driver'=>$driver,'database'=>$database,'database_sha256'=>hash_file('sha256',$path),'storage_sha256'=>hash_file('sha256',$root.'/storage.zip'),'files'=>$manifestFiles,'restore_note'=>'Preserve the original APP_KEY and server .env separately. Pause uploads/workers for a consistent cross-resource snapshot.'],JSON_PRETTY_PRINT));
            $this->info('Backup created: '.$root.'/manifest.json');return self::SUCCESS;
        }catch(\Throwable $e){$this->error($e->getMessage());return self::FAILURE;}finally{if($credentials && is_file($credentials))unlink($credentials);}
    }
}
