<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Draw;
use App\Models\Winner;
use App\Services\DrawService;
use App\Services\Draws\VerityDrawEngine;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WinnerController extends Controller
{
    public function index()
    {
        return Winner::with('competition:id,title', 'user:id,email,phone', 'draw:id,status')->latest()->get()->map(fn (Winner $w) => $w->toArray() + [
            'forfeit_label' => Winner::forfeitLabel($w->forfeit_category),
            'can_forfeit' => $w->verity_winner_id !== null && ! $w->isForfeited(),
            'claim_by' => $w->claimBy()?->toIso8601String(),
            'contact_overdue' => $w->contactOverdue(),
        ]);
    }

    /**
     * Forfeit a drawn winner through Verity: permanent and on the public audit chain. With redraw (the
     * default) the replacement is committed to a future drand round now and drawn automatically once
     * it's out (protocol R2); without, the prize is unawarded.
     */
    public function forfeit(Request $request, Winner $winner, VerityDrawEngine $verity)
    {
        $d = $request->validate([
            'reason' => ['required', Rule::in(array_keys(config('raffle.draws.forfeit_reasons')))],
            'note' => ['nullable', 'string', 'max:500'],
            'redraw' => ['required', 'boolean'],
            // The admin has read that this is permanent and public.
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Confirm that the forfeit is permanent and public.']);

        $redraw = $verity->forfeit($winner, $d['reason'], $d['note'] ?? null, (bool) $d['redraw'], $request->user());

        return response()->json(['message' => match (true) {
            $redraw !== null => "Forfeited. Redraw {$redraw->number} is committed to drand round ".number_format((int) $redraw->beacon_round)
                .' and runs automatically once that round is out (about a minute).',
            (bool) $d['redraw'] => 'Forfeited. No redraw was possible (the redraw limit is reached, or every entry has won), so the prize is unawarded.',
            default => 'Forfeited. The prize is unawarded (no redraw).',
        }]);
    }

    public function store(Request $request)
    {
        // Added by hand (a past winner): already dealt with, so no contact reminder.
        $winner = Winner::create($this->validated($request) + ['contacted_at' => now()]);

        return response()->json($winner, 201);
    }

    public function update(Request $request, Winner $winner)
    {
        $data = $this->validated($request, true);
        if ($winner->isForfeited()) {
            // A forfeited winner's claim is closed: its ID check and handover stay as they were.
            foreach (['verification' => 'ID check', 'handover' => 'handover'] as $col => $label) {
                if (array_key_exists($col, $data) && $data[$col] !== $winner->{$col}) {
                    abort(422, "This winner was forfeited, so the {$label} status is locked.");
                }
                unset($data[$col]);
            }
            if (! empty($data['show_on_site'])) {
                abort(422, 'A forfeited winner cannot be shown on the site as a winner.');
            }
        }
        if (! empty($data['show_on_site']) && ! $winner->show_on_site && ! $winner->isAnnounced()) {
            abort(422, "This winner hasn't been announced yet. Publish the result (or send the winner email, or reveal the redraw) before showing them on the site.");
        }
        if (isset($data['handover']) && $data['handover'] !== 'not_started' && ! $winner->contacted_at) {
            $data['contacted_at'] = now();
        }
        $winner->update($data);

        return response()->json($winner);
    }

    /**
     * "Send winner email now": the team has phoned the winner but the live is late. Emails the winner and
     * shows the win in their account; the public result still waits for "Publish result".
     */
    public function announce(Winner $winner, DrawService $draws)
    {
        $draw = $winner->draw_id ? Draw::find($winner->draw_id) : null;
        abort_if($winner->isForfeited(), 422, 'This winner was forfeited.');
        abort_if($winner->announced_at !== null, 422, 'The winner email has already been sent.');
        abort_if(! $draw || $winner->ticket_id !== $draw->winning_ticket_id, 422, 'Only the current winner of a draw can be sent the winner email.');
        abort_if($draw->status === 'published', 422, 'This result is already published: use "Reveal redraw winner" on the Draws page.');
        abort_unless($draw->status === 'drawn', 422, 'The draw hasn\'t run yet.');
        abort_unless($draws->announce($winner), 422, 'The winner email has already been sent.');

        return response()->json(['message' => 'Winner email sent. The result stays off the site until you publish it.']);
    }

    /** "Winner contacted": records when, so the 48-hour reminder stops. */
    public function contacted(Winner $winner)
    {
        $winner->update(['contacted_at' => $winner->contacted_at ?? now(), 'handover' => $winner->handover === 'not_started' ? 'contacted' : $winner->handover]);

        return response()->json($winner);
    }

    public function uploadImage(Request $request, Winner $winner)
    {
        $request->validate(['image' => ['required', 'image', 'max:8192']]);
        $winner->update(['image' => asset('storage/'.\App\Support\UploadedPhoto::store($request->file('image'), 'winners'))]);

        return response()->json($winner);
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $s = $partial ? 'sometimes' : 'required';
        $d = $request->validate([
            'displayName' => [$s, 'string', 'max:80'],
            'prize' => [$s, 'string', 'max:160'],
            'image' => ['nullable', 'string'],
            'verification' => ['sometimes', Rule::in(['awaiting_id', 'to_review', 'approved', 'denied'])],
            'handover' => ['sometimes', Rule::in(['not_started', 'contacted', 'booked', 'delivered'])],
            'showOnSite' => ['sometimes', 'boolean'],
            'drawnAt' => ['nullable', 'date'],
        ]);
        $map = ['displayName' => 'display_name', 'prize' => 'prize', 'image' => 'image', 'verification' => 'verification', 'handover' => 'handover', 'showOnSite' => 'show_on_site', 'drawnAt' => 'drawn_at'];

        return collect($map)->filter(fn ($col, $in) => array_key_exists($in, $d))->mapWithKeys(fn ($col, $in) => [$col => $d[$in]])->all();
    }
}
