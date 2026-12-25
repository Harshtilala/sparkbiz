<?php

namespace Tests\Unit;

use App\Services\AiSummaryService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AiSummaryServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'mailmind.ai.provider' => 'gemini',
            'mailmind.ai.gemini.api_key' => 'test-key',
            'mailmind.ai.gemini.model' => 'gemini-3.8-flash',
            'mailmind.ai.max_body_chars' => 2000,
        ]);
    }

    public function test_parses_valid_json_and_maps_priority_thresholds(): void
    {
        $service = new AiSummaryService;

        Http::fakeSequence('https://generativelanguage.googleapis.com/*')
            ->push($this->geminiTextResponse('{"summary":"Urgent contract review needed.","score":70}'))
            ->push($this->geminiTextResponse('```json'."\n".'{"summary":"Order shipped update.","score":40}'."\n".'```'))
            ->push($this->geminiTextResponse('{"summary":"Weekly store promo.","score":39}'));

        $high = $service->summarize('a@b.com', 'Contract', 'Please sign today.');
        $this->assertSame('high', $high['priority']);
        $this->assertSame(70, $high['score']);
        $this->assertSame('done', $high['status']);

        $medium = $service->summarize('a@b.com', 'Shipped', 'Order #123 shipped.');
        $this->assertSame('medium', $medium['priority']);
        $this->assertSame(40, $medium['score']);

        $low = $service->summarize('a@b.com', 'Promo', 'Save 20% this weekend.');
        $this->assertSame('low', $low['priority']);
        $this->assertSame(39, $low['score']);
    }

    public function test_retries_once_on_bad_json_and_succeeds(): void
    {
        $service = new AiSummaryService;

        Http::fakeSequence('https://generativelanguage.googleapis.com/*')
            ->push($this->geminiTextResponse('not valid json at all'))
            ->push($this->geminiTextResponse('{"summary":"Recovered summary.","score":65}'));

        $result = $service->summarize('a@b.com', 'Hello', 'Body text');

        Http::assertSentCount(2);
        $this->assertSame('done', $result['status']);
        $this->assertSame('Recovered summary.', $result['summary']);
        $this->assertSame('medium', $result['priority']);
    }

    public function test_uses_default_fallback_after_two_bad_json_responses(): void
    {
        $service = new AiSummaryService;

        Http::fakeSequence('https://generativelanguage.googleapis.com/*')
            ->push($this->geminiTextResponse('{bad'))
            ->push($this->geminiTextResponse('{"missing":"fields"}'));

        $result = $service->summarize('a@b.com', 'Hello', 'Fallback preview body text');

        Http::assertSentCount(2);
        $this->assertSame('fallback', $result['status']);
        $this->assertSame(50, $result['score']);
        $this->assertSame('medium', $result['priority']);
        $this->assertStringContainsString('Fallback preview body text', $result['summary']);
    }

    public function test_stops_batch_on_rate_limit(): void
    {
        $service = new AiSummaryService;

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response(['error' => 'quota'], 429),
        ]);

        $result = $service->summarize('a@b.com', 'Hello', 'Body');

        $this->assertSame('fallback', $result['status']);
        $this->assertTrue($result['stop_batch']);
    }

    public function test_stops_batch_on_invalid_api_key_400(): void
    {
        $service = new AiSummaryService;

        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([
                ['error' => ['code' => 400, 'message' => 'API key not valid.']],
            ], 400),
        ]);

        $result = $service->summarize('a@b.com', 'Hello', 'Body');

        $this->assertSame('fallback', $result['status']);
        $this->assertTrue($result['stop_batch']);
    }

    /**
     * Build a Gemini Interactions REST response payload.
     *
     * @return array<string, mixed>
     */
    private function geminiTextResponse(string $text): array
    {
        return [
            'steps' => [
                [
                    'type' => 'model_output',
                    'content' => [
                        ['type' => 'text', 'text' => $text],
                    ],
                ],
            ],
        ];
    }
}
