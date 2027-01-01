<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidRefVarAlias;

/** @var int $a */
$a = 1;
$ref = &$a;
$ref = 'bad'; // @case: ref-var-alias
