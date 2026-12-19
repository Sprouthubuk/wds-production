<?php

namespace App\Console\Commands;

use App\Models\Draw;
use App\Services\DrawService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The fallback reveal, in case the live is called off and nobody publishes. A draw Verity drew on drand
 * that is still unpublished raffle.draws.auto_reveal_after_hours after it was drawn is published (which
 * announces its winner), and a redraw winner on a published draw is revealed the same time after its
 * redraw. Never an external or physical draw, or a redraw of one: those are recorded from the live, so
 * the team reveals them. Off when the setting is null or 0.
 */
class AutoRevealDraws extends Command
{
    protected $signature = 'draws:auto-reveal';

    protected $description = 'Publish drand draws (and reveal redraw winners) left unrevealed past raffle.draws.auto_reveal_after_hours';

    public function handle(DrawService $draws): int
    {
        $hours = (float) (config('raffle.draws.auto_reveal_after_hours') ?? 0);
        if ($hours <= 0) {
            $this->info('Auto-reveal is off (raffle.draws.auto_reveal_after_hours).');

            return self::SUCCESS;
        }
        $before = now()->subSeconds((int) round($hours * 3600));
        $done = 0;

        $onDrand = fn ($q) => $q->where('engine', 'verity')->where(fn ($m) => $m->whereNull('method')->orWhere('method', 'verity'));

        foreach (Draw::query()->where('status', 'drawn')->where($onDrand)->whereNotNull('drawn_at')->where('drawn_at', '<=', $before)->get() as $draw) {
            try {
                $draw = $draws->publish($draw);
                $winner = $draws->currentWinner($draw);
                Log::info('draws:auto-reveal published a draw nobody revealed', ['draw' => $draw->id, 'competition' => $draw->competition_id, 'winner' => $winner?->id, 'after_hours' => $hours]);
                $this->line("Published draw {$draw->id} (competition {$draw->competition_id}).");
                $done++;
            } catch (Throwable $e) {
                Log::error('draws:auto-reveal could not publish a draw', ['draw' => $draw->id, 'error' => $e->getMessage()]);
            }
        }

        foreach (Draw::query()->where('status', 'published')->where($onDrand)->whereNotNull('winning_ticket_id')->get() as $draw) {
            $winner = $draws->unrevealedRedraw($draw);
            if (! $winner || ! $winner->drawn_at || $winner->drawn_at->gt($before)) {
                continue;
            }
            if ($draws->announce($winner)) {
                Log::info('draws:auto-reveal revealed a redraw winner nobody revealed', ['draw' => $draw->id, 'competition' => $draw->competition_id, 'winner' => $winner->id, 'redraw' => $winner->redraw_number]);
                $this->line("Revealed redraw {$winner->redraw_number} winner of draw {$draw->id}.");
                $done++;
            }
        }

        $this->info($done ? "Auto-revealed {$done}." : 'Nothing to reveal.');

        return self::SUCCESS;
    }
}
