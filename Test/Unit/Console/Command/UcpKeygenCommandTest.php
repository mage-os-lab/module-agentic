<?php

declare(strict_types=1);

namespace MageOS\Agentic\Test\Unit\Console\Command;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Api\WebsiteRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use MageOS\Agentic\Console\Command\UcpKeygenCommand;
use MageOS\Agentic\Model\Ucp\JwkCoordinates;
use MageOS\Agentic\Model\Ucp\UcpConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class UcpKeygenCommandTest extends TestCase
{
    /**
     * A test-only P-256 key whose x coordinate starts with a zero byte, so OpenSSL returns 31 bytes.
     * Never use it for anything but this test.
     */
    public const LEADING_ZERO_X_KEY = <<<'PEM'
        -----BEGIN PRIVATE KEY-----
        MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg6BiLgwepk/1okGjg
        69ZZUm9iEUkryXLMgwv+KM1DZHqhRANCAAQAphCpWhmgHS/vV2jm81uTXvBDBJGb
        IKXdGVyBI+k7dke/dgfiPIIjNNtA2tE1liljln51coJ8vOetwaugiS9A
        -----END PRIVATE KEY-----
        PEM;

    private EncryptorInterface&Stub $encryptor;
    private WriterInterface&Stub $writer;
    private WebsiteRepositoryInterface $websites;
    /** @var array<string, array{value:string, scope:string, scopeId:int}> */
    private array $saved = [];

    protected function setUp(): void
    {
        if (!\extension_loaded('openssl')) {
            $this->markTestSkipped('OpenSSL extension required.');
        }

        $this->encryptor = $this->createStub(EncryptorInterface::class);
        $this->encryptor->method('encrypt')->willReturnCallback(static fn (string $v): string => 'ENC:' . $v);

        $this->writer = $this->createStub(WriterInterface::class);
        $this->writer->method('save')->willReturnCallback(
            function (string $path, $value, string $scope, $scopeId): void {
                $this->saved[$path] = ['value' => (string) $value, 'scope' => $scope, 'scopeId' => (int) $scopeId];
            }
        );

        // Websites 1 and 2 exist; any other ID is missing.
        $website = $this->createStub(WebsiteInterface::class);
        $websites = $this->createStub(WebsiteRepositoryInterface::class);
        $websites->method('getById')->willReturnCallback(
            static fn (int $id): WebsiteInterface => \in_array($id, [1, 2], true)
                ? $website
                : throw new NoSuchEntityException()
        );
        $this->websites = $websites;
    }

    /**
     * @param array<string, string> $input
     */
    private function runKeygen(array $input): CommandTester
    {
        $command = new UcpKeygenCommand($this->encryptor, $this->writer, $this->websites, new JwkCoordinates());
        $tester = new CommandTester($command);
        $tester->execute($input);

        return $tester;
    }

    public function testGeneratesPublicJwkWithoutPrivateComponent(): void
    {
        $tester = $this->runKeygen(['--website' => '1']);

        $this->assertSame(0, $tester->getStatusCode());
        $this->assertArrayHasKey(UcpConfig::XML_UCP_SIGNING_JWK, $this->saved);

        $jwk = json_decode($this->saved[UcpConfig::XML_UCP_SIGNING_JWK]['value'], true);
        $this->assertSame('EC', $jwk['kty']);
        $this->assertSame('P-256', $jwk['crv']);
        $this->assertNotSame('', $jwk['x']);
        $this->assertNotSame('', $jwk['y']);
        $this->assertArrayNotHasKey('d', $jwk, 'Stored public JWK must never contain the private key.');
        $this->assertStringStartsWith('ucp-key-', $jwk['kid']);
    }

    public function testPrivateKeyStoredEncryptedAtWebsiteScope(): void
    {
        $this->runKeygen(['--website' => '2']);

        $private = $this->saved[UcpConfig::XML_UCP_SIGNING_PRIVATE];
        $this->assertStringStartsWith('ENC:', $private['value']);
        $this->assertStringContainsString('PRIVATE KEY', $private['value']);
        $this->assertSame(ScopeInterface::SCOPE_WEBSITES, $private['scope']);
        $this->assertSame(2, $private['scopeId']);
    }

    public function testDefaultWebsiteUsesDefaultScope(): void
    {
        $this->runKeygen(['--website' => '0']);

        $this->assertSame('default', $this->saved[UcpConfig::XML_UCP_SIGNING_JWK]['scope']);
    }

    /**
     * Values a cast to int would have silently turned into the default scope or another website.
     *
     * @return array<string, array{0: string}>
     */
    public static function malformedWebsiteIds(): array
    {
        return [
            'letters'          => ['abc'],
            'trailing junk'    => ['1junk'],
            'empty'            => [''],
            'negative'         => ['-1'],
            'decimal'          => ['1.5'],
            'leading space'    => [' 1'],
        ];
    }

    /**
     * @dataProvider malformedWebsiteIds
     * @param string $value
     * @return void
     */
    #[DataProvider('malformedWebsiteIds')]
    public function testAMalformedWebsiteIdIsRejectedBeforeAnythingIsWritten(string $value): void
    {
        $tester = $this->runKeygen(['--website' => $value]);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertSame([], $this->saved);
        $this->assertStringContainsString('--website must be a website ID', $tester->getDisplay());
    }

    /**
     * Config rows for a missing website break every storefront request once the config cache is rebuilt.
     *
     * @return void
     */
    public function testAWebsiteThatDoesNotExistIsRejectedBeforeAnythingIsWritten(): void
    {
        $tester = $this->runKeygen(['--website' => '999']);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertSame([], $this->saved);
        $this->assertStringContainsString('Website 999 does not exist', $tester->getDisplay());
    }

    /**
     * @return void
     */
    public function testAnExistingWebsiteStoresBothKeysAtItsScope(): void
    {
        $tester = $this->runKeygen(['--website' => '1']);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        foreach ([UcpConfig::XML_UCP_SIGNING_PRIVATE, UcpConfig::XML_UCP_SIGNING_JWK] as $path) {
            $this->assertSame(ScopeInterface::SCOPE_WEBSITES, $this->saved[$path]['scope']);
            $this->assertSame(1, $this->saved[$path]['scopeId']);
        }
    }

    /**
     * Website 0 is the default scope, so it is not looked up as a website.
     *
     * @return void
     */
    public function testWithoutAWebsiteTheKeysAreStoredAtTheDefaultScope(): void
    {
        $websites = $this->createMock(WebsiteRepositoryInterface::class);
        $websites->expects($this->never())->method('getById');
        $this->websites = $websites;

        $tester = $this->runKeygen([]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
        $this->assertSame('default', $this->saved[UcpConfig::XML_UCP_SIGNING_PRIVATE]['scope']);
        $this->assertSame(0, $this->saved[UcpConfig::XML_UCP_SIGNING_PRIVATE]['scopeId']);
    }

    /**
     * RFC 7518 §6.2.1.2: a P-256 coordinate is exactly 32 octets, so the leading zero byte OpenSSL
     * drops is restored. Strict consumers such as WebCrypto reject a 31-octet coordinate.
     *
     * @return void
     */
    public function testACoordinateWithALeadingZeroByteIsPaddedToThirtyTwoBytes(): void
    {
        $command = new class (
            $this->encryptor,
            $this->writer,
            $this->websites,
            new JwkCoordinates()
        ) extends UcpKeygenCommand {
            /**
             * @inheritDoc
             */
            protected function createKeyPair(): \OpenSSLAsymmetricKey|false
            {
                return openssl_pkey_get_private(UcpKeygenCommandTest::LEADING_ZERO_X_KEY);
            }
        };
        (new CommandTester($command))->execute(['--website' => '1']);

        $jwk = json_decode($this->saved[UcpConfig::XML_UCP_SIGNING_JWK]['value'], true);
        $this->assertSame('AKYQqVoZoB0v71do5vNbk17wQwSRmyCl3RlcgSPpO3Y', $jwk['x']);
        $this->assertSame('R792B-I8giM020Da0TWWKWOWfnVygny8563Bq6CJL0A', $jwk['y']);
    }
}
