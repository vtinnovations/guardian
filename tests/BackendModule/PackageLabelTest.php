<?php

declare(strict_types=1);

namespace Vtinnovations\Guardian\Tests\BackendModule;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vtinnovations\Guardian\BackendModule\RegistrationSummary;
use Vtinnovations\Guardian\Checker\SealedRecord;
use Vtinnovations\Guardian\Service\RegistrationPolicy;

/**
 * The package row shows Free, Pro or Demo — nothing else, and never a term.
 *
 * A demo is a time-limited paid record: the issuer's flag is the only thing
 * that tells it from an ordinary Pro, so these cases pin down that the flag is
 * carried all the way to the label, and that nothing else — a lifetime record,
 * a near expiry, the free fallback — is ever read as a demo.
 */
final class PackageLabelTest extends TestCase
{
    private const NOW  = 1_800_000_000;
    private const HOST = 'example.com';

    public function testDemoFlagOnAPaidRecordShowsDemo(): void
    {
        self::assertSame('package_demo', $this->label(['license_package' => 'pro', 'license_is_demo' => true]));
    }

    public function testPaidRecordWithoutTheFlagShowsPro(): void
    {
        self::assertSame('package_pro', $this->label(['license_package' => 'pro']));
    }

    public function testFreeRecordWithoutTheFlagShowsFree(): void
    {
        self::assertSame('package_free', $this->label(['license_package' => 'free']));
    }

    public function testExplicitDemoPackageStringShowsDemo(): void
    {
        // Older vocabulary, flag absent.
        self::assertSame('package_demo', RegistrationSummary::packageKey(false, 'demo'));
    }

    public function testTrialPackageStringShowsDemo(): void
    {
        // This bundle's own older word for a time-limited paid record.
        self::assertSame('package_demo', $this->label(['license_package' => 'trial']));
    }

    public function testLapsedPaidRecordRunningOnTheFreeFallbackShowsFree(): void
    {
        // The free fallback is Free, never Demo — and the fallback flag itself
        // must never be read as a demo marker.
        $state = RegistrationPolicy::decide(
            $this->record([
                'license_package'    => 'pro',
                'license_expires_at' => self::NOW - 1,
                'free_available'     => true,
            ]),
            self::HOST,
            self::NOW
        );

        self::assertFalse($state->isDemo);
        self::assertSame('package_free', RegistrationSummary::packageKey($state->isDemo, 'free'));
    }

    public function testLifetimePaidRecordShowsProNotLifetime(): void
    {
        $key = $this->label([
            'license_package'    => 'pro',
            'license_lifetime'   => true,
            'license_expires_at' => null,
        ]);

        self::assertSame('package_pro', $key);
    }

    #[DataProvider('notTrue')]
    public function testAFlagThatIsNotTrueFallsBackToThePackageString(mixed $value): void
    {
        self::assertSame('package_pro', $this->label(['license_package' => 'pro', 'license_is_demo' => $value]));
        self::assertSame('package_free', $this->label(['license_package' => 'free', 'license_is_demo' => $value]));
    }

    public static function notTrue(): iterable
    {
        yield 'false'  => [false];
        yield 'null'   => [null];
        yield 'string' => ['yes'];
        yield 'int'    => [1];
    }

    public function testARecordWithoutTheKeyBehavesExactlyAsBefore(): void
    {
        $record = $this->record(['license_package' => 'pro']);

        self::assertFalse(property_exists($record->document, 'license_is_demo'));
        self::assertFalse($record->isDemo());
        self::assertSame('package_pro', $this->label(['license_package' => 'pro']));
    }

    public function testAnUnknownPackageStringShowsNothing(): void
    {
        self::assertSame('', RegistrationSummary::packageKey(false, ''));
        self::assertSame('', RegistrationSummary::packageKey(false, 'enterprise'));
    }

    /** @param array<string, mixed> $overrides */
    private function label(array $overrides): string
    {
        $state = RegistrationPolicy::decide($this->record($overrides), self::HOST, self::NOW);

        return RegistrationSummary::packageKey($state->isDemo, $state->tier);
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
            'license_expires_at'  => self::NOW + 86400,
            'license_lifetime'    => false,
            'license_verified_at' => self::NOW,
            'free_available'      => true,
            'signature'           => 'signature-placeholder',
            'validation_status'   => 'valid',
        ], $overrides);

        $bytes = json_encode($document, \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);

        return new SealedRecord($bytes, ['license_version' => $document->license_version], $document);
    }
}
