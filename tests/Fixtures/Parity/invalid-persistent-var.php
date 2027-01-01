<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidPersistentVar;

/** @var list<int> $array */
$array = [1, 2, 3, 4, 5];

$array = 'not_a_list'; // @case: persistent-var-reassign
