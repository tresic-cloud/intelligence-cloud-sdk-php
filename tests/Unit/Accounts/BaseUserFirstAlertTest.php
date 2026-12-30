<?php

declare(strict_types=1);

namespace IntelligenceCloud\Tests\Unit\Accounts;

use IntelligenceCloud\Client;
use IntelligenceCloud\Testing\FakeApi;
use IntelligenceCloud\Tests\Unit\Support\AccountsTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;

/** 0.5.1: Base Users have First Alert for the alerts assigned to them, and every published operation has a method. */
final class BaseUserFirstAlertTest extends AccountsTestCase
{
    private const A = '0193a000-0000-7000-8000-00000000000a';
    private const B = '0193a000-0000-7000-8000-00000000000b';

    /** @return array{0:\IntelligenceCloud\Accounts\Customer,1:\IntelligenceCloud\Accounts\Team,2:string} */
    private function seeded(): array
    {
        $cust = $this->client->accounts->createCustomer(self::spec());
        $team = $cust->teams[0];
        $uid = $this->client->accounts->addBaseUser($cust, self::person(1), $team, '201', invite: false)->userId;
        return [$cust, $team, $uid];
    }

    private function license(object $cust, string $uid): string
    {
        foreach ($this->client->accounts->listMembers($cust) as $m) {
            if ($m->userId === $uid) {
                return $m->license;
            }
        }
        self::fail('not listed');
    }

    public function testHasFirstAlertAndJoinsNoGroup(): void
    {
        [$cust, $team, $uid] = $this->seeded();
        self::assertEqualsCanonicalizing(['after-call-copilot', 'first-alert-copilot'], $this->api->products($uid, $team->locationId));
        foreach (self::ALERT_GROUPS as $name) {
            self::assertNotContains($uid, $this->api->groupMembers($team->locationId, $name));
        }
        self::assertSame('base_user', $this->license($cust, $uid));
    }

    public function testAfterCallAloneIsStillABaseUser(): void
    {
        [$cust, $team, $uid] = $this->seeded();
        $this->client->products->disableUserProduct($team->locationId, $uid, 'first-alert-copilot');
        self::assertSame(['after-call-copilot'], $this->api->products($uid, $team->locationId));
        self::assertSame('base_user', $this->license($cust, $uid));
    }

    public function testInAnAlertGroupTheyAreOther(): void
    {
        [$cust, $team, $uid] = $this->seeded();
        $this->api->addMember($team->groups->upsetCustomers, $uid);
        self::assertSame('other', $this->license($cust, $uid));
    }

    public function testRemoveUserReleasesTheirLine(): void
    {
        [$cust, $team, $uid] = $this->seeded();
        self::assertSame(['201'], $this->api->faNumbers($team->locationId));
        $this->client->accounts->removeUser($cust, $uid);
        self::assertSame([], $this->api->faNumbers($team->locationId));
    }

    /** @return iterable<string,array{string,string,\Closure(Client):mixed}> */
    public static function operations(): iterable
    {
        $a = self::A;
        $b = self::B;
        $user = "/companies/$a/users/$b/products/first-alert-copilot";
        yield 'getReseller' => ['GET', "/resellers/$a", static fn (Client $c) => $c->resellers->getReseller($a)];
        yield 'enableCompanyUserProduct' => ['POST', "$user/enable", static fn (Client $c) => $c->products->enableCompanyUserProduct($a, $b, 'first-alert-copilot')];
        yield 'disableCompanyUserProduct' => ['POST', "$user/disable", static fn (Client $c) => $c->products->disableCompanyUserProduct($a, $b, 'first-alert-copilot')];
        yield 'listAlertHolders' => ['GET', '/alerts/assignees', static fn (Client $c) => $c->alerts->listAlertHolders()];
        yield 'assignAlert' => ['PATCH', "/alerts/$a", static fn (Client $c) => $c->alerts->assignAlert($a, ['assignee_user_id' => $b, 'expected_assignee_user_id' => null])];
        yield 'listAlertAssignees' => ['GET', "/alerts/$a/assignees", static fn (Client $c) => $c->alerts->listAlertAssignees($a)];
        yield 'changeAlertStatus' => ['POST', "/alerts/$a/status-changes", static fn (Client $c) => $c->alerts->changeAlertStatus($a, ['status' => 'resolved', 'expected_status' => 'new', 'expected_assignee_user_id' => null])];
        yield 'listAlertStatusChanges' => ['GET', "/alerts/$a/status-changes", static fn (Client $c) => $c->alerts->listAlertStatusChanges($a)];
        yield 'getAlertStatusChange' => ['GET', "/alerts/$a/status-changes/$b", static fn (Client $c) => $c->alerts->getAlertStatusChange($a, $b)];
        yield 'listAlertActivity' => ['GET', "/alerts/$a/activity", static fn (Client $c) => $c->alerts->listAlertActivity($a)];
    }

    #[DataProvider('operations')]
    public function testNewOperationsSendThePublishedRequest(string $method, string $path, \Closure $call): void
    {
        $c = $this->handled(
            static fn (RequestInterface $r) => self::json(200, ['data' => [], 'meta' => ['has_more' => false, 'next_cursor' => null]]),
            ['email' => null, 'password' => null, 'apiKey' => FakeApi::FAKE_API_KEY],
        );
        $call($c);
        self::assertCount(1, $this->history);
        $r = $this->history[0]['request'];
        self::assertSame([$method, '/api/v1' . $path], [$r->getMethod(), $r->getUri()->getPath()]);
        if ($method === 'PATCH') { // a null that expects nobody is sent, not dropped
            self::assertSame(['assignee_user_id' => self::B, 'expected_assignee_user_id' => null], json_decode((string) $r->getBody(), true));
        }
    }
}
