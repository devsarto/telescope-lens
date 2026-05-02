<?php

namespace DevSarto\TelescopeLens\Contracts;

interface LLMProvider
{
    /**
     * Send a chat completion request and return the raw response text.
     *
     * @throws \RuntimeException on transport or API failure
     */
    public function chat(string $system, string $user, int $maxTokens): string;
}
