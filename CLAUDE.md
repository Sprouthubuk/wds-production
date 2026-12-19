# Working on this repository

## Branch → PR → green → squash-merge

`main` is protected: every change goes through a pull request, and three checks must pass on a branch that
is up to date with `main`: **API (PHP 8.5): SQLite**, **API (PHP 8.5, MySQL 8.4)** and **Website build**.
Repository admins can bypass this in an emergency; don't, unless the owner says so.

1. Branch from an up-to-date `main` (`git switch main && git pull && git switch -c <short-topic>`). Never commit to `main`.
2. Commit in small, logical steps. Run `php artisan test` locally (and `cd web && npm run build` for website changes).
3. Push and open a PR to `main` (`gh pr create --draft` while work is in progress). Stacked work targets the parent PR's branch.
4. Wait for all three checks to be green. If `main` moved, update the branch (`git merge main` or rebase) and let CI run again.
5. When it's green and reviewed, **squash-merge** (`gh pr merge <n> --squash --delete-branch`), only when the owner asks.
   Don't merge drafts. Don't skip or weaken checks to make them pass.
6. Deploy follows `main` on Forge. Never deploy by pushing anywhere else.

## Things that must never happen

- No secrets in git, chat, PRs or logs: `.env`, `auth.json`, `VERITY_SEED_KEY`, `VERITY_OWNER_PEPPER`, tokens.
- Never edit `vendor/sprouthub/verity-engine`: its fingerprints must match the reviewed release (`verity:check`).
- Never write to `verity_*` tables directly, and never copy a database between staging and production.
- Migrations are additive. A draw's result is only changed through Verity (forfeit / redraw), never by hand.
- Files are UTF-8 with LF line endings (`.gitattributes`, `.editorconfig`). On Windows PowerShell 5.1, never rewrite a file
  with `Get-Content`/`Set-Content` without `-Encoding utf8`: it reads UTF-8 as ANSI and saves mojibake (`Â·`).
- On this Windows machine, only stop processes you started, by the PID you recorded when starting them (e.g. Stop-Process -Id <pid>). Never stop processes by name pattern or wildcard, and never touch system processes.

## Business rules

- **Free postal entry is the free route, as prominent as paid entry; no skill question** (Meta RMG, Dec 2026; this
  replaces the Nov 2026 skill question rule). Every paid competition has free postal entry, shown as prominently as
  online entry (equal-size tabs on the competition page, a button by every "Enter now"). The skill question is
  switched off by `config('raffle.skill_question')` (false), not deleted: nobody is asked, checkout checks nothing and
  publishing doesn't need one. Never delete or rewrite what it stored (`competitions.skill_question`,
  `order_lines.skill_answer`); the draw never reads either. A maximum per person counts paid and postal entries
  together; there is no separate limit on free entries.
- **Free postal entry has the same deadline as paid entry** (Meta RMG parity, Dec 2026; this replaces the earlier
  48-hour rule): postal entries must be **received by `closes_at`** (`Competition::postalClosesAt()`). An admin can
  set an earlier `postal_closes_at` per competition, but the default is the close; later envelopes are rejected:
  "Received after the competition closed". A published competition's postal deadline only moves later, to the close,
  through `competitions:amend-postal-close` (on the audit chain).

- **Nobody hears of a draw win before the reveal** (Dec 2026). Verity draws about a minute after the drand round and
  `DrawService::sync` mirrors the winner at once, but a win is only shown or emailed once `winners.announced_at` is set,
  by `DrawService::announce` (once, guarded): at **Publish result**, **Send winner email now**, **Reveal redraw winner**
  (a redraw on an already-published draw) or `draws:auto-reveal` (drand draws only, after
  `raffle.draws.auto_reveal_after_hours`, default 3; never external or physical). The account badge, the Live draws
  list, the winners list and `WinnerNotified` all key off it; "Show on site" is refused until then.

## Where things are

- `VERITY.md`: how WDS uses the Verity draw engine. `forge/README.md`: servers, deploy, go-live, staging.
- Tests: `php artisan test` (SQLite); CI also runs the whole suite on MySQL 8.4 as a non-root user.
