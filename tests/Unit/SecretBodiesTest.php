<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Tests\Unit\Support\TraceDump;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every request body or argument that can carry a secret (a connection key, a client secret, an SMTP
 * password, a webhook address, a new user's details) stays out of the trace of a failed call.
 */
final class SecretBodiesTest extends TestCase
{
    use TraceDump;

    private const SECRET = 'test-secret-value-zzz';
    private const ID = '00000000-0000-4000-8000-000000000001';

    private string $ignoreArgs;

    protected function setUp(): void
    {
        $this->ignoreArgs = (string) ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0');
    }

    protected function tearDown(): void
    {
        ini_set('zend.exception_ignore_args', $this->ignoreArgs);
    }

    /** @return array<string,array{0:\Closure(\IntelligenceCloud\Client):mixed}> */
    public static function calls(): array
    {
        $s = self::SECRET;
        $url = "https://hooks.example.com/ic/$s";
        return [
            'createConnector' => [fn ($c) => $c->connectors->createConnector(self::ID, ['name' => 'n', 'type' => 'netsapiens', 'config' => ['api_key' => $s]], false)],
            'updateConnector' => [fn ($c) => $c->connectors->updateConnector(self::ID, self::ID, ['config' => ['api_key' => $s]])],
            'testConnector' => [fn ($c) => $c->connectors->testConnector(self::ID, ['type' => 'netsapiens', 'config' => ['api_key' => $s]])],
            'saveResellerSmtpSettings' => [fn ($c) => $c->resellers->saveResellerSmtpSettings(self::ID, ['smtp_password' => $s])],
            'connectIdentityProvider' => [fn ($c) => $c->sso->connectIdentityProvider(self::ID, ['client_secret' => $s])],
            'saveAfterCallWebhook' => [fn ($c) => $c->webhooks->saveAfterCallWebhook(self::ID, ['webhook_url' => $url, 'enabled' => true])],
            'testFirstAlertWebhook' => [fn ($c) => $c->firstAlert->testFirstAlertWebhook(self::ID, ['url' => $url])],
            'saveFirstAlertConfig' => [fn ($c) => $c->firstAlert->saveFirstAlertConfig(self::ID, ['webhook_url' => $url, 'connector_mappings' => []])],
            'createCompanyUser' => [fn ($c) => $c->users->createCompanyUser(self::ID, ['email' => "$s@example.com", 'first_name' => 'A', 'last_name' => 'B', 'role' => 'frontline_user'])],
            'setAfterCallWebhook' => [fn ($c) => $c->intelligence->setAfterCallWebhook(self::ID, $url)],
            'setFirstAlertWebhook' => [fn ($c) => $c->intelligence->setFirstAlertWebhook(self::ID, $url)],
            'testFirstAlertWebhook (helper)' => [fn ($c) => $c->intelligence->testFirstAlertWebhook(self::ID, $url)],
        ];
    }

    #[DataProvider('calls')]
    public function testAFailedCallKeepsTheSecretOutOfTheTrace(\Closure $call): void
    {
        $api = new FakeApi();
        $client = $api->client();
        $api->failNext(status: 400);
        $failure = null;
        try {
            $call($client);
        } catch (\Throwable $e) {
            $failure = $e;
        }
        self::assertNotNull($failure, 'the call must fail');
        self::assertStringNotContainsString(self::SECRET, self::everything($failure));
    }

    #[DataProvider('calls')]
    public function testANetworkFailureKeepsTheSecretOutOfTheTrace(\Closure $call): void
    {
        $api = new FakeApi();
        $client = $api->client(maxRetries: 0);
        $api->failNext(network: 'read_timeout');
        $failure = null;
        try {
            $call($client);
        } catch (\Throwable $e) {
            $failure = $e;
        }
        self::assertNotNull($failure, 'the call must fail');
        self::assertStringNotContainsString(self::SECRET, self::everything($failure));
    }
}
