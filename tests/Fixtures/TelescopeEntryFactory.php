<?php

namespace DevSarto\TelescopeLens\Tests\Fixtures;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TelescopeEntryFactory
{
    protected string $type = 'request';
    protected ?string $uuid = null;
    protected ?string $batchId = null;
    protected ?string $familyHash = null;
    protected bool $shouldDisplayOnIndex = true;
    protected ?array $content = null;
    protected ?string $createdAt = null;
    protected array $tags = [];
    protected ?string $connection = null;

    public static function new(): self
    {
        return new self();
    }

    public function type(string $type): self
    {
        $clone = clone $this;
        $clone->type = $type;
        return $clone;
    }

    public function uuid(string $uuid): self
    {
        $clone = clone $this;
        $clone->uuid = $uuid;
        return $clone;
    }

    public function batchId(string $batchId): self
    {
        $clone = clone $this;
        $clone->batchId = $batchId;
        return $clone;
    }

    public function familyHash(string $familyHash): self
    {
        $clone = clone $this;
        $clone->familyHash = $familyHash;
        return $clone;
    }

    public function shouldNotDisplayOnIndex(): self
    {
        $clone = clone $this;
        $clone->shouldDisplayOnIndex = false;
        return $clone;
    }

    public function content(array $content): self
    {
        $clone = clone $this;
        $clone->content = $content;
        return $clone;
    }

    public function createdAt(string $createdAt): self
    {
        $clone = clone $this;
        $clone->createdAt = $createdAt;
        return $clone;
    }

    public function withUser(int $userId, string $name = 'Test User', string $email = 'test@example.com'): self
    {
        $clone = clone $this;
        $existingContent = $clone->content ?? $clone->defaultContent();
        $existingContent['user'] = ['id' => $userId, 'name' => $name, 'email' => $email];
        $clone->content = $existingContent;
        $clone->tags[] = 'Auth:' . $userId;
        return $clone;
    }

    public function withTag(string $tag): self
    {
        $clone = clone $this;
        $clone->tags[] = $tag;
        return $clone;
    }

    public function connection(string $connection): self
    {
        $clone = clone $this;
        $clone->connection = $connection;
        return $clone;
    }

    public function create(): object
    {
        $uuid = $this->uuid ?? (string) Str::uuid();
        $batchId = $this->batchId ?? (string) Str::uuid();
        $content = $this->content ?? $this->defaultContent();
        $createdAt = $this->createdAt ?? now()->toDateTimeString();
        $dbConnection = $this->connection ?? 'testing';

        DB::connection($dbConnection)->table('telescope_entries')->insert([
            'uuid'                    => $uuid,
            'batch_id'                => $batchId,
            'family_hash'             => $this->familyHash,
            'should_display_on_index' => $this->shouldDisplayOnIndex,
            'type'                    => $this->type,
            'content'                 => json_encode($content),
            'created_at'              => $createdAt,
        ]);

        foreach ($this->tags as $tag) {
            DB::connection($dbConnection)->table('telescope_entries_tags')->insert([
                'entry_uuid' => $uuid,
                'tag'        => $tag,
            ]);
        }

        return DB::connection($dbConnection)
            ->table('telescope_entries')
            ->where('uuid', $uuid)
            ->first();
    }

    protected function defaultContent(): array
    {
        return match ($this->type) {
            'request'        => $this->requestContent(),
            'query'          => $this->queryContent(),
            'exception'      => $this->exceptionContent(),
            'job'            => $this->jobContent(),
            'log'            => $this->logContent(),
            'cache'          => $this->cacheContent(),
            'command'        => $this->commandContent(),
            'gate'           => $this->gateContent(),
            'model'          => $this->modelContent(),
            'notification'   => $this->notificationContent(),
            'event'          => $this->eventContent(),
            'mail'           => $this->mailContent(),
            'schedule'       => $this->scheduleContent(),
            'redis'          => $this->redisContent(),
            'client_request' => $this->clientRequestContent(),
            default          => ['type' => $this->type],
        };
    }

    protected function requestContent(): array
    {
        return [
            'ip_address'        => '127.0.0.1',
            'uri'               => '/api/v1/orders',
            'method'            => 'GET',
            'controller_action' => 'App\\Http\\Controllers\\OrderController@index',
            'middleware'        => ['web', 'auth'],
            'headers'           => ['accept' => ['application/json']],
            'payload'           => [],
            'session'           => [],
            'response_headers'  => ['content-type' => ['application/json']],
            'response_status'   => 200,
            'response'          => ['data' => []],
            'duration'          => 145,
            'memory'            => 12.5,
        ];
    }

    protected function queryContent(): array
    {
        return [
            'connection' => 'mysql',
            'driver'     => 'mysql',
            'bindings'   => [],
            'sql'        => "select * from `orders` where `status` = 'pending' limit 10",
            'time'       => '45.20',
            'slow'       => false,
            'file'       => 'app/Services/OrderService.php',
            'line'       => 47,
            'hash'       => md5('select orders'),
        ];
    }

    protected function exceptionContent(): array
    {
        return [
            'class'   => 'RuntimeException',
            'file'    => 'app/Services/PaymentService.php',
            'line'    => 145,
            'message' => 'Payment gateway timeout',
            'context' => [],
            'trace'   => [
                ['file' => 'app/Services/PaymentService.php', 'line' => 145],
                ['file' => 'app/Http/Controllers/PaymentController.php', 'line' => 67],
            ],
        ];
    }

    /** As Telescope's JobWatcher records a queued job: the name under `name`, no `displayName`. */
    protected function jobContent(): array
    {
        return [
            'status'     => 'pending',
            'connection' => 'redis',
            'queue'      => 'default',
            'name'       => 'App\\Jobs\\ProcessOrder',
            'tries'      => 3,
            'timeout'    => null,
            'data'       => ['orderId' => 42],
        ];
    }

    /** A job as Telescope leaves it after JobWatcher::recordFailedJob(): the exception is an array. */
    public static function failedJobContent(string $name, string $message): array
    {
        return [
            'status'     => 'failed',
            'connection' => 'redis',
            'queue'      => 'payments',
            'name'       => $name,
            'tries'      => 3,
            'timeout'    => null,
            'data'       => [],
            'exception'  => [
                'message'      => $message,
                'trace'        => [['file' => '/app/app/Jobs/ProcessPayment.php', 'line' => 31]],
                'line'         => 31,
                'line_preview' => [31 => '        throw new GatewayTimeout($response);'],
            ],
        ];
    }

    protected function logContent(): array
    {
        return [
            'level'   => 'error',
            'message' => 'Payment failed: insufficient funds',
            'context' => ['order_id' => 42, 'user_id' => 1],
        ];
    }

    protected function cacheContent(): array
    {
        return [
            'type'       => 'miss',
            'key'        => 'cache:orders:user:5:page:1',
            'value'      => null,
            'expiration' => null,
        ];
    }

    protected function commandContent(): array
    {
        return [
            'command'   => 'queue:work',
            'exit_code' => 0,
            'arguments' => [],
            'options'   => ['--queue' => 'default'],
        ];
    }

    protected function gateContent(): array
    {
        return [
            'ability' => 'view-admin-panel',
            'result'  => 'denied',
            'user'    => ['id' => 5, 'name' => 'Admin User'],
            'arguments' => [],
        ];
    }

    protected function modelContent(): array
    {
        return [
            'model'   => 'App\\Models\\Order',
            'action'  => 'created',
            'changes' => ['status' => 'draft', 'user_id' => 1],
        ];
    }

    protected function notificationContent(): array
    {
        return [
            'notifiable' => 'App\\Models\\User:1',
            'notification' => 'App\\Notifications\\PaymentReceived',
            'channel'    => 'mail',
            'subject'    => 'Payment Received',
            'queued'     => false,
        ];
    }

    /** As Telescope's EventWatcher writes it: listeners as {name: Class@method, queued}. */
    protected function eventContent(): array
    {
        return [
            'name'      => 'App\\Events\\OrderCreated',
            'payload'   => ['order_id' => 42],
            'listeners' => [['name' => 'App\\Listeners\\SendOrderConfirmation@handle', 'queued' => false]],
            'broadcast' => false,
        ];
    }

    protected function mailContent(): array
    {
        return [
            'mailable' => 'App\\Mail\\OrderConfirmation',
            'subject'  => 'Your order has been confirmed',
            // As Telescope's MailWatcher writes them: address => name.
            'from'     => ['noreply@app.com' => 'App'],
            'to'       => ['user@example.com' => 'User'],
            'queued'   => false,
        ];
    }

    protected function scheduleContent(): array
    {
        return [
            'command'     => 'php artisan queue:work',
            'description' => null,
            'expression'  => '* * * * *',
            'timezone'    => 'UTC',
            'user'        => null,
            'output'      => 'No output',
        ];
    }

    protected function redisContent(): array
    {
        return [
            'command' => 'GET',
            'type'    => 'command',
            'time'    => '0.05',
        ];
    }

    protected function clientRequestContent(): array
    {
        return [
            'method'          => 'POST',
            'uri'             => 'https://api.payment.com/charge',
            'headers'         => [],
            'payload'         => ['amount' => 100],
            'response_status' => 200,
            'response'        => ['success' => true],
            'duration'        => 320,
        ];
    }
}
