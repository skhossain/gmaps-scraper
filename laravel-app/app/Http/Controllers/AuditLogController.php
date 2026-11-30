<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The activity log page (permission logs.view). Newest first, 100 rows at a time ("load more" by id). */
class AuditLogController extends Controller
{
    private const PAGE = 100;

    public function index(Request $request): Response|JsonResponse
    {
        $filters = [
            'user' => $request->integer('user') ?: null,
            'action' => preg_replace('/[^a-z_.]/', '', (string) $request->query('action', '')),
            'target' => trim((string) $request->query('target', '')),
            'from' => $this->date($request->query('from')),
            'to' => $this->date($request->query('to')),
        ];
        $rows = $this->query($filters, $request->integer('before') ?: null);

        // "Load more" fetches the next page as JSON.
        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['rows' => $rows]);
        }

        return Inertia::render('Logs/Index', [
            'rows' => $rows,
            'filters' => $filters,
            'users' => User::orderBy('username')->get(['id', 'username']),
            'pageSize' => self::PAGE,
        ]);
    }

    private function query(array $f, ?int $before)
    {
        $tz = config('app.display_timezone');
        $q = AuditLog::query()->orderByDesc('id')->limit(self::PAGE);
        if ($f['user']) {
            $q->where('user_id', $f['user']);
        }
        if ($f['action']) {
            // "call" matches call.start, call.answer, ...; "call.answer" matches only itself
            str_contains($f['action'], '.') ? $q->where('action', $f['action']) : $q->where('action', 'like', $f['action'].'.%');
        }
        if ($f['target']) {
            // A Bangladeshi mobile typed as 017... is stored as 88017...
            $t = preg_match('/^\+?0?1\d{9}$/', $f['target']) ? '880'.substr(preg_replace('/\D/', '', $f['target']), -10) : ltrim($f['target'], '+');
            $q->where('target_id', $t);
        }
        // Dates are days in the office's time zone, "to" inclusive.
        if ($f['from']) {
            $q->where('created_at', '>=', CarbonImmutable::parse($f['from'], $tz)->startOfDay()->utc());
        }
        if ($f['to']) {
            $q->where('created_at', '<', CarbonImmutable::parse($f['to'], $tz)->addDay()->startOfDay()->utc());
        }
        if ($before) {
            $q->where('id', '<', $before);
        }

        return $q->get();
    }

    private function date($v): ?string
    {
        return is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) ? $v : null;
    }
}
