<?php

namespace Tests\Feature;

use App\Jobs\RunBIAgent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ChatBackgroundStreamTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Minting a ticket signs a token locally: no request reaches the IQ server.
        config(['services.iq_stream' => [
            'url' => 'http://iq.internal:8080',
            'public_url' => 'https://stream.example.test',
            'key' => 'demo-app',
            'secret' => str_repeat('s', 32),
        ]]);
    }

    public function test_a_turn_is_queued_with_the_stream_of_the_ticket_the_browser_receives(): void
    {
        Queue::fake([RunBIAgent::class]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson(route('chat-background.stream'), $this->payload($user));

        $response->assertAccepted();
        $response->assertJsonStructure(['streamId', 'token', 'url', 'expiresAt']);
        $streamId = $response->json('streamId');
        $this->assertSame("https://stream.example.test/{$streamId}?token={$response->json('token')}", $response->json('url'));

        Queue::assertPushed(RunBIAgent::class, fn (RunBIAgent $job): bool => $job->streamId === $streamId
            && $job->threadId === "user-{$user->id}-thread"
            && $job->runId === 'run-1'
            && $job->prompt === 'Hello'
            && $job->continuation === false);
    }

    public function test_every_dispatch_publishes_on_a_stream_of_its_own(): void
    {
        Queue::fake([RunBIAgent::class]);
        $user = User::factory()->create();

        $first = $this->actingAs($user)->postJson(route('chat-background.stream'), $this->payload($user));
        $second = $this->actingAs($user)->postJson(route('chat-background.stream'), $this->payload($user));

        $this->assertNotSame($first->json('streamId'), $second->json('streamId'));
        Queue::assertPushedTimes(RunBIAgent::class, 2);
    }

    public function test_a_user_cannot_run_the_agent_on_another_users_thread(): void
    {
        Queue::fake([RunBIAgent::class]);
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        $response = $this->actingAs($user)->postJson(route('chat-background.stream'), $this->payload($otherUser));

        $response->assertForbidden();
        Queue::assertNotPushed(RunBIAgent::class);
    }

    public function test_a_malformed_frontend_tool_is_rejected_before_queuing_the_run(): void
    {
        Queue::fake([RunBIAgent::class]);
        $user = User::factory()->create();

        $response = $this->actingAs($user)->postJson(route('chat-background.stream'), $this->payload($user, tools: [
            ['name' => 'render_chart', 'description' => 'Display a chart.'],
        ]));

        $response->assertBadRequest();
        $response->assertSeeText('An AG-UI tool requires name, description and parameters.');
        Queue::assertNotPushed(RunBIAgent::class);
    }

    /**
     * @param  list<array<string, mixed>>  $tools
     * @return array<string, mixed>
     */
    protected function payload(User $user, array $tools = []): array
    {
        return [
            'threadId' => "user-{$user->id}-thread",
            'runId' => 'run-1',
            'messages' => [['id' => 'user-1', 'role' => 'user', 'content' => 'Hello']],
            'state' => [],
            'tools' => $tools,
        ];
    }
}
