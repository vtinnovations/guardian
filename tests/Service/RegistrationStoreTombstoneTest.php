<?php

declare(strict_types=1);

namespace Vtinnovations\Guardian\Tests\Service;

use PHPUnit\Framework\TestCase;
use Vtinnovations\Guardian\Checker\PackageSeal;
use Vtinnovations\Guardian\Checker\SealedRecord;
use Vtinnovations\Guardian\Service\CanonicalForm;
use Vtinnovations\Guardian\Service\RegistrationPolicy;
use Vtinnovations\Guardian\Service\RegistrationStore;
use Vtinnovations\Guardian\Tests\Support\LocalSigner;

/**
 * Rollback resistance after revocation.
 *
 * The store keeps a self-authenticating tombstone of the highest signed
 * negative state it has ever accepted. Restoring an older, historically valid
 * registration.json from backup must not bring paid entitlement back; only a
 * strictly newer signed valid state can.
 */
final class RegistrationStoreTombstoneTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private string $projectDir;

    private LocalSigner $signer;

    private RegistrationStore $store;

    protected function setUp(): void
    {
        if (!\function_exists('sodium_crypto_sign_detached')) {
            self::markTestSkipped('ext-sodium is required.');
        }

        $this->projectDir = sys_get_temp_dir() . '/guardian-tomb-' . bin2hex(random_bytes(6));
        mkdir($this->projectDir . '/var/updater', 0750, true);

        $this->signer = new LocalSigner();
        $this->store  = new RegistrationStore(
            $this->projectDir,
            new PackageSeal($this->signer, new CanonicalForm()),
            RegistrationPolicy::ACCEPTED_TIERS,
        );
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->projectDir);
    }

    public function testRestoringAnOlderValidFileDoesNotUndoARevocation(): void
    {
        $this->commit($this->record(['license_version' => 10]), true);
        self::assertSame(10, $this->store->current()?->version());

        $backup = $this->snapshotLivePair();

        // Signed revocation at a higher version, target host removed from the set.
        $status = $this->commit($this->record([
            'validation_status' => 'revoked',
            'license_version'   => 11,
            'license_domain'    => 'a.example.com',
            'license_domains'   => ['b.example.com'],
        ]), true);

        self::assertSame(RegistrationStore::OK, $status);
        $this->store->invalidate();
        self::assertTrue($this->store->current()?->isNegative());
        self::assertSame(11, $this->store->tombstoneVersion());

        // Administrator restores the old valid pair from a filesystem backup.
        $this->restoreLivePair($backup);
        $this->store->invalidate();

        $after = $this->store->current();
        self::assertNotNull($after);
        self::assertTrue($after->isNegative(), 'the tombstone must still win');
        self::assertSame(11, $after->version());
    }

    public function testAStrictlyNewerSignedValidStateReinstatesAndClearsTheTombstone(): void
    {
        $this->commit($this->record(['license_version' => 10]), true);
        $this->commit($this->record([
            'validation_status' => 'revoked',
            'license_version'   => 11,
            'license_domains'   => ['b.example.com'],
        ]), true);
        $this->store->invalidate();
        self::assertSame(11, $this->store->tombstoneVersion());

        $status = $this->commit($this->record(['license_version' => 20]), true);
        self::assertSame(RegistrationStore::OK, $status);
        $this->store->invalidate();

        self::assertTrue($this->store->current()?->isPositive());
        self::assertSame(20, $this->store->current()?->version());
        self::assertNull($this->store->tombstoneVersion());
    }

    public function testALowerVersionIsRefusedEvenAgainstTheTombstone(): void
    {
        $this->commit($this->record(['license_version' => 10]), true);
        $this->commit($this->record([
            'validation_status' => 'revoked',
            'license_version'   => 15,
            'license_domains'   => ['b.example.com'],
        ]), true);
        $this->store->invalidate();

        $status = $this->commit($this->record(['license_version' => 12]), true);

        self::assertSame(RegistrationStore::REJECTED_OLDER, $status);
        $this->store->invalidate();
        self::assertTrue($this->store->current()?->isNegative());
    }

    public function testPurgeClearsTheTombstone(): void
    {
        $this->commit($this->record(['license_version' => 10]), true);
        $this->commit($this->record([
            'validation_status' => 'revoked',
            'license_version'   => 11,
            'license_domains'   => ['b.example.com'],
        ]), true);
        $this->store->invalidate();
        self::assertSame(11, $this->store->tombstoneVersion());

        $this->store->purge();
        $this->store->invalidate();

        self::assertNull($this->store->tombstoneVersion());
        self::assertNull($this->store->current());
        self::assertFileDoesNotExist($this->projectDir . '/var/updater/registration.tomb');
    }

    private function commit(array $document, bool $requireNewer): string
    {
        $record = (new PackageSeal($this->signer, new CanonicalForm()))->open(
            $this->signer->package($document),
            'Guardian',
            'guardian',
            RegistrationPolicy::ACCEPTED_TIERS,
        );

        return $this->store->commit($record, 'a.example.com', $requireNewer);
    }

    /** @return array{json: string, seal: string} */
    private function snapshotLivePair(): array
    {
        return [
            'json' => (string) file_get_contents($this->projectDir . '/var/updater/registration.json'),
            'seal' => (string) file_get_contents($this->projectDir . '/var/updater/registration.seal'),
        ];
    }

    /** @param array{json: string, seal: string} $pair */
    private function restoreLivePair(array $pair): void
    {
        file_put_contents($this->projectDir . '/var/updater/registration.json', $pair['json']);
        file_put_contents($this->projectDir . '/var/updater/registration.seal', $pair['seal']);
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
            'license_expires_at'  => self::NOW + (365 * 86400),
            'license_lifetime'    => false,
            'license_verified_at' => self::NOW,
            'free_available'      => true,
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
