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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SignInTest extends TestCase
{
    private const CONFIG = ['password' => ['salt' => 's'], 'vlsm' => ['domain' => 'https://intelis.example.org/', 'auth-key' => 'test-key']];

    private Adapter $db;
    private array $sent = [];

    protected function setUp(): void
    {
        ini_set('error_log', '/dev/null');
        $this->db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $this->db->query('CREATE TABLE users (user_id INTEGER, user_name, email, status, server_password, hash_algorithm,
            password_source, intelis_password, intelis_verified_at, auth_token, secret_key, qc_sync_in_days, web_access,
            role_id, alt_email, mobile, alt_mobile, job_responsibility, comments)', Adapter::QUERY_MODE_EXECUTE);
        $this->db->query('CREATE TABLE global_config (global_name, global_value)', Adapter::QUERY_MODE_EXECUTE);
    }

    private function user(string $source, string $algorithm, string $password, ?string $verifiedAt = null): void
    {
        $this->db->query('INSERT INTO users (user_id, user_name, email, status, server_password, hash_algorithm,
            password_source, intelis_password, intelis_verified_at, auth_token, secret_key, qc_sync_in_days, web_access)
            VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute(
            ['Test User', 'test.login', 'active', $source === 'recency' ? $password : 'local', $algorithm, $source,
                $source === 'intelis' ? $password : null, $verifiedAt, '', '', '', 'yes']
        );
    }

    private function signIn(string $password, Response|ConnectException ...$answers): string
    {
        $stack = HandlerStack::create(new MockHandler($answers));
        $stack->push(Middleware::history($this->sent));
        $inteLis = new InteLisLogin(self::CONFIG['vlsm'], new Client(['handler' => $stack]));
        $result = (new UserTable($this->db, $inteLis))->userLoginApi(['email' => 'test.login', 'password' => $password], self::CONFIG);
        return $result['status'] === 'success' ? 'success' : $result['message'];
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

        $request = $this->sent[0]['request'];
        self::assertSame('https://intelis.example.org/api/v2/user/verify-login', (string) $request->getUri());
        self::assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
        self::assertSame(['loginId' => 'test.login', 'password' => 'new'], json_decode((string) $request->getBody(), true));
        self::assertSame(5, $this->sent[0]['options']['timeout']);
        self::assertNotFalse($this->sent[0]['options']['verify'] ?? true);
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

    public function testARecencyPasswordNeverGoesToInteLis(): void
    {
        $this->user('recency', 'phb', password_hash('saved', PASSWORD_BCRYPT));

        self::assertSame('success', $this->signIn('saved'));
        self::assertStringContainsString('incorrect', $this->signIn('other'));
        self::assertSame([], $this->sent);
    }

    public function testAnOldSha1PasswordStillWorksOnceAndIsReplaced(): void
    {
        $this->user('recency', 'sha1', sha1('saved' . 's'));

        self::assertStringContainsString('incorrect', $this->signIn('other'));
        self::assertSame('success', $this->signIn('saved'));
        self::assertTrue(password_verify('saved', $this->saved('server_password')));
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
            'webAccess' => 'yes', 'noOfDays' => '', 'selectedMapFacility' => '', 'passwordSource' => 'intelis'];
    }

    #[DataProvider('edits')]
    public function testTheOfflinePasswordBelongsToOneInteLisLogin(array $changes, bool $kept): void
    {
        $this->db->query('CREATE TABLE user_facility_map (user_id, facility_id)', Adapter::QUERY_MODE_EXECUTE);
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
            'back to Recency' => [['passwordSource' => 'recency'], false],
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
