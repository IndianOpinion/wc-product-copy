<?php

declare(strict_types=1);

namespace IndianOpinion\WcProductCopy\Tests\Unit;

use IndianOpinion\LlmJson\Testing\MockTransport;
use IndianOpinion\WcProductCopy\Caller\LlmJsonCaller;
use IndianOpinion\WcProductCopy\Exception\NotConfiguredException;
use IndianOpinion\WcProductCopy\Security\HostGuard;
use IndianOpinion\WcProductCopy\Settings;
use IndianOpinion\WcProductCopy\Tests\TestCase;

/**
 * Issue #14: the generic provider's base URL may not point at a loopback,
 * private, link-local or reserved address unless the operator allows it.
 */
final class BaseUrlGuardTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Never touch real DNS: names containing "intranet" resolve to a
        // private address, every other name to a public one.
        HostGuard::setResolver(static fn (string $host): array => str_contains($host, 'intranet') ? ['10.0.0.5'] : ['93.184.216.34']);
    }

    protected function tearDown(): void
    {
        HostGuard::setResolver(null);
        parent::tearDown();
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function privateUrls(): iterable
    {
        yield 'loopback with port' => ['https://127.0.0.1:8956/wc-product-copy'];
        yield 'other loopback' => ['https://127.0.0.2:8956/v1'];
        yield 'metadata address' => ['https://169.254.169.254/wc'];
        yield 'rfc1918' => ['https://192.168.1.20/v1'];
        yield 'plain http on the lan' => ['http://10.1.2.3:11434/v1'];
        yield 'localhost name' => ['http://localhost:11434/v1'];
        yield 'ipv6 loopback' => ['https://[::1]/v1'];
        yield 'ipv4 mapped ipv6' => ['https://[::ffff:10.0.0.1]/v1'];
        yield 'public name resolving privately' => ['https://llm.intranet.example/v1'];
    }

    /**
     * @dataProvider privateUrls
     */
    public function testAPrivateBaseUrlIsRefusedAtSave(string $url): void
    {
        [$clean, $errors] = Settings::validate(['provider' => 'generic', 'base_url' => $url, 'model' => 'm']);
        $this->assertSame('', $clean['base_url']);
        $this->assertCount(1, array_filter($errors, static fn (string $e): bool => str_starts_with($e, 'The base URL is refused')));
    }

    /**
     * @dataProvider privateUrls
     */
    public function testAPrivateBaseUrlStoredEarlierGetsNoRequest(string $url): void
    {
        $settings = Settings::fromArray(['provider' => 'generic', 'base_url' => $url, 'model' => 'm']);
        $mock = new MockTransport(MockTransport::completion(['x' => 1]));
        try {
            LlmJsonCaller::fromSettings($settings, 'secret-key', $mock);
            $this->fail('A private base URL was accepted.');
        } catch (NotConfiguredException $e) {
            // A literal private host is dropped when the settings load; a
            // name is refused when the caller resolves it.
            $this->assertMatchesRegularExpression('/refused|No base URL/', $e->getMessage());
        }
        $this->assertSame([], $mock->requests());
    }

    public function testLoadingTheSettingsDoesNoLookupAndTheCallerResolvesTheName(): void
    {
        $lookups = 0;
        HostGuard::setResolver(static function (string $host) use (&$lookups): array {
            $lookups++;
            return ['10.0.0.5'];
        });
        $settings = Settings::fromArray(['provider' => 'generic', 'base_url' => 'https://llm.intranet.example/v1', 'model' => 'm']);
        $this->assertSame(0, $lookups, 'reading the settings never waits on DNS');
        $this->assertSame('https://llm.intranet.example/v1', $settings->baseUrl());
        $this->expectExceptionMessage('The base URL is refused');
        LlmJsonCaller::fromSettings($settings, 'secret-key', new MockTransport());
    }

    public function testAPublicBaseUrlIsKeptAndTheOptInAllowsALocalOne(): void
    {
        [$clean, $errors] = Settings::validate(['provider' => 'generic', 'base_url' => 'https://api.example.com/v1', 'model' => 'm']);
        $this->assertSame('https://api.example.com/v1', $clean['base_url']);
        $this->assertSame([], array_filter($errors, static fn (string $e): bool => str_contains($e, 'base URL')));

        add_filter(HostGuard::FILTER, static fn (): bool => true);
        [$clean] = Settings::validate(['provider' => 'generic', 'base_url' => 'http://localhost:11434/v1', 'model' => 'm']);
        $this->assertSame('http://localhost:11434/v1', $clean['base_url']);
        LlmJsonCaller::fromSettings(Settings::fromArray($clean), '', new MockTransport());
    }
}
