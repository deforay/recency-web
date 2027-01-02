<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\UserTable;
use Application\Service\CommonService;
use Application\Service\InteLisLink;
use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\Driver\Pdo\Pdo;
use Laminas\Session\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class InteLisLinkTest extends TestCase
{
    private const KEY = '0123456789abcdef0123456789abcdef';
    private const VLSM = ['crosslogin' => true, 'domain' => 'https://intelis.example.org/', 'auth-key' => self::KEY, 'crosslogin-salt' => ''];

    private static function state(): string
    {
        $address = InteLisLink::start(self::VLSM);
        self::assertSame(1, preg_match('~^https://intelis\.example\.org/users/recency-sign-in\.php\?state=([0-9a-f]{32})$~', $address, $found));
        return $found[1];
    }

    /** As InteLIS makes it. */
    private static function code(array $data, ?string $key = null): string
    {
        return CommonService::encrypt(json_encode($data), $key ?? hash_hkdf('sha256', self::KEY, 32, 'recency-sign-in'));
    }

    public function testACodeWorksOnce(): void
    {
        $code = self::code(['loginId' => 'test.login', 'state' => self::state(), 'time' => time()]);

        self::assertSame(['loginId' => 'test.login', 'pass' => null], InteLisLink::user(self::VLSM, $code));
        self::assertNull(InteLisLink::user(self::VLSM, $code));
    }

    public function testACodeForAnotherBrowserIsRefusedAndUsesUpTheState(): void
    {
        $state = self::state();

        self::assertNull(InteLisLink::user(self::VLSM, self::code(['loginId' => 'test.login', 'state' => str_repeat('a', 32), 'time' => time()])));
        self::assertNull(InteLisLink::user(self::VLSM, self::code(['loginId' => 'test.login', 'state' => $state, 'time' => time()])));
    }

    #[DataProvider('wrongCodes')]
    public function testAWrongCodeIsRefused(array $change, ?string $key = null, array $vlsm = []): void
    {
        $code = self::code($change + ['loginId' => 'test.login', 'state' => self::state(), 'time' => time()], $key);

        self::assertNull(InteLisLink::user($vlsm + self::VLSM, $code));
    }

    public static function wrongCodes(): array
    {
        return [
            'too old' => [['time' => time() - 125]],
            'from the future' => [['time' => time() + 180]],
            'no time' => [['time' => null]],
            'no login' => [['loginId' => ' ']],
            'a list as login' => [['loginId' => ['a']]],
            'no state' => [['state' => null]],
            // Such as a password that a user chose, in the old link
            'made with the shared key itself' => [[], self::KEY],
            'link off' => [[], null, ['crosslogin' => false]],
        ];
    }

    public function testTextThatIsNoCodeIsRefused(): void
    {
        foreach (['', 'x', '!!', str_repeat('A', 80)] as $code) {
            self::state();
            self::assertNull(InteLisLink::user(self::VLSM, $code));
        }
    }

    public function testThePassFromInteLisStaysInTheSession(): void
    {
        $code = self::code(['loginId' => 'test.login', 'pass' => '1.a.u-1', 'state' => self::state(), 'time' => time()]);

        self::assertSame(['loginId' => 'test.login', 'pass' => '1.a.u-1'], InteLisLink::user(self::VLSM, $code));
    }

    public function testTheServiceGivesTheUserAndThePassToTheSignIn(): void
    {
        $config = ['vlsm' => self::VLSM];
        $users = $this->createMock(UserTable::class);
        $users->expects(self::once())->method('signInFromInteLis')->with('test.login', $config, '1.a.u-1')->willReturn('recency');
        $services = new \Laminas\ServiceManager\ServiceManager(['services' => ['Config' => $config, 'UserTable' => $users]]);
        $code = self::code(['loginId' => 'test.login', 'pass' => '1.a.u-1', 'state' => self::state(), 'time' => time()]);

        self::assertSame('recency', (new \Application\Service\UserService($services))->signInFromInteLis($code));
    }

    #[DataProvider('ways')]
    public function testTheInteLisLinkHandsBackThePass(?string $pass, string $state, bool $withCode, array $change = []): void
    {
        $session = new Container('credo');
        $session->inteLisPass = $pass;
        $services = new \Laminas\ServiceManager\ServiceManager(['services' => ['Config' => ['vlsm' => $change + self::VLSM]]]);

        $address = (new \Application\Service\UserService($services))->toInteLisAddress($state);

        self::assertSame($withCode, (new Container('crossLogin'))->logged === true);
        if (!$withCode) {
            self::assertSame('https://intelis.example.org/', $address);
            return;
        }
        self::assertStringStartsWith('https://intelis.example.org/login/login-process.php?code=', $address);
        parse_str((string) parse_url($address, PHP_URL_QUERY), $query);
        self::assertSame(['code'], array_keys($query));
        $data = json_decode(CommonService::decrypt($query['code'], hash_hkdf('sha256', self::KEY, 32, 'intelis-sign-in')), true);
        self::assertSame(['pass', 'state', 'time'], array_keys($data));
        self::assertSame([$pass, $state], [$data['pass'], $data['state']]);
        self::assertEqualsWithDelta(time(), $data['time'], 5);
    }

    public static function ways(): array
    {
        $state = str_repeat('ab', 16);
        return [
            'pass' => ['1.a.u-1', $state, true],
            'no pass' => [null, $state, false],
            'no state' => ['1.a.u-1', '', false],
            'state with another letter' => ['1.a.u-1', 'g' . substr($state, 1), false],
            'state with a line break' => ['1.a.u-1', $state . "\n", false],
            'link off' => ['1.a.u-1', $state, false, ['crosslogin' => false]],
        ];
    }

    #[DataProvider('settings')]
    public function testTheLinkNeedsHttpsAndALongKey(array $change): void
    {
        self::assertTrue(InteLisLink::isSetUp(self::VLSM));
        self::assertFalse(InteLisLink::isSetUp($change + self::VLSM));
    }

    public static function settings(): array
    {
        return ['off' => [['crosslogin' => false]], 'http' => [['domain' => 'http://intelis.example.org']], 'short key' => [['auth-key' => 'short']]];
    }

    #[DataProvider('users')]
    public function testOnlyAnActiveUserWithTheInteLisPasswordSignsIn(?string $loginId, string $status, int $role, string $access, int $copies, string $route, string $message, string $source = 'intelis'): void
    {
        $_SERVER['HTTP_USER_AGENT'] = 'test';
        $sqlite = new \PDO('sqlite::memory:');
        $db = new Adapter(new Pdo($sqlite));
        $run = static fn (string $sql) => $db->query($sql, Adapter::QUERY_MODE_EXECUTE);
        // As MySQL compares this column: é and e are the same letter
        $plain = static fn (string $text): string => strtr(mb_strtolower($text), ['é' => 'e']);
        // PHP 8.5 prefers a method that PHP 8.3 does not have
        @$sqlite->sqliteCreateCollation('accents', static fn (string $a, string $b): int => $plain($a) <=> $plain($b));
        $run('CREATE TABLE users (user_id INTEGER, user_name, email COLLATE accents, status, web_access, role_id, password_source)');
        $run('CREATE TABLE roles (role_id INTEGER, role_code)');
        $run("INSERT INTO roles VALUES (1, 'admin'), (2, 'remote_order_user')");
        $run('CREATE TABLE global_config (global_name, global_value)');
        $run("INSERT INTO global_config VALUES ('admin_email', ''), ('admin_phone', '')");
        $run('CREATE TABLE user_facility_map (user_id, facility_id)');
        $run('INSERT INTO user_facility_map VALUES (7, 3)');
        $run('CREATE TABLE recency (facility_id, term_outcome, vl_result)');
        $run('CREATE TABLE user_login_history (user_id, login_id, login_attempted_datetime, login_status, ip_address, browser, operating_system)');
        for ($i = 0; $i < $copies; $i++) {
            $run("INSERT INTO users VALUES (7 + $i, 'test user', 'test.login', '$status', '$access', $role, '$source')");
        }

        $crossLogin = new Container('crossLogin');
        $crossLogin->logged = false;
        InteLisLink::start(self::VLSM);
        $lists = new Container('query');
        $lists->exportRecencyDataQuery = 'the list of the last user';
        self::assertSame($route, (new UserTable($db))->signInFromInteLis($loginId, ['vlsm' => self::VLSM], 'the pass'));

        $session = new Container('credo');
        self::assertSame($route === 'login', isset((new Container('inteLisLink'))->state));
        self::assertSame($route === 'login', isset((new Container('query'))->exportRecencyDataQuery));
        self::assertSame($route === 'recency' ? [7, '3', null] : [null, null, null], [$session->userId, $session->facilityMap, $session->crossLoginPass]);
        self::assertSame($route === 'login' ? null : ($role === 1 ? 'admin' : 'remote_order_user'), $session->roleCode);
        self::assertSame($route === 'recency' ? 'the pass' : null, $session->inteLisPass);
        self::assertSame($route !== 'login', $crossLogin->logged);
        self::assertStringContainsString($message, (string) (new Container('alert'))->alertMsg);
    }

    public static function users(): array
    {
        return [
            'active' => ['test.login', 'active', 2, 'yes', 1, 'recency', ''],
            'capital letters' => ['Test.Login', 'active', 2, 'yes', 1, 'recency', ''],
            'another letter' => ['tést.login', 'active', 2, 'yes', 1, 'login', 'no Recency account'],
            'inactive' => ['test.login', 'inactive', 2, 'yes', 1, 'login', 'inactive'],
            'administrator with the InteLIS password' => ['test.login', 'active', 1, 'yes', 1, 'recency', ''],
            'password in Recency' => ['test.login', 'active', 2, 'yes', 1, 'login', 'Recency password', 'recency'],
            'administrator with a password in Recency' => ['test.login', 'active', 1, 'yes', 1, 'login', 'Recency password', 'recency'],
            'no web access' => ['test.login', 'active', 2, 'no', 1, 'login', 'no Recency account'],
            'unknown' => ['other', 'active', 2, 'yes', 1, 'login', 'no Recency account'],
            'two users with one login' => ['test.login', 'active', 2, 'yes', 2, 'login', 'no Recency account'],
            'wrong code' => [null, 'active', 2, 'yes', 1, 'login', 'did not work'],
        ];
    }
}
