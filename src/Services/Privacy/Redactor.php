<?php

namespace DevSarto\TelescopeLens\Services\Privacy;

/**
 * Masks secrets and personal data in text before it is sent to an AI provider or an alert
 * channel, and, when asked to, before it is stored.
 *
 * This is a safety net, not a guarantee: it catches the common shapes
 * (e-mail addresses, bearer tokens, API keys, key=value secrets, JWTs, card
 * numbers) and whatever extra patterns the application configures.
 */
class Redactor
{
    /** What a setting, header, field or column that holds a secret is called. */
    private const SECRET_NAME = '[A-Za-z0-9_-]{0,64}(?:password|passwd|passphrase|pwd|secret|token|api[_-]?key|access[_-]?key|private[_-]?key)'
        . '|(?:[A-Za-z0-9_-]{0,64}[_-])?pass';

    private const SECRET_KEY = '/^(?:' . self::SECRET_NAME . '|(?:proxy-)?authorization|(?:set-)?cookie)$/i';

    private const PATTERNS = [
        // JWTs — before the generic rules, which would only catch part of one.
        '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{4,}/' => '[jwt]',
        // Authorization header values.
        '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{8,}/i' => '$1 [redacted]',
        // Well-known key formats: Stripe/OpenAI/Anthropic style, AWS, Slack, GitHub.
        '/\b(?:sk|pk|rk)[-_][A-Za-z0-9_-]{16,}/' => '[key]',
        '/\bAKIA[0-9A-Z]{16}\b/'                  => '[key]',
        '/\bxox[abprs]-[A-Za-z0-9-]{10,}/'        => '[key]',
        '/\bgh[pousr]_[A-Za-z0-9]{20,}/'          => '[key]',
        // password=…, "token": "…", api_key: … (value up to the next delimiter).
        // The name can have a prefix: DB_PASSWORD, access_token, x-api-key, accessToken.
        '/(?<![A-Za-z0-9])(' . self::SECRET_NAME . ')(["\'`]?\s*[:=]\s*["\']?)(?!\[)[^\s"\',;&}\]]{3,}/i' => '$1$2[redacted]',
        // E-mail addresses.
        '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/' => '[email]',
        // Long hex blobs (hashes, session ids, signed payloads).
        '/\b[A-Fa-f0-9]{40,}\b/' => '[hex]',
    ];

    public function enabled(): bool
    {
        return (bool) config('telescope-lens.privacy.redact', true);
    }

    /** Masks when `privacy.redact` is on (the LLM path). */
    public function redact(string $text): string
    {
        return $this->enabled() ? $this->mask($text) : $text;
    }

    /** Always masks, whatever `privacy.redact` says. Callers apply their own switch. */
    public function mask(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        foreach (self::PATTERNS as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        // 13–19 digit runs that pass the Luhn check are card numbers; other long
        // numbers (timestamps, ids) are left alone.
        $text = preg_replace_callback(
            '/\b\d(?:[ -]?\d){12,18}\b/',
            fn (array $m) => $this->passesLuhn(preg_replace('/\D/', '', $m[0]) ?? '') ? '[card]' : $m[0],
            $text,
        ) ?? $text;

        foreach ((array) config('telescope-lens.privacy.redact_patterns', []) as $pattern) {
            if (! is_string($pattern) || $pattern === '') {
                continue;
            }
            // A broken user pattern must not take the feature down.
            $result = @preg_replace($pattern, '[redacted]', $text);
            if ($result !== null) {
                $text = $result;
            }
        }

        return $text;
    }

    /** maskArray() when `privacy.redact` is on (the LLM path). */
    public function redactArray(array $data): array
    {
        return $this->enabled() ? $this->maskArray($data) : $data;
    }

    /** Masks every string in a nested array, and everything under a key that names a secret. Keys are untouched. */
    public function maskArray(array $data): array
    {
        foreach ($data as $key => $value) {
            $secret = is_string($key) && preg_match(self::SECRET_KEY, $key) === 1;

            $data[$key] = match (true) {
                is_array($value)  => $secret ? $this->blank($value) : $this->maskArray($value),
                $secret           => $this->blank([$value])[0],
                is_string($value) => $this->mask($value),
                default           => $value,
            };
        }

        return $data;
    }

    /** Every value replaced, but for those that give nothing away: none, a flag, one masked before (`********`). */
    private function blank(array $values): array
    {
        return array_map(fn ($value) => match (true) {
            is_array($value)                                         => $this->blank($value),
            $value === null, is_bool($value)                         => $value,
            is_string($value) && preg_match('/^\**$/', $value) === 1 => $value,
            default                                                  => '[redacted]',
        }, $values);
    }

    private function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = ! $alt;
        }

        return $digits !== '' && $sum % 10 === 0;
    }
}
