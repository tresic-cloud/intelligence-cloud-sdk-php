<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit;

use IntelligenceCloud\Accounts\CustomerSpec;
use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Auth\InMemoryTokenStore;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\ApiError;
use IntelligenceCloud\Exception\ApiKeyNotAllowedError;
use IntelligenceCloud\Exception\AuthError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Internal\ApiKey;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Tests\Unit\Support\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ApiKeyTest extends TestCase
{
    /** @return array{valid:list<string>,invalid:list<array{name:string,key:string}>} */
    private static function vectors(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/api_key_vectors.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function key(): string
    {
        return self::vectors()['valid'][0];
    }

    /** @return array<string,array{0:string}> */
    public static function validKeys(): array
    {
        $out = [];
        foreach (self::vectors()['valid'] as $i => $k) {
            $out["valid $i"] = [$k];
        }
        return $out;
    }

    /** @return array<string,array{0:string}> */
    public static function invalidKeys(): array
    {
        $out = [];
        foreach (self::vectors()['invalid'] as $v) {
            $out[$v['name']] = [$v['key']];
        }
        return $out;
    }

    #[DataProvider('validKeys')]
    public function testValidVectorsPass(string $key): void
    {
        self::assertTrue(ApiKey::isValid($key));
        $ic = $this->scripted([], null, ['email' => null, 'password' => null, 'tokenStore' => null, 'apiKey' => $key]);
        self::assertSame('api_key', $ic->authMethod());
    }

    #[DataProvider('invalidKeys')]
    public function testInvalidVectorsAreRefusedBeforeAnyRequest(string $key): void
    {
        self::assertFalse(ApiKey::isValid($key));
        try {
            $this->scripted([], null, ['email' => null, 'password' => null, 'tokenStore' => null, 'apiKey' => $key]);
            self::fail('accepted');
        } catch (InvalidRequestError $e) {
            self::assertStringContainsString('copied whole', $e->getMessage());
            if (strlen($key) > 20) {
                self::assertStringNotContainsString(substr($key, 25, 20), $e->getMessage());
            }
        }
        self::assertSame([], $this->history);
    }

    private function keyed(array $responses, array $opts = []): Client
    {
        return $this->scripted($responses, null, $opts + ['email' => null, 'password' => null, 'tokenStore' => null, 'apiKey' => self::key()]);
    }

    public function testTheKeyGoesOnEveryRequestWithoutSigningIn(): void
    {
        $ic = $this->keyed([self::json(200, ['data' => []]), self::json(200, ['data' => []])]);
        $ic->locations->listCompanyLocations('00000000-0000-4000-8000-000000000001');
        $ic->account->getMe();
        self::assertSame(['GET /companies/00000000-0000-4000-8000-000000000001/locations', 'GET /me'], $this->sent());
        foreach ([0, 1] as $i) {
            self::assertSame('Bearer ' . self::key(), $this->request($i)->getHeaderLine('Authorization'));
        }
    }

    public function testA401WithAKeyIsFinal(): void
    {
        $ic = $this->keyed([self::json(401, ['error' => ['code' => 'API_KEY_INVALID', 'message' => 'The API key cannot be used.']], ['WWW-Authenticate' => 'Bearer error="invalid_token"'])]);
        try {
            $ic->account->getMe();
            self::fail('no error');
        } catch (AuthError $e) {
            self::assertSame('API_KEY_INVALID', $e->errorCode);
            self::assertSame(401, $e->status);
        }
        self::assertSame(['GET /me'], $this->sent()); // no retry, no sign-in
    }

    public function testA403FromThePlatformNamesTheOperation(): void
    {
        $ic = $this->keyed([self::json(403, ['error' => ['code' => 'API_KEY_NOT_ALLOWED', 'message' => 'API keys cannot be used for this request.', 'request_id' => 'r1']])]);
        try {
            $ic->companies->getCompanySecuritySettings('00000000-0000-4000-8000-000000000001');
            self::fail('no error');
        } catch (ApiKeyNotAllowedError $e) {
            self::assertSame('GET /companies/{companyId}/security-settings', $e->operation);
            self::assertSame(403, $e->status);
            self::assertSame('r1', $e->requestId);
            self::assertStringContainsString('GET /companies/{companyId}/security-settings is not available with an API key.', $e->getMessage());
            self::assertStringNotContainsString('00000000-0000-4000-8000-000000000001', $e->getMessage());
        }
    }

    public function testProductsAndConnectorTypesAreSentAndThePlatformDecides(): void
    {
        $refusal = ['error' => ['code' => 'API_KEY_NOT_ALLOWED', 'message' => 'API keys cannot be used for this request.']];
        $ic = $this->keyed([self::json(403, $refusal), self::json(200, ['data' => []])]);
        try {
            $ic->products->listProducts();
            self::fail('no error');
        } catch (ApiKeyNotAllowedError $e) {
            self::assertSame('GET /products', $e->operation);
        }
        $ic->connectors->listConnectorTypes();
        self::assertSame(['GET /products', 'GET /connector-types'], $this->sent());
    }

    public function testA503IsRetried(): void
    {
        $ic = $this->keyed([self::json(503, ['error' => ['code' => 'SERVICE_UNAVAILABLE', 'message' => 'x']]), self::json(200, ['data' => []])]);
        $ic->account->getMe();
        self::assertSame(['GET /me', 'GET /me'], $this->sent());
    }

    public function testRefusedOperationsAreNotSent(): void
    {
        $ic = $this->keyed([]);
        foreach ([
            fn () => $ic->companies->getCompaniesMfaSummary('00000000-0000-4000-8000-0000000000aa'),
            fn () => $ic->companies->updateCompany('00000000-0000-4000-8000-000000000001', ['mfa_enforced' => false]),
        ] as $call) {
            try {
                $call();
                self::fail('not refused');
            } catch (ApiKeyNotAllowedError $e) {
                self::assertSame(403, $e->status);
            }
        }
        self::assertSame([], $this->history);
    }

    public function testLoginAndLogoutOnAKeyClientAreInvalidRequests(): void
    {
        $ic = $this->keyed([]);
        foreach ([fn () => $ic->login(), fn () => $ic->logout()] as $call) {
            try {
                $call();
                self::fail('not refused');
            } catch (InvalidRequestError $e) {
                self::assertStringContainsString('a client with an API key needs none', $e->getMessage());
            }
        }
        self::assertSame([], $this->history);
    }

    public function testCredentialRules(): void
    {
        $cases = [
            ['email' => 'a@example.com', 'password' => 'pw', 'apiKey' => self::key()],
            ['email' => 'a@example.com', 'password' => null, 'apiKey' => self::key()],
            ['email' => null, 'password' => null, 'apiKey' => self::key(), 'tokenStore' => new InMemoryTokenStore()],
            ['email' => 'a@example.com', 'password' => null],
            ['email' => 'a@example.com', 'password' => ''],
            ['email' => '', 'password' => 'pw'],
        ];
        foreach ($cases as $opts) {
            try {
                $this->scripted([], null, $opts + ['tokenStore' => null]);
                self::fail('accepted ' . json_encode(array_keys(array_filter($opts))));
            } catch (InvalidRequestError $e) {
                self::assertStringNotContainsString(substr(self::key(), 25), $e->getMessage());
            }
        }
    }

    public function testTheEnvironmentVariableIsReadOnlyWithoutCredentials(): void
    {
        $old = getenv('IC_API_KEY');
        try {
            putenv('IC_API_KEY=' . self::key());
            $ic = $this->scripted([self::json(200, ['data' => []])], null, ['email' => null, 'password' => null, 'tokenStore' => null]);
            $ic->account->getMe();
            self::assertSame('Bearer ' . self::key(), $this->request(0)->getHeaderLine('Authorization'));
            $pw = $this->scripted([], null, []);
            self::assertSame('password', $pw->authMethod()); // explicit arguments win
            putenv('IC_API_KEY');
            $this->expectException(InvalidRequestError::class);
            $this->scripted([], null, ['email' => null, 'password' => null, 'tokenStore' => null]);
        } finally {
            putenv($old === false ? 'IC_API_KEY' : 'IC_API_KEY=' . $old);
        }
    }

    public function testKeysAreRedactedEverywhere(): void
    {
        $k = self::key();
        $p = explode('_', $k);
        $want = sprintf('icl_live_%s_[REDACTED]', $p[2]);
        self::assertSame("x $want y", ApiKey::redact("x $k y"));
        self::assertSame('a icl_[REDACTED] b', ApiKey::redact('a icl_xx_short b'));
        self::assertSame(ApiKey::redact(ApiKey::redact("x $k")), ApiKey::redact("x $k"));
        self::assertStringNotContainsString($p[3], ApiKey::redact($k . '[REDACTED]'));
        $e = new InvalidRequestError("bad $k");
        self::assertStringNotContainsString($p[3], $e->getMessage());
        $api = new ApiError(500, 'X', "server said $k", null, 'op');
        self::assertStringNotContainsString($p[3], (string) $api->serverMessage);
        $wrapped = new \IntelligenceCloud\Exception\AccountError('s', null, $api);
        self::assertStringNotContainsString($p[3], (string) $wrapped);
        $ic = $this->keyed([]);
        $dump = print_r($ic, true);
        self::assertStringNotContainsString($p[3], $dump);
        self::assertStringContainsString($want, $dump);
    }

    public function testTheAuthorizationHeaderIsNeverInAnError(): void
    {
        $ic = $this->keyed([self::json(500, ['error' => ['code' => 'INTERNAL', 'message' => 'boom']]), self::json(500, []), self::json(500, []), self::json(500, [])]);
        try {
            $ic->account->getMe();
            self::fail('no error');
        } catch (ApiError $e) {
            self::assertStringNotContainsString(explode('_', self::key())[3], $e->getMessage() . ' ' . (string) $e->serverMessage);
        }
    }

    public function testThePasswordDeprecationWarnsOncePerProcess(): void
    {
        $flag = new \ReflectionProperty(Client::class, 'passwordWarned');
        $flag->setValue(null, false);
        $seen = [];
        $silenced = [];
        set_error_handler(static function (int $no, string $msg) use (&$seen, &$silenced): bool {
            $seen[] = [$no, $msg];
            $silenced[] = (error_reporting() & E_USER_DEPRECATED) === 0; // raised with @: never displayed
            return true;
        }, E_USER_DEPRECATED);
        try {
            $this->scripted([]);
            $this->scripted([]);
            $this->keyed([]);
        } finally {
            restore_error_handler();
        }
        self::assertSame([[E_USER_DEPRECATED, Client::PASSWORD_DEPRECATION]], $seen);
        self::assertSame([true], $silenced);
        self::assertStringContainsString('31 March 2027', Client::PASSWORD_DEPRECATION);
    }

    private static function spec(bool $mfaOff): CustomerSpec
    {
        return new CustomerSpec(
            companyName: 'Riverbend Auto Group',
            admin: new PersonSpec(email: 'ops@example.com', firstName: 'Dana', lastName: 'Ortiz', phoneNumber: '+15555550142'),
            team: new TeamSpec(name: 'Riverbend - Main', street: '100 River Rd', city: 'Springfield', state: 'IL', country: 'US', zipcode: '62701', vertical: 'service-providers'),
            mfaOff: $mfaOff,
        );
    }

    public function testMfaOffIsRefusedWithAKeyBeforeAnyWrite(): void
    {
        $api = new FakeApi();
        $ic = $api->client(apiKey: FakeApi::FAKE_API_KEY);
        try {
            $ic->accounts->createCustomer(self::spec(true));
            self::fail('not refused');
        } catch (ApiKeyNotAllowedError $e) {
            self::assertStringContainsString('sign-in codes', $e->getMessage());
        }
        self::assertSame([], $api->writes());
    }

    public function testMfaOffStillWorksWithAPasswordAndWarns(): void
    {
        $flag = new \ReflectionProperty(\IntelligenceCloud\Accounts\Accounts::class, 'mfaOffWarned');
        $flag->setValue(null, false);
        $api = new FakeApi();
        $ic = $api->client();
        $seen = [];
        set_error_handler(static function (int $no, string $msg) use (&$seen): bool {
            $seen[] = $msg;
            self::assertSame(0, error_reporting() & E_USER_DEPRECATED, 'raised with @');
            return true;
        }, E_USER_DEPRECATED);
        try {
            $ic->accounts->createCustomer(self::spec(true));
        } finally {
            restore_error_handler();
        }
        self::assertCount(1, $seen);
        self::assertStringContainsString('mfaOff is deprecated', $seen[0]);
    }

    public function testTheFakeServesAKeyClientAsTheResellerAdmin(): void
    {
        $api = new FakeApi();
        $ic = $api->client(apiKey: FakeApi::FAKE_API_KEY);
        $customer = $ic->accounts->createCustomer(self::spec(false));
        self::assertNotSame('', $customer->companyId);
        self::assertSame([], $api->authLog()); // never signed in
        self::assertSame('reseller_admin', Client::unwrap($ic->account->getMe())['role']);
    }

    public function testTheFakeRefusesARevokedKeyAndKeyOnlyRoutes(): void
    {
        $api = new FakeApi();
        $revoked = $api->client(apiKey: FakeApi::FAKE_REVOKED_API_KEY);
        try {
            $revoked->account->getMe();
            self::fail('accepted');
        } catch (AuthError $e) {
            self::assertSame('API_KEY_INVALID', $e->errorCode);
        }
        $http = new \GuzzleHttp\Client(['handler' => \GuzzleHttp\HandlerStack::create($api->httpHandler()), 'http_errors' => false]);
        $h = ['Authorization' => 'Bearer ' . FakeApi::FAKE_API_KEY];
        foreach ([['GET', '/products'], ['GET', '/connector-types'], ['GET', '/resellers/00000000-0000-4000-8000-0000000000aa/companies/mfa'], ['POST', '/auth/logout']] as [$m, $p]) {
            $res = $http->request($m, 'https://app.intelligence.cloud/api/v1' . $p, ['headers' => $h]);
            self::assertSame(403, $res->getStatusCode(), "$m $p");
            self::assertSame('API_KEY_NOT_ALLOWED', json_decode((string) $res->getBody(), true)['error']['code']);
        }
        $res = $http->request('GET', 'https://app.intelligence.cloud/api/v1/me', ['headers' => ['Authorization' => 'Bearer ' . FakeApi::FAKE_REVOKED_API_KEY]]);
        self::assertSame(401, $res->getStatusCode());
        self::assertSame('Bearer error="invalid_token"', $res->getHeaderLine('WWW-Authenticate'));
    }

    public function testTheFakeConstantsMatchTheSharedVectors(): void
    {
        self::assertSame(self::vectors()['valid'][0], FakeApi::FAKE_API_KEY);
        self::assertSame(self::vectors()['valid'][1], FakeApi::FAKE_REVOKED_API_KEY);
    }
}
