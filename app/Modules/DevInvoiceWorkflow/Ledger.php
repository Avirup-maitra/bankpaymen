<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class Ledger
{
    const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public static function json(mixed $v): string
    {
        return json_encode(self::sort($v), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function sort(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (! array_is_list($v)) {
            ksort($v, SORT_STRING);
        }

        return array_map(self::sort(...), $v);
    }

    public static function rows(string $table, string $ref): array
    {
        $rows = DB::table('dev_inv_'.$table)->where('ref', $ref)->orderBy('position')->get()->map(function ($row) {
            $data = json_decode($row->data, true, 512, JSON_THROW_ON_ERROR);
            if (isset($row->amount) && array_key_exists('amount', $data)) {
                $data['unexpected_amount'] = $data['amount'];
            }
            if (array_key_exists('position', $data)) {
                $data['unexpected_position'] = $data['position'];
            }
            if (isset($row->amount)) {
                $data['amount'] = bcadd((string) $row->amount, '0', 2);
            }
            $data['position'] = (int) $row->position;

            return $data;
        })->all();

        return $table === 'invoice_lines' ? Distributions::attach($ref, $rows) : $rows;
    }

    public static function path(string $name): string
    {
        abort_unless(preg_match('/^[a-f0-9]{48}$/D', $name), 404);

        return config('devInvoice.storage').'/attachments/'.$name;
    }

    public static function snapshot($invoice): array
    {
        $header = json_decode($invoice->header, true, 512, JSON_THROW_ON_ERROR);
        $files = self::rows('attachments', $invoice->ref);
        foreach ($files as &$file) {
            $path = self::path($file['name']);
            $file['actual_digest'] = is_file($path) ? hash_file('sha256', $path) : null;
        }

        return ['header' => $header, 'index' => ['vendor_id' => (int) $invoice->vendor_id, 'org_id' => (int) $invoice->org_id, 'amount' => bcadd((string) $invoice->amount, '0', 2), 'sbu' => $invoice->sbu, 'invoice_date' => $invoice->invoice_date, 'fy' => (int) $invoice->fy, 'invoice_num' => $invoice->invoice_num],
            'lines' => self::rows('invoice_lines', $invoice->ref), 'attachments' => $files, 'steps' => self::rows('approval_steps', $invoice->ref)];
    }

    public static function blocks($ref)
    {
        return DB::table('dev_inv_approval_chain')->where('invoice_ref_id', $ref)->orderBy('block_index')->get();
    }

    private static function control($i): string
    {
        return self::json([$i->maker, $i->status, (int) $i->step, (bool) $i->sandbox, $i->mode]);
    }

    // Caller holds invoice lock for the entire transition.
    public static function append($i, $actor, $event, $role, $step, $comment, $otp): void
    {
        $state = self::snapshot($i);
        foreach ($state['attachments'] as $file) {
            abort_unless(is_string($file['actual_digest']) && hash_equals($file['digest'], $file['actual_digest']), 409, 'Document digest changed.');
        }
        $snapshot = self::json($state);
        $block = ['chain_scope' => $i->ref, 'invoice_ref_id' => $i->ref, 'block_index' => ++$i->version, 'step_no' => (int) $step, 'role_code' => $role, 'actor_email' => strtolower(trim($actor->email)), 'actor_name' => $actor->name, 'action' => $event, 'comments' => $comment, 'timestamp_utc' => now('UTC')->format('Y-m-d\TH:i:s.u\Z'), 'is_sandbox_simulation' => (int) $i->sandbox, 'previous_hash' => $i->tip, 'payload_snapshot_hash' => hash('sha256', $snapshot), 'control' => self::control($i)] + $otp;
        $evidence = self::json($block);
        $i->tip = hash('sha256', 'dev-invoice-v1|'.$evidence);
        DB::table('dev_inv_approval_chain')->insert($block + ['snapshot' => $snapshot, 'evidence' => $evidence, 'current_hash' => $i->tip]);
        DB::table('dev_inv_invoices')->where('ref', $i->ref)->update((array) $i);
        DB::afterCommit(static function () use ($i, $event) {
            // The database ledger is authoritative. Never log payloads or credentials.
            try {
                Log::build(['driver' => 'daily', 'path' => config('devInvoice.storage').'/logs/events.log', 'permission' => 0600, 'days' => 14])
                    ->info('Invoice transition', ['ref' => $i->ref, 'event' => $event, 'block' => $i->version]);
            } catch (\Throwable) {/* A logging outage cannot change a committed outcome. */
            }
        });
    }

    private static function diff($a, $b, $prefix = ''): string
    {
        if (is_array($a) && is_array($b)) {
            foreach (array_unique([...array_keys($a), ...array_keys($b)]) as $key) {
                $path = ltrim("$prefix.$key", '.');
                if (! array_key_exists($key, $a) || ! array_key_exists($key, $b)) {
                    return $path;
                }
                if ($a[$key] !== $b[$key]) {
                    return self::diff($a[$key], $b[$key], $path);
                }
            }
        }

        return $prefix;
    }

    public static function verifyInvoiceChain(string $ref): array
    {
        $i = DB::table('dev_inv_invoices')->where('ref', $ref)->firstOrFail();
        $previous = self::GENESIS;
        $n = 0;
        $approved = null;
        try {
            foreach (self::blocks($ref) as $row) {
                $block = (array) $row;
                foreach (['block_id', 'current_hash', 'snapshot', 'evidence'] as $key) {
                    unset($block[$key]);
                }
                foreach (['step_no', 'block_index', 'is_sandbox_simulation'] as $key) {
                    $block[$key] = (int) $block[$key];
                }
                if ($row->chain_scope !== $ref || $row->invoice_ref_id !== $ref) {
                    return self::fail($n, 'chain_scope');
                }
                if ($row->block_index != $n) {
                    return self::fail($n, 'block_index');
                }
                if ($row->previous_hash !== $previous) {
                    return self::fail($n, 'previous_hash');
                }
                if (self::json($block) !== $row->evidence) {
                    return self::fail($n, self::diff(json_decode($row->evidence, true), $block) ?: 'evidence');
                }
                if (hash('sha256', 'dev-invoice-v1|'.$row->evidence) !== $row->current_hash) {
                    return self::fail($n, 'current_hash');
                }
                if (hash('sha256', $row->snapshot) !== $row->payload_snapshot_hash) {
                    return self::fail($n, 'payload_snapshot_hash');
                }
                if ($row->action === 'APPROVED' && json_decode($row->control)[1] === 'APPROVED') {
                    $approved = $row;
                }
                $previous = $row->current_hash;
                $n++;
            }
            if (! $n || $n - 1 != $i->version || $previous !== $i->tip) {
                return self::fail($n, 'chain_tip');
            }
            if ($row->control !== self::control($i)) {
                return self::fail($n - 1, 'workflow_control');
            }
            $live = self::json(self::snapshot($i));
            foreach ([$approved, $row] as $checkpoint) {
                if ($checkpoint && $live !== $checkpoint->snapshot) {
                    return self::fail($checkpoint->block_index, self::diff(json_decode($checkpoint->snapshot, true), json_decode($live, true)) ?: 'payload');
                }
            }

            return ['status' => 'VERIFIED'];
        } catch (\JsonException|\ValueError|\TypeError|HttpException $e) {
            return self::fail($n, 'malformed evidence');
        }
    }

    private static function fail($n, $field)
    {
        return ['status' => 'TAMPER_DETECTED', 'block_index' => $n, 'field' => $field];
    }
}
