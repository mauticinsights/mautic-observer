<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInsightsBundle\Tests\EventSubscriber;

use MauticPlugin\MauticInsightsBundle\Buffer\DeferredOutboundEventQueue;
use MauticPlugin\MauticInsightsBundle\EventSubscriber\EventBufferFlushSubscriber;
use MauticPlugin\MauticInsightsBundle\Service\NoopInsightsApiSendGate;
use MauticPlugin\MauticInsightsBundle\Tests\Support\CapturingBufferTestSupport;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;

final class EventBufferFlushSubscriberFunctionalTest extends TestCase
{
    use CapturingBufferTestSupport;

    public function testRegistersTerminateEventsOnly(): void
    {
        $map = EventBufferFlushSubscriber::getSubscribedEvents();
        $this->assertArrayHasKey(KernelEvents::TERMINATE, $map);
        $this->assertArrayHasKey(ConsoleEvents::TERMINATE, $map);
        $this->assertArrayNotHasKey(KernelEvents::RESPONSE, $map);
    }

    public function testKernelTerminateFlushesBufferToEventApi(): void
    {
        $client = $this->createCapturingEventHttpClient();
        $buffer = $this->createMauticEventBufferForTests($client);

        $expectedRow = [
            'event' => 'mautic.custom.probe',
            'channel' => 'test',
        ];

        $flushSubscriber = new EventBufferFlushSubscriber($buffer, new DeferredOutboundEventQueue(), new NoopInsightsApiSendGate());
        $kernel = $this->createMock(HttpKernelInterface::class);
        $request = Request::create('/');

        $buffer->push('mautic.custom.probe', ['channel' => 'test']);

        $flushSubscriber->onKernelTerminate(new TerminateEvent($kernel, $request, new Response()));

        $rows = $this->flushBufferAndGetNormalizedEventRows($buffer);
        $this->assertSame([$expectedRow], $rows);
    }

    public function testConsoleTerminateFlushesBufferToEventApi(): void
    {
        $client = $this->createCapturingEventHttpClient();
        $buffer = $this->createMauticEventBufferForTests($client);
        $flushSubscriber = new EventBufferFlushSubscriber($buffer, new DeferredOutboundEventQueue(), new NoopInsightsApiSendGate());

        $buffer->push('mautic.custom.probe', ['channel' => 'cli']);

        $command = $this->createMock(Command::class);
        $flushSubscriber->onConsoleTerminate(new ConsoleTerminateEvent(
            $command,
            new ArrayInput([]),
            new NullOutput(),
            0
        ));

        $rows = $this->flushBufferAndGetNormalizedEventRows($buffer);
        $this->assertSame([
            [
                'event' => 'mautic.custom.probe',
                'channel' => 'cli',
            ],
        ], $rows);
    }
}
