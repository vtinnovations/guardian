<?php

declare(strict_types=1);

namespace Vtinnovations\Guardian\Tests\Service;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Vtinnovations\Guardian\Checker\PackageSeal;
use Vtinnovations\Guardian\External\ExchangeJournal;
use Vtinnovations\Guardian\External\RegistryClient;
use Vtinnovations\Guardian\External\ServiceEndpoints;
use Vtinnovations\Guardian\Service\CanonicalForm;
use Vtinnovations\Guardian\Service\HostInventory;
use Vtinnovations\Guardian\Service\RegistrationCoordinator;
use Vtinnovations\Guardian\Service\RegistrationPolicy;
use Vtinnovations\Guardian\Service\RegistrationState;
use Vtinnovations\Guardian\Service\RegistrationStore;
use Vtinnovations\Guardian\Service\SystemLogger;
use Vtinnovations\Guardian\Tests\Support\LocalSigner;

/**
 * The vendor-initiated update path, end to end from the authenticated request
 * envelope down to the entitlement the installation ends up with.
 *
 * The request-signature layer is exercised in {@see \Vtinnovations\Guardian\Tests\Security\RequestAuthorizerTest};
 * here the request is taken as already authenticated and the focus is the
 * coordinator's own checks: header/body agreement, replay, the positive vs.
 * negative domain rule, version monotonicity and the resulting state.
 */
final class RegistrationCoordinatorPushTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private LocalSigner $signer;

    private string $projectDir;

    protected function setUp(): void
    {
        if (!\function_exists('sodium_crypto_sign_detached')) {
            self::markTestSkipped('ext-sodium is required.');
        }

        if (!class_exists(\Contao\CoreBundle\Monolog\ContaoContext::class)) {
            self::markTestSkipped('contao/core-bundle is required for SystemLogger.');
        }

        $this->signer     = new LocalSigner();
        $this->projectDir = sys_get_temp_dir() . '/guardian-coord-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/var/updater', 0750, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->projectDir);
    }

    public function testAValidPositivePushActivatesThePaidState(): void
    {
        $coordinator = $this->coordinator(['a.example.com', 'www.example.com']);

        $result = $coordinator->applyPush(...$this->push($this->record(['license_version' => 10])));

        self::assertSame(200, $result['status']);
        self::assertSame('updated', $result['body']['status']);
        self::assertSame(10, $result['body']['license_version']);
        self::assertSame(RegistrationState::PAID_ACTIVE, $this->freshPolicy()->state()->state);
    }

    public function testASignedRevocationWhoseTargetHostWasRemovedDisablesEntitlement(): void
    {
        $coordinator = $this->coordinator(['a.example.com', 'www.example.com']);
        $coordinator->applyPush(...$this->push($this->record(['license_version' => 10])));

        $result = $coordinator->applyPush(...$this->push($this->record([
            'validation_status' => 'revoked',
            'license_version'   => 11,
            'license_domain'    => 'a.example.com',
            'license_domains'   => ['b.example.com'],
        ])));

        self::assertSame(200, $result['status']);
        self::assertSame('updated', $result['body']['status']);
        self::assertSame(11, $result['body']['license_version']);

        $state = $this->freshPolicy()->state();
        self::assertSame(RegistrationState::UNLICENSED, $state->state);
        self::assertSame([], $state->capabilities);
        self::assertTrue($state->hasAuthenticRecord);
    }

    public function testExactReplayReturnsAlreadyProcessed(): void
    {
        $coordinator = $this->coordinator(['a.example.com']);
        [$auth, $raw] = $this->push($this->record(['license_version' => 10]));

        $first  = $coordinator->applyPush($auth, $raw);
        $second = $coordinator->applyPush($auth, $raw);

        self::assertSame('updated', $first['body']['status']);
        self::assertSame(200, $second['status']);
        self::assertSame('already_processed', $second['body']['status']);
        self::assertSame(10, $second['body']['license_version']);
    }

    public function testSameRequestIdWithADifferentBodyIsRejected(): void
    {
        $coordinator = $this->coordinator(['a.example.com']);
        [$auth, $raw] = $this->push($this->record(['license_version' => 10]));
        $coordinator->applyPush($auth, $raw);

        [, $otherRaw] = $this->push($this->record(['license_version' => 11]), $auth['requestId'], $auth['nonce'] . 'x', $auth['timestamp']);
        $result       = $coordinator->applyPush($auth, $otherRaw);

        self::assertSame(409, $result['status']);
    }

    public function testALowerVersionPushIsRefused(): void
    {
        $coordinator = $this->coordinator(['a.example.com']);
        $coordinator->applyPush(...$this->push($this->record(['license_version' => 10])));

        $result = $coordinator->applyPush(...$this->push($this->record(['license_version' => 9])));

        self::assertSame(409, $result['status']);
        self::assertSame(RegistrationState::PAID_ACTIVE, $this->freshPolicy()->state()->state);
    }

    public function testRevocationStillLandsAfterTheHostHasLeftTheConfiguredInventory(): void
    {
        // Bind on a.example.com ...
        $this->coordinator(['a.example.com'])->applyPush(...$this->push($this->record(['license_version' => 10])));

        // ... then DNS moves on: the inventory no longer lists it, but the
        // bound host recorded at activation still identifies this install.
        $result = $this->coordinator([])->applyPush(...$this->push($this->record([
            'validation_status' => 'revoked',
            'license_version'   => 11,
            'license_domain'    => 'a.example.com',
            'license_domains'   => ['b.example.com'],
        ])));

        self::assertSame(200, $result['status']);
        self::assertSame('updated', $result['body']['status']);
    }

    public function testAPositivePushForAnUnconfiguredHostIsRejected(): void
    {
        $result = $this->coordinator(['other.example.com'])->applyPush(...$this->push($this->record([
            'license_domain'  => 'a.example.com',
            'license_domains' => ['a.example.com', 'www.example.com'],
            'license_version' => 10,
        ])));

        self::assertSame(403, $result['status']);
        self::assertNull($this->freshPolicy()->record());
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * @param list<string> $domains
     */
    private function coordinator(array $domains): RegistrationCoordinator
    {
        $canonical = new CanonicalForm();
        $seal      = new PackageSeal($this->signer, $canonical);
        $store     = new RegistrationStore($this->projectDir, $seal, RegistrationPolicy::ACCEPTED_TIERS);
        $inventory = $this->inventory($domains);

        return new RegistrationCoordinator(
            new RegistryClient($this->createMock(HttpClientInterface::class), new ServiceEndpoints(), $canonical),
            $seal,
            $store,
            new RegistrationPolicy($store, $inventory),
            $inventory,
            new ExchangeJournal($this->projectDir),
            $canonical,
            new SystemLogger(),
        );
    }

    private function freshPolicy(): RegistrationPolicy
    {
        $store = new RegistrationStore(
            $this->projectDir,
            new PackageSeal($this->signer, new CanonicalForm()),
            RegistrationPolicy::ACCEPTED_TIERS,
        );

        return new RegistrationPolicy($store, $this->inventory(['a.example.com', 'www.example.com']));
    }

    /** @param list<string> $domains */
    private function inventory(array $domains): HostInventory
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn($domains);

        return new HostInventory($connection, new RequestStack());
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array{0: array{requestId: string, nonce: string, timestamp: int}, 1: string}
     */
    private function push(array $document, ?string $requestId = null, ?string $nonce = null, ?int $timestamp = null): array
    {
        $requestId ??= 'req-' . bin2hex(random_bytes(6));
        $nonce     ??= 'nonce-' . bin2hex(random_bytes(6));
        $timestamp ??= time();

        $package = $this->signer->package($document);

        $body = [
            'action'              => 'license_update',
            'project'             => 'Guardian',
            'project_slug'        => 'guardian',
            'product_id'          => 'vt-guardian',
            'request_id'          => $requestId,
            'timestamp'           => $timestamp,
            'nonce'               => $nonce,
            'domain'              => (string) ($document['license_domain'] ?? 'a.example.com'),
            'license_payload_b64' => $package->license_payload_b64,
            'integrity'           => $package->integrity,
        ];

        return [
            ['requestId' => $requestId, 'nonce' => $nonce, 'timestamp' => $timestamp],
            json_encode($body, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
        ];
    }

    /** @param array<string, mixed> $overrides */
    private function record(array $overrides = []): array
    {
        return array_merge([
            'schema_version'      => 2,
            'project'             => 'Guardian',
            'project_slug'        => 'guardian',
            'license_key'         => 'GUARD-TEST-0001',
            'license_domain'      => 'a.example.com',
            'license_domains'     => ['a.example.com', 'www.example.com'],
            'license_max_domains' => 3,
            'license_package'     => 'pro',
            'license_features'    => [],
            'license_version'     => 10,
            'license_issued_at'   => self::NOW - 86400,
            'license_starts_at'   => self::NOW - 86400,
            'license_expires_at'  => null,
            'license_lifetime'    => true,
            'license_verified_at' => self::NOW,
            'free_available'      => false,
            'validation_status'   => 'valid',
        ], $overrides);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }

            $child = $path . '/' . $entry;
            is_dir($child) ? $this->removeTree($child) : @unlink($child);
        }

        @rmdir($path);
    }
}
