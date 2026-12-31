<?php

use DevSarto\TelescopeLens\Contracts\VectorStore;
use DevSarto\TelescopeLens\Services\Embedder;
use DevSarto\TelescopeLens\Services\LLMAdapter;
use DevSarto\TelescopeLens\Services\QdrantService;
use DevSarto\TelescopeLens\Support\EmbeddingModels;
use DevSarto\TelescopeLens\Support\EnvFile;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/*
 * Choosing an AI provider gives a setup that works: a model the provider has, a vector store of
 * that model's dimension, settings that read back as they were typed, requests the API accepts.
 */

/** @param  list<Response>  $responses */
function recordingClient(array $responses, ?array &$sent): Client
{
    $sent  = [];
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));

    return new Client(['handler' => $stack]);
}

function sentJson(array $sent, int $i = 0): array
{
    return json_decode((string) $sent[$i]['request']->getBody(), true) ?? [];
}

function qdrantWith(array $responses, ?array &$sent, string $collection = 'telescope_entries'): QdrantService
{
    $service = new QdrantService(collection: $collection);
    (new ReflectionProperty($service, 'client'))->setValue($service, recordingClient($responses, $sent));

    return $service;
}

// ─── Model and dimension ─────────────────────────────────────────────────────

it('uses a model the provider has, and its dimension', function (array $embedding, string $model, int $dimensions) {
    config(['telescope-lens.embedding' => $embedding]);

    expect(EmbeddingModels::modelFor($embedding['provider']))->toBe($model)
        ->and(EmbeddingModels::dimensions())->toBe($dimensions);
})->with([
    'only the provider is set'          => [['provider' => 'openai', 'model' => null, 'dimensions' => 0], 'text-embedding-3-small', 1536],
    'a config published before 1.4'     => [['provider' => 'openai', 'model' => 'all-MiniLM-L6-v2', 'dimensions' => 384], 'text-embedding-3-small', 1536],
    'the dimension an old wizard wrote' => [['provider' => 'openai', 'model' => 'text-embedding-3-large', 'dimensions' => 1536], 'text-embedding-3-large', 3072],
    'ollama, with a tag'                => [['provider' => 'ollama', 'model' => 'x', 'ollama_model' => 'mxbai-embed-large:latest', 'dimensions' => 0], 'mxbai-embed-large:latest', 1024],
    'hugging face'                      => [['provider' => 'huggingface', 'model' => 'all-MiniLM-L6-v2', 'dimensions' => 0], 'sentence-transformers/all-MiniLM-L6-v2', 384],
    'a model it does not know'          => [['provider' => 'ollama', 'ollama_model' => 'my-model', 'dimensions' => 640], 'my-model', 640],
    'a custom endpoint keeps its own'   => [['provider' => 'custom', 'model' => 'text-embedding-3-large', 'dimensions' => 1024], 'text-embedding-3-large', 1024],
]);

it('sends the provider its own model, and text without secrets', function () {
    config(['telescope-lens.embedding.provider' => 'openai', 'telescope-lens.embedding.model' => null, 'telescope-lens.embedding.openai_api_key' => 'sk-x']);
    $embedder = new Embedder('openai');
    (new ReflectionProperty($embedder, 'http'))->setValue($embedder, recordingClient([new Response(200, [], '{"data":[{"embedding":[0.1]}]}')], $sent));

    $embedder->embed('login failed for jane@example.com with password=hunter2secret');

    expect(sentJson($sent)['model'])->toBe('text-embedding-3-small')
        ->and(sentJson($sent)['input'])->toContain('login failed')->not->toContain('jane@example.com')->not->toContain('hunter2secret');
});

// ─── .env ────────────────────────────────────────────────────────────────────

it('writes a value that reads back exactly as it was typed', function (string $value) {
    $content = EnvFile::set("APP_NAME=Shop\nKEY=old\nLAST=1", 'KEY', $value);
    $content = EnvFile::set($content, 'NEW', $value);

    $read = Dotenv\Dotenv::parse($content);
    expect($read)->toBe(['APP_NAME' => 'Shop', 'KEY' => $value, 'LAST' => '1', 'NEW' => $value])
        ->and($content)->toEndWith("\n");
})->with(['plain', 'with space', 'sk-$1abc\\1', 'a#b', '${APP_NAME}', 'say "hi"', "it's", 'back\\slash', 'base64:ab+/c==', 'https://x.test:6333/a?b=c&d=e', '']);

// ─── Qdrant ──────────────────────────────────────────────────────────────────

it('connects to Qdrant as configured', function (string $url, string $base) {
    config(['telescope-lens.qdrant.url' => $url, 'telescope-lens.qdrant.api_key' => 'k', 'telescope-lens.qdrant.collection' => 'mine', 'telescope-lens.vector_store.driver' => 'qdrant']);

    $service = app(VectorStore::class);
    $client  = (new ReflectionProperty($service, 'client'))->getValue($service);
    expect((string) $client->getConfig('base_uri'))->toBe($base)
        ->and($client->getConfig('headers')['api-key'])->toBe('k')
        ->and((new ReflectionProperty($service, 'collection'))->getValue($service))->toBe('mine');
})->with([
    'cloud'        => ['https://abc.cloud.qdrant.io:6333', 'https://abc.cloud.qdrant.io:6333'],
    'default port' => ['https://abc.cloud.qdrant.io', 'https://abc.cloud.qdrant.io:6333'],
    'local'        => ['http://localhost:6333', 'http://localhost:6333'],
]);

it('creates the collection when there is none, for the model\'s dimension', function () {
    config(['telescope-lens.embedding.provider' => 'openai', 'telescope-lens.embedding.model' => null]);
    $qdrant = qdrantWith([new Response(404), ...array_fill(0, 7, new Response(200, [], '{}'))], $sent, 'mine');

    $qdrant->prepare();

    expect($sent[1]['request']->getMethod())->toBe('PUT')
        ->and((string) $sent[1]['request']->getUri())->toBe('/collections/mine')
        ->and(sentJson($sent, 1)['vectors']['size'])->toBe(1536);
});

it('keeps a collection that fits and refuses one that does not, deleting nothing', function () {
    config(['telescope-lens.embedding.provider' => 'openai', 'telescope-lens.embedding.model' => null]);
    $info = fn (int $size) => new Response(200, [], json_encode(['result' => ['config' => ['params' => ['vectors' => ['size' => $size]]]]]));

    qdrantWith([$info(1536)], $sent)->prepare();
    expect($sent)->toHaveCount(1);

    $other = qdrantWith([$info(384)], $sent);
    expect(fn () => $other->prepare())->toThrow(RuntimeException::class, 'sync-entries --reindex');
    expect($sent)->toHaveCount(1);
});

// ─── The wizard ──────────────────────────────────────────────────────────────

it('uses the choices at once, and says what to do when the store cannot be reached', function () {
    $tmp = sys_get_temp_dir() . '/lens-ai-' . uniqid();
    mkdir($tmp . '/config', 0755, true);
    file_put_contents($tmp . '/.env', 'APP_NAME=Shop');
    $base = app()->basePath();
    app()->setBasePath($tmp);
    app(VectorStore::class); // built from the old settings

    try {
        $this->artisan('telescope-lens:configure')
            ->expectsQuestion('Embedding provider?', 'openai')
            ->expectsQuestion('OpenAI embedding model', 'text-embedding-3-large')
            ->expectsQuestion('OpenAI API key', 'sk-$1#x')
            ->expectsQuestion('Which vector store?', 'qdrant')
            ->expectsQuestion('Qdrant URL', 'https://127.0.0.1:1')
            ->expectsQuestion('Qdrant API key', 'qk')
            ->expectsQuestion('Qdrant collection name', 'mine')
            ->expectsQuestion('LLM for query understanding and root cause?', 'none')
            ->expectsOutputToContain('vector store is not ready')
            ->assertSuccessful();

        expect(Dotenv\Dotenv::parse(file_get_contents($tmp . '/.env')))->toMatchArray([
            'APP_NAME' => 'Shop', 'TELESCOPE_LENS_EMBEDDING_PROVIDER' => 'openai', 'TELESCOPE_LENS_EMBED_DIM' => '3072',
            'OPENAI_API_KEY' => 'sk-$1#x', 'QDRANT_URL' => 'https://127.0.0.1:1', 'QDRANT_COLLECTION' => 'mine',
        ]);
        $store = app(VectorStore::class);
        expect((new ReflectionProperty($store, 'collection'))->getValue($store))->toBe('mine')
            ->and(EmbeddingModels::dimensions())->toBe(3072);
    } finally {
        app()->setBasePath($base);
        (new Illuminate\Filesystem\Filesystem())->deleteDirectory($tmp);
    }
});

// ─── LLM requests ────────────────────────────────────────────────────────────

it('asks each LLM in the form its API takes, with room to think', function (string $driver, string $answer, string $url, string $limit) {
    config(['telescope-lens.llm' => (require __DIR__ . '/../../../config/telescope-lens.php')['llm']]);
    $adapter = new LLMAdapter($driver, 'key', recordingClient([new Response(200, [], $answer)], $sent));

    expect($adapter->chat('system', 'user', 600))->toBe('The cause.');

    $body = sentJson($sent);
    expect((string) $sent[0]['request']->getUri())->toBe($url)
        ->and(data_get($body, $limit))->toBeGreaterThan(1500)
        ->and($body)->not->toHaveKey('response_format');
    if ($driver === 'openai') {
        expect($body)->not->toHaveKey('temperature')->not->toHaveKey('max_tokens');
    }
})->with(function () {
    $openAi = '{"choices":[{"message":{"content":"The cause."}}]}';

    return [
        'openai'      => ['openai', $openAi, 'https://api.openai.com/v1/chat/completions', 'max_completion_tokens'],
        'anthropic'   => ['anthropic', '{"content":[{"type":"thinking","thinking":"","signature":"x"},{"type":"text","text":"The cause."}]}', 'https://api.anthropic.com/v1/messages', 'max_tokens'],
        'gemini'      => ['gemini', '{"candidates":[{"content":{"parts":[{"text":"hm","thought":true},{"text":"The cause."}]}}]}', 'https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent', 'generationConfig.maxOutputTokens'],
        'groq'        => ['groq', $openAi, 'https://api.groq.com/openai/v1/chat/completions', 'max_tokens'],
        'mistral'     => ['mistral', $openAi, 'https://api.mistral.ai/v1/chat/completions', 'max_tokens'],
        'openrouter'  => ['openrouter', $openAi, 'https://openrouter.ai/api/v1/chat/completions', 'max_tokens'],
        'huggingface' => ['huggingface', $openAi, 'https://router.huggingface.co/v1/chat/completions', 'max_tokens'],
    ];
});
