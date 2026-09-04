<?php

declare(strict_types=1);

namespace Vtinnovations\Guardian\Tests\Cron;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Vtinnovations\Guardian\Checker\PackageSeal;
use Vtinnovations\Guardian\Cron\LeaseRefreshCron;
use Vtinnovations\Guardian\Service\CanonicalForm;
use Vtinnovations\Guardian\Service\HostInventory;
use Vtinnovations\Guardian\Service\RegistrationCoordinator;
use Vtinnovations\Guardian\Service\RegistrationPolicy;
use Vtinnovations\Guardian\Service\RegistrationStore;
use Vtinnovations\Guardian\Tests\Support\LocalSigner;

/**
 * The client half of the signed refresh lease.
 *
 * It must stay silent when nothing needs refreshing and re-run the ordinary
 * authenticated exchange once the signed deadline is within reach — the path
 * that eventually enforces a revocation even when push delivery never arrived.
 */
final class LeaseRefreshCronTest extends TestCase
{
    private string $projectDir;

    private LocalSigner $signer;

    private RegistrationStore $store;

    private HostInventory $inventory;

    protected function setUp(): void
    {
        if (!\function_exists('sodium_crypto_sign_detached')) {
            self::markTestSkipped('ext-sodium is required.');
        }

        $this->projectDir = sys_get_temp_dir() . '/guardian-lease-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/var/updater', 0750, true);

        $this->signer = new LocalSigner();
        $this->store  = new RegistrationStore(
            $this->projectDir,
            new PackageSeal($this->signer, new CanonicalForm()),
            RegistrationPolicy::ACCEPTED_TIERS,
        );

        $connection = $this->createMock(Connection::class);
        $connection->method('fetchFirstColumn')->willReturn(['a.example.com']);
        $this->inventory = new HostInventory($connection, new RequestStack());
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->projectDir);
    }

    public function testNoRecordMeansNoRefresh(): void
    {
        $coordinator = $this->createMock(RegistrationCoordinator::class);
        $coordinator->expects(self::never())->method('refresh');

        ($this->cron($coordinator))('cli');
    }

    public function testRecordWithoutALeaseIsNeverRefreshed(): void
    {
        $this->persist($this->record());

        $coordinator = $this->createMock(RegistrationCoordinator::class);
        $coordinator->expects(self::never())->method('refresh');

        ($this->cron($coordinator))('cli');
    }

    public function testRefreshIsNotAttemptedLongBeforeTheDeadline(): void
    {
        $this->persist($this->record([
            'license_refresh_required_at' => time() + (30 * 86400),
        ]));

        $coordinator = $this->createMock(RegistrationCoordinator::class);
        $coordinator->expects(self::never())->method('refresh');

        ($this->cron($coordinator))('cli');
    }

    public function testRefreshRunsOnceTheDeadlineIsWithinReach(): void
    {
        $this->persist($this->record([
            'license_refresh_required_at' => time() + 3600,
            'license_grace_until'         => time() + (7 * 86400),
        ]));

        $coordinator = $this->createMock(RegistrationCoordinator::class);
        $coordinator->expects(self::once())
            ->method('refresh')
            ->willReturn(['ok' => true, 'category' => 'committed', 'transient' => false]);

        ($this->cron($coordinator))('cli');
    }

    public function testASecondRunInsideTheThrottleWindowDoesNotRefreshAgain(): void
    {
        $this->persist($this->record([
            'license_refresh_required_at' => time() - 100,
            'license_grace_until'         => time() + 86400,
        ]));

        $coordinator = $this->createMock(RegistrationCoordinator::class);
        $coordinator->expects(self::once())
            ->method('refresh')
            ->willReturn(['ok' => false, 'category' => 'transport_error', 'transient' => true]);

        $cron = $this->cron($coordinator);
        $cron('cli');
        $cron('cli'); // throttled
    }

    private function cron(RegistrationCoordinator $coordinator): LeaseRefreshCron
    {
        return new LeaseRefreshCron(
            new RegistrationPolicy($this->store, $this->inventory),
            $coordinator,
            $this->projectDir,
        );
    }

    /** @param array<string, mixed> $document */
    private function persist(array $document): void
    {
        $record = (new PackageSeal($this->signer, new CanonicalForm()))->open(
            $this->signer->package($document),
            'Guardian',
            'guardian',
            RegistrationPolicy::ACCEPTED_TIERS,
        );

        self::assertSame(RegistrationStore::OK, $this->store->commit($record, 'a.example.com'));
        $this->store->invalidate();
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
            'license_domains'     => ['a.example.com'],
            'license_max_domains' => 3,
            'license_package'     => 'pro',
            'license_features'    => [],
            'license_version'     => 10,
            'license_issued_at'   => time() - 86400,
            'license_starts_at'   => time() - 86400,
            'license_expires_at'  => null,
            'license_lifetime'    => true,
            'license_verified_at' => time(),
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
