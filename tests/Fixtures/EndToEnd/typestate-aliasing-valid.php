<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\EndToEnd\TypestateAliasingValid;

interface State
{
}

final class Unauthenticated implements State
{
}

final class Authenticated implements State
{
}

/**
 * @template TState of State = Unauthenticated
 */
final class Session
{
    /**
     * @phpstan-self-out self<Authenticated>
     */
    public function login(): void
    {
    }

    /**
     * @phpstan-self-out self<Unauthenticated>
     */
    public function logout(): void
    {
    }
}

/**
 * @param Session<Authenticated> $session
 */
function accessVault(Session $session): void
{
}

/**
 * @return Session<Authenticated>
 */
function createAuthenticatedSession(): Session
{
    $s = new Session();
    $alias = $s;
    $s->login();

    return $alias;
}

final class Holder
{
    /**
     * @var Session<Authenticated>|null
     */
    public ?Session $session = null;

    public function storeAlias(): void
    {
        $s = new Session();
        $alias = $s;
        $s->login();
        $this->session = $alias;
    }
}

function runValid(bool $cond): void
{
    $s1 = new Session();
    $s1->login();
    accessVault($s1);

    $alice = new Session();
    $shared = $alice;
    $alice->login();
    accessVault($shared);

    $a = new Session();
    $b = $a;
    $c = $b;
    $a->login();
    accessVault($c);

    $rev = new Session();
    $revAlias = $rev;
    $revAlias->login();
    accessVault($rev);

    $branched = new Session();
    $branchedAlias = $branched;
    if ($cond) {
        $branched->login();
        accessVault($branchedAlias);
    }

    $created = createAuthenticatedSession();
    accessVault($created);
}
