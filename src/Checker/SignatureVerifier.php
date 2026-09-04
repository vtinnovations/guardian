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

namespace Vtinnovations\Guardian\Checker;

/**
 * The narrow verification contract the package seal and the request authorizer
 * depend on.
 *
 * Production wires the single implementation, {@see TrustAnchors}, which pins
 * the vendor's public keys in code. The interface exists so that the parts of
 * the flow built *on top of* verification — negative-state acceptance, the
 * version tombstone, the refresh lease — can be exercised end to end in tests
 * against a locally generated key, without a test seam ever reaching the
 * production ring. It is not a place to add configuration: the only shipped
 * implementation still refuses anything a remote response tries to introduce.
 */
interface SignatureVerifier
{
    /** True when a signed workflow can succeed at all. */
    public function isReady(): bool;

    /** Readiness category. Anything other than {@see TrustAnchors::READY} denies. */
    public function readiness(): string;

    /**
     * Verifies a detached signature against one explicitly named key.
     *
     * @return string a reason token; {@see TrustAnchors::READY} means verified
     */
    public function verifyWithKey(
        string $purpose,
        string $message,
        string $signature,
        string $keyId,
        string $algorithm,
        ?int $now = null,
    ): string;

    /**
     * Verifies a detached signature that does not name its key, against every
     * anchor usable for the purpose.
     *
     * @return string a reason token; {@see TrustAnchors::READY} means verified
     */
    public function verifyAny(string $purpose, string $message, string $signature, ?int $now = null): string;
}
