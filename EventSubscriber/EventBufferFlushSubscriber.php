<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInsightsBundle\EventSubscriber;

use MauticPlugin\MauticInsightsBundle\Buffer\DeferredOutboundEventQueue;
use MauticPlugin\MauticInsightsBundle\Buffer\MauticEventBuffer;
use MauticPlugin\MauticInsightsBundle\InsightsApiConfig;
use MauticPlugin\MauticInsightsBundle\Service\InsightsApiSendGate;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Drains {@see DeferredOutboundEventQueue} into {@see MauticEventBuffer} then flushes POST {@see InsightsApiConfig::EVENT_NOTIFY_URL}.
 *
 * HTTP: {@see KernelEvents::TERMINATE} only (not response — keep the client response free of Insights I/O).
 * CLI: {@see ConsoleEvents::TERMINATE} for short commands; long-lived workers also interval-drain inside {@see MauticEventBuffer}.
 */
final class EventBufferFlushSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private MauticEventBuffer $mauticEventBuffer,
        private DeferredOutboundEventQueue $deferredOutboundEventQueue,
        private InsightsApiSendGate $insightsApiSendGate,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Before BulkSyncOnEnableSubscriber (-2048): live outbox drain first.
            KernelEvents::TERMINATE => ['onKernelTerminate', -1536],
            ConsoleEvents::TERMINATE => ['onConsoleTerminate', -1536],
        ];
    }

    public function onKernelTerminate(TerminateEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $this->flushOutbound();
    }

    public function onConsoleTerminate(ConsoleTerminateEvent $event): void
    {
        // Always drain on CLI exit (short commands and worker shutdown).
        unset($event);
        $this->flushOutbound();
    }

    private function flushOutbound(): void
    {
        $this->insightsApiSendGate->tick();
        $this->deferredOutboundEventQueue->flushTo($this->mauticEventBuffer);
        $this->mauticEventBuffer->flush();
    }
}
