<?php

namespace Lens;

/**
 * Takes secrets and personal data out of what is sent: by the name of the key in input, and by what
 * it looks like in free text. It is a safety net, not a guarantee.
 *
 * Every pattern takes time in proportion to the text, also for text written to make it slow: a
 * repeat is possessive (`++`) or has a small maximum, and a lookbehind lets a run of characters be
 * tried once, not from each of its characters.
 */
final class Mask
{
    public const MASKED = '[redacted]';
    public const FAILED = '[not sent: it could not be masked]';
    private const CUT   = '[cut]';

    /** Looked at past the limit, so that a secret lying across the cut is still recognised. */
    private const MARGIN = 256;

    private const MAX_DEPTH = 8;
    private const MAX_VALUE = 1000;   // bytes of one text in the input

    private const SECRET_KEY = '/passw(?:or)?d|passphrase|pwd|secret|credential|(?:api|access|private)[_-]?key|authorization|cookie'
        . '|(?:token|signature|session[_-]?id)$'
        . '|(?<![a-z])(?:pass|pin|otp|cvv2?|cvc2?|ssn|iban|jwt|card(?:[_-]?(?:number|num|no))?)$/i';

    private const SECRET_NAME = '(?:(?:passw(?:or)?d|passphrase|pwd|secret|token|(?:api|access|private)[_-]?key'
        . '|(?<![a-z])(?:pass|pin|otp|cvv2?|cvc2?|ssn))(?:[_-]?confirmation|[_-]?\d{1,2})?)';

    /** What may stand between a name and its value: `=`, `": "`, `' => '`, `\":\"`, `] => `, `>`. Not `::`. */
    private const IS = '[\\\\"\'`\]]{0,6}+\s*+(?:=>|[=>]|:(?!:))\s*+(?:\[(?=["\'\\\\]))?+';

    private const PATTERNS = [
        '/-----BEGIN [A-Z ]{0,40}PRIVATE KEY-----(?:[^-]++|-(?!----))*+(?:-----END [A-Z ]{0,40}-----)?/' => '[key]',
        '/(?<![A-Za-z0-9])eyJ[\w-]{8,}+(?:\.[\w-]*+){0,4}/' => '[jwt]',
        // The whole header: what follows can be a scheme with its value, or several cookies.
        '/((?:authorization|cookie)' . self::IS . '\\\\?["\']?)(?![\s\[])[^\r\n"\'\\\\]{3,}+/i' => '$1' . self::MASKED,
        '/(?<![A-Za-z0-9])(Bearer|Basic)\s++[\w.~+\/=-]{8,}+/i' => '$1 ' . self::MASKED,
        // Stripe, OpenAI and Anthropic, AWS, Slack, GitHub, GitLab, Google, SendGrid, npm.
        '/(?<![A-Za-z0-9])(?:(?:sk|pk|rk|whsec)[_-][\w-]{16,}+|(?:AKIA|ASIA)[0-9A-Z]{16}|(?:xox[a-z]|xapp)-[\w-]{10,}+'
            . '|gh[pousr]_\w{20,}+|github_pat_\w{20,}+|glpat-[\w-]{16,}+|AIza[\w-]{30,}+|SG\.[\w.-]{20,}+|npm_\w{20,}+)/' => '[key]',
        '/(hooks\.slack\.com\/)[\w\/-]++/' => '$1' . self::MASKED,
        // scheme://user:password@host
        '/(:\/\/[^\s\/:@]*+:)[^\s\/@]++@/' => '$1' . self::MASKED . '@',
        // A value in quotes goes up to its closing quote, spaces included.
        '/(' . self::SECRET_NAME . self::IS . ')(?:'
            . '(\\\\++["\'])(?:[^"\'\\\\]++|\\\\++(?!["\']))++'
            . '|(")(?:[^"\\\\]++|\\\\.)++'
            . '|(\')(?:[^\'\\\\]++|\\\\.)++'
            // "using password: YES" is what a database says, not a password.
            . '|(?!\[|(?:yes|no|null|true|false|none)(?![\w-]))[^\s"\'`,;&<>)}\]]{3,}+'
            . ')/is' => '$1$2$3$4' . self::MASKED,
        '/(?<![\w.+\x80-\xFF-])[\w.+\x80-\xFF-]++(?:@|%40)(?:[A-Za-z0-9\x80-\xFF-]++\.){1,8}[A-Za-z\x80-\xFF]{2,}+/' => '[email]',
        '/(?<![A-Za-z0-9])[A-Fa-f0-9]{40,}+(?![A-Za-z0-9])/' => '[hex]',
        // A long run of small letters, capitals and at least 3 digits is a random token, not a word.
        '/(?<![A-Za-z0-9])(?=(?:[A-Za-z]*+\d){3})(?=[a-z\d]*+[A-Z])(?=[A-Z\d]*+[a-z])[A-Za-z0-9]{32,}+/' => self::MASKED,
    ];

    /** 13 to 19 digits, together or in the groups printed on a card. */
    private const CARD = '/(?<![\w.])(?:[2-6]\d{12,18}|[2-6]\d{3}([ -])\d{4}\1\d{4}\1\d{1,7}|3\d{3}([ -])\d{6}\2\d{5})(?!\w)/';

    /** Free text with its secrets masked, as valid UTF-8 of at most $limit bytes. */
    public static function text(string $text, int $limit): string
    {
        // Only what can be kept is looked at. Masking makes text shorter: when too little is left, look at more.
        for ($window = $limit + self::MARGIN; ; $window *= 4) {
            $masked = self::mask(Utf8::cut($text, $window));
            if ($masked === null || strlen($text) <= $window) {
                return Utf8::cut($masked ?? self::FAILED, $limit);
            }
            $safe = strlen($masked) - self::MARGIN;   // after this it can end in half a secret
            if ($safe >= $limit || $window > 16 * $limit) {
                return Utf8::cut($safe > 0 ? $masked : self::CUT, $safe > 0 ? min($safe, $limit) : $limit);
            }
        }
    }

    private static function mask(string $text): ?string
    {
        $text = preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text);

        return $text === null ? null : preg_replace_callback(self::CARD, static fn (array $m): string => self::isCard($m[0]) ? '[card]' : $m[0], $text);
    }

    /**
     * Input with its secrets masked, long values cut and deep or late ones left out.
     *
     * @param int $bytes about how much to keep
     */
    public static function input(array $input, int $bytes): array
    {
        return self::values($input, false, $bytes, self::MAX_DEPTH);
    }

    private static function values(array $values, bool $isSecret, int &$left, int $depth): array
    {
        $kept = [];
        foreach ($values as $key => $value) {
            if ($left <= 0) {
                $kept['…'] = self::CUT;
                break;
            }
            $secret = $isSecret || (is_string($key) && preg_match(self::SECRET_KEY, $key) !== 0);
            // Two keys can become the same here. The array keeps one: a name used twice is not valid.
            $key  = is_string($key) ? self::text($key, 100) : $key;
            $left -= strlen((string) $key) + 6;   // quotes, colon, comma

            $kept[$key] = is_array($value)
                ? ($depth > 1 ? self::values($value, $secret, $left, $depth - 1) : self::CUT)
                : self::value($value, $secret, $left);
        }

        return $kept;
    }

    private static function value(mixed $value, bool $isSecret, int &$left): string|int|float|bool|null
    {
        // These give nothing away: no value, a flag, one that was masked before.
        if ($value === null || is_bool($value) || (is_string($value) && trim($value, '*') === '')) {
            $value = is_string($value) ? substr($value, 0, 20) : $value;
        } elseif ($isSecret) {
            $value = self::MASKED;
        } elseif (is_string($value)) {
            $value = self::text($value, max(0, min(self::MAX_VALUE, $left)));
        } elseif (is_int($value)) {
            $value = self::isCard((string) $value) ? '[card]' : $value;
        } elseif (! is_float($value) || ! is_finite($value)) {
            $value = Utf8::cut(get_debug_type($value), 100);   // such as the class of an uploaded file
        }
        $left -= is_string($value) ? strlen($value) : 8;

        return $value;
    }

    /** The check digit every card number has. It leaves most other long numbers alone. */
    private static function isCard(string $number): bool
    {
        $digits = strrev(str_replace([' ', '-'], '', $number));
        $length = strlen($digits);
        if ($length < 13 || $length > 19 || $digits[$length - 1] < '2' || $digits[$length - 1] > '6') {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < $length; $i++) {
            $digit = (int) $digits[$i] * ($i % 2 + 1);
            $sum += $digit > 9 ? $digit - 9 : $digit;
        }

        return $sum % 10 === 0;
    }
}
