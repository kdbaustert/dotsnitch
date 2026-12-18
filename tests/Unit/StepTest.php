<?php

declare(strict_types=1);

use App\Data\ProcessResult;
use App\Sync\Step;
use Tests\Fakes\FakeShell;

it('gives stderr as the error, or the exit code when there is none', function () {
    expect((new ProcessResult(1, 'out', "  bad flag\n"))->error())->toBe('bad flag')
        ->and((new ProcessResult(2, 'out'))->error())->toBe('exited with code 2');
});

it('describes a command step as you would type it and logs the command', function () {
    $shell = (new FakeShell)->expect(['brew', 'install', 'jq']);
    $step = Step::command($shell, ['brew', 'install', 'jq']);

    expect($step->description)->toBe('brew install jq')
        ->and(($step->run)())->toBe(['kind' => 'command', 'command' => ['brew', 'install', 'jq']])
        ->and($shell->ran())->toBe([['brew', 'install', 'jq']]);
});

it('logs the undo with the environment it runs in', function () {
    $shell = (new FakeShell)->expect(['mise', 'install', 'node@22']);
    $step = Step::command($shell, ['mise', 'install', 'node@22'], 600, ['MISE_GLOBAL_CONFIG_FILE' => '/x'], [['mise', 'uninstall', 'node@22']]);

    expect(($step->run)())->toBe([
        'kind' => 'command',
        'command' => ['mise', 'install', 'node@22'],
        'undo' => [['mise', 'uninstall', 'node@22']],
        'environment' => ['MISE_GLOBAL_CONFIG_FILE' => '/x'],
    ])->and($shell->environmentOf(['mise', 'install', 'node@22']))->toBe(['MISE_GLOBAL_CONFIG_FILE' => '/x']);
});

it('throws stderr, then stdout, then the exit code when the command fails', function (string $output, string $errorOutput, string $message) {
    $shell = (new FakeShell)->expect(['git', 'push'], $output, 3, $errorOutput);

    expect(fn () => (Step::command($shell, ['git', 'push'])->run)())->toThrow(RuntimeException::class, $message);
})->with([
    'stderr' => ['out', "rejected\n", 'rejected'],
    'stdout' => ["up to date\n", '', 'up to date'],
    'neither' => ['', '', 'Exited with code 3'],
]);
