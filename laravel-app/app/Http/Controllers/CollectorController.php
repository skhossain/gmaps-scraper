<?php

namespace App\Http\Controllers;

use App\Models\ScrapeLog;
use App\Models\ScrapeRun;
use App\Models\Template;
use App\Support\AppSettings;
use App\Support\Audit;
use App\Support\BusinessFilters;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The collector page. Starting a search only queues a run in the database; the Node worker
 * (collector-worker/worker.js) runs it and writes progress and log lines back, which the page polls.
 */
class CollectorController extends Controller
{
    private const WORKER_STALE_SECONDS = 90; // no heartbeat for this long = worker is not running

    public function page(Request $request): Response
    {
        return Inertia::render('Collector/Index', [
            'settings' => AppSettings::all(),
            'types' => BusinessFilters::types(),
            'templates' => Template::orderByRaw('lower(title)')->get(['id', 'title', 'body']),
            'lastTemplateId' => AppSettings::lastTemplateId($request->user()->id),
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        $min = AppSettings::minDelay();
        $data = $request->validate([
            'businessType' => ['required', 'string', 'max:100'],
            'delay' => ['nullable', 'integer'],
            'maxResults' => ['nullable', 'integer'],
            'jobs' => ['required', 'array', 'min:1', 'max:500'],
            'jobs.*.district' => ['required', 'string', 'max:60'],
            'jobs.*.thana' => ['nullable', 'string', 'max:80'],
        ], ['jobs.required' => 'Select at least one district.', 'jobs.min' => 'Select at least one district.', 'jobs.max' => 'Too many locations selected (max 500).']);

        $jobs = collect($data['jobs'])->map(fn ($j) => ['district' => trim($j['district']), 'thana' => trim($j['thana'] ?? '')])
            ->unique(fn ($j) => $j['district'].'|'.$j['thana'])->values()->all();
        $busy = fn () => ValidationException::withMessages(['businessType' => 'A collector run is already queued or running.']);
        if (ScrapeRun::whereIn('status', ScrapeRun::ACTIVE)->exists()) {
            throw $busy();
        }
        try {
            // Own transaction (a savepoint when nested), so a lost race on the one-active-run index rolls back cleanly.
            $run = DB::transaction(fn () => ScrapeRun::create([
                'user_id' => $request->user()->id,
                'business_type' => trim($data['businessType']),
                'delay' => max($min, (int) ($data['delay'] ?? $min)), // never below the configured minimum
                'max_results' => min(200, max(1, (int) ($data['maxResults'] ?? 20))),
                'jobs' => $jobs,
                'progress' => ['current' => 0, 'total' => 0, 'saved' => 0, 'skipped' => 0, 'duplicates' => 0],
                'totals' => ['saved' => 0, 'skipped' => 0, 'duplicates' => 0],
            ]));
        } catch (UniqueConstraintViolationException) {
            throw $busy();
        }
        Audit::log('scrape.start', ['scrape_run', $run->id], [
            'businessType' => $run->business_type, 'delay' => $run->delay, 'maxResults' => $run->max_results,
            'locations' => count($jobs), 'sample' => array_slice($jobs, 0, 10),
        ]);

        return response()->json(['ok' => true, 'id' => $run->id, 'queued' => count($jobs)]);
    }

    public function stop(): JsonResponse
    {
        $run = ScrapeRun::whereIn('status', ScrapeRun::ACTIVE)->first();
        if ($run) {
            if ($run->status === 'queued') {
                // Not picked up yet: cancel straight away.
                $run->update(['status' => 'stopped', 'finished_at' => now(), 'stop_requested' => true]);
                ScrapeLog::create(['scrape_run_id' => $run->id, 'level' => 'warn', 'message' => 'Cancelled before it started.']);
            } else {
                $run->update(['stop_requested' => true]);
                ScrapeLog::create(['scrape_run_id' => $run->id, 'level' => 'warn', 'message' => 'Stop requested. Finishing the current listing and cancelling the rest of the queue...']);
            }
            Audit::log('scrape.stop', ['scrape_run', $run->id]);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * The active run (or the last one), plus log lines newer than ?after=<log id>.
     * ?run=<id> keeps following a run the page already shows, so its final state is not missed.
     */
    public function status(Request $request): JsonResponse
    {
        $run = ScrapeRun::whereIn('status', ScrapeRun::ACTIVE)->first()
            ?? ($request->integer('run') ? ScrapeRun::find($request->integer('run')) : null)
            ?? ScrapeRun::latest('id')->first();
        if (! $run) {
            return response()->json(['run' => null, 'logs' => [], 'worker' => $this->workerState(null)]);
        }
        $after = $request->integer('after');
        $cols = ['id', 'level', 'message', 'created_at'];
        $logs = $after
            ? $run->logs()->where('id', '>', $after)->orderBy('id')->limit(500)->get($cols)  // new lines since the last poll
            : $run->logs()->orderByDesc('id')->limit(300)->get($cols)->reverse()->values();  // first load: the latest 300

        return response()->json([
            'run' => $run->only(['id', 'business_type', 'delay', 'max_results', 'jobs', 'status', 'current_job', 'progress', 'totals', 'stop_requested', 'error', 'created_at', 'started_at', 'finished_at']),
            'logs' => $logs,
            'worker' => $this->workerState($run),
        ]);
    }

    /** "ok", "waiting" (queued, not picked up yet) or "offline" (no heartbeat), so the page can warn. */
    private function workerState(?ScrapeRun $run): string
    {
        if (! $run || ! $run->isActive()) {
            return 'ok';
        }
        $since = $run->status === 'queued' ? $run->created_at : ($run->heartbeat_at ?? $run->started_at);

        return $since && $since->diffInSeconds(now()) > self::WORKER_STALE_SECONDS ? 'offline'
            : ($run->status === 'queued' ? 'waiting' : 'ok');
    }
}
