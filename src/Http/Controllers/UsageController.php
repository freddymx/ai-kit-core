<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SolutionForest\AiKit\Support\UsageStats;

final class UsageController
{
    public function __construct(private readonly UsageStats $usage)
    {
    }

    /** GET /usage?days=30 */
    public function index(Request $request): JsonResponse
    {
        $days = max(1, min((int) $request->integer('days', 30), 90));
        $participant = $this->participant($request);

        return response()->json([
            'totals' => $this->usage->totals($days, $participant),
            'daily' => $this->usage->daily($days, $participant),
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Scope usage to the authenticated user by default, mirroring the
     * conversation endpoints. api.conversations_scope=all exposes the global
     * aggregate to a trusted operator guard.
     */
    private function participant(Request $request): ?object
    {
        if (config('ai-kit.api.conversations_scope', 'user') === 'all') {
            return null;
        }

        $user = $request->user();

        abort_if($user === null, 401, 'Authentication is required.');

        return $user;
    }
}
