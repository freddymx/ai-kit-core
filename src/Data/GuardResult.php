<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Data;

/**
 * Result of inspecting one message with the deterministic PromptGuard.
 *
 * "text" is the sanitized version of the input (offending sentences replaced,
 * dangerous formatting stripped). "blocked" is true only when the configured
 * action is "block" and at least one deceptive pattern matched.
 */
final readonly class GuardResult
{
    /**
     * @param  list<array{rule:string, category:string, severity:string}>  $findings
     */
    public function __construct(
        public string $text,
        public array $findings = [],
        public bool $blocked = false,
    ) {
    }

    public function suspicious(): bool
    {
        return $this->findings !== [];
    }
}
