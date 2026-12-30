<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

final class SupplierUpload
{
    public const CHUNK = 524288;

    public const MAX_BYTES = 134217728;

    public const MAX_ROWS = 250000;

    public static function handle(Request $r)
    {
        abort_unless(Scope::admin(), 404);
        $chunk = $r->input('operation') === 'part';
        $rules = ['upload' => ['required', 'regex:/^[a-f0-9]{32}$/D'], 'size' => 'required|integer|min:1|max:'.self::MAX_BYTES];
        $v = $r->validate($rules + ($chunk ? ['offset' => 'required|integer|min:0|max:'.self::MAX_BYTES, 'part' => 'required|file|max:512'] : ['digest' => ['required', 'regex:/^[a-f0-9]{64}$/D'], 'operation' => 'required|in:finish_preview,finish_import']));
        $dir = config('devInvoice.storage').'/supplier-uploads';
        File::ensureDirectoryExists($dir, 0700);
        $key = hash_hmac('sha256', $v['upload'].'|'.$v['size'].'|'.Scope::email(), $r->session()->token());
        $path = $dir.'/'.$key.'.part';
        if ($chunk) {
            $offset = (int) $v['offset'];
            if ($offset === 0) {
                foreach (glob($dir.'/*.part') as $old) {
                    if (is_file($old) && filemtime($old) < time() - 3600) {
                        File::delete($old);
                    }
                }
            }
            $file = $v['part'];
            Entry::check($file->getSize() === min(self::CHUNK, (int) $v['size'] - $offset), 'Incomplete upload part. Please retry.');
            $stream = @fopen($path, $offset === 0 ? 'xb' : 'r+b');
            Entry::check($stream !== false, 'Upload expired or already started. Please retry.');
            try {
                Entry::check(flock($stream, LOCK_EX) && fstat($stream)['size'] === $offset && fseek($stream, $offset) === 0, 'Upload parts arrived out of order. Please retry.');
                Entry::check(fwrite($stream, $file->get()) === $file->getSize(), 'Could not write the upload. Please retry.');
            } finally {
                fclose($stream);
            }

            return response()->json(['received' => $offset + $file->getSize()]);
        }
        $stream = @fopen($path, 'rb');
        Entry::check($stream && flock($stream, LOCK_EX | LOCK_NB) && is_file($path) && fstat($stream)['size'] === (int) $v['size'], 'Upload is incomplete, expired or already processing. Please retry.');
        Entry::check(hash_equals($v['digest'], hash_file('sha256', $path)), 'File verification failed. Please retry.');
        $preview = $v['operation'] === 'finish_preview';

        // One file per transaction. Keep the connection active during long validations.
        return response()->stream(function () use ($stream, $path, $preview, $dir) {
            $send = static function (array $message) {
                echo json_encode($message, JSON_THROW_ON_ERROR)."\n";
                if (! app()->runningInConsole()) {
                    if (ob_get_level() > 0) {
                        @ob_flush();
                    }
                    flush();
                }
            };
            $lock = fopen($dir.'/processing.lock', 'c');
            try {
                Entry::check($lock && flock($lock, LOCK_EX | LOCK_NB), 'Another supplier file is processing. Please wait and retry.');
                if (! app()->runningInConsole()) {
                    set_time_limit(900);
                    if (ini_parse_quantity(ini_get('memory_limit')) > 0 && ini_parse_quantity(ini_get('memory_limit')) < 536870912) {
                        ini_set('memory_limit', '512M');
                    }
                }
                $stats = SupplierMaster::apply(SupplierMaster::read($path), false, $preview, static function ($count) use ($send) {
                    Entry::check(! connection_aborted(), 'Connection closed.');
                    $send(['processed' => $count]);
                });
                $send(['result' => $stats]);
            } catch (ValidationException $e) {
                $send(['error' => collect($e->errors())->flatten()->first()]);
            } catch (\Throwable $e) {
                $send(['error' => 'Supplier processing failed. Check the master and retry.']);
            } finally {
                if ($lock) {
                    fclose($lock);
                }
                File::delete($path);
                fclose($stream);
            }
        }, 200, ['Content-Type' => 'application/x-ndjson', 'X-Accel-Buffering' => 'no']);
    }
}
