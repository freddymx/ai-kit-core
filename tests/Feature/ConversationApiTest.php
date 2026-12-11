<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Ai\Models\Conversation;
use SolutionForest\AiKit\Tests\Support\TestUser;

uses(RefreshDatabase::class);

function conversationParticipant(int $id): TestUser
{
    $user = new TestUser();
    $user->forceFill(['id' => $id]);

    return $user;
}

function seedConversation(object $participant, string $title): Conversation
{
    return Conversation::create([
        'id' => (string) Str::uuid(),
        'title' => $title,
        'participant_type' => Conversation::participantType($participant),
        'participant_id' => Conversation::participantKey($participant),
    ]);
}

it("lists only the authenticated user's conversations", function (): void {
    $alice = conversationParticipant(1);

    seedConversation($alice, 'Alice thread');
    seedConversation(conversationParticipant(2), 'Bob thread');

    $this->actingAs($alice)
        ->getJson('/api/ai-kit/conversations')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.title', 'Alice thread')
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('returns 404 for a conversation owned by someone else', function (): void {
    $alice = conversationParticipant(1);
    $bobConversation = seedConversation(conversationParticipant(2), 'Bob thread');

    $this->actingAs($alice)
        ->getJson("/api/ai-kit/conversations/{$bobConversation->id}")
        ->assertNotFound();
});

it('shows the authenticated user own conversation', function (): void {
    $alice = conversationParticipant(1);
    $conversation = seedConversation($alice, 'Alice thread');

    $this->actingAs($alice)
        ->getJson("/api/ai-kit/conversations/{$conversation->id}")
        ->assertOk()
        ->assertJsonPath('title', 'Alice thread')
        ->assertJsonPath('messages', []);
});

it('can expose the whole log to a trusted guard', function (): void {
    config()->set('ai-kit.api.conversations_scope', 'all');

    seedConversation(conversationParticipant(1), 'Alice thread');
    seedConversation(conversationParticipant(2), 'Bob thread');

    $this->actingAs(conversationParticipant(1))
        ->getJson('/api/ai-kit/conversations')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('requires authentication for conversations', function (): void {
    $this->getJson('/api/ai-kit/conversations')->assertUnauthorized();
});
