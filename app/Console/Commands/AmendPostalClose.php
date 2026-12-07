<?php

namespace App\Console\Commands;

use App\Exceptions\EntryException;
use App\Models\Competition;
use App\Models\User;
use App\Services\PostalCloseAmendments;
use App\Services\PreOpeningAmendments;
use Illuminate\Console\Command;

/**
 * Moves a published competition's postal deadline later, to its close (the same deadline as online entries).
 * A dry run unless --apply. See App\Services\PostalCloseAmendments for the rules and how it's recorded.
 */
class AmendPostalClose extends Command
{
    protected $signature = 'competitions:amend-postal-close
        {slug : The competition}
        {--reason= : Why. Public and permanent: it goes on the draw\'s audit record}
        {--by= : The email of the admin making the change}
        {--apply : Write the change (without it, only show what would happen)}';

    protected $description = 'Move a competition\'s postal deadline later, to its close, on the public audit record (dry run unless --apply)';

    public function handle(PostalCloseAmendments $amendments): int
    {
        $apply = (bool) $this->option('apply');
        $c = Competition::where('slug', (string) $this->argument('slug'))->first();
        if (! $c) {
            return $this->refuse(["No competition has the slug {$this->argument('slug')}."]);
        }
        $by = User::where('email', mb_strtolower(trim((string) $this->option('by'))))->first();

        $problems = [...$amendments->problems($c), ...$amendments->systemProblems()];
        $reason = '';
        try {
            $reason = PreOpeningAmendments::cleanReason((string) $this->option('reason'));
        } catch (EntryException $e) {
            $problems[] = $e->getMessage();
        }
        if (! $by || ! $by->isAdmin() || $by->suspended_at || $by->closed_at) {
            $problems[] = 'Say who is making the change: --by= an active admin account\'s email.';
        }

        $uk = fn ($at) => $at ? Competition::ukDeadline($at).' (UK time)' : 'not set';
        $this->line($apply ? 'Applying:' : 'Dry run (nothing is written; add --apply to write):');
        $this->line("  Competition: {$c->title} (".($c->verity_ref ?? 'not published')."), {$c->status}, {$c->tickets_allocated} tickets allocated");
        $this->line('  Closes: '.$uk($c->closes_at));
        $this->line('  Postal deadline: '.$uk($c->postalClosesAt()).' → '.$uk($c->closes_at).' (the close)');
        $this->line("  Reason (public): {$reason}");
        if ($problems || ! $by) {
            return $this->refuse($problems);
        }
        $this->line("  By: {$by->email} (on the public audit record as admin:{$by->id})");
        $this->line('  Witness email recipients: '.count((array) config('verity.anchor_recipients')));

        if (! $apply) {
            $this->info('Allowed. Nothing written.');

            return self::SUCCESS;
        }

        try {
            $event = $amendments->apply($c, $reason, $by);
        } catch (EntryException $e) {
            return $this->refuse([$e->getMessage()]);
        }
        $c->refresh();
        $this->info('Done: postal entries now close with the competition, '.$uk($c->postalClosesAt()).". Audit record #{$event->seq}, hash {$event->hash}");

        $mailed = $amendments->emailWitnesses($event, $c);
        if ($mailed) {
            $this->info('Witness email sent.');
        } else {
            $this->error('The change is saved, but the witness email could not be sent. Forward this to the anchor recipients:');
            $this->line(PostalCloseAmendments::witnessText($event, $c));
        }
        $anchored = $this->call('verity:anchor') === self::SUCCESS;
        if (! $anchored) {
            $this->error('The change is saved, but the anchor failed. Run verity:anchor again.');
        }

        return $mailed && $anchored ? self::SUCCESS : self::FAILURE;
    }

    /** @param  list<string>  $problems */
    private function refuse(array $problems): int
    {
        foreach ($problems as $p) {
            $this->error("  Refused: {$p}");
        }
        $this->line('Nothing written.');

        return self::FAILURE;
    }
}
