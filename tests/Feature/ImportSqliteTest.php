<?php

namespace Tests\Feature;

use App\Models\Business;
use App\Models\Message;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use PDO;
use Tests\TestCase;

/** Builds a small database in the OLD app's format and imports it. */
class ImportSqliteTest extends TestCase
{
    use RefreshDatabase;

    private string $file;

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = tempnam(sys_get_temp_dir(), 'legacy').'.db';
        $db = new PDO('sqlite:'.$this->file);
        $db->exec(<<<'SQL'
            CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, password_hash TEXT, role TEXT, created_at DATETIME DEFAULT CURRENT_TIMESTAMP);
            CREATE TABLE businesses (id INTEGER PRIMARY KEY, business_type TEXT, district TEXT, name TEXT, phone TEXT, address TEXT, map_url TEXT UNIQUE,
              created_at DATETIME, thana TEXT DEFAULT '', active INTEGER DEFAULT 1, no_whatsapp INTEGER DEFAULT 0, last_activity TEXT);
            CREATE TABLE templates (id INTEGER PRIMARY KEY, title TEXT, body TEXT, updated_at DATETIME);
            CREATE TABLE settings (key TEXT PRIMARY KEY, value TEXT);
            CREATE TABLE messages (id INTEGER PRIMARY KEY, business_id INTEGER, channel TEXT, body TEXT, status TEXT, user_id INTEGER, created_at DATETIME, sent_at DATETIME);
            CREATE TABLE contact_notes (id INTEGER PRIMARY KEY, business_id INTEGER, kind TEXT, note TEXT, user_id INTEGER, created_at DATETIME);
            INSERT INTO users VALUES (3, 'boss', 'aa:bb', 'admin', '2026-10-01 10:00:00'), (8, 'agent', 'aa:bb', 'user', '2026-10-02 10:00:00');
            INSERT INTO businesses VALUES
              (5, 'Tiles', 'Dhaka', 'রহিম টাইলস', '01712-345678', 'Road 1', 'https://maps/a', '2026-10-03 02:44:15', 'Mirpur', 1, 0, '2026-10-05 08:00:00'),
              (9, 'Tiles', 'Dhaka', 'Bad' || char(0) || 'Name', '+880 1812 000000', 'Road 2', 'manual:x', '2026-10-03 03:00:00', '', 0, 1, NULL);
            INSERT INTO templates VALUES (1, 'Offer', 'Hello {name}', '2026-10-01 00:00:00');
            INSERT INTO settings VALUES ('company', 'Probal'), ('vapidPublicKey', 'PUB');
            INSERT INTO messages VALUES (1, 5, 'whatsapp', 'hi', 'sent', 8, '2026-10-05 08:00:00', '2026-10-05 08:00:00'),
              (2, 999, 'sms', 'orphan', 'draft', 8, '2026-10-05 08:00:00', NULL),
              (3, 5, 'sms', 'by deleted user', 'draft', 42, '2026-10-05 08:00:00', NULL);
            INSERT INTO contact_notes VALUES (1, 5, 'call', 'Interested', 8, '2026-10-05 07:00:00');
        SQL);
    }

    /** Runs the import. When the exit code is not the expected one, the failure shows what the command printed. */
    private function import(array $options = [], int $expect = 0): void
    {
        $code = Artisan::call('crm:import-sqlite', ['file' => $this->file] + $options);
        $this->assertSame($expect, $code, "crm:import-sqlite printed:\n".Artisan::output());
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        parent::tearDown();
    }

    public function test_dry_run_changes_nothing(): void
    {
        $this->import(['--dry-run' => true]);
        $this->assertSame(0, Business::count());
    }

    public function test_import_keeps_ids_text_times_and_skips_orphans(): void
    {
        $this->import(['--temp-password' => 'Temp-Pass-1']);

        $b = Business::find(5);
        $this->assertSame('রহিম টাইলস', $b->name);
        $this->assertSame('1712345678', $b->phone_tail);
        $this->assertSame('2026-10-03 02:44:15', $b->created_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-05 08:00:00', $b->last_activity->utc()->format('Y-m-d H:i:s'));
        $this->assertSame('BadName', Business::find(9)->name); // NUL byte removed
        $this->assertFalse(Business::find(9)->active);
        $this->assertSame(5, Business::findByPhone('8801712345678')->id);

        $this->assertSame([1, 3], Message::orderBy('id')->pluck('id')->all()); // #2 pointed at a missing business
        $this->assertNull(Message::find(3)->user_id); // user 42 no longer exists

        $agent = User::where('username', 'agent')->first();
        $this->assertSame(8, $agent->id);
        $this->assertTrue($agent->must_change_password);
        $this->assertTrue(Hash::check('Temp-Pass-1', $agent->password));
        $this->assertSame(config('permissions.default_user'), $agent->permissions);

        // New rows continue after the imported ids.
        $this->assertSame(10, Business::create(['name' => 'New', 'phone' => '01900000000', 'map_url' => 'manual:new'])->id);
    }

    public function test_refuses_to_overwrite_without_fresh(): void
    {
        $this->import();
        $this->import(expect: 1); // PostgreSQL already has data
        $this->import(['--fresh' => true, '--no-interaction' => true]);
        $this->assertSame(2, Business::count());
    }
}
