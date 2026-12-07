<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The default postal deadline is now the close (it was 48 hours before). A competition already published was
 * published with the old default, so it keeps that deadline, written out, until it is moved to the close openly,
 * on the audit chain (competitions:amend-postal-close). Nothing moves silently on deploy.
 *
 * Only fills empty postal_closes_at on published paid competitions; nothing is removed. Down: nothing to undo
 * safely (the values written are what those competitions already had).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('competitions')
            ->whereNotNull('verity_ref')->whereNull('postal_closes_at')->whereNotNull('closes_at')
            ->where('ticket_price_pence', '>', 0)
            ->orderBy('id')->get(['id', 'closes_at'])
            ->each(fn ($c) => DB::table('competitions')->where('id', $c->id)->whereNull('postal_closes_at')
                ->update(['postal_closes_at' => Carbon::parse($c->closes_at, 'UTC')->subHours(48)->format('Y-m-d H:i:s')]));
    }

    public function down(): void {}
};
