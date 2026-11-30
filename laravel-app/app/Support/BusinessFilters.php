<?php

namespace App\Support;

use App\Models\Business;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** The filters shared by the business list, the CRM search, the CSV export and (later) bulk sending. */
class BusinessFilters
{
    public static function fromRequest(Request $r): array
    {
        return self::fromArray($r->query());
    }

    public static function fromArray(array $a): array
    {
        $r = new \Illuminate\Support\Fluent($a);

        return [
            'search' => trim(mb_substr((string) $r->get('search', ''), 0, 100)),
            'district' => (string) $r->get('district', ''),
            'thana' => (string) $r->get('thana', ''),
            'type' => (string) $r->get('type', ''),
            'status' => in_array($r->get('status'), ['active', 'inactive', 'all'], true) ? $r->get('status') : 'active',
            'wa' => in_array($r->get('wa'), ['yes', 'no'], true) ? $r->get('wa') : '',
        ];
    }

    public static function apply(Builder $q, array $f): Builder
    {
        match ($f['status'] ?? 'active') {
            'active' => $q->where('active', true),
            'inactive' => $q->where('active', false),
            default => null,
        };
        if (($f['wa'] ?? '') === 'no') {
            $q->where('no_whatsapp', true);
        } elseif (($f['wa'] ?? '') === 'yes') {
            $q->where('no_whatsapp', false);
        }
        foreach (['district' => 'district', 'thana' => 'thana', 'type' => 'business_type'] as $key => $col) {
            if (($f[$key] ?? '') !== '') {
                $q->where($col, $f[$key]);
            }
        }
        if (($f['search'] ?? '') !== '') {
            self::search($q, $f['search'], ['name', 'phone', 'address', 'business_type']);
        }
        // Bulk sending: only businesses that have not been sent a WhatsApp message yet.
        if (! empty($f['unsent'])) {
            $q->whereNotExists(fn ($m) => $m->selectRaw('1')->from('messages')->whereColumn('messages.business_id', 'businesses.id')
                ->where('messages.channel', 'whatsapp')->where('messages.status', 'sent'));
        }

        return $q;
    }

    /** Substring search (trigram indexes). A number also matches however the phone was written. */
    public static function search(Builder $q, string $text, array $columns): Builder
    {
        $like = '%'.addcslashes($text, '%_\\').'%';
        $digits = preg_replace('/\D/', '', $text);

        return $q->where(function ($w) use ($columns, $like, $digits) {
            foreach ($columns as $c) {
                $w->orWhere($c, 'ilike', $like);
            }
            if (strlen($digits) >= 4) {
                // "01712 345678" finds "+880 1712-345678": compare digits, ignoring a leading 0/880
                $w->orWhere('phone_digits', 'like', '%'.ltrim(preg_replace('/^880/', '', $digits), '0').'%');
            }
        });
    }

    /** Business types for the filter dropdown (cached briefly: a DISTINCT over a big table is not free). */
    public static function types(): array
    {
        return Cache::remember('business_types', 60, fn () => DB::table('businesses')
            ->where('business_type', '<>', '')->distinct()->orderBy('business_type')->pluck('business_type')->all());
    }

    /** Per-business message/note counters, evaluated only for the rows on the page. */
    public static function withActivityCounts(Builder $q): Builder
    {
        return $q->withCount([
            'messages as sent_count' => fn ($m) => $m->where('status', 'sent'),
            'messages as draft_count' => fn ($m) => $m->where('status', 'draft'),
            'notes as note_count',
        ]);
    }

    public static function newQuery(): Builder
    {
        return Business::query();
    }
}
