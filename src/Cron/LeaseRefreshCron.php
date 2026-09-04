<?php

declare(strict_types=1);

/*
 * Guardian
 *
 * Package: vtinnovations/guardian
 * Copyright: V&T Innovations Team
 * Licence: LGPL-3.0-or-later
 * Website: https://www.v-t.one
 */

namespace Vtinnovations\Guardian\Cron;

use Contao\CoreBundle\DependencyInjection\Attribute\AsCronJob;
use Vtinnovations\Guardian\Service\RegistrationCoordinator;
use Vtinnovations\Guardian\Service\RegistrationPolicy;

/**
 * Keeps the signed refresh lease honoured.
 *
 * Server-initiated push cannot on its own guarantee that a revocation reaches
 * an installation — it may be offline, firewalled or have moved DNS. The signed
 * record therefore carries a refresh deadline, and this job is the client half
 * of that contract: once the deadline is near, it re-runs the ordinary
 * authenticated exchange with V-T.ONE.
 *
 * It is deliberately thin. It decides *when* a refresh is due and then hands
 * off to the coordinator, which already treats a transport failure as
 * non-destructive (whatever was valid stays valid, but only until the signed
 * grace cutoff — {@see RegistrationPolicy::decide()} enforces that) and a
 * signed negative response as an authoritative tombstone.
 */
#[AsCronJob('hourly')]
final class LeaseRefreshCron
{
    /**
     * Start refreshing this long before the deadline, so a few failed attempts
     * still have room to succeed before protected features are affected.
     */
    private const LEAD_SECONDS = 21600;

    /** Shortest gap between two attempts, guarding against double scopes. */
    private const MIN_INTERVAL = 1800;

    public function __construct(
        private readonly RegistrationPolicy $policy,
        private readonly RegistrationCoordinator $coordinator,
        private readonly string $projectDir,
    ) {
    }

    public function __invoke(string $scope): void
    {
        unset($scope);

        $record = $this->policy->record();

        if (null === $record) {
            return;
        }

        $refreshAt = $record->refreshRequiredAt();

        if (null === $refreshAt || time() < $refreshAt - self::LEAD_SECONDS) {
            return;
        }

        if (!$this->attemptDue()) {
            return;
        }

        $this->recordAttempt();

        // Non-destructive by contract: a network failure changes nothing here,
        // and the grace window in the entitlement policy is what eventually
        // closes the door if this never succeeds.
        $this->coordinator->refresh();
    }

    private function attemptDue(): bool
    {
        $raw  = @file_get_contents($this->attemptFile());
        $last = \is_string($raw) ? (int) trim($raw) : 0;

        return time() - $last >= self::MIN_INTERVAL;
    }

    private function recordAttempt(): void
    {
        $dir = $this->projectDir . '/var/updater';

        if (!is_dir($dir)) {
            @mkdir($dir, 0750, true);
        }

        if (false !== @file_put_contents($this->attemptFile(), (string) time(), \LOCK_EX)) {
            @chmod($this->attemptFile(), 0600);
        }
    }

    private function attemptFile(): string
    {
        return $this->projectDir . '/var/updater/lease.attempt';
    }
}
