<?php

declare(strict_types=1);

namespace TypePHP\PHPStan\Tests\Support;

use RuntimeException;

final class PhpStanProcessRunner
{
    /**
     * @return array{
     *     exitCode: int,
     *     errors: list<array{line: int, message: string, identifier: ?string}>,
     *     internalErrors: list<string>
     * }
     */
    public static function analyse(string $configPath, string $fixturePath): array
    {
        $phpstanBin = \dirname(__DIR__, 2) . '/vendor/bin/phpstan';
        $command = [
            PHP_BINARY,
            $phpstanBin,
            'analyse',
            '--no-progress',
            '--error-format=json',
            '--configuration=' . $configPath,
            $fixturePath,
        ];

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open($command, $descriptors, $pipes, \dirname(__DIR__, 2));
        if (! \is_resource($process)) {
            throw new RuntimeException('Failed to spawn PHPStan subprocess.');
        }

        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $exitCode = proc_close($process);

        if (! \is_string($stdout) || trim($stdout) === '') {
            throw new RuntimeException(\sprintf('PHPStan produced empty JSON output (exit %d): %s', $exitCode, (string) $stderr));
        }

        /**
         * @var array{
         *     files?: array<string, array{
         *         messages: list<array{
         *             line?: int|null,
         *             message: string,
         *             identifier?: string|null,
         *             ...
         *         }>,
         *         ...
         *     }>,
         *     errors?: list<string>,
         *     ...
         * }|null $decoded
         */
        $decoded = json_decode($stdout, true);
        if (! \is_array($decoded)) {
            throw new RuntimeException(\sprintf('Invalid JSON from PHPStan: %s (stderr: %s)', $stdout, (string) $stderr));
        }

        $errors = [];
        foreach ($decoded['files'] ?? [] as $fileReport) {
            foreach ($fileReport['messages'] as $msg) {
                $errors[] = [
                    'line' => $msg['line'] ?? 0,
                    'message' => $msg['message'],
                    'identifier' => $msg['identifier'] ?? null,
                ];
            }
        }

        $internalErrors = [];
        foreach ($decoded['errors'] ?? [] as $err) {
            $internalErrors[] = (string) $err;
        }

        return [
            'exitCode' => $exitCode,
            'errors' => $errors,
            'internalErrors' => $internalErrors,
        ];
    }
}
