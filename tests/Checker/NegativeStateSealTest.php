<?php

declare(strict_types=1);

namespace Vtinnovations\Guardian\Tests\Checker;

use PHPUnit\Framework\TestCase;
use Vtinnovations\Guardian\Checker\PackageSeal;
use Vtinnovations\Guardian\Checker\SealFailure;
use Vtinnovations\Guardian\Service\CanonicalForm;
use Vtinnovations\Guardian\Service\RegistrationPolicy;
use Vtinnovations\Guardian\Tests\Support\LocalSigner;

/**
 * A cryptographically authentic negative entitlement is a successful state
 * update, not a verification failure.
 *
 * The pivotal case: a signed `revoked` package that names a host the issuer has
 * just removed from `license_domains` — the source side of a domain transfer —
 * must open cleanly. The equivalent positive package must still be rejected.
 */
final class NegativeStateSealTest extends TestCase
{
    private const NOW = 1_800_000_000;

    private LocalSigner $signer;

    private PackageSeal $seal;

    protected function setUp(): void
    {
        if (!\function_exists('sodium_crypto_sign_detached')) {
            self::markTestSkipped('ext-sodium is required.');
        }

        $this->signer = new LocalSigner();
        $this->seal   = new PackageSeal($this->signer, new CanonicalForm());
    }

    public function testSignedPositivePackageOpensAsAPositiveState(): void
    {
        $record = $this->open($this->record());

        self::assertTrue($record->isPositive());
        self::assertFalse($record->isNegative());
        self::assertSame('a.example.com', $record->operationHost());
    }

    public function testSignedRevocationWhoseTargetHostWasRemovedFromTheSetOpens(): void
    {
        // a.example.com is intentionally absent from the new authorised set.
        $record = $this->open($this->record([
            'validation_status' => 'revoked',
            'license_version'   => 11,
            'license_domain'    => 'a.example.com',
            'license_domains'   => ['b.example.com'],
        ]));

        self::assertTrue($record->isNegative());
        self::assertSame('a.example.com', $record->operationHost());
        self::assertSame('revoked', $record->status());
    }

    public function testSignedFullRevocationWithAnEmptyAuthorisedSetOpens(): void
    {
        $record = $this->open($this->record([
            'validation_status' => 'revoked',
            'license_version'   => 12,
            'license_domains'   => [],
        ]));

        self::assertTrue($record->isNegative());
        self::assertSame([], $record->hosts());
    }

    public function testExpiredIsAlsoAnAuthenticNegativeState(): void
    {
        $record = $this->open($this->record([
            'validation_status' => 'expired',
            'license_version'   => 13,
            'license_domains'   => ['b.example.com'],
        ]));

        self::assertTrue($record->isNegative());
    }

    public function testPositivePackageWhoseOperationHostIsAbsentIsStillRejected(): void
    {
        $this->expectException(SealFailure::class);

        try {
            $this->open($this->record([
                'license_domain'  => 'a.example.com',
                'license_domains' => ['b.example.com'],
            ]));
        } catch (SealFailure $failure) {
            self::assertSame('host_not_in_set', $failure->category);

            throw $failure;
        }
    }

    public function testEmptyAuthorisedSetIsStillRejectedForAPositiveState(): void
    {
        $this->expectException(SealFailure::class);

        try {
            $this->open($this->record(['license_domains' => []]));
        } catch (SealFailure $failure) {
            self::assertSame('schema_invalid', $failure->category);

            throw $failure;
        }
    }

    private function open(array $document): \Vtinnovations\Guardian\Checker\SealedRecord
    {
        return $this->seal->open(
            $this->signer->package($document),
            'Guardian',
            'guardian',
            RegistrationPolicy::ACCEPTED_TIERS,
        );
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
}
