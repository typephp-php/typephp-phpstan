<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Support;

use RuntimeException;

final class TypePhpProcessRunner
{
    /**
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    public static function run(string $scriptPath): array
    {
        $typephpBin = \dirname(__DIR__, 2) . '/vendor/bin/typephp';
        $command = [
            PHP_BINARY,
            $typephpBin,
            $scriptPath,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, \dirname(__DIR__, 2));
        if (! \is_resource($process)) {
            throw new RuntimeException('Failed to spawn TypePHP subprocess.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [
            'exitCode' => proc_close($process),
            'stdout' => \is_string($stdout) ? $stdout : '',
            'stderr' => \is_string($stderr) ? $stderr : '',
        ];
    }
}
