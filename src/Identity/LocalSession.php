<?php

declare(strict_types=1);

namespace Fonitas\Platform\Identity;

use Gemvc\Stcms\Auth\AuthSession;

final class LocalSession
{
    private const KEY = 'fonitas_identity';
    private const IDLE = 1800;
    private const MAX = 43200;

    public function __construct(private readonly AuthSession $session, private readonly AccountRepository $accounts)
    {
    }

    public function signIn(Account $account): void
    {
        if (!$account->verified || $account->passwordHash === null) {
            throw new \LogicException('Unverified local identity.');
        }
        // STCMS rotates the session identifier, clears all prior state and issues a new CSRF token.
        // Never put local identifiers in STCMS's upstream JWT slot.
        $this->session->signOut();
        $now = time();
        $this->session->set(self::KEY, ['id' => $account->id, 'version' => $account->authVersion, 'issued' => $now, 'seen' => $now]);
    }

    public function signOut(): void
    {
        $this->session->signOut();
    }

    public function current(): ?Account
    {
        $state = $this->session->data()[self::KEY] ?? null;
        if ($state === null) {
            return null;
        }
        $now = time();
        if (!is_array($state) || !is_int($state['id'] ?? null) || !is_int($state['version'] ?? null)
            || !is_int($state['issued'] ?? null) || !is_int($state['seen'] ?? null)
            || $state['issued'] > $now || $state['seen'] > $now
            || $now - $state['issued'] >= self::MAX || $now - $state['seen'] >= self::IDLE) {
            $this->signOut();
            return null;
        }
        $account = $this->accounts->byId($state['id']);
        if ($account === null || !$account->verified || $account->authVersion !== $state['version']) {
            $this->signOut();
            return null;
        }
        $state['seen'] = $now;
        $this->session->set(self::KEY, $state);
        return $account;
    }
}
