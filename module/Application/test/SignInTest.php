<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\UserTable;
use Application\Service\InteLisLogin;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Laminas\Db\Adapter\Adapter;
use Laminas\Session\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SignInTest extends TestCase
{
    private const CONFIG = ['password' => ['salt' => 's'], 'vlsm' => ['domain' => 'https://intelis.example.org/', 'auth-key' => 'test-key', 'crosslogin' => false]];

    private Adapter $db;
    private array $sent = [];

    protected function setUp(): void
    {
        ini_set('error_log', '/dev/null');
        $this->db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $this->db->query('CREATE TABLE users (user_id INTEGER, user_name, email, status, server_password, hash_algorithm,
            password_source, intelis_password, intelis_verified_at, intelis_asked, web_access,
            role_id, alt_email, mobile, alt_mobile, job_responsibility, comments)', Adapter::QUERY_MODE_EXECUTE);
        $this->db->query('CREATE TABLE sign_in_failures (account COLLATE NOCASE PRIMARY KEY, attempts INTEGER, last_attempt_at)', Adapter::QUERY_MODE_EXECUTE);
        $this->db->query('CREATE TABLE roles (role_id INTEGER, role_code)', Adapter::QUERY_MODE_EXECUTE);
        $this->db->query("INSERT INTO roles VALUES (1, 'admin'), (6, 'remote_order_user')", Adapter::QUERY_MODE_EXECUTE);
        $this->db->query('CREATE TABLE user_facility_map (user_id, facility_id)', Adapter::QUERY_MODE_EXECUTE);
        $this->db->query('CREATE TABLE recency (facility_id, term_outcome, vl_result)', Adapter::QUERY_MODE_EXECUTE);
        $this->db->query('CREATE TABLE user_login_history (user_id, login_id, login_attempted_datetime, login_status, ip_address, browser, operating_system)', Adapter::QUERY_MODE_EXECUTE);
        $this->db->query('CREATE TABLE global_config (global_name, global_value)', Adapter::QUERY_MODE_EXECUTE);
        $this->db->query("INSERT INTO global_config VALUES ('admin_email', ''), ('admin_phone', '')", Adapter::QUERY_MODE_EXECUTE);
    }

    private function user(string $source, string $algorithm, string $password, ?string $verifiedAt = null): void
    {
        $this->db->query('INSERT INTO users (user_id, user_name, email, status, server_password, hash_algorithm,
            password_source, intelis_password, intelis_verified_at, web_access, role_id)
            VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, 6)')->execute(
            ['Test User', 'test.login', 'active', $source === 'recency' ? $password : 'local', $algorithm, $source,
                $source === 'intelis' ? $password : null, $verifiedAt, 'yes']
        );
    }

    private function signIn(string $password, Response|ConnectException|\Closure ...$answers): string
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->sent));
        $inteLis = new InteLisLogin(self::CONFIG['vlsm'], new Client(['handler' => $stack]));
        return $this->submit(new UserTable($this->db, $inteLis), 'test.login', $password);
    }

    /** Sends the sign-in form with the captcha solved. Returns 'success' or the message on the page. */
    private function submit(UserTable $table, string $login, string $password): string
    {
        $_SERVER['HTTP_USER_AGENT'] = 'test';
        $captcha = new Container('captcha');
        $captcha->status = 'success';
        $route = $table->loginProcessDetails(['userName' => $login, 'loginPassword' => $password], self::CONFIG);
        $session = new Container('credo');
        $signedIn = isset($session->userId);
        unset($session->userId);
        self::assertSame($route !== 'login', $signedIn);
        return $route === 'login' ? (string) (new Container('alert'))->alertMsg : 'success';
    }

    private static function answer(array $data, int $status = 200): Response
    {
        return new Response($status, [], json_encode(['status' => 'success', 'data' => $data]));
    }

    private function saved(string $column): ?string
    {
        return $this->db->query("SELECT $column FROM users", Adapter::QUERY_MODE_EXECUTE)->current()[$column];
    }

    public function testInteLisDecidesForAUserWhosePasswordIsThere(): void
    {
        $this->user('intelis', 'phb', password_hash('old', PASSWORD_BCRYPT));

        self::assertSame('success', $this->signIn('new', self::answer(['verified' => true])));
        self::assertTrue(password_verify('new', $this->saved('intelis_password')));
        self::assertSame('local', $this->saved('server_password'));
        self::assertSame('success', $this->signIn('new', new Response(500)), 'starts the 7 days');

        $request = $this->sent[0]['request'];
        self::assertSame('https://intelis.example.org/api/v2/user/verify-login', (string) $request->getUri());
        self::assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        self::assertSame(['loginId' => 'test.login', 'password' => 'new'], json_decode((string) $request->getBody(), true));
        self::assertSame(5, $this->sent[0]['options']['timeout']);
        self::assertNotFalse($this->sent[0]['options']['verify'] ?? true);
    }

    /** The password stays in the session only while InteLIS gives no pass. */
    #[DataProvider('passes')]
    public function testThePassReplacesThePasswordInTheSession(string $source, array $answer, ?string $pass, bool $hasSalt = true): void
    {
        $this->user($source, 'phb', password_hash('right', PASSWORD_BCRYPT), date('Y-m-d H:i:s'));
        $config = self::CONFIG;
        $config['vlsm'] = ['crosslogin' => true, 'crosslogin-salt' => $hasSalt ? base64_encode(str_repeat('k', 32)) : ''] + $config['vlsm'];
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([self::answer($answer)]))]);
        $_SERVER['HTTP_USER_AGENT'] = 'test';
        $captcha = new Container('captcha');
        $captcha->status = 'success';

        $route = (new UserTable($this->db, new InteLisLogin($config['vlsm'], $client)))
            ->loginProcessDetails(['userName' => 'test.login', 'loginPassword' => 'right'], $config);

        $session = new Container('credo');
        self::assertSame('recency', $route);
        self::assertSame($pass, $session->inteLisPass);
        self::assertSame($pass === null && $hasSalt, $session->crossLoginPass !== null);
    }

    public static function passes(): array
    {
        return [
            'InteLIS gives a pass' => ['intelis', ['verified' => true, 'pass' => '1.a.u-1'], '1.a.u-1'],
            'user moves to the InteLIS password' => ['recency', ['verified' => true, 'pass' => '1.a.u-1'], '1.a.u-1'],
            'empty pass' => ['intelis', ['verified' => true, 'pass' => ''], null],
            'InteLIS without the update' => ['intelis', ['verified' => true], null],
            'new install without the old salt' => ['intelis', ['verified' => true], null, false],
            'pass with a wrong password' => ['recency', ['verified' => false, 'reason' => 'invalid_credentials', 'pass' => '1.a.u-1'], null],
            'password only right in Recency' => ['recency', ['verified' => false, 'reason' => 'invalid_credentials'], null],
        ];
    }

    #[DataProvider('refusals')]
    public function testARefusalStandsEvenWhenTheSavedPasswordIsRight(int $status, string $reason, string $message): void
    {
        $this->user('intelis', 'phb', password_hash('saved', PASSWORD_BCRYPT), date('Y-m-d H:i:s'));

        self::assertStringContainsString($message, $this->signIn('saved', self::answer(['verified' => false, 'reason' => $reason], $status)));
    }

    public static function refusals(): array
    {
        return [
            'wrong' => [200, 'invalid_credentials', 'incorrect'],
            'locked' => [200, 'locked', '15 minutes'],
            'reset' => [200, 'password_reset_required', 'new password'],
            'too many requests' => [429, '', 'in a minute'],
        ];
    }

    #[DataProvider('outages')]
    public function testTheLastPasswordWorksForSevenDaysWithoutInteLis(string $verified, string $password, bool $accepted): void
    {
        $this->user('intelis', 'phb', password_hash('saved', PASSWORD_BCRYPT), $verified === '' ? null : date('Y-m-d H:i:s', strtotime($verified)));

        foreach ([new ConnectException('down', new Request('POST', '/')), new Response(500), new Response(404), new Response(200, [], '<html>')] as $answer) {
            $result = $this->signIn($password, $answer);
            $accepted ? self::assertSame('success', $result) : self::assertStringContainsString('cannot be reached', $result);
        }
    }

    public static function outages(): array
    {
        return [
            'verified 6 days ago' => ['-6 days', 'saved', true],
            'verified 8 days ago' => ['-8 days', 'saved', false],
            'never verified' => ['', 'saved', false],
            'wrong password' => ['-1 day', 'other', false],
        ];
    }

    private function change(string $set): void
    {
        $this->db->query("UPDATE users SET $set", Adapter::QUERY_MODE_EXECUTE);
    }

    #[DataProvider('algorithms')]
    public function testAUserWithTheSamePasswordInBothMovesToInteLis(string $algorithm, string $saved): void
    {
        $this->user('recency', $algorithm, $saved);

        self::assertSame('success', $this->signIn('saved', self::answer(['verified' => true])));
        self::assertSame('intelis', $this->saved('password_source'));
        self::assertTrue(password_verify('saved', $this->saved('intelis_password')));

        // From now on InteLIS decides, and the password still works while it is down
        self::assertSame('success', $this->signIn('saved', new Response(500)));
        self::assertStringContainsString('incorrect', $this->signIn('saved', self::answer(['verified' => false, 'reason' => 'invalid_credentials'])));
    }

    public static function algorithms(): array
    {
        return [
            'phb' => ['phb', password_hash('saved', PASSWORD_BCRYPT)],
            'old sha1' => ['sha1', sha1('saved' . 's')],
        ];
    }

    /** InteLIS locks a user after a few wrong passwords, so a second question would do harm. */
    #[DataProvider('finalAnswers')]
    public function testInteLisIsAskedOnceForEachSavedPassword(string $algorithm, string $saved, string $reason): void
    {
        $this->user('recency', $algorithm, $saved);

        self::assertSame('success', $this->signIn('saved', self::answer(['verified' => false, 'reason' => $reason])));
        self::assertSame('success', $this->signIn('saved'));
        self::assertSame('success', $this->signIn('saved'));
        self::assertCount(1, $this->sent);
        self::assertSame('recency', $this->saved('password_source'));

        // The password sync or an admin saves another password
        $this->change("server_password = '" . password_hash('new', PASSWORD_BCRYPT) . "'");
        self::assertSame('success', $this->signIn('new', self::answer(['verified' => true])));
        self::assertSame('intelis', $this->saved('password_source'));
    }

    public static function finalAnswers(): array
    {
        return [
            'wrong' => ['phb', password_hash('saved', PASSWORD_BCRYPT), 'invalid_credentials'],
            'wrong, old sha1' => ['sha1', sha1('saved' . 's'), 'invalid_credentials'],
            'reset' => ['phb', password_hash('saved', PASSWORD_BCRYPT), 'password_reset_required'],
        ];
    }

    public function testWithoutAnAnswerTheUserSignsInAndInteLisIsAskedAgain(): void
    {
        $this->user('recency', 'phb', password_hash('saved', PASSWORD_BCRYPT));

        $noAnswers = [new ConnectException('down', new Request('POST', '/')), new Response(500), new Response(401), new Response(429),
            self::answer(['verified' => false, 'reason' => 'locked'])];
        foreach ($noAnswers as $answer) {
            self::assertSame('success', $this->signIn('saved', $answer));
            self::assertSame('recency', $this->saved('password_source'));
        }
        self::assertSame('success', $this->signIn('saved', self::answer(['verified' => true])));
        self::assertSame('intelis', $this->saved('password_source'));
    }

    #[DataProvider('neverAsked')]
    public function testInteLisIsNotAsked(string $set, string $password, string $result): void
    {
        $this->user('recency', 'phb', password_hash('saved', PASSWORD_BCRYPT));
        $this->change($set);

        self::assertStringContainsString($result, $this->signIn($password, self::answer(['verified' => true])));
        self::assertSame([], $this->sent);
        self::assertSame('recency', $this->saved('password_source'));
    }

    public static function neverAsked(): array
    {
        return [
            'a wrong Recency password' => ['role_id = 6', 'other', 'incorrect'],
            'an admin' => ['role_id = 1', 'saved', 'success'],
            'a role that does not exist' => ['role_id = 99', 'saved', 'incorrect'],
            'an inactive user' => ["status = 'inactive'", 'saved', 'inactive'],
        ];
    }

    public function testAnotherLoginIdIsAskedAgain(): void
    {
        $this->user('recency', 'phb', password_hash('saved', PASSWORD_BCRYPT));
        $this->signIn('saved', self::answer(['verified' => false, 'reason' => 'invalid_credentials']));

        $this->change("email = 'TEST.login'");
        $stack = HandlerStack::create(new MockHandler([self::answer(['verified' => true])]));
        $table = new UserTable($this->db, new InteLisLogin(self::CONFIG['vlsm'], new Client(['handler' => $stack])));
        $this->submit($table, 'TEST.login', 'saved');
        self::assertSame('intelis', $this->saved('password_source'));
    }

    public function testTwoSignInsAtTheSameMomentAskInteLisOnce(): void
    {
        $this->user('recency', 'phb', password_hash('saved', PASSWORD_BCRYPT));

        $this->signIn('saved', function () {
            self::assertSame('success', $this->signIn('saved'));
            return self::answer(['verified' => false, 'reason' => 'invalid_credentials']);
        });
        self::assertCount(1, $this->sent);
    }

    #[DataProvider('changesMeanwhile')]
    public function testAnAnswerForAUserWhoChangedMeanwhileIsDropped(string $source, string $change, string $result): void
    {
        $this->user($source, 'phb', password_hash('saved', PASSWORD_BCRYPT));

        $answer = $this->signIn('saved', function () use ($change) {
            $this->change($change);
            return self::answer(['verified' => true]);
        });
        self::assertStringContainsString($result, $answer);
        self::assertSame($source, $this->saved('password_source'));
        self::assertNull($this->saved('intelis_verified_at'));
    }

    public static function changesMeanwhile(): array
    {
        return [
            'became an admin' => ['recency', 'role_id = 1', 'success'],
            'other role' => ['intelis', 'role_id = 1', 'incorrect'],
            'no web access' => ['intelis', "web_access = 'no'", 'incorrect'],
            'other login ID' => ['intelis', "email = 'other.login'", 'incorrect'],
        ];
    }

    public function testInteLisIsNotAskedAboutAnInactiveUser(): void
    {
        $this->user('intelis', 'phb', password_hash('saved', PASSWORD_BCRYPT), date('Y-m-d H:i:s'));
        $this->change("status = 'inactive'");

        self::assertStringContainsString('incorrect', $this->signIn('saved'));
        self::assertSame([], $this->sent);
    }

    #[DataProvider('refusedMoves')]
    public function testAnAdminCannotLeaveAUserWithoutAUsablePassword(string $from, array $config, string $password = ''): void
    {
        $this->user($from, 'phb', password_hash('saved', PASSWORD_BCRYPT));

        $form = $this->form(['passwordSource' => $from === 'intelis' ? 'recency' : 'intelis', 'userName' => 'Changed', 'servPass' => $password]);
        self::assertSame(0, (new UserTable($this->db))->updateUserDetails($form, $config));
        self::assertSame($from, $this->saved('password_source'));
        self::assertSame('Test User', $this->saved('user_name'));
        self::assertStringContainsString('not changed', (new \Laminas\Session\Container('alert'))->alertMsg);
    }

    public static function refusedMoves(): array
    {
        return [
            'to Recency without a new password' => ['intelis', self::CONFIG],
            'to Recency with a blank password' => ['intelis', self::CONFIG, '  '],
            'to InteLIS without a server name' => ['recency', ['vlsm' => ['domain' => 'https://', 'auth-key' => 'k']]],
            'to InteLIS without a key' => ['recency', ['vlsm' => ['domain' => 'https://intelis.example.org', 'auth-key' => '']]],
        ];
    }

    public function testAUserThatAnAdminMovedBackStaysOnRecency(): void
    {
        $this->user('intelis', 'phb', password_hash('saved', PASSWORD_BCRYPT), date('Y-m-d H:i:s'));
        $back = $this->form(['passwordSource' => 'recency', 'servPass' => 'given', 'roleName' => base64_encode('6')]);

        (new UserTable($this->db))->updateUserDetails($back, self::CONFIG);
        self::assertSame('success', $this->signIn('given', self::answer(['verified' => true])));
        self::assertSame([], $this->sent);
        self::assertSame('recency', $this->saved('password_source'));
    }

    public function testAnOldSha1PasswordStillWorksOnceAndIsReplaced(): void
    {
        $this->user('recency', 'sha1', sha1('saved' . 's'));

        self::assertStringContainsString('incorrect', $this->signIn('other'));
        self::assertSame('success', $this->signIn('saved', new Response(500)));
        self::assertTrue(password_verify('saved', $this->saved('server_password')));
    }

    private const LOCKED = 'Too many failed sign-ins. Try again in 15 minutes.';

    public function testFiveWrongPasswordsLockTheAccountForFifteenMinutes(): void
    {
        $this->user('recency', 'phb', password_hash('saved', PASSWORD_BCRYPT));
        for ($i = 0; $i < 5; $i++) {
            self::assertStringContainsString('incorrect', $this->signIn("guess $i"));
        }
        self::assertSame(self::LOCKED, $this->signIn('saved', new Response(500)));

        $this->attemptsWere('-14 minutes');
        self::assertSame(self::LOCKED, $this->signIn('saved', new Response(500)), 'an attempt during the lock does not end it');
        $this->attemptsWere('-16 minutes');
        self::assertSame('success', $this->signIn('saved', new Response(500)));
    }

    private function attemptsWere(string $time): void
    {
        $this->db->query('UPDATE sign_in_failures SET last_attempt_at = ?', [date('Y-m-d H:i:s', strtotime($time))]);
    }

    public function testARightPasswordStartsTheCountAgain(): void
    {
        $this->user('recency', 'phb', password_hash('saved', PASSWORD_BCRYPT));
        for ($round = 0; $round < 2; $round++) {
            for ($i = 0; $i < 4; $i++) {
                $this->signIn('guess');
            }
            self::assertSame('success', $this->signIn('saved', new Response(500)));
        }
    }

    public function testAnUnknownLoginIsLockedInTheSameWay(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::assertStringContainsString('incorrect', $this->signIn('guess'));
        }
        self::assertSame(self::LOCKED, $this->signIn('guess'));
    }

    public function testInteLisIsNotAskedForALockedAccount(): void
    {
        $this->user('intelis', 'phb', password_hash('saved', PASSWORD_BCRYPT), date('Y-m-d H:i:s'));
        // During an outage the saved password works, so each guess counts
        for ($i = 0; $i < 5; $i++) {
            self::assertStringContainsString('cannot be reached', $this->signIn('guess', new Response(500)));
        }
        self::assertSame(self::LOCKED, $this->signIn('saved', self::answer(['verified' => true])));
        self::assertCount(5, $this->sent);
    }

    public function testAnAnswerThatIsNoWrongPasswordDoesNotLock(): void
    {
        $this->user('intelis', 'phb', password_hash('saved', PASSWORD_BCRYPT), date('Y-m-d H:i:s', strtotime('-8 days')));
        foreach ([new Response(500), self::answer(['verified' => false, 'reason' => 'locked']), self::answer([], 429), self::answer(['verified' => false, 'reason' => 'password_reset_required'])] as $answer) {
            for ($i = 0; $i < 5; $i++) {
                self::assertNotSame('success', $this->signIn('right', clone $answer));
            }
            self::assertCount(5, $this->sent, 'InteLIS is asked each time');
            $this->sent = [];
        }
        self::assertSame('success', $this->signIn('right', self::answer(['verified' => true])));
    }

    public function testANewPasswordFromAnAdminEndsTheLock(): void
    {
        $this->user('recency', 'phb', password_hash('saved', PASSWORD_BCRYPT));
        for ($i = 0; $i < 5; $i++) {
            $this->signIn('guess');
        }
        (new UserTable($this->db))->updateUserDetails($this->form(['passwordSource' => 'recency', 'servPass' => 'given', 'roleName' => base64_encode('6')]), self::CONFIG);
        self::assertSame('success', $this->signIn('given', new Response(500)));
    }

    public function testAnUnknownKindOfPasswordIsRefused(): void
    {
        $this->user('recency', '', 'anything');

        self::assertStringContainsString('incorrect', $this->signIn('whatever'));
    }

    public function testThePasswordIsNotSentWithoutHttpsOrAKey(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([]))]);
        foreach ([['domain' => 'http://intelis.example.org', 'auth-key' => 'k'], ['domain' => 'https://intelis.example.org'], []] as $config) {
            self::assertSame(InteLisLogin::UNAVAILABLE, (new InteLisLogin($config, $client))->check('test.login', 'p'));
        }
    }

    /** A password that JSON cannot carry must not look like an outage: InteLIS would not count the guess. */
    public function testAPasswordInteLisCannotReadIsWrong(): void
    {
        $this->user('intelis', 'phb', password_hash('saved', PASSWORD_BCRYPT), date('Y-m-d H:i:s'));

        self::assertStringContainsString('incorrect', $this->signIn("saved\0\xff"));
        self::assertStringContainsString('incorrect', $this->signIn("saved\0"));
        self::assertStringContainsString('incorrect', $this->signIn("\xff"));
    }

    #[DataProvider('withdrawals')]
    public function testAPasswordInteLisWithdrewStopsWorkingOffline(string $reason, string $password, string $offline): void
    {
        $this->user('intelis', 'phb', password_hash('saved', PASSWORD_BCRYPT), date('Y-m-d H:i:s'));

        $this->signIn($password, self::answer(['verified' => false, 'reason' => $reason]));
        self::assertStringContainsString($offline, $this->signIn('saved', new Response(500)));
    }

    public static function withdrawals(): array
    {
        return [
            'the last password is refused' => ['invalid_credentials', 'saved', 'cannot be reached'],
            'a new password is required' => ['password_reset_required', 'saved', 'cannot be reached'],
            'a wrong guess changes nothing' => ['invalid_credentials', 'guess', 'success'],
        ];
    }

    private function form(array $changes = []): array
    {
        return $changes + ['userId' => base64_encode('1'), 'userName' => 'Test User', 'roleName' => base64_encode('1'), 'email' => 'test.login',
            'altEmail' => '', 'mobile' => '', 'altMobile' => '', 'JobResponse' => '', 'comments' => '', 'servPass' => '', 'userStatus' => 'active',
            'webAccess' => 'yes', 'selectedMapFacility' => '', 'passwordSource' => 'intelis'];
    }

    /** The table of these tests has no column of the old phone app. */
    public function testAnAdministratorAddsAUser(): void
    {
        (new UserTable($this->db))->addUserDetails($this->form(['servPass' => 'given', 'comments' => 'a note']));

        self::assertSame(['test.login', 'a note', 'active'], [$this->saved('email'), $this->saved('comments'), $this->saved('status')]);
        self::assertTrue(password_verify('given', $this->saved('server_password')));
    }

    #[DataProvider('edits')]
    public function testTheOfflinePasswordBelongsToOneInteLisLogin(array $changes, bool $kept): void
    {
        $this->user('intelis', 'phb', password_hash('saved', PASSWORD_BCRYPT), date('Y-m-d H:i:s'));

        (new UserTable($this->db))->updateUserDetails($this->form($changes), self::CONFIG);

        self::assertSame($kept, $this->saved('intelis_password') !== null);
        self::assertSame($kept, $this->saved('intelis_verified_at') !== null);
    }

    public static function edits(): array
    {
        return [
            'another name' => [['userName' => 'New Name'], true],
            'another login' => [['email' => 'other.login'], false],
            'back to Recency' => [['passwordSource' => 'recency', 'servPass' => 'given'], false],
        ];
    }

    public function testEditProfileChangesOnlyAPasswordKeptInRecency(): void
    {
        $config = ['vlsm' => ['crosslogin' => true, 'domain' => 'https://127.0.0.1:1'], 'password' => ['salt' => 's']];
        $form = $this->form(['email' => 'someone.else', 'servPass' => 'changed']);

        $this->user('recency', 'phb', 'before');
        (new UserTable($this->db))->updateProfile($form, $config);
        self::assertTrue(password_verify('changed', $this->saved('server_password')));
        self::assertSame('test.login', $this->saved('email'));

        $this->db->query("UPDATE users SET password_source = 'intelis', server_password = 'before'", Adapter::QUERY_MODE_EXECUTE);
        (new UserTable($this->db))->updateProfile($form, $config);
        self::assertSame('before', $this->saved('server_password'));
    }
}
