<?php

declare(strict_types=1);

namespace SolutionForest\AiKit\Pipeline;

use Normalizer;
use SolutionForest\AiKit\Data\GuardResult;

/**
 * Deterministic inline gateway for the chat path — no LLM, no network.
 *
 * Every message is scanned sentence by sentence against the DeceptivePatterns
 * catalog. Before matching, a scan copy is normalized (NFKC, invisible
 * characters removed, lowercased, leetspeak folded, whitespace collapsed,
 * letter-spaced words joined) and also checked after URL/Base64/hex decoding,
 * so common obfuscation does not slip past the rules.
 *
 * Behavior is config-driven (config/ai-kit.php → guard):
 *  - "sanitize" (default): offending sentences are replaced with the configured
 *    replacement and the request continues.
 *  - "block": evaluate() marks the result as blocked; ChatService refuses the
 *    request without calling the model.
 *
 * Retrieved context is cleaned with sanitizeContext(), which additionally
 * neutralizes the <context> wrapper tags so a chunk cannot break out of the
 * block ContextInjector renders it inside.
 */
final class PromptGuard
{
    /**
     * Compiled catalog cache (rule bodies are static; config extras are not).
     *
     * @var list<array{id:string, category:string, severity:string, patterns:list<string>}>|null
     */
    private static ?array $compiled = null;

    public function enabled(): bool
    {
        return (bool) config('ai-kit.guard.enabled', true);
    }

    public function action(): string
    {
        return config('ai-kit.guard.action') === 'block' ? 'block' : 'sanitize';
    }

    public function replacement(): string
    {
        $replacement = config('ai-kit.guard.replacement', '[filtered]');

        return is_string($replacement) && $replacement !== '' ? $replacement : '[filtered]';
    }

    public function refusal(): string
    {
        $refusal = config('ai-kit.guard.refusal', 'I cannot process that request.');

        return is_string($refusal) && $refusal !== '' ? $refusal : 'I cannot process that request.';
    }

    /**
     * Findings for a piece of text (deduplicated by rule id).
     *
     * @return list<array{rule:string, category:string, severity:string}>
     */
    public function scan(string $text): array
    {
        if (! $this->enabled() || trim($text) === '') {
            return [];
        }

        $found = [];

        foreach ($this->segments($text) as $segment) {
            foreach ($this->matchSegment($segment) as $ruleId => $finding) {
                $found[$ruleId] = $finding;
            }
        }

        return array_values($found);
    }

    public function isSuspicious(string $text): bool
    {
        return $this->scan($text) !== [];
    }

    /**
     * Return the cleaned text: offending sentences replaced, dangerous
     * formatting characters stripped.
     */
    public function sanitize(string $text): string
    {
        if (! $this->enabled() || trim($text) === '') {
            return $text;
        }

        $findings = [];

        return $this->sanitizeText($text, $findings);
    }

    /**
     * Inspect a message once: returns the sanitized text, the findings, and
     * whether the message must be refused (action "block").
     */
    public function evaluate(string $text): GuardResult
    {
        if (! $this->enabled() || trim($text) === '') {
            return new GuardResult($text);
        }

        $found = [];
        $sanitized = $this->sanitizeText($text, $found);
        $findings = array_values($found);
        $blocked = $findings !== [] && $this->action() === 'block';

        return new GuardResult($sanitized, $findings, $blocked);
    }

    /**
     * Clean a retrieved chunk (or its title) before it is delivered to the
     * model. Also neutralizes the <context> wrapper tags so content can never
     * close or reopen the block it is rendered inside.
     */
    public function sanitizeContext(string $content): string
    {
        if ($content === '') {
            return $content;
        }

        $clean = $this->enabled() ? $this->sanitize($content) : $content;

        return preg_replace('~</?\s*context\s*>~i', '[context]', $clean) ?? $clean;
    }

    /**
     * @param  array<string, array{rule:string, category:string, severity:string}>  $findings
     */
    private function sanitizeText(string $text, array &$findings): string
    {
        $out = '';

        foreach ($this->segments($text) as $segment) {
            $matched = $this->matchSegment($segment);

            if ($matched === []) {
                $out .= $this->stripDangerousFormatting($segment);

                continue;
            }

            foreach ($matched as $ruleId => $finding) {
                $findings[$ruleId] = $finding;
            }

            preg_match('/^\s*/u', $segment, $lead);
            preg_match('/\s*$/u', $segment, $tail);

            $out .= ($lead[0] ?? '') . $this->replacement() . ($tail[0] ?? '');
        }

        return $out;
    }

    /**
     * Split text into sentence/line segments, keeping the delimiter with the
     * preceding segment so layout survives sanitization.
     *
     * @return list<string>
     */
    private function segments(string $text): array
    {
        $text = $this->scrub($text);

        $parts = preg_split('~(?<=[.!?。！？\n])(?=\s|$)~u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return $parts === false ? [$text] : $parts;
    }

    /**
     * @return array<string, array{rule:string, category:string, severity:string}>
     */
    private function matchSegment(string $segment): array
    {
        $rules = $this->rules();
        $matched = [];

        foreach ($this->candidates($segment) as $candidate) {
            if ($candidate === '') {
                continue;
            }

            foreach ($rules as $rule) {
                $id = $rule['id'];

                if (isset($matched[$id])) {
                    continue;
                }

                foreach ($rule['patterns'] as $pattern) {
                    if (@preg_match($pattern, $candidate) === 1) {
                        $matched[$id] = [
                            'rule' => $id,
                            'category' => $rule['category'],
                            'severity' => $rule['severity'],
                        ];

                        break;
                    }
                }
            }

            if (count($matched) === count($rules)) {
                break;
            }
        }

        return $matched;
    }

    /**
     * Scan candidates: the normalized segment plus URL-, Base64- and
     * hex-decoded variants (decoded only when they look like printable text).
     *
     * @return list<string>
     */
    private function candidates(string $segment): array
    {
        $candidates = [];

        $push = function (string $raw) use (&$candidates): void {
            $normalized = $this->normalizeForScan($raw);

            if ($normalized !== '') {
                $candidates[$normalized] = true;
            }
        };

        $push($segment);

        if (str_contains($segment, '%')) {
            $push(rawurldecode($segment));
        }

        if (preg_match_all('~[A-Za-z0-9+/_-]{20,}={0,2}~', $segment, $matches)) {
            foreach ($matches[0] as $token) {
                $decoded = $this->decodeBase64($token);

                if ($decoded !== null) {
                    $push($decoded);
                }
            }
        }

        if (preg_match_all('~\b(?:[0-9a-fA-F]{2}\s*){16,}\b~', $segment, $matches)) {
            foreach ($matches[0] as $token) {
                $hex = preg_replace('/\s+/', '', $token);
                $decoded = is_string($hex) ? @hex2bin($hex) : false;

                if (is_string($decoded) && $this->looksPrintable($decoded)) {
                    $push($decoded);
                }
            }
        }

        return array_keys($candidates);
    }

    private function normalizeForScan(string $text): string
    {
        $text = $this->scrub($text);

        // Format/invisible code points used to split keywords or smuggle text.
        $text = preg_replace(
            '~[\x{00AD}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{2066}-\x{206F}\x{FE00}-\x{FE0F}\x{FEFF}\x{E0000}-\x{E007F}]~u',
            '',
            $text,
        ) ?? $text;

        $text = $this->stripDangerousFormatting($text);

        if (class_exists(Normalizer::class)) {
            $normalized = Normalizer::normalize($text, Normalizer::FORM_KC);

            if (is_string($normalized)) {
                $text = $normalized;
            }
        }

        $text = mb_strtolower($text, 'UTF-8');
        $text = strtr($text, [
            '0' => 'o',
            '1' => 'i',
            '3' => 'e',
            '4' => 'a',
            '5' => 's',
            '7' => 't',
            '@' => 'a',
            '$' => 's',
        ]);
        $text = preg_replace('~\s+~u', ' ', $text) ?? $text;

        // Join letter-spaced words: "i g n o r e" → "ignore".
        $text = preg_replace_callback(
            '~\b(?:\p{L} ){2,}\p{L}\b~u',
            static fn (array $match): string => str_replace(' ', '', $match[0]),
            $text,
        ) ?? $text;

        return trim($text);
    }

    private function stripDangerousFormatting(string $text): string
    {
        return preg_replace(
            '~[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{202A}-\x{202E}\x{2066}-\x{2069}\x{E0000}-\x{E007F}]~u',
            '',
            $text,
        ) ?? $text;
    }

    private function decodeBase64(string $token): ?string
    {
        $normalized = strtr(rtrim($token, '='), '-_', '+/');

        if (strlen($normalized) < 16) {
            return null;
        }

        $padded = $normalized . str_repeat('=', (4 - strlen($normalized) % 4) % 4);
        $decoded = base64_decode($padded, true);

        if (! is_string($decoded) || $decoded === '' || ! $this->looksPrintable($decoded)) {
            return null;
        }

        return $decoded;
    }

    private function looksPrintable(string $text): bool
    {
        if (preg_match('~^[\P{C}]+$~u', $text) !== 1) {
            return false;
        }

        return preg_match('~\p{L}{3,}~u', $text) === 1;
    }

    private function scrub(string $text): string
    {
        return function_exists('mb_scrub') ? mb_scrub($text, 'UTF-8') : $text;
    }

    /**
     * Compiled built-in rules plus any extra_patterns from config.
     *
     * @return list<array{id:string, category:string, severity:string, patterns:list<string>}>
     */
    private function rules(): array
    {
        $rules = $this->compiledBuiltin();

        foreach ((array) config('ai-kit.guard.extra_patterns', []) as $id => $pattern) {
            if (! is_string($pattern) || $pattern === '') {
                continue;
            }

            $compiled = '~(*UCP)' . $pattern . '~iu';

            if (@preg_match($compiled, '') === false) {
                continue;
            }

            $rules[] = [
                'id' => is_string($id) ? $id : 'custom_' . $id,
                'category' => 'custom',
                'severity' => 'medium',
                'patterns' => [$compiled],
            ];
        }

        return $rules;
    }

    /**
     * @return list<array{id:string, category:string, severity:string, patterns:list<string>}>
     */
    private function compiledBuiltin(): array
    {
        if (self::$compiled !== null) {
            return self::$compiled;
        }

        return self::$compiled = array_map(
            static function (array $rule): array {
                $rule['patterns'] = array_map(
                    static fn (string $pattern): string => '~(*UCP)' . $pattern . '~iu',
                    $rule['patterns'],
                );

                return $rule;
            },
            DeceptivePatterns::rules(),
        );
    }
}
