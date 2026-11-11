<?php

declare(strict_types=1);

namespace App\Services\Session;

/**
 * Read-once flash messages with an optional HTTP lifecycle guard.
 *
 * Messages are marked as consumed after being read (read-once behavior).
 */
final class ArrayFlash implements FlashInterface
{
    /** @var array<string, array<int, string>> */
    private array $messages = [];

    /** @var array<string, bool> */
    private array $consumed = [];

    /** @param null|\Closure(): void $assertWritable */
    public function __construct(private readonly ?\Closure $assertWritable = null)
    {
    }

    public function add(string $key, string $message): void
    {
        ($this->assertWritable)?->__invoke();
        $this->messages[$key] ??= [];

        $this->messages[$key][] = $message;
        $this->consumed[$key] = false;
    }

    /** @return array<int, string> */
    public function get(string $key): array
    {
        ($this->assertWritable)?->__invoke();
        if (! isset($this->messages[$key])) {
            return [];
        }

        $messages = $this->messages[$key];
        unset($this->messages[$key], $this->consumed[$key]);

        return $messages;
    }

    public function has(string $key): bool
    {
        return isset($this->messages[$key]) && ! $this->consumed[$key];
    }

    public function clear(): void
    {
        ($this->assertWritable)?->__invoke();
        $this->messages = [];
        $this->consumed = [];
    }

    /** @param array<int, string> $messages */
    public function set(string $key, array $messages): void
    {
        ($this->assertWritable)?->__invoke();
        $this->messages[$key] = $messages;
        $this->consumed[$key] = false;
    }

    /** @return array<string, array<int, string>> */
    public function all(): array
    {
        ($this->assertWritable)?->__invoke();
        $all = [];

        foreach ($this->messages as $key => $messages) {
            $all[$key] = $messages;
        }

        $this->messages = [];
        $this->consumed = [];

        return $all;
    }

    /**
     * Get all flash data for session persistence without consuming it.
     *
     * @return array<string, array<int, string>>
     */
    public function toArray(): array
    {
        return $this->messages;
    }

    /**
     * Load persisted flash data.
     *
     * @param array<string, array<int, string>> $data
     */
    public function fromArray(array $data): void
    {
        ($this->assertWritable)?->__invoke();
        $this->messages = $data;
        $this->consumed = [];

        foreach (array_keys($data) as $key) {
            $this->consumed[$key] = false;
        }
    }
}
