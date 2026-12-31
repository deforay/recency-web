<?php

namespace Application\Service;

use Laminas\Db\Adapter\Adapter;
use Laminas\Db\Adapter\Exception\ExceptionInterface;
use Laminas\Db\Sql\Expression;
use Laminas\Db\TableGateway\TableGateway;

/**
 * Locks an account for 15 minutes after 5 wrong passwords.
 *
 * Each attempt counts before the password check, so many requests at the same
 * moment get no more than 5 guesses.
 */
final class SignInLimit
{
    private const ATTEMPTS = 5;
    private const MINUTES = 15;

    private TableGateway $table;

    /**
     * The login as typed, for known and unknown accounts. The table compares it in the
     * same way as users.email, so the answers do not show which accounts exist.
     */
    public function __construct(Adapter $adapter, private string $login)
    {
        // The column is latin1. Another character becomes a question mark, not an error.
        $this->login = mb_substr(mb_convert_encoding(mb_convert_encoding($login, 'Windows-1252', 'UTF-8'), 'UTF-8', 'Windows-1252'), 0, 255);
        $this->table = new TableGateway('sign_in_failures', $adapter);
    }

    /** Counts an attempt. Returns false when the account is locked. */
    public function start(): bool
    {
        $this->table->delete(['last_attempt_at < ?' => date('Y-m-d H:i:s', strtotime('-' . self::MINUTES . ' minutes'))]);
        if ($this->count()) {
            return true;
        }
        try {
            return $this->table->insert(['account' => $this->login, 'attempts' => 1, 'last_attempt_at' => date('Y-m-d H:i:s')]) > 0;
        } catch (ExceptionInterface) {
            // Locked, or another request made the row a moment ago
            return $this->count();
        }
    }

    /** The attempt was no wrong guess, for example because InteLIS did not check the password. */
    public function takeBack(): void
    {
        $this->table->update(['attempts' => new Expression('attempts - 1')], ['account' => $this->login, 'attempts > 0']);
    }

    /** After a right password, or a new password from an admin. */
    public function clear(): void
    {
        $this->table->delete(['account' => $this->login]);
    }

    private function count(): bool
    {
        return $this->table->update(
            ['attempts' => new Expression('attempts + 1'), 'last_attempt_at' => date('Y-m-d H:i:s')],
            ['account' => $this->login, 'attempts < ?' => self::ATTEMPTS]
        ) > 0;
    }
}
