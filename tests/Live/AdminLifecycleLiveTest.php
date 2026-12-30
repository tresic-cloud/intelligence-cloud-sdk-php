<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Live;

use IntelligenceCloud\Accounts\AlertSetting;
use IntelligenceCloud\Accounts\AlertSettings;
use IntelligenceCloud\Accounts\ConnectorSpec;
use IntelligenceCloud\Accounts\Customer;
use IntelligenceCloud\Accounts\CustomerSpec;
use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Accounts\TeamSpec;
use IntelligenceCloud\Client;
use IntelligenceCloud\Exception\ApiKeyNotAllowedError;
use IntelligenceCloud\Exception\AccountError;
use IntelligenceCloud\Exception\ConflictError;
use IntelligenceCloud\Exception\ExtensionMappingError;
use IntelligenceCloud\Exception\ValidationError;
use PHPUnit\Framework\Attributes\Depends;

/**
 * The account layer against a test reseller, as reseller admin (see LiveTestCase for the environment).
 *
 * Reads: the existing customer IC_LIVE_EXISTING_COMPANY_ID. Writes: only in the company named
 * IC_LIVE_COMPANY_NAME, created on the first run and deactivated at the end of every run. Test
 * users are created with invite: false; the platform always emails the company's primary contact.
 *
 * IC_LIVE_EXPECT_CONNECTOR says which status the test key reaches: "error" (the default; the
 * connector ends in error/invalid_permissions and user number mappings are refused) or "active".
 */
final class AdminLifecycleLiveTest extends LiveTestCase
{
    /** @return list<string> */
    private static function phrases(string $var): array
    {
        $lines = file(self::requireEnv($var), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_values(array_filter(array_map('trim', $lines), static fn ($l) => $l !== ''));
    }

    private static function expectConnector(): string
    {
        return self::env('IC_LIVE_EXPECT_CONNECTOR') ?? 'error';
    }

    private static function connector(): ConnectorSpec
    {
        return ConnectorSpec::netsapiens(self::requireEnv('SBX_NS_API_URL'), self::requireEnv('SBX_NS_DOMAIN'), self::requireEnv('SBX_NS_API_KEY'), timeout: 90.0);
    }

    private static function customerSpec(): CustomerSpec
    {
        return new CustomerSpec(
            companyName: self::requireEnv('IC_LIVE_COMPANY_NAME'),
            admin: new PersonSpec(self::testEmail(1), 'SDK', 'Admin', phoneNumber: '+15555550100'),
            team: new TeamSpec(self::env('IC_LIVE_LOCATION_NAME') ?? 'SDK Test - Main', '1 Example Way', 'Springfield', 'IL', 'United States', '62701', self::env('IC_LIVE_VERTICAL') ?? 'csps-msps'),
            connector: self::connector(),
            alerts: new AlertSettings(
                customerThreat: new AlertSetting(phrases: self::phrases('IC_LIVE_THREAT_PHRASES_FILE')),
                upsetCustomer: new AlertSetting(phrases: self::phrases('IC_LIVE_UPSET_PHRASES_FILE')),
            ),
            companyCode: self::env('IC_LIVE_COMPANY_CODE'),
            mfaOff: self::admin()->authMethod() === 'password', // not available with an API key
            reactivate: true, // a previous run deactivated it
        );
    }

    private static ?Customer $customer = null;
    /** @var list<string> */
    private static array $users = [];

    // ------------------------------------------------------------ reads

    public function testReadsAnExistingCustomer(): void
    {
        $ic = self::admin();
        $c = $ic->accounts->getCustomer(self::requireEnv('IC_LIVE_EXISTING_COMPANY_ID'));
        self::assertNotNull($c->management);
        self::assertNotEmpty($c->teams);
        self::assertNull($c->management->rules->customerThreat, 'Management has no alert rules');
        foreach ($c->teams as $t) {
            self::assertNotNull($t->groups->insightsHubAccess);
            self::assertNotNull($t->rules->lowSentiment);
        }
        $members = $ic->accounts->listMembers($c);
        foreach ($members as $m) {
            self::assertContains($m->license, ['base_user', 'base_manager', 'integration', 'other']);
        }
        self::assertFalse($ic->accounts->syncLines($c, dryRun: true)->applied);
    }

    public function testConnectorResponsesAreProjected(): void
    {
        $ic = self::admin();
        $companyId = self::requireEnv('IC_LIVE_EXISTING_COMPANY_ID');
        $c = $ic->accounts->getCustomer($companyId);
        $team = $c->teams[0] ?? null;
        if ($team === null || $team->connectorId === null) {
            self::markTestSkipped('The existing customer has no connector.');
        }
        $con = Client::unwrap($ic->connectors->getConnector($team->locationId, $team->connectorId));
        self::assertArrayNotHasKey('subscription_id', $con);
        foreach (array_keys($con['config']) as $k) {
            self::assertDoesNotMatchRegularExpression('/key|secret|token|password/i', (string) $k);
        }
        foreach ($ic->connectors->listCompanyConnectors($companyId, ['status' => $con['status']])->items as $row) {
            self::assertSame($con['status'], $row['status']);
            self::assertArrayNotHasKey('unmonitored', $row);
        }
    }

    public function testFindCompanyByName(): void
    {
        $ic = self::admin();
        $companyId = self::requireEnv('IC_LIVE_EXISTING_COMPANY_ID');
        $name = Client::unwrap($ic->companies->getCompany($companyId))['company_name'];
        $rid = Client::unwrap($ic->account->getMe())['reseller_id'];
        self::assertContains($companyId, array_column($ic->companies->findCompanies($rid, $name), 'id'));
    }

    // ------------------------------------------------------------ account layer (writes in the SDK test company only)

    public function testCreateCustomer(): void
    {
        $ic = self::admin();
        $spec = self::customerSpec();
        try {
            $c = $ic->accounts->createCustomer($spec);
        } catch (AccountError $e) {
            // A connector that does not become active stops the helper after everything else is built.
            self::assertSame('connectors', $e->step);
            self::assertSame('error', self::expectConnector());
            $c = $e->result;
        }
        self::$customer = $c;
        $team = $c->teams[0];
        self::assertNotNull($team->connectorId);
        // a running connector reports active or connected
        self::assertContains($team->connectorStatus, self::expectConnector() === 'active' ? ['active', 'connected'] : ['error']);
        if (self::expectConnector() === 'error') {
            self::assertSame('invalid_permissions', $team->connectorStateReason);
        }
        if ($ic->authMethod() === 'password') {
            self::assertFalse(Client::unwrap($ic->companies->getCompany($c->companyId))['mfa_enforced']);
        }
        self::assertNull($c->management->rules->customerThreat, 'Management has no alert rules');
        $rule = Client::unwrap($ic->firstAlert->getAlertRule($team->locationId, (string) $team->rules->customerThreat));
        self::assertSame('all', $rule['match_logic']);
        if (in_array(sprintf('rule:%s:Customer Threat', $team->name), $c->created, true)) {
            self::assertFalse($rule['enabled'], 'rules are created switched off');
        }
        $kw = array_values(array_filter($rule['triggers'], fn ($t) => $t['trigger_type'] === 'keyword_match'));
        self::assertEqualsCanonicalizing(self::phrases('IC_LIVE_THREAT_PHRASES_FILE'), $kw[0]['config']['keywords']);
        self::assertFalse(Client::unwrap($ic->insightsHub->getInsightsHubConfig($team->locationId))['monitor_all_numbers']);

        // Re-running creates nothing new.
        try {
            $again = $ic->accounts->createCustomer(new CustomerSpec(...[...get_object_vars($spec), 'companyId' => $c->companyId]));
        } catch (AccountError $e) {
            $again = $e->result;
        }
        self::assertSame([], $again->created);
        self::assertSame($team->rules->customerThreat, $again->teams[0]->rules->customerThreat);
    }

    #[Depends('testCreateCustomer')]
    public function testMfaSettingIsRefusedWithAKey(): void
    {
        $ic = self::admin();
        if ($ic->authMethod() !== 'api_key') {
            self::markTestSkipped('IC_API_KEY is not set.');
        }
        try {
            $ic->companies->updateCompany(self::$customer->companyId, ['mfa_enforced' => true]);
            self::fail('accepted');
        } catch (ApiKeyNotAllowedError $e) {
            self::assertSame('PATCH /companies/{companyId}', $e->operation);
        }
    }

    #[Depends('testCreateCustomer')]
    public function testAddBaseUserStopsAtTheRefusedMapping(): void
    {
        $ic = self::admin();
        $c = self::$customer;
        if (self::expectConnector() !== 'error') {
            self::markTestSkipped('The test key connects; see testMappingSuccessPath.');
        }
        $ext = self::requireEnv('IC_LIVE_FREE_EXTENSION');
        try {
            $ic->accounts->addBaseUser($c, new PersonSpec(self::testEmail(2), 'SDK', 'Agent'), $c->teams[0], $ext, invite: false);
            self::fail('user mappings need an active connector');
        } catch (AccountError $e) {
            self::assertSame('line', $e->step);
            self::assertInstanceOf(ExtensionMappingError::class, $e->cause());
            self::assertSame(422, $e->cause()->cause()->status);
            self::$users[] = $e->result->userId;
        }
        $team = $c->teams[0];
        $products = Client::unwrap($ic->users->getLocationUser($team->locationId, self::$users[0]))['enabled_products'];
        self::assertSame(['after-call-copilot', 'first-alert-copilot'], $products);
        $fa = Client::unwrap($ic->firstAlert->getFirstAlertConfig($team->locationId));
        $numbers = [];
        foreach ($fa['connector_mappings'] ?? [] as $m) {
            $numbers = array_merge($numbers, $m['monitored_numbers']);
        }
        self::assertNotContains($ext, $numbers, 'nothing after the refused mapping was changed');
    }

    #[Depends('testCreateCustomer')]
    public function testAddBaseManager(): void
    {
        $ic = self::admin();
        $c = self::$customer;
        $team = $c->teams[0];
        $m = $ic->accounts->addBaseManager($c, new PersonSpec(self::testEmail(3), 'SDK', 'Manager'), [$team], invite: false);
        self::$users[] = $m->userId;
        self::assertFalse($m->invited);
        self::assertSame('base_manager', $m->license);
        $prefs = $ic->firstAlert->getAlertNotificationPreferences($team->locationId, $m->userId);
        self::assertFalse($prefs['emailNotifications']['masterEnabled'], 'alert email stays off');
        self::assertTrue(Client::unwrap($ic->insightsHub->getUserInsightsHubAccess($team->locationId, $m->userId))['enabled']);
        self::assertContains($m->userId, array_map(fn ($x) => $x->userId, $ic->accounts->listMembers($c, license: 'base_manager')));
        $out = $ic->accounts->activateAlerts($c);
        self::assertSame([], $out->noManager);
    }

    #[Depends('testAddBaseManager')]
    public function testExtensionConflictTextIsReplaced(): void
    {
        $ext = self::requireEnv('IC_LIVE_CONFLICT_EXTENSION');
        $c = self::$customer;
        $team = $c->teams[0];
        try {
            self::admin()->afterCallSettings->updateUserAfterCallSettings($team->locationId, (string) end(self::$users), [
                'connector_mappings' => [['connector_id' => $team->connectorId, 'monitored_numbers' => [$ext]]],
            ]);
            self::fail('expected a 409');
        } catch (ConflictError $e) {
            self::assertSame(ConflictError::EXTENSION_CONFLICT_MESSAGE, $e->getMessage());
            self::assertSame([$ext], $e->extensions);
        } catch (ValidationError $e) {
            self::markTestIncomplete('The API answered ' . $e->status . ' before the extension check.');
        }
    }

    #[Depends('testCreateCustomer')]
    public function testFirstAlertWebhookReadMergeWrite(): void
    {
        $ic = self::admin();
        $team = self::$customer->teams[0];
        $ext = self::requireEnv('IC_LIVE_FREE_EXTENSION');
        $ic->firstAlert->addMonitoredNumbers($team->locationId, (string) $team->connectorId, [$ext]);
        $ic->intelligence->setFirstAlertWebhook($team->locationId, 'https://hooks.example.com/sdk-test/alerts');
        self::assertSame('https://hooks.example.com/sdk-test/alerts', $ic->intelligence->getFirstAlertWebhook($team->locationId));
        $ic->firstAlert->removeMonitoredNumbers($team->locationId, (string) $team->connectorId, [$ext]);
        self::assertSame('https://hooks.example.com/sdk-test/alerts', $ic->intelligence->getFirstAlertWebhook($team->locationId), 'a numbers change keeps the URL');
        $ic->intelligence->setFirstAlertWebhook($team->locationId, null);
        self::assertNull($ic->intelligence->getFirstAlertWebhook($team->locationId));
    }

    #[Depends('testAddBaseManager')]
    public function testMappingSuccessPath(): void
    {
        if (self::expectConnector() !== 'active') {
            self::markTestSkipped('Needs a read/write phone-system key (IC_LIVE_EXPECT_CONNECTOR=active).');
        }
        $ic = self::admin();
        $c = self::$customer;
        $team = $c->teams[0];
        $ext = self::requireEnv('IC_LIVE_FREE_EXTENSION');
        $u = $ic->accounts->addBaseUser($c, new PersonSpec(self::testEmail(2), 'SDK', 'Agent'), $team, $ext, invite: false);
        self::$users[] = $u->userId;
        self::assertFalse($u->invited);
        self::assertSame([$ext], $ic->users->userNumbers($c->companyId, $u->userId, (string) $team->connectorId));
        self::assertContains($ext, $ic->users->userNumbers($c->companyId, self::$users[0], (string) $team->connectorId));
    }

    public static function tearDownAfterClass(): void
    {
        if (getenv('IC_LIVE') !== '1' || self::$customer === null) {
            return;
        }
        $ic = self::admin();
        $c = self::$customer;
        foreach (self::$users as $id) {
            try {
                $ic->accounts->removeUser($c, $id);
            } catch (\Throwable) {
            }
        }
        try {
            $ic->accounts->offboardCustomer($c);
        } catch (\Throwable) {
        }
    }
}
