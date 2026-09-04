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

namespace Vtinnovations\Guardian\Tests\Support;

use Vtinnovations\Guardian\Checker\SignatureVerifier;
use Vtinnovations\Guardian\Service\CanonicalForm;

/**
 * A self-contained Ed25519 signer plus the matching {@see SignatureVerifier}.
 *
 * Production pins the vendor's public keys in {@see \Vtinnovations\Guardian\Checker\TrustAnchors},
 * whose private counterpart only exists on V-T.ONE infrastructure — so the
 * positive verification paths (a genuinely signed package, a genuinely signed
 * revocation) cannot be exercised against the real ring. This helper generates
 * a throwaway keypair for the length of a test and produces byte-exact
 * canonical signatures the way the vendor server does, so the client behaviour
 * built on top of verification — negative-state acceptance, the version
 * tombstone, the refresh lease — can be tested end to end.
 *
 * It is test-only and never reaches the container: the interface is aliased to
 * TrustAnchors in production.
 */
final class LocalSigner implements SignatureVerifier
{
    public const KEY_ID = 'vtone-test';

    private readonly string $secretKey;

    private readonly string $publicKey;

    private readonly CanonicalForm $canonical;

    public function __construct()
    {
        $pair            = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($pair);
        $this->publicKey = sodium_crypto_sign_publickey($pair);
        $this->canonical = new CanonicalForm();
    }

    public function isReady(): bool
    {
        return true;
    }

    public function readiness(): string
    {
        return 'ready';
    }

    public function verifyWithKey(string $purpose, string $message, string $signature, string $keyId, string $algorithm, ?int $now = null): string
    {
        if (self::KEY_ID !== $keyId) {
            return 'unknown_signing_key';
        }

        if ('ed25519' !== strtolower(trim($algorithm))) {
            return 'unsupported_algorithm';
        }

        return $this->verify($message, $signature) ? 'ready' : 'signature_rejected';
    }

    public function verifyAny(string $purpose, string $message, string $signature, ?int $now = null): string
    {
        return $this->verify($message, $signature) ? 'ready' : 'signature_rejected';
    }

    /**
     * Builds a transport-shaped signed package around a record.
     *
     * @param array<string, mixed> $document
     */
    public function package(array $document): \stdClass
    {
        $record = (object) $document;

        // Sign the canonical document with its detached `signature` removed,
        // exactly as the vendor server does, then carry the signature inside
        // the persisted bytes.
        $record->signature = $this->sign($this->canonical->detachedMessage($record));

        $bytes = $this->canonical->encode($record);

        $envelope = (object) [
            'project'             => $record->project,
            'project_slug'        => $record->project_slug,
            'license_version'     => $record->license_version,
            'license_md5'         => md5($bytes),
            'generated_at'        => time(),
            'key_id'              => self::KEY_ID,
            'signature_algorithm' => 'ed25519',
        ];
        $envelope->signature = $this->sign($this->canonical->detachedMessage($envelope));

        $package                      = new \stdClass();
        $package->license_payload_b64 = base64_encode($bytes);
        $package->integrity           = $envelope;

        return $package;
    }

    private function sign(string $message): string
    {
        return base64_encode(sodium_crypto_sign_detached($message, $this->secretKey));
    }

    private function verify(string $message, string $signature): bool
    {
        $raw = base64_decode($signature, true);

        if (!\is_string($raw) || \SODIUM_CRYPTO_SIGN_BYTES !== \strlen($raw)) {
            return false;
        }

        return sodium_crypto_sign_verify_detached($raw, $message, $this->publicKey);
    }
}
