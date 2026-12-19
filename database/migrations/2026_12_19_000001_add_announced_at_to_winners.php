<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Additive. winners.announced_at: when the winner and the public were told about this win (the reveal),
 * set once by DrawService::announce. Until then a drawn winner is not shown in their account, on the Live
 * draws list or the winners list, and gets no email.
 *
 * Backfill, and nothing else: a winner whose draw is already published and who is that draw's current
 * winning ticket is announced at the draw's published_at, so results already on the site stay there.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('winners', function (Blueprint $table) {
            $table->timestamp('announced_at')->nullable()->after('drawn_at');
        });
        $this->backfill();
    }

    public function backfill(): void
    {
        DB::table('draws')->where('status', 'published')->whereNotNull('published_at')->whereNotNull('winning_ticket_id')
            ->orderBy('id')->get(['id', 'winning_ticket_id', 'published_at'])
            ->each(fn ($d) => DB::table('winners')->where('draw_id', $d->id)->where('ticket_id', $d->winning_ticket_id)
                ->whereNull('announced_at')->update(['announced_at' => $d->published_at]));
    }

    public function down(): void
    {
        Schema::table('winners', function (Blueprint $table) {
            $table->dropColumn('announced_at');
        });
    }
};
