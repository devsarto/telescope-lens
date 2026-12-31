<?php

namespace DevSarto\TelescopeLens\Contracts;

/** A vector store that needs something created before the first vector: a column, a collection. */
interface PreparesVectorStore
{
    /**
     * Creates what is missing, for the configured embedding model. Never deletes a vector.
     *
     * @throws \RuntimeException  With what to do about it, when the store cannot be used as it is.
     */
    public function prepare(): void;
}
