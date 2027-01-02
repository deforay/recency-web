<?php

declare(strict_types=1);

namespace ApplicationTest;

use Application\Model\FacilitiesTable;
use Application\Model\TempMailTable;
use Application\Model\UserTable;
use Laminas\Db\Adapter\Adapter;
use PHPUnit\Framework\TestCase;

/** An ID from a form names one row. It must not add a condition to the database command. */
final class EditedIdTest extends TestCase
{
    private const ID = '1 OR 1=1';

    private Adapter $db;

    protected function setUp(): void
    {
        $this->db = new Adapter(['driver' => 'Pdo_Sqlite', 'database' => ':memory:']);
        $this->execute('CREATE TABLE user_facility_map (user_id INTEGER, facility_id INTEGER)');
        $this->execute('INSERT INTO user_facility_map VALUES (1, 1), (1, 2), (2, 1), (2, 2)');
    }

    private function execute(string $sql): array
    {
        $result = $this->db->query($sql, Adapter::QUERY_MODE_EXECUTE);
        return $result instanceof \Laminas\Db\ResultSet\ResultSet ? $result->toArray() : [];
    }

    private function left(): array
    {
        return array_map('array_values', $this->execute('SELECT user_id, facility_id FROM user_facility_map ORDER BY 1, 2'));
    }

    public function testSavingAUserChangesOnlyTheFacilitiesOfThatUser(): void
    {
        $this->execute('CREATE TABLE users (user_id INTEGER, user_name, role_id, email, alt_email, mobile, alt_mobile,
            job_responsibility, comments, status, web_access, password_source, intelis_password, intelis_verified_at, intelis_asked)');
        $this->execute("INSERT INTO users (user_id, user_name, email, password_source) VALUES (1, 'One', 'one', 'recency'), (2, 'Two', 'two', 'recency')");

        $saved = (new UserTable($this->db))->updateUserDetails([
            'userId' => base64_encode(self::ID), 'userName' => 'New', 'roleName' => base64_encode('6'), 'email' => 'one',
            'altEmail' => '', 'mobile' => '', 'altMobile' => '', 'JobResponse' => '', 'comments' => '', 'servPass' => '',
            'userStatus' => 'active', 'webAccess' => 'yes', 'selectedMapFacility' => base64_encode('3'), 'passwordSource' => 'recency',
        ], []);

        self::assertSame(1, $saved);
        self::assertEquals([[1, 3], [2, 1], [2, 2]], $this->left());
        self::assertSame(['New', 'Two'], array_column($this->execute('SELECT user_name FROM users ORDER BY user_id'), 'user_name'));
    }

    public function testSavingAFacilityChangesOnlyTheUsersOfThatFacility(): void
    {
        $this->execute('CREATE TABLE facilities (facility_id INTEGER, facility_name, province, district, city, latitude, longitude,
            email, alt_email, status, facility_type_id)');
        $this->execute("INSERT INTO facilities (facility_id, facility_name) VALUES (1, 'One'), (2, 'Two')");

        $saved = (new FacilitiesTable($this->db))->updateFacilitiesDetails([
            'facilityId' => base64_encode(self::ID), 'facilityName' => 'New', 'location_one' => '', 'location_two' => '',
            'location_three' => '', 'latitude' => '', 'longitude' => '', 'email' => '', 'altEmail' => '',
            'facilityStatus' => 'active', 'facilityType' => '1', 'selectedMapUser' => '3',
        ]);

        self::assertSame(1, $saved);
        self::assertEquals([[1, 2], [2, 2], [3, 1]], $this->left());
        self::assertSame(['New', 'Two'], array_column($this->execute('SELECT facility_name FROM facilities ORDER BY facility_id'), 'facility_name'));
    }

    public function testOneMailIsChangedOrDeleted(): void
    {
        $this->execute('CREATE TABLE temp_mail (temp_id INTEGER, status)');
        $this->execute("INSERT INTO temp_mail VALUES (1, 'pending'), (2, 'pending')");
        $mails = new TempMailTable($this->db);

        $mails->updateTempMailStatus(self::ID);
        self::assertSame(['not-sent', 'pending'], array_column($this->execute('SELECT status FROM temp_mail ORDER BY temp_id'), 'status'));
        $mails->deleteTempMail(self::ID);
        self::assertEquals([2], array_column($this->execute('SELECT temp_id FROM temp_mail'), 'temp_id'));
    }
}
