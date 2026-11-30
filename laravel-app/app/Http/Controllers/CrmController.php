<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\ContactNote;
use App\Models\Template;
use App\Support\AppSettings;
use App\Support\Audit;
use App\Support\BusinessFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** CRM: contacted businesses, one business's message log and contact notes. */
class CrmController extends Controller
{
    public function page(Request $request): Response
    {
        return Inertia::render('Crm/Index', [
            'settings' => AppSettings::all(),
            'types' => BusinessFilters::types(),
            'templates' => Template::orderByRaw('lower(title)')->get(['id', 'title', 'body']),
            'lastTemplateId' => AppSettings::lastTemplateId($request->user()->id),
            'noteKinds' => ContactNote::KINDS,
            'selected' => $request->integer('business') ?: null,
        ]);
    }

    /**
     * With a search text or any filter: all businesses (name/phone), recently active first.
     * With neither: only businesses that have messages or notes, newest activity first.
     */
    public function list(Request $request): JsonResponse
    {
        $f = BusinessFilters::fromRequest($request);
        $q = BusinessFilters::apply(Business::query(), ['status' => 'all', 'search' => ''] + $f);
        $searching = $f['search'] !== '' || $f['district'] !== '' || $f['thana'] !== '' || $f['type'] !== '';
        if ($f['search'] !== '') {
            BusinessFilters::search($q, $f['search'], ['name', 'phone']);
        }
        if (! $searching) {
            $q->whereNotNull('last_activity');
        }
        $rows = BusinessFilters::withActivityCounts($q)
            ->orderByRaw('last_activity DESC NULLS LAST')->orderByDesc('id')->limit(200)
            ->get(['id', 'name', 'phone', 'active', 'no_whatsapp', 'last_activity']);

        return response()->json(['businesses' => $rows, 'searching' => $searching, 'types' => BusinessFilters::types()]);
    }

    public function show(Business $business): JsonResponse
    {
        return response()->json([
            'business' => $business,
            'messages' => $business->messages()->with('user:id,username')->orderByDesc('id')->get(),
            'notes' => $business->notes()->with('user:id,username')->orderByDesc('id')->get(),
        ]);
    }

    public function storeNote(Request $request, Business $business): JsonResponse
    {
        $data = $request->validate([
            'note' => ['required', 'string', 'max:4000'],
            'kind' => ['nullable', Rule::in(ContactNote::KINDS)],
        ]);
        $note = $business->notes()->create(['kind' => $data['kind'] ?? 'note', 'note' => trim($data['note']), 'user_id' => $request->user()->id]);
        Audit::log('note.add', ['business', $business->id], ['noteId' => $note->id, 'kind' => $note->kind]);

        return response()->json(['ok' => true, 'id' => $note->id]);
    }

    /** Notes are part of the record: only an admin may delete one. */
    public function destroyNote(Request $request, ContactNote $note): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403, 'Only an admin can delete notes.');
        $note->delete();
        Audit::log('note.delete', ['business', $note->business_id], ['noteId' => $note->id, 'kind' => $note->kind, 'note' => mb_substr($note->note, 0, 300)]);

        return response()->json(['ok' => true]);
    }
}
