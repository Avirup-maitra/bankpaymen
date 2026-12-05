<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
class VerifyBackup extends Command {
    protected $signature='backup:verify {manifest : Path to manifest.json}';
    protected $description='Verify backup hashes and restore into a new isolated drill directory (never overwrites a live database)';
    public function handle(): int {
        try {
            $manifest=realpath($this->argument('manifest'));if(!$manifest)throw new \RuntimeException('Manifest not found.');
            $data=json_decode(file_get_contents($manifest),true,512,JSON_THROW_ON_ERROR);$root=dirname($manifest);
            if(!in_array($data['database']??'', ['database.sqlite','database.sql'],true))throw new \RuntimeException('Invalid database filename.');
            $db=$root.'/'.$data['database'];if(hash_file('sha256',$db)!==$data['database_sha256'] || hash_file('sha256',$root.'/storage.zip')!==$data['storage_sha256'])throw new \RuntimeException('Backup checksum mismatch.');
            $drill=$root.'/restore-drill-'.bin2hex(random_bytes(4));mkdir($drill,0700,true);copy($db,$drill.'/'.$data['database']);
            $zip=new \ZipArchive();if($zip->open($root.'/storage.zip')!==true)throw new \RuntimeException('Archive is unreadable.');
            foreach($data['files'] as $name=>$hash){if(str_contains($name,'..')||str_starts_with($name,'/')||str_contains($name,':')||str_contains($name,'\\'))throw new \RuntimeException('Unsafe archive path.');$stream=$zip->getStream($name);if(!$stream)throw new \RuntimeException('Missing archive entry.');$target=$drill.'/storage/'.$name;if(!is_dir(dirname($target)))mkdir(dirname($target),0700,true);$out=fopen($target,'wb');stream_copy_to_stream($stream,$out);fclose($out);fclose($stream);if(hash_file('sha256',$target)!==$hash)throw new \RuntimeException('Restored file checksum mismatch.');}$zip->close();
            if($data['driver']==='sqlite'){$pdo=new \PDO('sqlite:'.$drill.'/database.sqlite');if($pdo->query('PRAGMA integrity_check')->fetchColumn()!=='ok')throw new \RuntimeException('Restored database integrity check failed.');$this->info('SQLite restore integrity verified.');}
            else $this->warn('MySQL dump checksum verified only. Import database.sql into a disposable MySQL staging database and run acceptance checks before declaring a database restore verified.');
            $this->info('Storage restore drill verified: '.$drill);return self::SUCCESS;
        }catch(\Throwable $e){$this->error($e->getMessage());return self::FAILURE;}
    }
}
