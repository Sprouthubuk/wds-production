<?php

namespace App\Services;

use App\Models\Competition;
use App\Models\Draw;
use App\Models\Ticket;
use App\Models\Winner;

/**
 * What the public may see of a draw's result: nothing until WDS publishes it, then the draw and its verify
 * page, and the current winner ("First I." and the ticket) only once announced (DrawService::announce).
 * Read only. Used by the Live draws list (GET /draws) and a finished competition's page (CompetitionResource).
 */
final class PublicResult
{
    /** A closed or drawn competition's published result, or null (still to be drawn, or not published yet). */
    public static function forCompetition(Competition $c): ?array
    {
        if (! in_array($c->status, ['closed', 'drawn'], true)) {
            return null;
        }
        $d = Draw::query()->where('competition_id', $c->id)->where('status', 'published')->latest('drawn_at')->latest('id')->first();
        if (! $d) {
            return null;
        }
        $w = self::announcedWinner($d);

        return [
            'drawId' => $d->id,
            'drawnAt' => $d->drawn_at?->toIso8601String(),
            'publishedAt' => $d->published_at?->toIso8601String(),
            'winner' => $w?->display_name,
            'ticket' => $w ? Ticket::query()->find($d->winning_ticket_id)?->display($c->total_tickets) : null,
            'livestreamUrl' => $d->livestream_url,
            'verifyUrl' => config('raffle.draws.verify_page').'/'.$d->id,
            'note' => $w ? null : self::note($d),
        ];
    }

    /** The current winner, once announced: a redraw's winner is held until "Reveal redraw winner". */
    public static function announcedWinner(Draw $draw): ?Winner
    {
        return $draw->winning_ticket_id
            ? Winner::where('draw_id', $draw->id)->where('ticket_id', $draw->winning_ticket_id)->whereNull('forfeited_at')->whereNotNull('announced_at')->first()
            : null;
    }

    /**
     * No current winner: the winner was forfeited and a redraw is waiting (for its drand round, or to be
     * revealed), or no redraw was possible and the prize went unawarded.
     */
    public static function note(Draw $draw): string
    {
        return $draw->winning_ticket_id || self::redrawPending($draw) ? 'Redraw pending' : 'Prize unawarded';
    }

    private static function redrawPending(Draw $draw): bool
    {
        $vcId = \Sprouthub\Verity\Models\Competition::where('ref', $draw->verity_ref)->value('id');

        return $vcId && \Sprouthub\Verity\Models\Redraw::where('competition_id', $vcId)->where('status', 'scheduled')->exists();
    }
}
