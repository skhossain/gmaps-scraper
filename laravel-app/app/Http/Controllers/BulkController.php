<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessBulkRun;
use App\Models\Business;
use App\Models\BulkRun;
use App\Models\Template;
use App\Services\WhatsApp\MetaTemplates;
use App\Services\WhatsApp\WhatsAppClient;
use App\Support\AppSettings;
use App\Support\Audit;
use App\Support\BusinessFilters;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** Bulk WhatsApp through the Cloud API (permission bulk.send), plus Meta template submission. */
class BulkController extends Controller
{
    public function page(WhatsAppClient $wa): Response
    {
        return Inertia::render('Bulk/Index', [
            'configured' => $wa->configured(),
            'max' => config('whatsapp.bulk.max_recipients'),
            'placeholders' => array_keys(MetaTemplates::SAMPLE),
            'types' => BusinessFilters::types(),
            'templates' => Template::orderByRaw('lower(title)')->get(['id', 'title', 'body']),
        ]);
    }

    /** Filters for bulk: always active businesses that are not marked "no WhatsApp". */
    private function filters(Request $request): array
    {
        return ['status' => 'active', 'wa' => 'yes', 'unsent' => $request->boolean('skipSent')]
            + BusinessFilters::fromArray((array) $request->input('filters', []));
    }

    public function preview(Request $request): JsonResponse
    {
        $q = BusinessFilters::apply(Business::query(), $this->filters($request));
        $total = (clone $q)->count();

        return response()->json([
            'total' => $total,
            'willSend' => min($total, config('whatsapp.bulk.max_recipients')),
            'sample' => $q->orderByDesc('id')->limit(5)->get(['id', 'name', 'phone']),
        ]);
    }

    public function start(Request $request, WhatsAppClient $wa): JsonResponse
    {
        if (! $wa->configured()) {
            throw ValidationException::withMessages(['mode' => 'WhatsApp API is not configured (set WHATSAPP_TOKEN and WHATSAPP_PHONE_NUMBER_ID).']);
        }
        $max = config('whatsapp.bulk.max_recipients');
        $data = $request->validate([
            'mode' => ['required', Rule::in(['text', 'template'])],
            'text' => ['required_if:mode,text', 'nullable', 'string', 'max:4000'],
            'template.name' => ['required_if:mode,template', 'nullable', 'regex:/^[a-z0-9_]{1,512}$/'],
            'template.language' => ['required_if:mode,template', 'nullable', 'regex:/^[a-zA-Z_]{2,10}$/'],
            'template.params' => ['array', 'max:10'],
            'template.params.*' => [Rule::in(array_keys(MetaTemplates::SAMPLE))],
            'limit' => ['nullable', 'integer', 'min:1'],
            'delayMs' => ['nullable', 'integer'],
            'skipSent' => ['boolean'],
        ], ['template.params.*.in' => 'Unknown template field. Use: '.implode(', ', array_keys(MetaTemplates::SAMPLE)).'.']);
        if (BulkRun::whereIn('status', BulkRun::ACTIVE)->exists()) {
            throw ValidationException::withMessages(['mode' => 'A bulk send is already running.']);
        }
        $limit = min($max, max(1, (int) ($data['limit'] ?? $max)));
        $ids = BusinessFilters::apply(Business::query(), $this->filters($request))->orderByDesc('id')->limit($limit)->pluck('id')->all();
        if (! $ids) {
            throw ValidationException::withMessages(['filters' => 'No businesses match these filters.']);
        }
        $s = AppSettings::all();
        try {
            $run = DB::transaction(fn () => BulkRun::create([
                'user_id' => $request->user()->id,
                'mode' => $data['mode'],
                'text' => $data['mode'] === 'text' ? trim($data['text']) : null,
                'template' => $data['mode'] === 'template' ? ['name' => $data['template']['name'], 'language' => $data['template']['language'], 'params' => array_values($data['template']['params'] ?? [])] : null,
                'filters' => $this->filters($request),
                'skip_sent' => $request->boolean('skipSent'),
                'delay_ms' => min(10000, max(300, (int) ($data['delayMs'] ?? 1500))),
                'settings' => ['company' => $s['company'], 'contact' => $s['contact']],
                'recipient_ids' => $ids,
                'total' => count($ids),
            ]));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['mode' => 'A bulk send is already running.']);
        }
        ProcessBulkRun::dispatch($run->id);
        Audit::log('bulk.start', ['bulk_run', $run->id], ['total' => $run->total, 'mode' => $run->mode, 'template' => $run->template['name'] ?? null,
            'text' => mb_substr((string) $run->text, 0, 300), 'filters' => $run->filters]);

        return response()->json(['ok' => true, 'total' => $run->total]);
    }

    public function status(): JsonResponse
    {
        $run = BulkRun::whereIn('status', BulkRun::ACTIVE)->first() ?? BulkRun::latest('id')->first();

        return response()->json(['run' => $run?->makeHidden(['recipient_ids', 'settings'])]);
    }

    public function stop(): JsonResponse
    {
        $run = BulkRun::whereIn('status', BulkRun::ACTIVE)->first();
        if ($run) {
            $run->update(['stop_requested' => true]);
            Audit::log('bulk.stop', ['bulk_run', $run->id]);
        }

        return response()->json(['ok' => true]);
    }

    public function metaTemplates(MetaTemplates $meta): JsonResponse
    {
        return response()->json(['templates' => $meta->list()]);
    }

    /** Submits one of our templates to Meta for approval ({name} -> {{1}}). */
    public function submitMeta(Request $request, Template $template, MetaTemplates $meta): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'regex:/^[a-z0-9_]{1,512}$/'],
            'language' => ['required', 'regex:/^[a-zA-Z_]{2,10}$/'],
            'category' => ['required', Rule::in(['MARKETING', 'UTILITY'])],
        ], ['name.regex' => 'Name: only lowercase letters, numbers and underscores (e.g. shop_offer_1).']);
        $r = $meta->submit($data['name'], $data['language'], $data['category'], $template->body);
        Audit::log('template.submit_meta', ['template', $template->id], $data + ['status' => $r['status']]);

        return response()->json(['ok' => true, 'status' => $r['status']]);
    }
}
