<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\EndToEnd\TypestateAliasingInvalid;

interface State
{
}

final class Unauthenticated implements State
{
}

final class Authenticated implements State
{
}

final class Admin implements State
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
 * @param Session<Admin> $session
 */
function accessAdminVault(Session $session): void
{
}

function untypedLayer(object $s): void
{
    if ($s instanceof Session) {
        $s->login();
    }
}

/**
 * @return Session<Authenticated>
 */
function returnLoggedOutAlias(): Session
{
    $s = new Session();
    $s->login();
    $alias = $s;
    $s->logout();

    return $alias; // @case: reverse-alias-return
}

final class Holder
{
    /**
     * @var Session<Authenticated>|null
     */
    public ?Session $session = null;

    public function storeLoggedOutAlias(): void
    {
        $s = new Session();
        $s->login();
        $alias = $s;
        $s->logout();
        $this->session = $alias; // @case: reverse-alias-property
    }
}

function runInvalid(bool $cond): void
{
    $s1 = new Session();
    $s1->login();
    $s1->logout();
    accessVault($s1); // @case: direct-logout

    $alice = new Session();
    $alice->login();
    $shared = $alice;
    $alice->logout();
    accessVault($shared); // @case: reverse-alias-arg

    $wrong = new Session();
    $wrongAlias = $wrong;
    $wrong->login();
    accessAdminVault($wrongAlias); // @case: wrong-state

    $maybeOut = new Session();
    $maybeOutAlias = $maybeOut;
    $maybeOut->login();
    if ($cond) {
        $maybeOut->logout();
    }
    accessVault($maybeOutAlias); // @case: conditional-logout

    $bob = new Session();
    untypedLayer($bob);
    accessVault($bob); // @case: opaque-boundary
}
