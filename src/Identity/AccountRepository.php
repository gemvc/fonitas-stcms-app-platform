<?php

declare(strict_types=1);

namespace Fonitas\Platform\Identity;

use Fonitas\Platform\Installation\SqlDialect;
use PDO;
use Throwable;

final class AccountRepository
{
    private const FIELDS = 'id,email,password_hash,verified_at,role,auth_version';

    public function __construct(private readonly PDO $pdo)
    {
    }

    private function account(array|false $row): ?Account
    {
        return $row === false ? null : new Account(
            (int) $row['id'], $row['email'], $row['password_hash'],
            $row['verified_at'] !== null, Role::from($row['role']), (int) $row['auth_version'],
        );
    }

    public function byEmail(string $email): ?Account
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::FIELDS . ' FROM identity_users WHERE email = ?');
        $stmt->execute([$email]);
        return $this->account($stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function byId(int $id): ?Account
    {
        $stmt = $this->pdo->prepare('SELECT ' . self::FIELDS . ' FROM identity_users WHERE id = ?');
        $stmt->execute([$id]);
        return $this->account($stmt->fetch(PDO::FETCH_ASSOC));
    }

    /** Email-first registration: a pending row has no password and cannot sign in. */
    public function issueToken(string $email, string $purpose): ?string
    {
        if (!in_array($purpose, ['verify', 'reset'], true)) {
            throw new \InvalidArgumentException('Invalid token purpose.');
        }
        SqlDialect::beginWrite($this->pdo);
        try {
            if ($purpose === 'verify') {
                $insert = $this->pdo->prepare(SqlDialect::insertIgnoreSql($this->pdo, 'identity_users', ['email'], ['email']));
                $insert->execute([$email]);
            }
            $forUpdate = SqlDialect::forUpdate($this->pdo);
            $stmt = $this->pdo->prepare('SELECT ' . self::FIELDS . ' FROM identity_users WHERE email=?' . $forUpdate);
            $stmt->execute([$email]);
            $account = $this->account($stmt->fetch(PDO::FETCH_ASSOC));
            if ($account === null || $account->verified !== ($purpose === 'reset')) {
                $this->pdo->commit();
                return null;
            }
            $token = bin2hex(random_bytes(32));
            $expiresAt = SqlDialect::utcAfter($purpose === 'verify' ? 86400 : 1800);
            // Delete then insert under the user row lock; one live token per purpose.
            $delete = $this->pdo->prepare('DELETE FROM identity_tokens WHERE user_id=? AND purpose=?');
            $delete->execute([$account->id, $purpose]);
            $insert = $this->pdo->prepare('INSERT INTO identity_tokens (user_id,purpose,token_hash,expires_at)
                VALUES (?,?,?,?)');
            $insert->execute([$account->id, $purpose, hash('sha256', $token), $expiresAt]);
            $this->pdo->commit();
            return $token;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** GET links never consume tokens. Confirmations rotate all local sessions. */
    public function complete(#[\SensitiveParameter] string $token, string $purpose, #[\SensitiveParameter] string $password): bool
    {
        if (!in_array($purpose, ['verify', 'reset'], true)) {
            return false;
        }
        $digest = hash('sha256', $token);
        $now = SqlDialect::utcNow();
        $find = $this->pdo->prepare('SELECT user_id FROM identity_tokens WHERE token_hash=? AND purpose=? AND expires_at>?');
        $find->execute([$digest, $purpose, $now]);
        $id = $find->fetchColumn();
        if ($id === false) {
            return false;
        }
        $hash = Credentials::hash($password);
        SqlDialect::beginWrite($this->pdo);
        try {
            $forUpdate = SqlDialect::forUpdate($this->pdo);
            // Lock in the same order as issuance (user before token) to serialize rotation.
            $stmt = $this->pdo->prepare('SELECT ' . self::FIELDS . ' FROM identity_users WHERE id=?' . $forUpdate);
            $stmt->execute([$id]);
            $account = $this->account($stmt->fetch(PDO::FETCH_ASSOC));
            $nowLocked = SqlDialect::utcNow();
            $check = $this->pdo->prepare('SELECT user_id FROM identity_tokens
                WHERE token_hash=? AND purpose=? AND user_id=? AND expires_at>?' . $forUpdate);
            $check->execute([$digest, $purpose, $id, $nowLocked]);
            if ($account === null || $account->verified !== ($purpose === 'reset') || $check->fetchColumn() === false) {
                $this->pdo->rollBack();
                return false;
            }
            $update = $this->pdo->prepare('UPDATE identity_users
                SET password_hash=?, verified_at=COALESCE(verified_at, ?), auth_version=auth_version+1 WHERE id=?');
            $update->execute([$hash, $nowLocked, $id]);
            $delete = $this->pdo->prepare('DELETE FROM identity_tokens WHERE user_id=?');
            $delete->execute([$id]);
            $this->pdo->commit();
            return true;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function promoteVerified(string $email): bool
    {
        // CLI operator-only. No HTTP action calls this method.
        $stmt = $this->pdo->prepare('UPDATE identity_users SET role=?, auth_version=auth_version+1
            WHERE email=? AND verified_at IS NOT NULL AND password_hash IS NOT NULL AND role<>?');
        $stmt->execute([Role::Owner->value, $email, Role::Owner->value]);
        return $stmt->rowCount() === 1;
    }
}
