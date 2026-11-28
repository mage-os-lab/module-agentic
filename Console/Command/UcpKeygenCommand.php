<?php

declare(strict_types=1);

namespace MageOS\Agentic\Console\Command;

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Api\WebsiteRepositoryInterface;
use Magento\Store\Model\ScopeInterface;
use MageOS\Agentic\Model\Ucp\JwkCoordinates;
use MageOS\Agentic\Model\Ucp\UcpConfig;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Generates an ECDSA P-256 (ES256) signing keypair for the UCP profile.
 *
 * The private key PEM is stored encrypted in config; only the public JWK (x/y, no "d") is stored
 * in plain text and printed. The private key is never printed.
 */
class UcpKeygenCommand extends Command
{
    private const OPTION_WEBSITE = 'website';

    /**
     * @param EncryptorInterface $encryptor
     * @param WriterInterface $configWriter
     * @param WebsiteRepositoryInterface $websiteRepository
     * @param JwkCoordinates $coordinates
     * @param string|null $name
     */
    public function __construct(
        private readonly EncryptorInterface $encryptor,
        private readonly WriterInterface $configWriter,
        private readonly WebsiteRepositoryInterface $websiteRepository,
        private readonly JwkCoordinates $coordinates,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    /**
     * @inheritDoc
     */
    protected function configure(): void
    {
        $this->setName('ucp:keygen')
            ->setDescription('Generate an ECDSA P-256 signing keypair for the UCP /.well-known/ucp profile')
            ->addOption(
                self::OPTION_WEBSITE,
                null,
                InputOption::VALUE_REQUIRED,
                'Website ID to store the keypair against; 0 stores it at the default scope',
                '0'
            );

        parent::configure();
    }

    /**
     * @inheritDoc
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $websiteId = $this->resolveWebsiteId((string) $input->getOption(self::OPTION_WEBSITE), $output);
        if ($websiteId === null) {
            return Command::INVALID;
        }

        $resource = $this->createKeyPair();

        if ($resource === false) {
            $output->writeln('<error>Failed to generate EC keypair (OpenSSL EC support unavailable).</error>');
            return Command::FAILURE;
        }

        $privatePem = '';
        if (!openssl_pkey_export($resource, $privatePem)) {
            $output->writeln('<error>Failed to export private key.</error>');
            return Command::FAILURE;
        }

        $details = openssl_pkey_get_details($resource);
        if ($details === false || !isset($details['ec']['x'], $details['ec']['y'])) {
            $output->writeln('<error>Failed to read EC key coordinates.</error>');
            return Command::FAILURE;
        }

        $jwk = [
            'kty' => 'EC',
            'crv' => 'P-256',
            'use' => 'sig',
            'kid' => 'ucp-key-' . date('Y-m'),
            'x'   => $this->coordinates->encode($details['ec']['x'], 'P-256'),
            'y'   => $this->coordinates->encode($details['ec']['y'], 'P-256'),
        ];

        $scope = $websiteId > 0 ? ScopeInterface::SCOPE_WEBSITES : 'default';

        $this->configWriter->save(
            UcpConfig::XML_UCP_SIGNING_PRIVATE,
            $this->encryptor->encrypt($privatePem),
            $scope,
            $websiteId
        );

        $publicJwkJson = (string) json_encode($jwk, JSON_UNESCAPED_SLASHES);
        $this->configWriter->save(
            UcpConfig::XML_UCP_SIGNING_JWK,
            $publicJwkJson,
            $scope,
            $websiteId
        );

        $output->writeln('<info>UCP signing keypair generated for website ' . $websiteId . '.</info>');
        $output->writeln('Public JWK (also stored in config):');
        $output->writeln((string) json_encode($jwk, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        $output->writeln('<comment>Run "bin/magento cache:flush config" for the change to take effect.</comment>');

        return Command::SUCCESS;
    }

    /**
     * Validate the --website option before anything is generated or written.
     *
     * Only a non-negative integer is accepted: a cast would turn "abc" into the default scope and
     * "1junk" into website 1. A website ID must exist, because config rows for a missing website
     * make every storefront request fail once the config cache is rebuilt.
     *
     * @param string $value
     * @param OutputInterface $output
     * @return int|null The website ID (0 = default scope), or null when the value is rejected
     */
    private function resolveWebsiteId(string $value, OutputInterface $output): ?int
    {
        if (preg_match('/\A\d+\z/', $value) !== 1) {
            $output->writeln(\sprintf(
                '<error>--website must be a website ID, or 0 for the default scope; got "%s". '
                . 'Nothing was written.</error>',
                $value
            ));
            return null;
        }

        $websiteId = (int) $value;
        if ($websiteId === 0) {
            return 0;
        }

        try {
            $this->websiteRepository->getById($websiteId);
        } catch (NoSuchEntityException) {
            $output->writeln(\sprintf(
                '<error>Website %d does not exist. Nothing was written.</error>',
                $websiteId
            ));
            return null;
        }

        return $websiteId;
    }

    /**
     * Generate a new EC P-256 keypair.
     *
     * @return \OpenSSLAsymmetricKey|false
     */
    protected function createKeyPair(): \OpenSSLAsymmetricKey|false
    {
        return openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name'       => 'prime256v1',
        ]);
    }
}
