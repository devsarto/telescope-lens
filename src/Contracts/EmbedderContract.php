<?php

namespace DevSarto\TelescopeLens\Contracts;

interface EmbedderContract
{
    /**
     * Embed the given text and return a float vector (384 dimensions by default).
     *
     * @return float[]
     */
    public function embed(string $text): array;
}
