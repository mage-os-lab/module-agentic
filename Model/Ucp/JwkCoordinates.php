<?php

declare(strict_types=1);

namespace MageOS\Agentic\Model\Ucp;

/**
 * Fixed-length `x`/`y` coordinates for EC JWKs.
 *
 * RFC 7518 §6.2.1.2 and §6.2.1.3 require each coordinate to be the full size of the curve: 32 octets
 * for P-256, 48 for P-384. OpenSSL returns coordinates as unsigned integers without leading zero
 * bytes, so about one P-256 key in 128 has a 31-octet coordinate, which strict consumers such as
 * WebCrypto reject.
 */
class JwkCoordinates
{
    /**
     * Coordinate size in octets, per curve.
     */
    private const SIZES = ['P-256' => 32, 'P-384' => 48];

    /**
     * Base64url-encode a raw coordinate, left-padded with zero bytes to the curve's size.
     *
     * @param string $coordinate Unsigned big-endian bytes, as OpenSSL returns them
     * @param string $crv JWK curve name
     * @return string
     */
    public function encode(string $coordinate, string $crv): string
    {
        $size = self::SIZES[$crv] ?? 0;

        return rtrim(strtr(base64_encode(str_pad($coordinate, $size, "\0", STR_PAD_LEFT)), '+/', '-_'), '=');
    }

    /**
     * Pad the coordinates of a stored EC JWK that was written with short ones.
     *
     * Coordinates that already have the full size are returned exactly as stored.
     *
     * @param array<string,mixed> $jwk
     * @return array<string,mixed>
     */
    public function normalize(array $jwk): array
    {
        $crv = $jwk['crv'] ?? null;
        if (($jwk['kty'] ?? null) !== 'EC' || !\is_string($crv) || !isset(self::SIZES[$crv])) {
            return $jwk;
        }

        foreach (['x', 'y'] as $member) {
            $value = $jwk[$member] ?? null;
            // phpcs:ignore Magento2.Functions.DiscouragedFunction -- decodes a base64url JWK member
            $raw = \is_string($value) ? base64_decode(strtr($value, '-_', '+/'), true) : false;
            if ($raw !== false && $raw !== '' && \strlen($raw) < self::SIZES[$crv]) {
                $jwk[$member] = $this->encode($raw, $crv);
            }
        }

        return $jwk;
    }
}
