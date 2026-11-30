<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Support\Audit;
use App\Support\BusinessFilters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** The saved-business list on the collector page, manual adds, flags and the CSV export. */
class BusinessController extends Controller
{
    public const PAGE_SIZES = [100, 200, 400, 500];

    public function index(Request $request): JsonResponse
    {
        $perPage = in_array($request->integer('perPage'), self::PAGE_SIZES, true) ? $request->integer('perPage') : self::PAGE_SIZES[0];
        $filters = BusinessFilters::fromRequest($request);
        $base = BusinessFilters::apply(Business::query(), $filters);
        $total = (clone $base)->count();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min($pages, max(1, $request->integer('page', 1))); // filters may have shrunk the result

        $rows = BusinessFilters::withActivityCounts($base)
            ->orderByDesc('id')->offset(($page - 1) * $perPage)->limit($perPage)
            ->get(['id', 'business_type', 'district', 'thana', 'name', 'phone', 'address', 'map_url', 'active', 'no_whatsapp', 'created_at']);

        return response()->json(compact('total', 'rows', 'page', 'pages', 'perPage') + ['types' => BusinessFilters::types()]);
    }

    /** Added by hand. Only name and phone are required; map_url is unique, so a blank one gets a "manual:" placeholder. */
    public function store(Request $request): JsonResponse
    {
        $clean = fn ($v, $max) => mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $v)), 0, $max);
        $data = [
            'name' => $clean($request->input('name'), 200),
            'phone' => $clean($request->input('phone'), 40),
            'address' => $clean($request->input('address'), 500),
            'business_type' => $clean($request->input('business_type'), 100),
            'district' => $clean($request->input('district'), 60),
            'thana' => $clean($request->input('thana'), 80),
        ];
        $digits = preg_replace('/\D/', '', $data['phone']);
        $map = trim((string) $request->input('map_url', ''));
        $errors = [];
        if ($data['name'] === '') {
            $errors['name'] = 'Name is required.';
        }
        if (strlen($digits) < 8 || strlen($digits) > 15) {
            $errors['phone'] = 'Enter a valid phone number (8-15 digits).';
        }
        if ($map !== '' && ! preg_match('#^https?://#i', $map)) {
            $errors['map_url'] = 'Map link must start with http:// or https://';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
        $data['map_url'] = $map !== '' ? mb_substr(strtok($map, '?'), 0, 1000) : 'manual:'.Str::uuid();

        if (Business::where('phone_tail', substr($digits, -10))->orWhere('map_url', $data['map_url'])->exists()) {
            throw ValidationException::withMessages(['phone' => 'A business with this phone number or map link already exists.']);
        }
        $b = Business::create($data);
        Cache::forget('business_types');
        Audit::log('business.add', ['business', $b->id], ['name' => $b->name, 'phone' => $b->phone, 'district' => $b->district, 'thana' => $b->thana]);

        return response()->json(['ok' => true, 'id' => $b->id]);
    }

    /** Businesses are deactivated, never deleted (keeps history and de-duplication). */
    public function setActive(Request $request, Business $business): JsonResponse
    {
        $business->update(['active' => $request->boolean('active')]);
        Audit::log('business.active', ['business', $business->id], ['active' => $business->active]);

        return response()->json(['ok' => true]);
    }

    public function setNoWhatsapp(Request $request, Business $business): JsonResponse
    {
        $business->update(['no_whatsapp' => $request->boolean('noWhatsapp')]);
        Audit::log('business.no_whatsapp', ['business', $business->id], ['noWhatsapp' => $business->no_whatsapp]);

        return response()->json(['ok' => true]);
    }

    /** Streamed in chunks so a very large export never sits in memory. */
    public function export(Request $request): StreamedResponse
    {
        $filters = BusinessFilters::fromRequest($request);
        Audit::log('export.csv', details: $filters);
        $columns = ['id', 'business_type', 'district', 'thana', 'name', 'phone', 'address', 'map_url', 'created_at', 'no_whatsapp'];

        return response()->streamDownload(function () use ($filters, $columns) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\u{FEFF}"); // BOM so Excel shows Bengali text correctly
            fputcsv($out, $columns, escape: '');
            BusinessFilters::apply(Business::query(), $filters)->select($columns)
                ->lazyByIdDesc(2000, 'id')->each(function ($b) use ($out, $columns) {
                    $row = $b->getAttributes();
                    if (str_starts_with($row['map_url'], 'manual:')) {
                        $row['map_url'] = ''; // placeholder for businesses added without a map link
                    }
                    $row['no_whatsapp'] = $b->no_whatsapp ? 1 : 0;
                    $row['created_at'] = $b->created_at?->timezone(config('app.display_timezone'))->format('Y-m-d H:i:s');
                    fputcsv($out, array_map(fn ($c) => $row[$c] ?? '', $columns), escape: '');
                });
            fclose($out);
        }, 'businesses_'.now(config('app.display_timezone'))->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=utf-8']);
    }
}
