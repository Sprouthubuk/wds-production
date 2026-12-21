<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Services\EntrantReport;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Admin → Entrants (admin only: personal data). Who has entered what, one row per person (normalised
 * email), active tickets only. Read only. No card or payment details, no ID verification files.
 */
class EntrantController extends Controller
{
    public function __construct(private EntrantReport $report) {}

    public function index(Request $request)
    {
        $f = $this->filters($request);
        $page = $this->report->query($f)->paginate(EntrantReport::PER_PAGE, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        return response()->json([
            'summary' => $this->report->summary(),
            'competitions' => $this->report->competitions(),
            'data' => $this->report->hydrate(collect($page->items()), $f),
            'meta' => ['total' => $page->total(), 'perPage' => $page->perPage(), 'currentPage' => $page->currentPage(), 'lastPage' => max(1, $page->lastPage())],
        ])->header('Cache-Control', 'no-store, private');
    }

    /** Exactly what the current filters show (every page), one online/postal column pair per competition. */
    public function export(Request $request)
    {
        $f = $this->filters($request);
        $comps = $this->report->competitions();
        $rows = [];
        foreach ($this->report->query($f)->get()->chunk(500) as $chunk) {
            array_push($rows, ...$this->report->hydrate($chunk->values(), $f));
        }
        Log::info('Admin Entrants CSV downloaded', [
            'admin_id' => $request->user()->id, 'at' => now()->toIso8601String(), 'filters' => $f, 'rows' => count($rows),
        ]);

        $head = ['Name', 'Email', 'Phone', 'Account', 'Marketing consent', 'Total tickets', 'Total spent (GBP)', 'First entry (UK)', 'Last entry (UK)'];
        foreach ($comps as $c) {
            array_push($head, "{$c['title']} online", "{$c['title']} postal");
            if ($c['event'] > 0) {
                $head[] = "{$c['title']} event";
            }
        }
        $uk = fn (string $iso) => Carbon::parse($iso)->timezone('Europe/London')->format('Y-m-d H:i');
        $name = 'wds-entrants-'.now('Europe/London')->toDateString().'.csv';

        return response()->streamDownload(function () use ($head, $rows, $comps, $uk) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM so Excel shows £ and accents
            fputcsv($out, $head, escape: '');
            foreach ($rows as $r) {
                $line = [$r['name'], $r['email'], $r['phone'], $r['hasAccount'] ? 'yes' : 'no', $r['marketing'] ? 'yes' : 'no',
                    $r['tickets'], number_format((float) $r['spent'], 2, '.', ''), $uk($r['firstAt']), $uk($r['lastAt'])];
                foreach ($comps as $c) {
                    $n = $r['competitions'][$c['id']] ?? null;   // blank if they didn't enter it
                    array_push($line, $n ? $n['online'] : '', $n ? $n['postal'] : '');
                    if ($c['event'] > 0) {
                        $line[] = $n ? $n['event'] : '';
                    }
                }
                fputcsv($out, array_map([ReportController::class, 'cell'], $line), escape: '');
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    private function filters(Request $request): array
    {
        $d = $request->validate([
            'competitions' => ['sometimes', 'array', 'max:100'],
            'competitions.*' => ['integer'],
            'match' => ['sometimes', 'in:any,all'],
            'route' => ['sometimes', 'array'],
            'route.*' => ['in:online,postal,free,event'],
            'has' => ['sometimes', 'nullable', 'integer'],
            'not' => ['sometimes', 'nullable', 'integer'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'from' => ['sometimes', 'nullable', 'date'],
            'to' => ['sometimes', 'nullable', 'date'],
            'segment' => ['sometimes', 'nullable', 'in:'.implode(',', array_keys(EntrantReport::SEGMENTS))],
        ]);

        return array_filter($d + [
            'sort' => is_string($s = $request->query('sort')) && isset(EntrantReport::SORTS[$s]) ? $s : null,
            'dir' => in_array($request->query('dir'), ['asc', 'desc'], true) ? $request->query('dir') : null,
        ], fn ($v) => $v !== null && $v !== '' && $v !== []);
    }
}
