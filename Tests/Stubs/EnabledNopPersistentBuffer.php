<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInsightsBundle\Tests\Stubs;

use MauticPlugin\MauticInsightsBundle\Buffer\EventBufferLoadResult;
use MauticPlugin\MauticInsightsBundle\Buffer\PersistentEventBufferInterface;

/**
 * Always-enabled in-memory durable buffer for unit tests: supports spill via {@see append()} and
 * {@see loadAndLock()} so {@see \MauticPlugin\MauticInsightsBundle\Buffer\MauticEventBuffer} can
 * exercise the outbox path without the filesystem.
 */
final class EnabledNopPersistentBuffer implements PersistentEventBufferInterface
{
    /** @var list<array<string, mixed>> */
    private array $store = [];

    private bool $locked = false;

    public function isEnabled(): bool
    {
        return true;
    }

    public function append(array $payloads): void
    {
        if ([] === $payloads) {
            return;
        }
        array_push($this->store, ...$payloads);
    }

    public function loadAndLock(): EventBufferLoadResult
    {
        if ($this->locked) {
            return new EventBufferLoadResult([], false);
        }

        $this->locked = true;

        return new EventBufferLoadResult($this->store, true);
    }

    public function clear(): void
    {
        $this->store = [];
        $this->locked = false;
    }
}
