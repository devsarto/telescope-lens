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

    /*
     * TO ADD A NAME that holds a secret, in input and in text: add it to NAMES, or to LAST_NAMES when it is
     * secret only as the last word. TO ADD THE SHAPE of a token or key: add it to TOKENS.
     *
     * Names are in small letters with a space between words: "api key" is also api_key, api-key, apiKey, API_KEYS.
     * A name counts as whole words: "pin" is in user_pin and pinCode, not in shipping. With a "*" it also counts
     * as the end of a word: "*password" is in dbpassword.
     */

    /** Secret with any words around them: password_confirmation, old_secret_key. */
    private const NAMES = [
        '*password', '*passwd', '*passphrase', 'pwd', 'pass code', 'pass key', 'pass phrase', '*secret', '*credential',
        'pin', 'otp', 'security code', 'cvv', 'cvc', 'credit card', 'card number', 'card num', 'card no', 'iban', 'ssn',
        'api key', 'app key', 'access key', 'private key', 'encryption key', 'signing key', 'jwt', '*token hash', '*token value',
        '*authorization', '*cookie', 'session id', '*sessid',
    ];

    /** Secret only at the end: access_token, not token_type; smtp_pass, not pass_rate; card, not card_type. */
    private const LAST_NAMES = ['*token', '*signature', 'pass', 'card'];

    private const TOKENS = [
        'Stripe, OpenAI, Anthropic' => '(?:sk|pk|rk|whsec)[_-][\w-]{16,}+',
        'AWS'                       => '(?:AKIA|ASIA)[0-9A-Z]{16}',
        'Slack'                     => '(?:xox[a-z]|xapp)-[\w-]{10,}+',
        'GitHub'                    => '(?:gh[pousr]|github_pat)_\w{20,}+',
        'GitLab'                    => 'glpat-[\w-]{16,}+',
        'Google'                    => 'AIza[\w-]{30,}+',
        'SendGrid'                  => 'SG\.[\w.-]{20,}+',
        'npm'                       => 'npm_\w{20,}+',
        'Telegram'                  => '(?:bot)?\d{6,16}:[\w-]{30,}+',
    ];

    /** Of a private key that begins above the text: all before its end. And its lines, when the end is missing too. */
    private const PARTS_OF_KEYS = [
        '/\A(?:[^-]++|-(?!----(?:BEGIN|END) ))*+-----END [A-Z ]{0,40}PRIVATE KEY-----/' => '[key]',
        '/(?<![^\s"\'])[A-Za-z0-9+\/]{60,}+={0,2}(?![^\s"\'\\\\.,;])/'                                    => '[key]',
    ];

    /** What may stand between a name and its value: `=`, `[0]=`, `": "`, `' => '`, `\":\"`, `[]=`, `] => `, `>`. Not `::`. */
    private const IS = '(?:\[["\']?[\w-]{1,40}+["\']?\])?+[\\\\"\'`\[\]]{0,6}+\s*+(?:=>|[=>]|:(?!:))\s*+';

    /** The value after a name. \K keeps what stands before it. */
    private const VALUE = '(?:'
        // In quotes: up to the closing quote, spaces included. "users"."token" is a column.
        . '\\\\++["\']\K(?:[^"\'\\\\]++|\\\\++(?!["\']))++'
        . '|(?!"\w++"\.")"\K(?:[^"\\\\]++|\\\\.)++'
        . '|\'\K(?:[^\'\\\\]++|\\\\.)++'
        // A list or an object, with what is inside it. A bracket in quotes does not end it.
        . '|\K(?<nested>[\[{](?:[^\[\]{}"\\\\]++|\\\\.|"(?:[^"\\\\]++|\\\\.)*+"?|(?&nested))*+[\]}]?)'
        // "using password: YES" is what a database says, not a password.
        // And in "on a.token = b.token" the value is a column.
        . '|(?!(?:yes|no|null|true|false|none)(?![\w-])|[a-z]\w*+\.\w{0,40}?(?:token|password|secret|key|hash)(?![\w.-]))\K[^\s"\'`,;&<>()\[\]{}]{3,}+'
        . ')';

    /**
     * Options of one letter: `mysqldump -pS3cret`, `curl -u name:password`. Of -p only what cannot be a word, a number or
     * a path: not -path, -pix_fmt, -p8080:80 or -p./here. But behind the name of a MySQL program it can be nothing else.
     * name() has put its mark in the place of a colon.
     */
    private const OPTIONS = [
        '/\b(?:mysql|mariadb)[\w-]*+["\']?(?:\s++(?!["\']?-p)[^\s|;&]++){0,20}+\s++["\']?-p' . self::VALUE . '/' => self::MASKED,
        '/(?<![\w-])-p=?+(?![a-z]++(?:[_-][a-z]++)*+(?:[^\w-]|$)|[\d.:-]++(?![^\s"\',;)\]])|[.\/~])' . self::VALUE . '/' => self::MASKED,
        '/(?<![\w-])((?:-[uU]|--user)["\'\s=]{0,4}+(?!\d++:\d++(?!\S))[^\s:"\'\/\x02]++[:\x02])(?!\/\/)[^\s"\']++/' => '$1' . self::MASKED,
    ];

    /** 13 to 19 digits, together or in the groups printed on a card. */
    private const CARD = '/(?<![\w.])(?:[2-6]\d{12,18}|[2-6]\d{3}([ -])\d{4}\1\d{4}\1\d{1,7}|3\d{3}([ -])\d{6}\2\d{5})(?!\w)/';

    /** Free text with its secrets masked, as valid UTF-8 of at most $limit bytes. */
    public static function text(string $text, int $limit): string
    {
        return self::cutAndMask($text, $limit, false);
    }

    /**
     * Some lines of a source file. They keep their numbers: what is masked over several lines leaves as many behind.
     * A private key is recognised too when only a part of it is in these lines.
     */
    public static function code(string $code, int $limit): string
    {
        return self::cutAndMask($code, $limit, true);
    }

    private static function cutAndMask(string $text, int $limit, bool $keepLines): string
    {
        // Only what can be kept is looked at. Masking makes text shorter: when too little is left, look at more.
        for ($window = $limit + self::MARGIN; ; $window *= 4) {
            $masked = self::mask(Utf8::cut($text, $window), $keepLines);
            if ($masked === null || strlen($text) <= $window) {
                return Utf8::cut($masked ?? self::FAILED, $limit);
            }
            $safe = strlen($masked) - self::MARGIN;   // after this it can end in half a secret
            if ($safe >= $limit || $window > 16 * $limit) {
                return Utf8::cut($safe > 0 ? $masked : self::CUT, $safe > 0 ? min($safe, $limit) : $limit);
            }
        }
    }

    /**
     * The name of a command, a job or a route. In `password:reset` the colon is part of the name, or all
     * commands of `password` would count as one. `--password=x` after it is masked as in any text.
     */
    public static function name(string $name, int $limit): string
    {
        $marked = preg_replace_callback('/(?<![^\s"\'])[a-z][\w-]*+(?::[a-z_-]++)++(?![^\s"\'])/i', static fn (array $m): string => str_replace(':', "\x02", $m[0]), $name);

        return str_replace("\x02", ':', self::text($marked ?? $name, $limit));
    }

    /** @return array<string, string> each pattern with what replaces it, in this order */
    private static function patterns(): array
    {
        static $patterns = null;   // made once
        if ($patterns !== null) {
            return $patterns;
        }

        return $patterns = [
            '/-----BEGIN [A-Z ]{0,40}PRIVATE KEY-----(?:[^-]++|-(?!----))*+(?:-----END [A-Z ]{0,40}-----)?/' => '[key]',
            '/(?<![A-Za-z0-9])(?:' . implode('|', self::TOKENS) . ')/' => '[key]',
            '/(?<![A-Za-z0-9])eyJ[\w-]{8,}+(?:\.[\w-]*+){0,4}/' => '[jwt]',
            // The whole header: what follows can be a scheme with its value, or several cookies.
            '/(?:authorization|cookie)' . self::IS . '\K(?![\s\[{])[^\r\n"\'\\\\]{3,}+/i' => self::MASKED,
            '/(?<![A-Za-z0-9])(Bearer|Basic)\s++[\w.~+\/=-]{8,}+/i' => '$1 ' . self::MASKED,
            '/(hooks\.slack\.com\/|discord(?:app)?\.com\/api\/(?:v\d{1,3}\/)?webhooks\/)[\w\/-]++/' => '$1' . self::MASKED,
            // scheme://user:password@host
            '/(:\/\/[^\s\/:@]*+:)[^\s\/@]++@/' => '$1' . self::MASKED . '@',
            ...self::OPTIONS,
            '/' . self::nameInText() . self::IS . self::VALUE . '/is' => self::MASKED,
            '/(?<![\w.+\x80-\xFF-])[\w.+\x80-\xFF-]++(?:@|%40)(?:[A-Za-z0-9\x80-\xFF-]++\.){1,8}[A-Za-z\x80-\xFF]{2,}+/' => '[email]',
            '/(?<![A-Za-z0-9])[A-Fa-f0-9]{40,}+(?![A-Za-z0-9])/' => '[hex]',
            // A long run of small letters, capitals and at least 3 digits is a random token, not a word.
            '/(?<![A-Za-z0-9])(?=(?:[A-Za-z]*+\d){3})(?=[a-z\d]*+[A-Z])(?=[A-Z\d]*+[a-z])[A-Za-z0-9]{32,}+/' => self::MASKED,
        ];
    }

    /** {"name": "password", "value": "..."} */
    private static function pairPattern(): string
    {
        return '/(?<![a-z])(?:name|key)' . self::IS . '\\\\*+["\'][\w.-]{0,40}?' . self::nameInText() . '\\\\*+["\']\s*+,\s*+\\\\*+["\']value'
            . self::IS . self::VALUE . '/is';
    }

    /** --password two, --db-password "two words". Not the option that follows: --password --force */
    private static function optionPattern(): string
    {
        return '/(?<![\w-])--(?:[a-z\d]++-){0,5}?' . self::nameInText() . '\s++(?!--?[a-z])' . self::VALUE . '/is';
    }

    /** What is given to a function, in quotes: env('DB_PASSWORD', 'x'), withToken('x'), withBasicAuth('name', 'x'). Not $token or "". */
    private static function argumentPattern(): string
    {
        return '/(?:\(\s*+["\'][\w.-]{0,60}?' . self::nameInText() . '["\']\s*+,'
            . '|(?<![a-z])(?:with|set)[a-z]{0,20}?(?:token|password|secret|(?:api|access|private)key)\('
            . '|(?<![a-z])with(?:basic|digest)auth\(\s*+(?:"[^"]{0,200}+"|\'[^\']{0,200}+\'|[^\s"\',()]{1,200}+)\s*+,)'
            . '\s*+(?:"\K(?:[^"\\\\]++|\\\\.)++|\'\K(?:[^\'\\\\]++|\\\\.)++)/is';
    }

    /** "InvalidPasswordException: ..." is a class, and "tokens: 512" a count. */
    private static function nameInText(): string
    {
        return '(?:' . self::names(self::NAMES) . '[\w-]{0,40}+(?<!Exception|Error)'
            . '|(?!tokens' . self::IS . '\d++(?![\w.-]))' . self::lastNames() . ')';
    }

    /** The names as a pattern, where a word can start or end at a capital too. */
    private static function names(array $names): string
    {
        $start = '(?-i:(?<![A-Za-z])|(?<=[a-z])(?=[A-Z]))';
        $end   = '(?-i:(?![a-z])(?!(?<=[A-Z])[A-Z](?![a-z])))';
        $whole = array_filter($names, static fn (string $name): bool => $name[0] !== '*');
        $parts = str_replace('*', '', array_diff($names, $whole));

        // $start is there once for all of them: written in front of each it takes half as long again.
        return str_replace(' ', '[ _-]?', '(?:' . implode('|', $parts) . '|' . $start . '(?:' . implode('|', $whole) . '))s?') . $end;
    }

    private static function lastNames(): string
    {
        // laravel_session is a cookie with a secret; "session" alone is usually not one.
        return '(?:' . self::names(self::LAST_NAMES) . '|(?<=[_-])session|(?-i:(?<=[a-z])Session))(?:[_-]?\d{1,2})?';
    }

    private static function mask(string $text, bool $keepLines): ?string
    {
        if ($keepLines) {   // first: the other patterns would take only some of the letters of such a line
            $text = self::replace(self::PARTS_OF_KEYS, $text, true);
        }
        // Few texts have these, and the patterns take long to compile.
        if ($text !== null && stripos($text, 'value') !== false) {
            $text = self::replace([self::pairPattern() => self::MASKED], $text, $keepLines);
        }
        if ($text !== null && str_contains($text, '--')) {
            $text = self::replace([self::optionPattern() => self::MASKED], $text, $keepLines);
        }
        if ($text !== null && str_contains($text, '(')) {
            $text = self::replace([self::argumentPattern() => self::MASKED], $text, $keepLines);
        }
        $text = $text === null ? null : self::replace(self::patterns(), $text, $keepLines);

        return $text === null ? null : preg_replace_callback(self::CARD, static fn (array $m): string => self::isCard($m[0]) ? '[card]' : $m[0], $text);
    }

    /**
     * Which of the two is meant is asked here and not by keeping self::x(...) or preg_replace(...) in a variable: with its JIT
     * on, PHP 8.2 and 8.3 crashed after calling through that.
     *
     * @param array<string, string> $patterns each with what replaces it
     * @param bool $keepLines each replacement has the line ends of what it replaces
     */
    private static function replace(array $patterns, string $text, bool $keepLines): ?string
    {
        if (! $keepLines) {
            return preg_replace(array_keys($patterns), array_values($patterns), $text);
        }
        foreach ($patterns as $pattern => $replacement) {
            $text = preg_replace_callback($pattern, static function (array $m) use ($replacement): string {
                $with = str_replace('$1', $m[1] ?? '', $replacement);

                return $with . str_repeat("\n", max(0, substr_count($m[0], "\n") - substr_count($with, "\n")));
            }, $text);
            if ($text === null) {
                return null;
            }
        }

        return $text;
    }

    /**
     * Input with its secrets masked, long values cut and deep or late ones left out.
     *
     * @param int $bytes about how much to keep
     * @param int $text  the most of one text
     */
    public static function input(array $input, int $bytes, int $text = self::MAX_VALUE): array
    {
        return self::values($input, false, $bytes, self::MAX_DEPTH, $text);
    }

    /** Whether one of the names in a statement or in a key is the name of a secret: its value is then not beside it. */
    public static function namesSecret(string $text): bool
    {
        foreach (preg_split('/\W+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $name) {
            if (self::isSecret($name, null)) {
                return true;
            }
        }

        return false;
    }

    private static function values(array $values, bool $isSecret, int &$left, int $depth, int $longest): array
    {
        $kept = [];
        // ['name' => 'password', 'value' => '...'], as some forms send it.
        $name = $values['name'] ?? $values['key'] ?? null;
        $pair = is_string($name) && isset($values['value']) && self::isSecret($name, $values['value']);
        foreach ($values as $key => $value) {
            if ($left <= 0) {
                $kept['…'] = self::CUT;
                break;
            }
            $secret = $isSecret || (is_string($key) && self::isSecret($key, $value)) || ($pair && $key === 'value');
            // Two keys can become the same here. The array keeps one: a name used twice is not valid.
            $key  = is_string($key) ? self::text($key, 100) : $key;
            $left -= strlen((string) $key) + 6;   // quotes, colon, comma

            $kept[$key] = is_array($value)
                ? ($depth > 1 ? self::values($value, $secret, $left, $depth - 1, $longest) : self::CUT)
                : self::value($value, $secret, $left, $longest);
        }

        return $kept;
    }

    private static function isSecret(string $name, mixed $value): bool
    {
        // No real name is that long, and looking through it takes time.
        if (strlen($name) > 200) {
            return true;
        }
        static $secret = null;   // made once
        $secret ??= '/' . self::names(self::NAMES) . '|' . self::lastNames() . '$/iD';
        $isCount = is_numeric($value) && str_ends_with(strtolower($name), 'tokens');

        return ! $isCount && preg_match($secret, $name) !== 0;
    }

    private static function value(mixed $value, bool $isSecret, int &$left, int $longest): string|int|float|bool|null
    {
        // These give nothing away: no value, a flag, one that was masked before.
        if ($value === null || is_bool($value) || (is_string($value) && strspn($value, '*') === strlen($value))) {
            $value = is_string($value) ? substr($value, 0, 20) : $value;
        } elseif ($isSecret) {
            $value = self::MASKED;
        } elseif (is_string($value)) {
            $value = self::text($value, max(0, min($longest, $left)));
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
