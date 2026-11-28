<?php

declare(strict_types=1);

namespace MageOS\Agentic\Test\Unit\Model\Ucp;

use MageOS\Agentic\Model\Ucp\JwkCoordinates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * EC JWK coordinates are always the full curve size (RFC 7518 §6.2.1.2), even when OpenSSL drops a
 * leading zero byte.
 */
class JwkCoordinatesTest extends TestCase
{
    /**
     * A P-256 x coordinate whose first byte is zero, as OpenSSL returns it: 31 bytes.
     */
    private const SHORT_X_HEX = 'a610a95a19a01d2fef5768e6f35b935ef04304919b20a5dd195c8123e93b76';

    /**
     * The same coordinate, base64url-encoded without and with its leading zero byte.
     */
    private const SHORT_X = 'phCpWhmgHS_vV2jm81uTXvBDBJGbIKXdGVyBI-k7dg';
    private const PADDED_X = 'AKYQqVoZoB0v71do5vNbk17wQwSRmyCl3RlcgSPpO3Y';

    /**
     * A full-length y coordinate.
     */
    private const Y = 'R792B-I8giM020Da0TWWKWOWfnVygny8563Bq6CJL0A';

    /**
     * @return void
     */
    public function testAShortP256CoordinateIsLeftPaddedToThirtyTwoBytes(): void
    {
        $encoded = (new JwkCoordinates())->encode((string) hex2bin(self::SHORT_X_HEX), 'P-256');

        $this->assertSame(self::PADDED_X, $encoded);
        $this->assertSame("\0" . hex2bin(self::SHORT_X_HEX), $this->decode($encoded));
    }

    /**
     * @return void
     */
    public function testAFullLengthCoordinateIsOnlyEncoded(): void
    {
        $raw = (string) hex2bin('00' . self::SHORT_X_HEX);

        $this->assertSame(self::PADDED_X, (new JwkCoordinates())->encode($raw, 'P-256'));
    }

    /**
     * @return void
     */
    public function testAP384CoordinateIsPaddedToFortyEightBytes(): void
    {
        $encoded = (new JwkCoordinates())->encode(str_repeat("\x01", 47), 'P-384');

        $this->assertSame("\0" . str_repeat("\x01", 47), $this->decode($encoded));
    }

    /**
     * @return void
     */
    public function testACoordinateOnAnUnknownCurveIsOnlyEncoded(): void
    {
        $this->assertSame('AQID', (new JwkCoordinates())->encode("\x01\x02\x03", 'P-521'));
        $this->assertSame('', (new JwkCoordinates())->encode('', 'P-521'));
    }

    /**
     * Base64url uses "-" and "_" instead of "+" and "/", and drops the "=" padding.
     *
     * @return void
     */
    public function testTheEncodingIsUnpaddedBase64Url(): void
    {
        // Standard base64 of these 32 bytes is "+/+/" ten times, then "+/8=".
        $encoded = (new JwkCoordinates())->encode(str_repeat("\xfb\xff\xbf", 10) . "\xfb\xff", 'P-256');

        $this->assertSame(str_repeat('-_-_', 10) . '-_8', $encoded);
    }

    /**
     * A key stored before coordinates were padded is published with its short coordinate padded.
     *
     * @return void
     */
    public function testAStoredShortCoordinateIsPadded(): void
    {
        $jwk = ['kty' => 'EC', 'crv' => 'P-256', 'kid' => 'k', 'use' => 'sig', 'x' => self::SHORT_X, 'y' => self::Y];

        $this->assertSame(
            ['kty' => 'EC', 'crv' => 'P-256', 'kid' => 'k', 'use' => 'sig', 'x' => self::PADDED_X, 'y' => self::Y],
            (new JwkCoordinates())->normalize($jwk)
        );
    }

    /**
     * @return void
     */
    public function testAStoredShortYCoordinateIsPadded(): void
    {
        $jwk = ['kty' => 'EC', 'crv' => 'P-256', 'x' => self::Y, 'y' => self::SHORT_X];

        $this->assertSame(self::PADDED_X, (new JwkCoordinates())->normalize($jwk)['y']);
    }

    /**
     * Keys that need no padding, or that this class does not understand, come back untouched.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function untouchedKeys(): array
    {
        $p256 = static fn (array $members): array => ['kty' => 'EC', 'crv' => 'P-256', ...$members];

        return [
            'full-length coordinates'          => [$p256(['x' => self::PADDED_X, 'y' => self::Y])],
            'full length, stored with padding' => [$p256(['x' => self::PADDED_X . '=', 'y' => self::Y])],
            'an OKP key'                       => [['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => self::SHORT_X]],
            'an EC key on an unknown curve'    => [['kty' => 'EC', 'crv' => 'P-521', 'x' => self::SHORT_X]],
            'no kty'                           => [['crv' => 'P-256', 'x' => self::SHORT_X, 'y' => self::Y]],
            'a non-string curve'               => [['kty' => 'EC', 'crv' => ['P-256'], 'x' => self::SHORT_X]],
            'a coordinate that is not base64'  => [$p256(['x' => 'not base64!', 'y' => self::Y])],
            'an empty coordinate'              => [$p256(['x' => '', 'y' => self::Y])],
            'a non-string coordinate'          => [$p256(['x' => 42, 'y' => self::Y])],
            'no coordinates'                   => [$p256([])],
        ];
    }

    /**
     * @dataProvider untouchedKeys
     * @param array<string, mixed> $jwk
     * @return void
     */
    #[DataProvider('untouchedKeys')]
    public function testAKeyThatNeedsNoPaddingIsReturnedAsStored(array $jwk): void
    {
        $this->assertSame($jwk, (new JwkCoordinates())->normalize($jwk));
    }

    /**
     * @param string $base64Url
     * @return string
     */
    private function decode(string $base64Url): string
    {
        return (string) base64_decode(strtr($base64Url, '-_', '+/'), true);
    }
}
