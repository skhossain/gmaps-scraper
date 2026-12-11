<?php

namespace App\Jobs;

use App\Exceptions\WhatsAppException;
use App\Models\BulkRun;
use App\Models\Business;
use App\Models\Message;
use App\Models\WaConversation;
use App\Services\WhatsApp\Inbox;
use App\Services\WhatsApp\WebhookHandler;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Sends a bulk WhatsApp run in slices: it sends for about 45 s, saves how far it got (`position`) and queues
 * itself again. Long runs therefore never hit a job timeout, and a restarted queue worker carries on where it
 * stopped without sending anyone a second message.
 */
class ProcessBulkRun implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    // Errors that will fail every message the same way: stop instead of burning through the whole list.
    private const FATAL_CODES = [0, 190, 10, 100, 131031, 131042, 132001, 132000, 132005, 132007, 132012, 368, 130429, 131048, 131056];

    public function __construct(public int $runId) {}

    public function handle(WhatsAppClient $wa): void
    {
        $run = BulkRun::find($this->runId);
        if (! $run || ! $run->isActive()) {
            return;
        }
        if ($run->status === 'queued') {
            $run->update(['status' => 'running', 'started_at' => now()]);
        }
        $ids = $run->recipient_ids;
        $deadline = microtime(true) + config('whatsapp.bulk.run_seconds');

        while ($run->position < count($ids)) {
            if (BulkRun::whereKey($run->id)->value('stop_requested')) {
                $this->finish($run, 'stopped', 'Stopped by user');

                return;
            }
            $fatal = $this->sendOne($run, $wa, (int) $ids[$run->position]);
            $run->position++;
            $run->save();
            if ($fatal) {
                $this->finish($run, 'failed', 'Stopped: '.$fatal);

                return;
            }
            if ($run->position < count($ids)) {
                if (microtime(true) > $deadline) {
                    // Next slice, after the usual gap. It always comes after at least one message, so the run moves on.
                    self::dispatch($run->id)->delay(now()->addMilliseconds($run->delay_ms));

                    return;
                }
                Sleep::for($run->delay_ms)->milliseconds();
            }
        }
        $this->finish($run, 'done');
    }

    /** @return string|null an error message when the whole run must stop */
    private function sendOne(BulkRun $run, WhatsAppClient $wa, int $businessId): ?string
    {
        $b = Business::find($businessId);
        try {
            $to = $b ? Inbox::waId($b->phone) : '';
        } catch (ValidationException) {
            $to = ''; // not a usable number
        }
        // Checked again here: the business may have changed since the run started.
        if (! $b || ! $b->active || $b->no_whatsapp || ! Inbox::isValidBdMobile($to)
            || Inbox::blockedAsNotInterested($run->user, WaConversation::find($to))) {
            $run->skipped++;

            return null;
        }
        $data = $b->only(['name', 'phone', 'address', 'business_type', 'district', 'thana', 'map_url']) + $run->settings;
        $fill = fn ($s) => preg_replace_callback('/\{(\w+)\}/', fn ($m) => array_key_exists($m[1], $data) ? (string) $data[$m[1]] : $m[0], $s);
        try {
            if ($run->mode === 'template') {
                $t = $run->template;
                $params = array_map(fn ($f) => trim(preg_replace('/\s*[\n\t]+\s*|\s{4,}/u', ' ', (string) ($data[$f] ?? ''))), $t['params']);
                $wamid = $wa->sendTemplate($to, $t['name'], $t['language'], $params);
                $body = "[Template {$t['name']}] ".implode(' | ', $params);
            } else {
                $body = $fill($run->text);
                $wamid = $wa->sendText($to, $body);
            }
            Message::create(['business_id' => $b->id, 'channel' => 'whatsapp', 'body' => mb_substr($body, 0, 4000), 'status' => 'sent',
                'sent_at' => now(), 'user_id' => $run->user_id, 'wa_message_id' => $wamid]);
            $run->sent++;
        } catch (WhatsAppException $e) {
            $run->failed++;
            if ($e->metaCode === WebhookHandler::NOT_ON_WHATSAPP) {
                $b->update(['no_whatsapp' => true]);
            }
            if (count($run->errors) < 50) {
                $run->errors = [...$run->errors, ['id' => $b->id, 'name' => $b->name, 'phone' => $b->phone, 'error' => $e->getMessage(), 'code' => $e->metaCode]];
            }
            if (in_array($e->metaCode, self::FATAL_CODES, true) || $e->httpStatus === 401) {
                return $e->getMessage();
            }
        }

        return null;
    }

    private function finish(BulkRun $run, string $status, ?string $reason = null): void
    {
        $run->update(['status' => $status, 'stop_reason' => $reason, 'finished_at' => now()]);
    }

    /** An unexpected crash must not leave the run "running" forever (that would block new runs). */
    public function failed(?Throwable $e): void
    {
        BulkRun::whereKey($this->runId)->whereIn('status', BulkRun::ACTIVE)
            ->update(['status' => 'failed', 'stop_reason' => 'Stopped: '.($e?->getMessage() ?? 'unknown error'), 'finished_at' => now()]);
    }
}
