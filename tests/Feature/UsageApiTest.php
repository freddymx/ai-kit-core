<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Ai\Enums\MessageStatus;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use SolutionForest\AiKit\Tests\Support\TestUser;

uses(RefreshDatabase::class);

function usageParticipant(int $id): TestUser
{
    $user = new TestUser();
    $user->forceFill(['id' => $id]);

    return $user;
}

function seedUsageFor(object $participant, int $prompt, int $completion): void
{
    $conversation = Conversation::create([
        'id' => (string) Str::uuid(),
        'title' => 'Chat',
        'participant_type' => Conversation::participantType($participant),
        'participant_id' => Conversation::participantKey($participant),
    ]);

    ConversationMessage::create([
        'id' => (string) Str::uuid(),
        'conversation_id' => $conversation->id,
        'participant_type' => Conversation::participantType($participant),
        'participant_id' => Conversation::participantKey($participant),
        'agent' => 'TestAgent',
        'role' => 'assistant',
        'content' => 'answer',
        'attachments' => [],
        'steps' => [],
        'usage' => ['input_tokens' => $prompt, 'output_tokens' => $completion],
        'meta' => [],
        'status' => MessageStatus::Completed,
    ]);
}

it('scopes usage to the authenticated user', function (): void {
    $alice = usageParticipant(1);

    seedUsageFor($alice, 100, 20);
    seedUsageFor(usageParticipant(2), 300, 80);

    $this->actingAs($alice)
        ->getJson('/api/ai-kit/usage')
        ->assertOk()
        ->assertJsonPath('totals.total', 120)
        ->assertJsonPath('totals.messages', 1)
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('can expose global usage to a trusted guard', function (): void {
    config()->set('ai-kit.api.conversations_scope', 'all');

    seedUsageFor(usageParticipant(1), 100, 20);
    seedUsageFor(usageParticipant(2), 300, 80);

    $this->actingAs(usageParticipant(1))
        ->getJson('/api/ai-kit/usage')
        ->assertOk()
        ->assertJsonPath('totals.total', 500)
        ->assertJsonPath('totals.messages', 2);
});

it('requires authentication for usage', function (): void {
    $this->getJson('/api/ai-kit/usage')->assertUnauthorized();
});
