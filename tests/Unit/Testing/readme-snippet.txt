use IntelligenceCloud\Accounts\PersonSpec;
use IntelligenceCloud\Exception\AccountError;
use IntelligenceCloud\Exception\ValidationError;
use IntelligenceCloud\Exception\WrongLoginError;
use IntelligenceCloud\Testing\FakeApi;
use PHPUnit\Framework\TestCase;

final class MyIntegrationTest extends TestCase
{
    public function testAddsABaseUser(): void
    {
        $api = new FakeApi();
        $seeded = $api->seedCustomer();                       // "Riverbend Auto Group", fictional
        $admin = $api->client(role: 'admin');                 // a real IntelligenceCloud\Client
        $team = $seeded->customer->teams[0];
        $sam = new PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz');

        $member = $admin->accounts->addBaseUser($seeded->customer, $sam, $team, '2109');

        self::assertSame('base_user', $member->license);
        self::assertContains(['POST', "/companies/{$seeded->companyId()}/users"], $api->writes());
        self::assertSame('2109', $api->faNumbers($team->locationId)[count($api->faNumbers($team->locationId)) - 1]);
        $start = count($api->requests);
        $admin->accounts->addBaseUser($seeded->customer, $sam, $team, '2109');
        self::assertSame([], $api->writesSince($start));      // safe to run again
    }

    public function testReadsAPersonsDay(): void
    {
        $api = new FakeApi();
        $ids = $api->seedCalls(3);                            // fictional calls, newest first
        $me = $api->client(role: 'user');

        $briefs = $me->conversations->calls();

        self::assertSame($ids, array_map(fn ($b) => $b->id, $briefs));
        self::assertStringStartsWith('***', $briefs[0]->callerNumber);   // numbers are masked
        self::assertSame(['Asked about an appointment'], $me->conversations->brief($ids[0])->keyPoints);
        $this->expectException(WrongLoginError::class);
        $api->client(role: 'admin')->conversations->calls();
    }

    public function testResumesAfterAFailedWrite(): void
    {
        $api = new FakeApi();
        $seeded = $api->seedCustomer();
        $admin = $api->client(role: 'admin');
        $team = $seeded->customer->teams[0];
        $sam = new PersonSpec('sam.ortiz@example.com', 'Sam', 'Ortiz');
        $api->failWrite(2);                                   // the second write of the next call fails

        try {
            $admin->accounts->addBaseUser($seeded->customer, $sam, $team, '2109');
            self::fail('expected a stop');
        } catch (AccountError $e) {
            self::assertInstanceOf(ValidationError::class, $e->find(ValidationError::class));
            $stopped = $e;
        }
        $again = $admin->accounts->addBaseUser($seeded->customer, $sam, $team, '2109');   // carries on
        self::assertSame($stopped->result->userId, $again->userId);
    }
}
