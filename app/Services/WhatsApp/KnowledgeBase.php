<?php

namespace App\Services\WhatsApp;

/**
 * The knowledge file, cut down to what one customer needs, so every answer costs fewer tokens.
 *
 * In the file, a part between "<!-- ai: PHR STK -->" and "<!-- /ai -->" belongs to those business types and is sent
 * only for them; untagged parts are always sent. A table row whose first cell is a package code of a tagged type
 * (PHR-P, MFI...) is sent only for that type. HTML comments are notes for the owner and are never sent.
 */
class KnowledgeBase
{
    private const BLOCK = '/<!--\s*ai:\s*([A-Za-z0-9_ ]+?)\s*-->(.*?)<!--\s*\/ai\s*-->/s';

    /** A part about prices and bargaining, left out while the admin has switched prices off. */
    private const PRICE = '/<!--\s*price\s*-->.*?<!--\s*\/price\s*-->/s';

    private const ROW_CODE = '/^\|\s*([A-Z][A-Z0-9]*)(?:-[A-Z0-9-]+)?\s*\|/';

    public function __construct(private string $text) {}

    public static function load(): self
    {
        return new self((string) file_get_contents(config('whatsapp.ai_reply.knowledge_file')));
    }

    /**
     * Every business type tagged in the file, in file order.
     *
     * @return list<string>
     */
    public function types(): array
    {
        preg_match_all(self::BLOCK, $this->text, $m);

        return collect($m[1])->flatMap(fn (string $tags) => preg_split('/\s+/', strtoupper(trim($tags))))->unique()->values()->all();
    }

    /**
     * Each business type with the heading of a part tagged with it, for the settings page.
     *
     * @return array<string, string>
     */
    public function labels(): array
    {
        preg_match_all(self::BLOCK, $this->text, $m, PREG_SET_ORDER);
        $labels = array_fill_keys($this->types(), '');
        // A part tagged with one type names it best; a shared part ("STK MFG") only names a type with no part of its own.
        usort($m, fn (array $x, array $y) => substr_count(trim($x[1]), ' ') <=> substr_count(trim($y[1]), ' '));
        foreach ($m as [, $tags, $body]) {
            $heading = preg_match('/^#{1,6}\s+(.+)$/mu', $body, $h) ? trim(preg_replace('/^[\d০-৯.]+\s*/u', '', $h[1])) : '';
            foreach (preg_split('/\s+/', strtoupper(trim($tags))) as $type) {
                $labels[$type] = $labels[$type] ?: $heading;
            }
        }

        return $labels;
    }

    /**
     * The file for a customer of these business types; none known yet: only the parts every customer needs.
     * Without prices, the parts marked as prices are left out.
     *
     * @param  list<string>  $types
     */
    public function for(array $types, bool $prices = true): string
    {
        $known = $this->types();
        $wanted = array_intersect(array_map('strtoupper', $types), $known);

        $text = preg_replace_callback(self::BLOCK, function (array $m) use ($wanted) {
            return array_intersect(preg_split('/\s+/', strtoupper(trim($m[1]))), $wanted) ? $m[2] : '';
        }, $prices ? $this->text : preg_replace(self::PRICE, '', $this->text));

        $lines = array_filter(explode("\n", $text), function (string $line) use ($known, $wanted) {
            return ! preg_match(self::ROW_CODE, $line, $m) || ! in_array($m[1], $known, true) || in_array($m[1], $wanted, true);
        });
        $text = preg_replace('/<!--.*?-->/s', '', implode("\n", $lines)); // owner notes

        return trim(preg_replace("/\n{3,}/", "\n\n", $text));
    }
}
