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

    private function __construct(Adapter $adapter, private string $account)
    {
        $this->table = new TableGateway('sign_in_failures', $adapter);
    }

    public static function forUser(Adapter $adapter, int|string $userId): self
    {
        return new self($adapter, 'user-' . $userId);
    }

    /** An unknown login gets the same limit, so the answer does not show which accounts exist. */
    public static function forUnknownLogin(Adapter $adapter, string $login): self
    {
        return new self($adapter, hash('sha256', mb_strtolower(trim($login))));
    }

    /** Counts an attempt. Returns false when the account is locked. */
    public function start(): bool
    {
        $this->table->delete(['last_attempt_at < ?' => date('Y-m-d H:i:s', strtotime('-' . self::MINUTES . ' minutes'))]);
        if ($this->count()) {
            return true;
        }
        try {
            return $this->table->insert(['account' => $this->account, 'attempts' => 1, 'last_attempt_at' => date('Y-m-d H:i:s')]) > 0;
        } catch (ExceptionInterface) {
            // Locked, or another request made the row a moment ago
            return $this->count();
        }
    }

    /** The attempt was no wrong guess, for example because InteLIS did not check the password. */
    public function takeBack(): void
    {
        $this->table->update(['attempts' => new Expression('attempts - 1')], ['account' => $this->account, 'attempts > 0']);
    }

    /** After a right password, or a new password from an admin. */
    public function clear(): void
    {
        $this->table->delete(['account' => $this->account]);
    }

    private function count(): bool
    {
        return $this->table->update(
            ['attempts' => new Expression('attempts + 1'), 'last_attempt_at' => date('Y-m-d H:i:s')],
            ['account' => $this->account, 'attempts < ?' => self::ATTEMPTS]
        ) > 0;
    }
}
