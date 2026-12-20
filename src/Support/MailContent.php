<?php

namespace DevSarto\TelescopeLens\Support;

/**
 * Reads a Telescope mail entry's content, in the shape Telescope's MailWatcher writes it:
 * `mailable`, `queued`, `subject`, and the addresses `from`, `to`, `cc`, `bcc`, `replyTo`,
 * each a map of address → name (`{"buyer@example.com": "Buyer"}`).
 */
final class MailContent
{
    /**
     * The addresses of one field. An older shape (and other tools) used a list of
     * {address, name}, or plain addresses.
     *
     * @return list<string>
     */
    public static function addresses(array $content, string $field = 'to'): array
    {
        $value = $content[$field] ?? null;
        if (is_string($value)) {
            return $value !== '' ? [$value] : [];
        }
        if (! is_array($value)) {
            return [];
        }

        $addresses = [];
        foreach ($value as $key => $item) {
            $address = match (true) {
                is_array($item)                    => $item['address'] ?? null,
                is_string($key) && str_contains($key, '@') => $key,
                default                            => $item,
            };
            if (is_string($address) && $address !== '') {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }
}
