<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Testing;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\HandlerStack;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\AuthError;
use IntelligenceCloud\Exception\FrontlineRequiredError;
use IntelligenceCloud\Exception\InvalidRequestError;
use IntelligenceCloud\Exception\WrongLoginError;
use IntelligenceCloud\Testing\FakeApi;
use PHPUnit\Framework\TestCase;

/**
 * IDB-3187: a frontline user's own API key. `FakeApi::client(role: 'user', apiKey: ...)` acts as that
 * frontline user, conversation data included, as the platform does; a key without `role: 'user'` still
 * acts as the reseller admin.
 */
final class FakeApiFrontlineKeyTest extends TestCase
{
    private const BASE = 'https://app.intelligence.cloud/api/v1';

    /** A second fictional key that passes the client check (shared vectors). */
    private static function otherKey(): string
    {
        $v = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/api_key_vectors.json'), true, 512, JSON_THROW_ON_ERROR);
        $key = $v['valid'][2];
        self::assertNotContains($key, [FakeApi::FAKE_API_KEY, FakeApi::FAKE_REVOKED_API_KEY]);
        return $key;
    }

    /** @return array<string,mixed> */
    private static function rawMe(FakeApi $api, string $key): array
    {
        $http = new GuzzleClient(['handler' => HandlerStack::create($api->httpHandler()), 'http_errors' => false]);
        $res = $http->request('GET', self::BASE . '/me', ['headers' => ['Authorization' => 'Bearer ' . $key]]);
        self::assertSame(200, $res->getStatusCode());
        return json_decode((string) $res->getBody(), true)['data'];
    }

    public function testAFrontlineKeyActsAsAFrontlineUserWithoutSigningIn(): void
    {
        $api = new FakeApi();
        $ic = $api->client(role: 'user', apiKey: FakeApi::FAKE_API_KEY);
        self::assertSame('api_key', $ic->authMethod());
        $me = Client::unwrap($ic->account->getMe());
        self::assertSame('frontline_user', $me['role']);
        self::assertSame('company_user', $me['user_type']);
        self::assertSame([], $ic->conversations->calls());         // no WrongLoginError
        self::assertSame('frontline_user', $ic->intelligence->requireFrontline()['role']); // no FrontlineRequiredError
        self::assertSame([], $api->authLog);                          // never signed in
    }

    public function testAFrontlineKeyForASeededPersonSeesWhatTheirPasswordLoginSees(): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer();
        $api->seedCalls(4, $s->customer->teams[0]->locationId);
        $byKey = $api->client(role: 'user', asUser: 'base.user11@example.com', apiKey: FakeApi::FAKE_API_KEY);
        $byPassword = $api->client(role: 'user', asUser: 'base.user11@example.com');
        $ids = static fn (Client $c): array => array_map(static fn ($b) => $b->id, $c->conversations->calls());
        self::assertCount(2, $ids($byKey));                           // a Base User: only their own lines
        self::assertSame($ids($byPassword), $ids($byKey));
        self::assertSame('base.user11@example.com', $byKey->conversations->me()->email);
        self::assertSame([], $byKey->conversations->alerts());

        $manager = $api->client(role: 'user', asUser: $s->managers['dana.cho@example.com'], apiKey: self::otherKey());
        self::assertCount(4, $manager->conversations->calls());
        self::assertCount(2, $manager->conversations->alerts());
        self::assertSame(['login'], array_column($api->authLog, 0)); // only the password client signed in
    }

    public function testAFrontlineKeyCannotUseTheAccountLayer(): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer();
        $ic = $api->client(role: 'user', apiKey: FakeApi::FAKE_API_KEY);
        $this->expectException(WrongLoginError::class);
        $ic->accounts->licenseReport($s->customer);
    }

    public function testAResellerKeyIsUnchanged(): void
    {
        $api = new FakeApi(role: 'user');                             // the fake's default role does not decide for a key
        foreach ([$api->client(apiKey: FakeApi::FAKE_API_KEY), $api->client(role: 'admin', apiKey: FakeApi::FAKE_API_KEY)] as $ic) {
            self::assertSame('reseller_admin', Client::unwrap($ic->account->getMe())['role']);
            try {
                $ic->intelligence->searchCalls(text: 'refund');
                self::fail('expected FrontlineRequiredError');
            } catch (FrontlineRequiredError $e) {
                self::assertSame('reseller_admin', $e->role);
            }
        }
        self::assertSame('reseller_admin', self::rawMe($api, self::otherKey())['role']); // a key no client was built with
    }

    public function testEachKeyKeepsItsOwnOwner(): void
    {
        $api = new FakeApi();
        $api->client(role: 'user', apiKey: self::otherKey());
        $admin = $api->client(apiKey: FakeApi::FAKE_API_KEY);
        self::assertSame('frontline_user', self::rawMe($api, self::otherKey())['role']);
        self::assertSame('reseller_admin', self::rawMe($api, FakeApi::FAKE_API_KEY)['role']);
        self::assertSame('reseller_admin', Client::unwrap($admin->account->getMe())['role']);
    }

    public function testOneKeyBelongsToOnePerson(): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer();
        $api->client(role: 'user', asUser: 'base.user11@example.com', apiKey: FakeApi::FAKE_API_KEY);
        $again = $api->client(role: 'user', asUser: 'base.user11@example.com', apiKey: FakeApi::FAKE_API_KEY); // the same person: fine
        self::assertSame('base.user11@example.com', $again->conversations->me()->email);
        $others = [
            ['role' => 'user', 'asUser' => $s->managers['dana.cho@example.com']],
            ['role' => 'user'],
            ['role' => 'admin'],
            [],
        ];
        foreach ($others as $opts) {
            try {
                $api->client(...($opts + ['apiKey' => FakeApi::FAKE_API_KEY]));
                self::fail('expected InvalidRequestError for ' . json_encode($opts));
            } catch (InvalidRequestError $e) {
                self::assertSame('This API key already belongs to another login in this fake; use FakeApi::newApiKey() for a second one.', $e->getMessage());
                self::assertStringNotContainsString(FakeApi::FAKE_API_KEY, $e->getMessage());
            }
        }

        $api2 = new FakeApi();
        $api2->client(apiKey: FakeApi::FAKE_API_KEY);                // used as the reseller admin first
        $this->expectException(InvalidRequestError::class);
        $api2->client(role: 'user', apiKey: FakeApi::FAKE_API_KEY);
    }

    public function testTheSameGenericFrontlineKeyCanBuildMoreClients(): void
    {
        $api = new FakeApi();
        $one = $api->client(role: 'user', apiKey: FakeApi::FAKE_API_KEY);
        $two = $api->client(role: 'user', apiKey: FakeApi::FAKE_API_KEY);
        self::assertSame(Client::unwrap($one->account->getMe())['role'], Client::unwrap($two->account->getMe())['role']);
        self::assertSame('frontline_user', self::rawMe($api, FakeApi::FAKE_API_KEY)['role']);
    }

    public function testNewApiKeyMakesAFreshValidKeyForEachPerson(): void
    {
        $keys = [];
        for ($i = 0; $i < 20; $i++) {
            $k = FakeApi::newApiKey();
            self::assertTrue(\IntelligenceCloud\Internal\ApiKey::isValid($k), $k);
            self::assertStringStartsWith('icl_live_', $k);
            self::assertNotContains($k, [FakeApi::FAKE_API_KEY, FakeApi::FAKE_REVOKED_API_KEY]);
            $keys[] = $k;
        }
        self::assertCount(20, array_unique($keys));

        $api = new FakeApi();
        $s = $api->seedCustomer();
        $api->seedCalls(4, $s->customer->teams[0]->locationId);
        $user = $api->client(role: 'user', asUser: 'base.user11@example.com', apiKey: FakeApi::newApiKey());
        $manager = $api->client(role: 'user', asUser: 'dana.cho@example.com', apiKey: FakeApi::newApiKey());
        $admin = $api->client(apiKey: FakeApi::newApiKey());
        self::assertCount(2, $user->conversations->calls());
        self::assertCount(4, $manager->conversations->calls());
        self::assertSame('reseller_admin', Client::unwrap($admin->account->getMe())['role']);
        self::assertSame([], $api->authLog);
    }

    public function testAKeyThatIsNotTextIsLeftToTheClient(): void
    {
        $api = new FakeApi();
        $this->expectException(\TypeError::class);
        $api->client(role: 'user', apiKey: 42);
    }

    public function testAsUserStillNeedsTheUserRoleWithAKey(): void
    {
        $api = new FakeApi();
        $api->seedCustomer();
        foreach ([['role' => 'admin'], []] as $opts) {
            try {
                $api->client(...($opts + ['asUser' => 'base.user11@example.com', 'apiKey' => FakeApi::FAKE_API_KEY]));
                self::fail('expected InvalidRequestError');
            } catch (InvalidRequestError $e) {
                self::assertStringContainsString('asUser needs role: "user"', $e->getMessage());
            }
        }
        $this->expectException(InvalidRequestError::class);
        $api->client(role: 'user', asUser: 'nobody@example.com', apiKey: FakeApi::FAKE_API_KEY);
    }

    public function testARevokedKeyIsRefusedForAFrontlineClientToo(): void
    {
        $api = new FakeApi();
        $ic = $api->client(role: 'user', apiKey: FakeApi::FAKE_REVOKED_API_KEY);
        try {
            $ic->conversations->calls();
            self::fail('accepted');
        } catch (AuthError $e) {
            self::assertSame('API_KEY_INVALID', $e->errorCode);
        }
    }

    public function testTheKeyOfADeactivatedPersonIsRefused(): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer();
        $person = $s->people[0];
        foreach ($s->people as $p) {
            if ($p->email === 'base.user11@example.com') {
                $person = $p;
            }
        }
        $key = FakeApi::newApiKey();
        $ic = $api->client(role: 'user', asUser: $person->email, apiKey: $key);
        self::assertSame($person->email, $ic->conversations->me()->email);
        $other = $api->client(role: 'user', asUser: 'dana.cho@example.com', apiKey: FakeApi::newApiKey());

        $api->client(apiKey: FakeApi::newApiKey())->users->deactivateCompanyUser($s->companyId, $person->userId);

        $after = $api->client(role: 'user', asUser: $person->email, apiKey: $key); // a fresh client: nothing cached
        try {
            $after->account->getMe();
            self::fail('accepted');
        } catch (AuthError $e) {
            self::assertSame('API_KEY_INVALID', $e->errorCode);
            self::assertSame(401, $e->status);
        }
        self::assertSame('dana.cho@example.com', $other->conversations->me()->email); // others' keys still work
    }

    /** IC spec IDB-3397 User Story 5, scenario 3: reactivating the person does not bring the key back. */
    public function testDeactivationRevokesThePersonsKeyForGood(): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer();
        $person = self::person($s, 'base.user11@example.com');
        $key = FakeApi::newApiKey();
        $api->client(role: 'user', asUser: $person->email, apiKey: $key)->conversations->me();
        $admin = $api->client(apiKey: FakeApi::newApiKey());
        $admin->users->deactivateCompanyUser($s->companyId, $person->userId);
        $admin->users->reactivateCompanyUser($s->companyId, $person->userId);
        self::assertKeyRefused($api->client(role: 'user', asUser: $person->email, apiKey: $key));
        $fresh = $api->client(role: 'user', asUser: $person->email, apiKey: FakeApi::newApiKey()); // a new key works
        self::assertSame($person->email, $fresh->conversations->me()->email);
    }

    /** IC spec IDB-3397 User Story 5, scenario 4: deactivating the company revokes its people's keys for good. */
    public function testCompanyDeactivationRevokesEveryKeyOfItsPeopleForGood(): void
    {
        $api = new FakeApi();
        $s = $api->seedCustomer();
        $userKey = FakeApi::newApiKey();
        $managerKey = FakeApi::newApiKey();
        $api->client(role: 'user', asUser: 'base.user11@example.com', apiKey: $userKey);
        $api->client(role: 'user', asUser: 'dana.cho@example.com', apiKey: $managerKey);
        $admin = $api->client(apiKey: FakeApi::newApiKey());
        $admin->companies->deactivateCompany($s->companyId);
        self::assertKeyRefused($api->client(role: 'user', asUser: 'base.user11@example.com', apiKey: $userKey));
        self::assertKeyRefused($api->client(role: 'user', asUser: 'dana.cho@example.com', apiKey: $managerKey));
        $admin->companies->reactivateCompany($s->companyId);
        self::assertKeyRefused($api->client(role: 'user', asUser: 'base.user11@example.com', apiKey: $userKey));
        self::assertSame('reseller_admin', Client::unwrap($admin->account->getMe())['role']); // the reseller key is not the company's
    }

    public function testAsUserWithoutRoleUserThrowsForAKeyClient(): void
    {
        $api = new FakeApi(role: 'user');                             // the default role does not count for a key
        $api->seedCustomer();
        try {
            $api->client(asUser: 'base.user11@example.com', apiKey: FakeApi::newApiKey());
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            self::assertStringContainsString('asUser needs role: "user"', $e->getMessage());
        }
        $ok = $api->client(role: 'user', asUser: 'base.user11@example.com', apiKey: FakeApi::newApiKey());
        self::assertSame('base.user11@example.com', $ok->conversations->me()->email);
    }

    public function testAKeyTheClientRefusesIsNeverRecorded(): void
    {
        $api = new FakeApi();
        $api->seedCustomer();
        $key = FakeApi::newApiKey();
        try {
            $api->client(role: 'user', asUser: 'base.user11@example.com', apiKey: $key, email: 'x@example.com', password: 'pw');
            self::fail('expected InvalidRequestError');
        } catch (InvalidRequestError $e) {
            self::assertStringContainsString('not both', $e->getMessage());
        }
        $other = $api->client(role: 'user', asUser: 'dana.cho@example.com', apiKey: $key); // the key is still free
        self::assertSame('dana.cho@example.com', $other->conversations->me()->email);
    }

    private static function person(\IntelligenceCloud\Testing\SeededCustomer $s, string $email): \IntelligenceCloud\Testing\SeededPerson
    {
        foreach ($s->people as $p) {
            if ($p->email === $email) {
                return $p;
            }
        }
        self::fail("no seeded person $email");
    }

    private static function assertKeyRefused(Client $ic): void
    {
        try {
            $ic->account->getMe();
            self::fail('accepted');
        } catch (AuthError $e) {
            self::assertSame('API_KEY_INVALID', $e->errorCode);
            self::assertSame(401, $e->status);
        }
    }

    public function testTheFakeKeepsNoKeyInItsDebugOutput(): void
    {
        $api = new FakeApi();
        $api->client(role: 'user', apiKey: FakeApi::FAKE_API_KEY);
        $dump = print_r($api, true) . var_export($api->__debugInfo(), true);
        self::assertStringNotContainsString(FakeApi::FAKE_API_KEY, $dump);
        self::assertStringNotContainsString(substr(FakeApi::FAKE_API_KEY, 22), $dump);
    }
}
