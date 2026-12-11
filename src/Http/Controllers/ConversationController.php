<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Http\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Ai\Models\Conversation;
use Laravel\Ai\Models\ConversationMessage;
use SolutionForest\AiKit\Support\UsageStats;

final class ConversationController
{
    public function __construct(private readonly UsageStats $usage)
    {
    }

    /** GET /conversations */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'data' => $this->scopedQuery($request)
                ->withCount('messages')
                ->latest('updated_at')
                ->limit(50)
                ->get()
                ->map(fn (Conversation $c) => [
                    'id' => $c->id,
                    'title' => $c->title,
                    'messages' => $c->messages_count,
                    'tokens' => $this->usage->conversationTokens((string) $c->id),
                    'updated_at' => $c->updated_at,
                ])->values()->all(),
        ])->header('Cache-Control', 'no-store, private');
    }

    /** GET /conversations/{id} */
    public function show(Request $request, string $id): JsonResponse
    {
        $conversation = $this->scopedQuery($request)->find($id);

        // 404 (not 403) for someone else's conversation: do not confirm that
        // the id exists.
        abort_if($conversation === null, 404, 'Conversation not found.');

        $messages = ConversationMessage::query()->where('conversation_id', $id)->orderBy('created_at')->get();

        return response()->json([
            'id' => $conversation->id,
            'title' => $conversation->title,
            'tokens' => $this->usage->conversationTokens((string) $id),
            'messages' => $messages->map(fn (ConversationMessage $m) => [
                'role' => $m->role,
                'content' => $m->content,
                'usage' => UsageStats::messageTokens($m->usage),
                'created_at' => $m->created_at,
            ])->values()->all(),
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Conversations the caller may read. By default only the authenticated
     * user's own conversations; set api.conversations_scope=all to expose the
     * full log to a trusted operator guard (the Filament panel already has its
     * own, separately authorized resource).
     *
     * @return Builder<Conversation>
     */
    private function scopedQuery(Request $request): Builder
    {
        $query = Conversation::query();

        if (config('ai-kit.api.conversations_scope', 'user') === 'all') {
            return $query;
        }

        $user = $request->user();

        abort_if($user === null, 401, 'Authentication is required.');

        return $query
            ->where('participant_type', Conversation::participantType($user))
            ->where('participant_id', Conversation::participantKey($user));
    }
}
