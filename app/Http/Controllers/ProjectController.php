<?php

namespace App\Http\Controllers;

use App\Models\AdSource;
use App\Models\Project;
use App\Models\WaConversation;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Projects (the businesses this CRM serves) and the mapping of Click-to-WhatsApp ads to a project + category. */
class ProjectController extends Controller
{
    /** For pickers and filters in the inbox. */
    public function index(): JsonResponse
    {
        return response()->json(['projects' => Project::orderBy('name')->get(['id', 'name', 'active']), 'categories' => config('crm.categories'), 'sources' => config('crm.sources'), 'statuses' => config('crm.statuses'),
            'ads' => AdSource::orderByDesc('id')->limit(100)->get(['id', 'source_id', 'headline'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:100', 'unique:projects,name']]);
        $p = Project::create(['name' => trim($d['name'])]);
        Audit::log('project.create', ['project', $p->id], ['name' => $p->name]);

        return response()->json(['ok' => true, 'project' => $p]);
    }

    public function update(Request $request, Project $project): JsonResponse
    {
        $d = $request->validate(['name' => ['required', 'string', 'max:100', Rule::unique('projects', 'name')->ignore($project->id)], 'active' => ['boolean']]);
        $project->update(['name' => trim($d['name']), 'active' => $d['active'] ?? $project->active]);
        Audit::log('project.update', ['project', $project->id], ['name' => $project->name]);

        return response()->json(['ok' => true]);
    }

    public function destroy(Project $project): JsonResponse
    {
        $project->delete(); // conversations / templates / ads keep existing, just without a project
        Audit::log('project.delete', ['project', $project->id], ['name' => $project->name]);

        return response()->json(['ok' => true]);
    }

    /** Maps an ad to a project + category, and files the customers who already came through that ad. */
    public function mapAd(Request $request, AdSource $adSource): JsonResponse
    {
        $d = $request->validate(['project_id' => ['nullable', 'integer', 'exists:projects,id'], 'category' => ['nullable', 'string', Rule::in(array_keys(config('crm.categories')))]]);
        $adSource->update(['project_id' => $d['project_id'] ?? null, 'category' => $d['category'] ?? null]);
        $set = array_filter(['project_id' => $adSource->project_id, 'category' => $adSource->category], fn ($v) => $v !== null);
        $filed = $set ? WaConversation::where('ad_source_id', $adSource->id)->where('tag_manual', false)->update($set) : 0;
        Audit::log('ad.map', ['ad', $adSource->id], ['source_id' => $adSource->source_id, 'project_id' => $adSource->project_id, 'category' => $adSource->category, 'conversations' => $filed]);

        return response()->json(['ok' => true, 'conversations' => $filed]);
    }
}
