<?php

declare(strict_types=1);

namespace Vtinnovations\Guardian\Tests\Service;

use PHPUnit\Framework\TestCase;
use Vtinnovations\Guardian\Checker\SealedRecord;
use Vtinnovations\Guardian\Service\RegistrationPolicy;
use Vtinnovations\Guardian\Service\RegistrationState;

/**
 * The signed refresh lease.
 *
 * Push delivery of a revocation cannot be guaranteed, so a revocable
 * entitlement also carries an online-refresh obligation. Before the deadline
 * the local state operates normally; a transient failure to refresh keeps
 * protected features alive only through the signed grace window; past that they
 * fail closed exactly as an expiry does.
 */
final class RegistrationPolicyLeaseTest extends TestCase
{
    private const NOW  = 1_800_000_000;
    private const HOST = 'example.com';

    public function testBeforeTheDeadlineTheFullSetIsGranted(): void
    {
        $state = RegistrationPolicy::decide(
            $this->record(['license_refresh_required_at' => self::NOW + 100, 'license_grace_until' => self::NOW + 200]),
            self::HOST,
            self::NOW,
        );

        self::assertSame(RegistrationState::PAID_ACTIVE, $state->state);
        self::assertTrue($state->isPaid());
    }

    public function testWithinTheGraceWindowProtectedFeaturesStillOperate(): void
    {
        $state = RegistrationPolicy::decide(
            $this->record(['license_refresh_required_at' => self::NOW - 100, 'license_grace_until' => self::NOW + 100]),
            self::HOST,
            self::NOW,
        );

        self::assertTrue($state->isPaid());
    }

    public function testAfterGraceAPaidRecordFallsBackWhenTheIssuerAuthorisesIt(): void
    {
        $state = RegistrationPolicy::decide(
            $this->record([
                'license_refresh_required_at' => self::NOW - 200,
                'license_grace_until'         => self::NOW - 100,
                'free_available'              => true,
            ]),
            self::HOST,
            self::NOW,
        );

        self::assertSame(RegistrationState::PAID_FALLBACK, $state->state);
        self::assertSame([RegistrationState::CAP_BACKUP], $state->capabilities);
        self::assertFalse($state->allows(RegistrationState::CAP_UPDATES));
    }

    public function testAfterGraceWithoutAuthorisedFallbackEverythingFailsClosed(): void
    {
        $state = RegistrationPolicy::decide(
            $this->record([
                'license_refresh_required_at' => self::NOW - 200,
                'license_grace_until'         => self::NOW - 100,
                'free_available'              => false,
            ]),
            self::HOST,
            self::NOW,
        );

        self::assertSame(RegistrationState::UNLICENSED, $state->state);
        self::assertSame('lease_refresh_required', $state->reason);
        self::assertSame([], $state->capabilities);
    }

    public function testPastTheDeadlineWithNoGraceFieldFailsClosedImmediately(): void
    {
        $state = RegistrationPolicy::decide(
            $this->record(['license_refresh_required_at' => self::NOW - 1, 'free_available' => false]),
            self::HOST,
            self::NOW,
        );

        self::assertSame(RegistrationState::UNLICENSED, $state->state);
        self::assertSame('lease_refresh_required', $state->reason);
    }

    public function testALifetimeRecordIsStillSubjectToTheLease(): void
    {
        // "lifetime" defers normal expiry, not the refresh obligation.
        $state = RegistrationPolicy::decide(
            $this->record([
                'license_lifetime'            => true,
                'license_expires_at'          => null,
                'license_refresh_required_at' => self::NOW - 10,
                'free_available'              => false,
            ]),
            self::HOST,
            self::NOW,
        );

        self::assertSame(RegistrationState::UNLICENSED, $state->state);
        self::assertSame('lease_refresh_required', $state->reason);
    }

    public function testARecordWithoutLeaseFieldsIsUnaffected(): void
    {
        $state = RegistrationPolicy::decide($this->record(), self::HOST, self::NOW);

        self::assertSame(RegistrationState::PAID_ACTIVE, $state->state);
    }

    /** @param array<string, mixed> $overrides */
    private function record(array $overrides = []): SealedRecord
    {
        $document = (object) array_merge([
            'schema_version'      => 2,
            'project'             => 'Guardian',
            'project_slug'        => 'guardian',
            'license_key'         => 'GUARD-TEST-0001',
            'license_domain'      => self::HOST,
            'license_domains'     => [self::HOST],
            'license_max_domains' => 3,
            'license_package'     => 'pro',
            'license_features'    => [],
            'license_version'     => 7,
            'license_issued_at'   => self::NOW - 86400,
            'license_starts_at'   => self::NOW - 86400,
            'license_expires_at'  => self::NOW + (365 * 86400),
            'license_lifetime'    => false,
            'license_verified_at' => self::NOW,
            'free_available'      => true,
            'signature'           => 'signature-placeholder',
            'validation_status'   => 'valid',
        ], $overrides);

        return new SealedRecord(
            json_encode($document, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR),
            ['license_version' => $document->license_version],
            $document,
        );
    }
}
