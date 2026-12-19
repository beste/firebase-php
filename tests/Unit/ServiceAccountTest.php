<?php

declare(strict_types=1);

namespace Kreait\Firebase\Tests\Unit;

use CuyZ\Valinor\Mapper\Configurator\MapKeysToCamelCase;
use CuyZ\Valinor\MapperBuilder;
use CuyZ\Valinor\Normalizer\Format;
use CuyZ\Valinor\NormalizerBuilder;
use Kreait\Firebase\ServiceAccount;
use PHPUnit\Framework\TestCase;

final class ServiceAccountTest extends TestCase
{
    /**
     * @see https://github.com/beste/firebase-php/pull/1034
     */
    public function testItCanBeMappedAndNormalizedToSnakeCase(): void
    {
        $input = [
            'type' => 'service_account',
            'project_id' => 'project-id',
            'client_email' => 'client-email',
            'private_key' => 'private-key',
            'auth_provider_x509_cert_url' => 'https://www.googleapis.com/oauth2/v1/certs',
            'client_x509_cert_url' => 'https://www.googleapis.com/robot/v1/metadata/x509/test',
            'extra_key' => 'ignored',
        ];

        $serviceAccount = (new MapperBuilder())
            ->allowSuperfluousKeys()
            ->configureWith(new MapKeysToCamelCase())
            ->mapper()
            ->map(ServiceAccount::class, $input);

        $this->assertSame('project-id', $serviceAccount->projectId);
        $this->assertSame('https://www.googleapis.com/oauth2/v1/certs', $serviceAccount->authProviderX509CertUrl);
        $this->assertSame('https://www.googleapis.com/robot/v1/metadata/x509/test', $serviceAccount->clientX509CertUrl);

        $normalized = (new NormalizerBuilder())
            ->normalizer(Format::array())
            ->normalize($serviceAccount);

        $this->assertIsArray($normalized);
        $this->assertSame('project-id', $normalized['project_id']);
        $this->assertSame('https://www.googleapis.com/oauth2/v1/certs', $normalized['auth_provider_x509_cert_url']);
        $this->assertSame('https://www.googleapis.com/robot/v1/metadata/x509/test', $normalized['client_x509_cert_url']);
    }
}
