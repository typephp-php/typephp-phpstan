<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Fixtures\Parity\InvalidRefShapeElem;

/** @var array{id: int} $shape */
$shape = ['id' => 1];
$id = &$shape['id'];
$id = 'bad'; // @case: ref-shape-elem
