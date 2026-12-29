<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V2\InsightsController;
use App\Services\PlayBilling;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class V2InsightsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.gemini.key' => 'test']);
        Http::preventStrayRequests();
    }

    private function pro(bool|RuntimeException $answer): void
    {
        $play = Mockery::mock(PlayBilling::class);
        $call = $play->shouldReceive('isActivePro');
        $answer instanceof RuntimeException ? $call->andThrow($answer) : $call->andReturn($answer);
        $this->app->instance(PlayBilling::class, $play);
    }

    private function gemini(array|string $reply): void
    {
        $text = is_array($reply) ? json_encode($reply) : $reply;
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => $text]]]]]])]);
    }

    private function ask(array $extra = [])
    {
        return $this->postJson('/api/v2/insights', [
            'purchase_token' => 'tok-secret', 'currency' => 'PKR', 'days_elapsed' => 12, 'days_total' => 31,
            'total' => 5000, 'previous_total' => 4000, 'income' => 0,
            'categories' => [['name' => 'Snacks & Drinks', 'total' => 5000, 'previous' => 4000, 'count' => 9, 'budget' => null]],
            ...$extra,
        ]);
    }

    public function test_pro_gets_a_cleaned_summary_and_the_token_is_not_sent_to_gemini(): void
    {
        $this->pro(true);
        $this->gemini(['summary' => 'Snacks rose.', 'suggestions' => [
            ['title' => 'Fewer snacks', 'detail' => 'Up PKR 1,000.', 'category' => 'Snacks & Drinks'],
            ['title' => 'Other', 'detail' => 'Something.', 'category' => 'Made up'],
            ['title' => 'No detail'],
            'junk',
        ]]);

        $this->ask()->assertOk()->assertExactJson(['summary' => 'Snacks rose.', 'suggestions' => [
            ['title' => 'Fewer snacks', 'detail' => 'Up PKR 1,000.', 'category' => 'Snacks & Drinks'],
            ['title' => 'Other', 'detail' => 'Something.', 'category' => null],
        ]]);
        Http::assertSent(fn (Request $r) => str_contains($r->body(), 'Snacks & Drinks') && ! str_contains($r->body(), 'tok-secret'));
    }

    public function test_changes_are_worked_out_before_the_ai_sees_them(): void
    {
        $this->pro(true);
        $this->gemini(['summary' => 'Fine.', 'suggestions' => []]);
        $row = fn ($name, $total, $previous, $budget) => compact('name', 'total', 'previous', 'budget') + ['count' => 1];

        $this->ask(['categories' => [
            $row('Eating Out', 21400, 9800, 12000), $row('Bills', 52000, 55000, 55000), $row('Pets', 900, 0, null), $row('Fuel', 500, 500, 500),
        ]])->assertOk();

        Http::assertSent(function (Request $r) {
            $prompt = $r->data()['contents'][0]['parts'][0]['text'];
            $sent = json_decode(substr($prompt, strrpos($prompt, "DATA:\n") + 6), true);
            $this->assertSame('up PKR 1,000 (25%)', $sent['vs_last_month']);
            $this->assertSame([
                ['up PKR 11,600 (118%)', 'over by PKR 9,400 (78%)'], ['down PKR 3,000 (5%)', 'under by PKR 3,000 (5%)'],
                ['up PKR 900', null], ['the same', 'the same'],
            ], array_map(fn ($c) => [$c['vs_last_month'], $c['vs_budget']], $sent['categories']));

            return true;
        });
    }

    public function test_without_pro_nothing_is_sent(): void
    {
        $this->pro(false);
        Http::fake();
        $this->ask()->assertStatus(402)->assertJsonPath('code', 'paywall');
        $this->ask(['purchase_token' => null])->assertStatus(402);
        Http::assertNothingSent();
    }

    public function test_a_google_outage_is_not_the_paywall(): void
    {
        $this->pro(new RuntimeException('down'));
        $this->ask()->assertStatus(503)->assertJsonPath('code', 'error');
    }

    public function test_a_broken_reply_is_an_error(): void
    {
        $this->pro(true);
        $this->gemini('not json');
        $this->ask()->assertStatus(502)->assertJsonPath('code', 'error');
    }

    public function test_daily_limit_per_subscription(): void
    {
        $this->pro(true);
        $this->gemini(['summary' => 'Ok.', 'suggestions' => []]);
        for ($i = 0; $i < InsightsController::PER_DAY; $i++) {
            $this->travel(7)->seconds(); // stay under the per-minute limit
            $this->ask()->assertOk();
        }
        $this->travel(7)->seconds();
        $this->ask()->assertStatus(429)->assertJsonPath('code', 'limit');
    }

    public function test_bad_figures_are_rejected(): void
    {
        $this->pro(true);
        $this->ask(['categories' => []])->assertStatus(422);
        $this->ask(['total' => -1])->assertStatus(422);
    }
}
