<?php

namespace Tests\Feature;

use App\Models\AiAlert;
use App\Models\AiExample;
use App\Models\AiQuestion;
use App\Models\User;
use App\Models\WaConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/** Teaching the AI: taught answers in its prompt, and the questions it could not answer. Gemini and Meta are faked. */
class AiTrainingTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-app-secret';

    private const CUSTOMER = '8801712345678';

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.token' => 'TOKEN', 'whatsapp.phone_number_id' => 'PNID', 'whatsapp.app_secret' => self::SECRET, 'backup.configured' => false]);
        $knowledge = tempnam(sys_get_temp_dir(), 'kb');
        file_put_contents($knowledge, "# General\n<!-- ai: SCH -->\n## School\nSchool details\n<!-- /ai -->\n<!-- ai: HSP -->\n## Hospital\nHospital details\n<!-- /ai -->");
        config(['whatsapp.ai_reply.enabled' => true, 'whatsapp.ai_reply.knowledge_file' => $knowledge, 'services.gemini.key' => 'GKEY', 'services.gemini.model' => 'gemini-test']);
        Sleep::fake();
    }

    private function teacher(): User
    {
        return User::create(['username' => 'teacher', 'password' => 'Secret-123', 'role' => 'user', 'permissions' => ['inbox.view', 'ai.teach'], 'must_change_password' => false]);
    }

    /** @param  array<string, mixed>  $answer */
    private function fakeApis(array $answer): void
    {
        $body = ['candidates' => [['content' => ['parts' => [['text' => json_encode(['reply' => 'Ji', 'alert' => 'none', 'business_types' => ['SCH'], ...$answer])]]]]]];
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response($body),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.AI'.uniqid()]]]),
        ]);
    }

    private function customerWrites(string $waId, string $id, string $text): void
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '1', 'changes' => [['field' => 'messages', 'value' => [
            'contacts' => [['profile' => ['name' => 'Rahim'], 'wa_id' => $waId]],
            'messages' => [['from' => $waId, 'id' => $id, 'timestamp' => (string) time(), 'type' => 'text', 'text' => ['body' => $text]]],
        ]]]]]]);
        $headers = ['Content-Type' => 'application/json', 'X-Hub-Signature-256' => 'sha256='.hash_hmac('sha256', $body, self::SECRET)];
        $this->call('POST', '/webhooks/whatsapp', [], [], [], $this->transformHeadersToServerVars($headers), $body)->assertOk();
    }

    private function lastPrompt(): string
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'generativelanguage'))->last()[0]['system_instruction']['parts'][0]['text'];
    }

    public function test_taught_answers_for_the_customers_business_and_for_everyone_are_in_the_prompt(): void
    {
        WaConversation::create(['wa_id' => self::CUSTOMER, 'category' => 'school', 'source' => 'ad']);
        AiExample::factory()->create(['types' => 'SCH', 'question' => 'Result card print hoy?', 'answer' => 'Ji, ek click e shob result card.']);
        AiExample::factory()->create(['types' => null, 'question' => 'Office kothay?', 'answer' => 'Dhaka, Mirpur.']);
        AiExample::factory()->create(['types' => 'HSP', 'question' => 'Lab report?', 'answer' => 'Hospital only answer']);
        $this->fakeApis([]);

        $this->customerWrites(self::CUSTOMER, 'wamid.in1', 'Result card?');

        $prompt = $this->lastPrompt();
        $this->assertStringContainsString("===== EXAMPLES FROM OUR TEAM =====\nCustomer: Office kothay?\nOur answer: Dhaka, Mirpur.\n\nCustomer: Result card print hoy?", $prompt);
        $this->assertStringNotContainsString('Hospital only answer', $prompt);
        $this->assertLessThan(strpos($prompt, '===== THIS CHAT ====='), strpos($prompt, '===== EXAMPLES FROM OUR TEAM ====='));
    }

    public function test_a_question_the_ai_could_not_answer_is_counted_once_per_customer(): void
    {
        $this->fakeApis(['alert' => 'FEATURE_UNKNOWN', 'note' => 'Asks about offline use', 'question_topic' => 'Internet chara chole?']);

        $this->customerWrites(self::CUSTOMER, 'wamid.a1', 'Offline e chole?');
        $this->customerWrites(self::CUSTOMER, 'wamid.a2', 'Bolen na, offline?'); // the same customer again
        $this->customerWrites('8801811111111', 'wamid.b1', 'Net na thakle?');

        $question = AiQuestion::sole();
        $this->assertSame(['Internet chara chole?', 2, 'SCH', '8801811111111'], [$question->topic, $question->asked, $question->types, $question->last_wa_id]);
        $this->assertSame([$question->id], AiAlert::pluck('question_id')->unique()->values()->all());
        $this->assertStringContainsString("Open questions the knowledge does not answer yet (for \"question_topic\"):\n- Internet chara chole?", $this->lastPrompt());
    }

    public function test_an_agents_answer_to_an_unanswered_question_is_taught_from_the_inbox(): void
    {
        $teacher = $this->teacher();
        $question = AiQuestion::factory()->create(['topic' => 'Internet chara chole?', 'types' => 'SCH']);
        AiAlert::factory()->create(['wa_id' => self::CUSTOMER, 'type' => 'FEATURE_UNKNOWN', 'kind' => 'confused', 'question_id' => $question->id]);

        $this->actingAs($teacher)->getJson('/api/inbox/'.self::CUSTOMER.'/ai-question')->assertJsonPath('question.topic', 'Internet chara chole?');

        $this->actingAs($teacher)->postJson('/api/ai-examples', [
            'question' => 'Internet chara chole?', 'answer' => 'Na, internet lagbe; mobile data teই chole.', 'types' => ['sch'], 'wa_id' => self::CUSTOMER, 'question_id' => $question->id,
        ])->assertOk();

        $example = AiExample::sole();
        $this->assertSame(['SCH', $teacher->id], [$example->types, $example->created_by]);
        $this->assertSame(['answered', $example->id], [$question->fresh()->resolution, $question->fresh()->example_id]);
        $this->actingAs($teacher)->getJson('/api/inbox/'.self::CUSTOMER.'/ai-question')->assertJsonPath('question', null);
    }

    public function test_the_training_page_lists_questions_and_answers_and_needs_the_permission(): void
    {
        $agent = User::create(['username' => 'agent', 'password' => 'Secret-123', 'role' => 'user', 'permissions' => ['inbox.view'], 'must_change_password' => false]);
        $this->actingAs($agent)->get('/ai-training')->assertForbidden();
        $this->actingAs($agent)->postJson('/api/ai-examples', ['question' => 'q', 'answer' => 'a'])->assertForbidden();

        $teacher = $this->teacher();
        $often = AiQuestion::factory()->create(['asked' => 9]);
        AiQuestion::factory()->create(['asked' => 2]);
        AiQuestion::factory()->resolved()->create(['asked' => 50]);
        $example = AiExample::factory()->create();

        $this->actingAs($teacher)->get('/ai-training')->assertOk()
            ->assertInertia(fn ($page) => $page->component('AiTraining/Index')->has('questions', 3)->where('questions.0.id', $often->id)
                ->has('examples', 1)->where('types', ['SCH' => 'School', 'HSP' => 'Hospital']));

        $this->actingAs($teacher)->postJson("/api/ai-questions/{$often->id}/resolve", ['resolution' => 'knowledge'])->assertOk();
        $this->assertSame('knowledge', $often->fresh()->resolution);
        $this->actingAs($teacher)->putJson("/api/ai-examples/{$example->id}", ['question' => 'Q2', 'answer' => 'A2', 'types' => []])->assertOk();
        $this->assertSame(['Q2', null], [$example->fresh()->question, $example->fresh()->types]);
        $this->actingAs($teacher)->deleteJson("/api/ai-examples/{$example->id}")->assertOk();
        $this->assertSame(0, AiExample::count());
    }
}
