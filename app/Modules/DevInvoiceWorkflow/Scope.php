<?php

namespace App\Modules\DevInvoiceWorkflow;

use Illuminate\Support\Facades\DB;

final class Scope
{
    public static function admin($user = null): bool
    {
        $user ??= auth('web')->user();

        return $user && $user->isAdmin() && strtolower(trim($user->email)) === Access::EMAIL;
    }

    public static function email(): string
    {
        return strtolower(trim(auth('web')->user()->email));
    }

    public static function membership($user)
    {
        return DB::table('dev_inv_members')->where('user_id', $user->getKey())->where('email', strtolower(trim($user->email)))->value('unit_id');
    }

    public static function units()
    {
        $q = Entry::lookup('operating_units');
        if (! self::admin()) {
            abort_unless(config('devInvoice.team') === true, 404);
            $q->where('id', self::membership(auth('web')->user()));
        }

        return $q;
    }

    public static function invoices()
    {
        $q = DB::table('dev_inv_invoices');
        if (! self::admin()) {
            $unit = self::units()->firstOrFail();
            $q->where('sbu', $unit->label)->where('org_id', $unit->org_id);
        }

        return $q;
    }

    public static function batches()
    {
        return DB::table('dev_inv_batches')->whereIn('unit_id', self::units()->select('id'));
    }

    public static function batchFor($ref)
    {
        return self::batches()->where('id', DB::table('dev_inv_batch_items')->where('ref', $ref)->value('batch_id'))->first();
    }

    public static function record($event, $result): void
    {
        DB::table('dev_inv_setup_log')->insert(['actor' => self::email(), 'event' => $event, 'result' => Ledger::json($result), 'created_at' => now('UTC')]);
    }
}
