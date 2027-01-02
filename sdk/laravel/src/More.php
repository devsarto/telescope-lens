<?php

namespace Lens\Laravel;

use BackedEnum;
use DateTimeInterface;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\Request;
use Lens\Mask;
use Symfony\Component\HttpFoundation\Response;
use UnitEnum;

/**
 * What goes with a message only when the application asks for it, because it can be about a person: LENS_SEND. Message masks
 * the secrets in all of it.
 */
final class More
{
    public const CHOICES = ['headers', 'ip', 'session', 'responses', 'query_values', 'cache_values', 'mails', 'events', 'jobs', 'models', 'calls'];

    /** These say nothing about a person, and go with each request. */
    private const HEADERS = ['accept', 'accept-language', 'cache-control', 'content-length', 'content-type', 'host', 'user-agent', 'x-requested-with'];

    /** These have the address of the visitor. */
    private const ADDRESSES = ['forwarded', 'x-forwarded-for', 'x-real-ip', 'x-client-ip', 'x-cluster-client-ip', 'cf-connecting-ip', 'cf-connecting-ipv6', 'true-client-ip', 'fastly-client-ip'];

    /** PHP puts the password of a login by the browser here, under a name that Mask does not know. */
    private const PASSWORDS = ['php-auth-pw', 'php-auth-digest'];

    /** Where Laravel keeps whole sessions, jobs and values of the cache: of these none is sent with a statement. */
    private const PRIVATE_TABLES = '/\b(?:sessions|cache|jobs|failed_jobs|job_batches)\b/i';

    private const MAX_BODY  = 64 * 1024;
    private const MAX_STEP  = 24 * 1024;   // about what is held of one step until the end of the work: some more than is sent
    private const MAX_ITEMS = 50;
    private const MAX_DEPTH = 4;

    /** @var array<string, true> */
    private readonly array $chosen;

    /** @param list<string> $chosen of CHOICES, or "all" */
    public function __construct(array $chosen = [])
    {
        $this->chosen = array_fill_keys(in_array('all', $chosen, true) ? self::CHOICES : array_intersect(self::CHOICES, $chosen), true);
    }

    public function has(string $choice): bool
    {
        return isset($this->chosen[$choice]);
    }

    public function ofRequest(Request $request, ?Response $response): array
    {
        return array_filter([
            'headers'          => $this->headers($request->headers->all()),
            'ip_address'       => $this->has('ip') ? $request->ip() : null,
            'session'          => $this->has('session') && $request->hasSession() ? self::values($request->session()->all(), self::MAX_BODY) : null,
            'response_headers' => $response === null ? null : $this->headers($response->headers->all()),
            'response'         => $this->has('responses') && $response !== null ? self::body($response->getContent(), (string) $response->headers->get('Content-Type')) : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /** @return array<string, string> */
    private function headers(array $headers): array
    {
        $headers = $this->has('headers') ? $headers : array_intersect_key($headers, array_flip(self::HEADERS));
        $headers = $this->has('ip') ? $headers : array_diff_key($headers, array_flip(self::ADDRESSES));

        return array_fill_keys(array_keys(array_intersect_key($headers, array_flip(self::PASSWORDS))), Mask::MASKED)
            + array_map(static fn (array $values): string => implode(', ', $values), $headers);
    }

    /** @return array{bindings?: array} */
    public function ofQuery(string $sql, array $bindings): array
    {
        if ($bindings === [] || ! $this->has('query_values')) {
            return [];
        }

        return ['bindings' => preg_match(self::PRIVATE_TABLES, $sql) === 0 && ! Mask::namesSecret($sql) ? self::values($bindings) : array_fill(0, min(count($bindings), self::MAX_ITEMS), Mask::MASKED)];
    }

    public function ofCall(\Illuminate\Http\Client\Request $request, ?ClientResponse $response): array
    {
        if (! $this->has('calls')) {
            return [];
        }
        $more = ['request_headers' => $this->headersOfCall($request->headers()), 'payload' => self::payload($request)];
        if ($response !== null) {
            $more += ['response_headers' => $this->headersOfCall($response->headers()), 'response' => self::answer($response)];
        }

        return array_filter($more);
    }

    /** Nothing of a large one, which would have to be read as a whole. */
    private static function payload(\Illuminate\Http\Client\Request $request): array
    {
        if (($request->toPsrRequest()->getBody()->getSize() ?? PHP_INT_MAX) > self::MAX_BODY) {
            return [];
        }
        $values = $request->data();
        if (! $request->isMultipart()) {
            return self::values($values);
        }
        // Each part says its name beside its content, where Mask does not look for it.
        $parts = [];
        foreach ($values as $name => $part) {
            $isPart = is_array($part) && isset($part['name']);
            $parts[$isPart ? (string) $part['name'] : $name] = $isPart ? (isset($part['filename']) ? 'file' : $part['contents'] ?? null) : $part;
        }

        return self::values($parts);
    }

    /** The beginning of it. Where the application goes on reading stays as it was, and a download is not taken into the memory. */
    private static function answer(ClientResponse $response): array|string|null
    {
        $type = $response->header('Content-Type');
        $body = $response->toPsrResponse()->getBody();
        if (! self::isText($type) || ! $body->isSeekable() || ! $body->isReadable()) {
            return null;
        }
        $at = $body->tell();
        try {
            $body->rewind();

            return self::body(Utils::copyToString($body, self::MAX_STEP + 1), $type, self::MAX_STEP);
        } finally {
            $body->seek($at);
        }
    }

    private static function isText(string $type): bool
    {
        return preg_match('~json|^text/|xml~i', $type) === 1;
    }

    private function headersOfCall(array $headers): array
    {
        return array_map(static fn (array $values): string => implode(', ', $values), $headers);
    }

    /** Only what can be read: an object or a list of JSON, or a text. */
    private static function body(string|false $body, string $type, int $limit = self::MAX_BODY): array|string|null
    {
        if ($body === false || $body === '' || ! self::isText($type)) {
            return null;
        }
        if (strlen($body) > $limit) {
            // Half of it is no JSON any more, and in a text the names of its secrets are looked for as well.
            return substr($body, 0, $limit);
        }
        $values = str_contains($type, 'json') ? json_decode($body, true) : null;

        return is_array($values) ? $values : $body;
    }

    /** @return array{value?: mixed} nothing when the key names a secret: Mask looks at names, and here the name is not beside the value */
    public static function ofValue(string $key, mixed $value): array
    {
        if (Mask::namesSecret($key)) {
            return ['value' => Mask::MASKED];
        }

        return self::values(['value' => is_object($value) && ! $value instanceof Model && ! $value instanceof DateTimeInterface && ! $value instanceof UnitEnum ? self::properties($value) : $value]);
    }

    /** What an event or a job has in its properties, also in those that only its class can read. Without the empty ones. */
    public static function properties(object $of): array
    {
        $properties = [];
        foreach ((array) $of as $name => $value) {
            $name = substr((string) $name, (int) strrpos("\0{$name}", "\0"));
            if ($value !== null && $value !== [] && $value !== '') {
                $properties[$name] = $value;
            }
        }

        return self::values($properties);
    }

    /** As it can be written down, without asking a database or the application for anything. */
    public static function values(array $values, int $bytes = self::MAX_STEP): array
    {
        return self::kept($values, self::MAX_DEPTH, $bytes);
    }

    private static function kept(array $values, int $depth, int &$left): array
    {
        $kept = [];
        foreach (array_slice($values, 0, self::MAX_ITEMS, true) as $name => $value) {
            if ($left <= 0) {
                break;
            }
            $value = match (true) {
                $value instanceof Model             => $depth > 1 ? self::kept(self::attributes($value), $depth - 1, $left) : $value::class,
                $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
                $value instanceof BackedEnum        => $value->value,
                $value instanceof UnitEnum          => $value->name,
                is_object($value)                   => $value::class,
                is_array($value)                    => $depth > 1 ? self::kept($value, $depth - 1, $left) : 'array',
                is_string($value) && preg_match('/^\$(?:2[abxy]|argon2)/', $value) === 1 => Mask::MASKED,
                default                             => $value,
            };
            if (is_string($value) && strlen($value) > $left) {
                $value = substr($value, 0, $left);
            }
            $left -= strlen((string) $name) + (is_string($value) ? strlen($value) : 8);
            $kept[$name] = $value;
        }

        return $kept;
    }

    /** As the database has them: a cast or an accessor is code of the application. What the model hides stays hidden. */
    public static function attributes(Model $model, ?array $of = null): array
    {
        return array_diff_key($of ?? $model->getAttributes(), array_flip($model->getHidden()));
    }
}
