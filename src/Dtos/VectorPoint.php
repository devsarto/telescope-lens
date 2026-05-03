<?php

namespace DevSarto\TelescopeLens\Dtos;

/**
 * A single vector point ready to be upserted into the vector store.
 *
 * Payload contains only non-PII metadata. QdrantService::qdrantPayload() further strips
 * it to the minimal external-safe set before sending to the Qdrant HTTP API.
 */
readonly class VectorPoint
{
    public function __construct(
        public string $uuid,
        public array  $vector,
        public array  $payload,
    ) {}

    public function toArray(): array
    {
        return [
            'uuid'    => $this->uuid,
            'vector'  => $this->vector,
            'payload' => $this->payload,
        ];
    }
}
