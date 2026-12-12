<?php

declare(strict_types=1);

namespace MauticPlugin\MauticInsightsBundle\Tests;

use Mautic\PluginBundle\Entity\Integration;
use MauticPlugin\MauticInsightsBundle\Buffer\MauticEventBuffer;
use MauticPlugin\MauticInsightsBundle\InsightsApiConfig;
use MauticPlugin\MauticInsightsBundle\Service\InsightsHttpTokenResolver;
use MauticPlugin\MauticInsightsBundle\Service\InsightsOutboundTokenProvider;
use MauticPlugin\MauticInsightsBundle\Service\InsightsPublishedIntegrationFinder;
use MauticPlugin\MauticInsightsBundle\Service\NoopInsightsApiSendGate;
use MauticPlugin\MauticInsightsBundle\Service\ResilientEventSender;
use MauticPlugin\MauticInsightsBundle\Tests\Stubs\EnabledNopPersistentBuffer;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class MauticEventBufferDrainTest extends TestCase
{
    /**
     * @var list<array{method: string, url: string, options: array<string, mixed>}>
     */
    private array $capturedRequests = [];

    public function testPushDoesNotSendHttpEvenAboveFormerFlushSize(): void
    {
        $client = $this->createCapturingClient();
        $buffer = $this->createBuffer($client, 3600.0);

        for ($i = 0; $i < 150; ++$i) {
            $buffer->push('mautic.email.on_send', ['n' => $i]);
        }

        $this->assertSame([], $this->capturedRequests);

        $buffer->flush();
        $this->assertCount(2, $this->capturedRequests);
        $first = json_decode($this->capturedRequests[0]['options']['body'], true, 512, JSON_THROW_ON_ERROR);
        $second = json_decode($this->capturedRequests[1]['options']['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(100, $first['events']);
        $this->assertCount(50, $second['events']);
    }

    public function testCliIntervalDrainSendsWithoutExplicitFlush(): void
    {
        $this->assertSame('cli', \PHP_SAPI, 'PHPUnit must run as CLI for interval drain');

        $client = $this->createCapturingClient();
        $buffer = $this->createBuffer($client, 0.05);

        $buffer->push('mautic.email.on_send', ['n' => 1]);
        $this->assertSame([], $this->capturedRequests, 'first push only starts the interval clock');

        usleep(60_000);
        $buffer->push('mautic.email.on_send', ['n' => 2]);

        $this->assertNotSame([], $this->capturedRequests);
        $decoded = json_decode($this->capturedRequests[0]['options']['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(2, $decoded['events']);
    }

    public function testFlushDrainsDurableBacklogWhenMemoryEmpty(): void
    {
        $client = $this->createCapturingClient();
        $persistent = new EnabledNopPersistentBuffer();
        $persistent->append([
            [
                'event' => 'mautic.backlog',
                'ts' => '2026-01-01T00:00:00.000000Z',
                'channel' => 'stored',
            ],
        ]);

        $buffer = $this->createBuffer($client, 3600.0, $persistent);
        $buffer->flush();

        $this->assertCount(1, $this->capturedRequests);
        $decoded = json_decode($this->capturedRequests[0]['options']['body'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('mautic.backlog', $decoded['events'][0]['event']);
        $this->assertSame('stored', $decoded['events'][0]['channel']);
    }

    private function createCapturingClient(): MockHttpClient
    {
        $this->capturedRequests = [];

        return new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $this->capturedRequests[] = [
                'method' => $method,
                'url' => $url,
                'options' => $options,
            ];

            return new MockResponse('{}', ['http_code' => 200]);
        });
    }

    private function createBuffer(
        MockHttpClient $client,
        float $drainIntervalSeconds,
        ?EnabledNopPersistentBuffer $persistent = null,
    ): MauticEventBuffer {
        $integration = new Integration(true, [], InsightsApiConfig::NAME, [
            InsightsApiConfig::HTTP_TOKEN_FIELD => 'test-token',
        ]);
        $finder = InsightsPublishedIntegrationFinder::createForTest($integration);
        $sender = new ResilientEventSender($client, new NullLogger(), 1, 0);
        $tokenProvider = new InsightsOutboundTokenProvider($finder, new InsightsHttpTokenResolver(null), null);

        return new MauticEventBuffer(
            $sender,
            $tokenProvider,
            $persistent ?? new EnabledNopPersistentBuffer(),
            new NoopInsightsApiSendGate(),
            $drainIntervalSeconds
        );
    }
}
