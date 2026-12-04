<?php

namespace App\Http\Controllers;

use App\Models\AdSource;
use App\Models\Business;
use App\Models\Project;
use App\Models\Setting;
use App\Models\Template;
use App\Support\AppSettings;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Message templates (WhatsApp + SMS) and the settings shown on the same page. */
class TemplateController extends Controller
{
    public function page(): Response
    {
        return Inertia::render('Templates/Index', [
            'templates' => $this->all(),
            'projects' => Project::orderBy('name')->get(['id', 'name', 'active']),
            'categories' => config('crm.categories'),
            'adSources' => AdSource::orderByRaw('project_id is not null')->orderByDesc('id')->limit(100)->get(['id', 'source_id', 'source_type', 'headline', 'source_url', 'project_id', 'category']),
            'settings' => AppSettings::all(),
            'minDelayRange' => AppSettings::MIN_DELAY_RANGE,
            // A real saved business makes the preview more convincing.
            'sample' => Business::orderByDesc('id')->first(['name', 'phone', 'address', 'business_type', 'district', 'thana', 'map_url']),
        ]);
    }

    /** Used by the collector and CRM pages to pick up edits made here. */
    public function index(Request $request): JsonResponse
    {
        return response()->json(['templates' => $this->all(), 'lastUsedId' => AppSettings::lastTemplateId($request->user()->id), 'settings' => AppSettings::all()]);
    }

    public function store(Request $request): JsonResponse
    {
        $t = Template::create($this->validated($request));
        Audit::log('template.create', ['template', $t->id], ['title' => $t->title]);

        return response()->json(['ok' => true, 'id' => $t->id]);
    }

    public function update(Request $request, Template $template): JsonResponse
    {
        $template->update($this->validated($request));
        Audit::log('template.update', ['template', $template->id], ['title' => $template->title]);

        return response()->json(['ok' => true]);
    }

    public function destroy(Template $template): JsonResponse
    {
        $template->delete();
        Audit::log('template.delete', ['template', $template->id], ['title' => $template->title]);

        return response()->json(['ok' => true]);
    }

    /** Remembers the template this user sent with, so it stays selected next time. */
    public function lastUsed(Request $request): JsonResponse
    {
        Setting::put("lastTemplate:{$request->user()->id}", (string) ($request->integer('id') ?: ''));

        return response()->json(['ok' => true]);
    }

    private function validated(Request $request): array
    {
        $d = $request->validate(['title' => ['required', 'string', 'max:100'], 'body' => ['required', 'string', 'max:2000'],
            'category' => ['nullable', 'string', \Illuminate\Validation\Rule::in(array_keys(config('crm.categories')))],
            'project_id' => ['nullable', 'integer', 'exists:projects,id']],
            ['title.required' => 'Title and message are required.', 'body.required' => 'Title and message are required.']);

        return ['title' => trim($d['title']), 'body' => trim($d['body']), 'category' => $d['category'] ?? null, 'project_id' => $d['project_id'] ?? null];
    }

    private function all()
    {
        return Template::orderByRaw('lower(title)')->get(['id', 'title', 'body', 'category', 'project_id']);
    }
}
