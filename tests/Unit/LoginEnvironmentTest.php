<?php

declare(strict_types=1);

use App\Support\LoginEnvironment;
use Tests\Fakes\FakeShell;

const LOGIN_ENV_COMMAND = ['/bin/zsh', '+m', '-lic', 'printf __DOTSNITCH_ENV__; /usr/bin/env -0'];

/**
 * What the login shell prints: any banner from .zshrc, the marker, then `env -0` output.
 *
 * @param  array<string, string>  $variables
 */
function loginEnvOutput(array $variables, string $banner = ''): string
{
    $entries = array_map(fn ($name, $value) => "{$name}={$value}", array_keys($variables), $variables);

    return $banner.'__DOTSNITCH_ENV__'.implode("\0", $entries)."\0";
}

it('reads the variables after the marker and skips banners and per-process ones', function () {
    $shell = (new FakeShell)->expect(LOGIN_ENV_COMMAND, loginEnvOutput([
        'PATH' => '/usr/bin',
        'PWD' => '/somewhere',
        'OLDPWD' => '/before',
        'SHLVL' => '2',
        '_' => '/usr/bin/env',
        'NVM_DIR' => '/Users/me/.nvm',
    ], banner: "Welcome back\n"));

    $environment = (new LoginEnvironment($shell, ['HOME' => '/Users/me']))->variables();

    expect($environment)->toBe(['PATH' => '/usr/bin', 'NVM_DIR' => '/Users/me/.nvm', 'HOME' => '/Users/me']);
});

it('keeps newlines and equals signs inside a value', function () {
    $shell = (new FakeShell)->expect(LOGIN_ENV_COMMAND, loginEnvOutput(['MOTD' => "a=b\nc"]));

    expect((new LoginEnvironment($shell, ['HOME' => '/h']))->variables()['MOTD'])->toBe("a=b\nc");
});

it('prefers the inherited HOME, and takes the shell one when none is inherited', function () {
    $output = loginEnvOutput(['HOME' => '/from/shell']);
    $shell = (new FakeShell)->expect(LOGIN_ENV_COMMAND, $output);

    expect((new LoginEnvironment($shell, ['HOME' => '/inherited']))->variables()['HOME'])->toBe('/inherited')
        ->and((new LoginEnvironment($shell, []))->variables()['HOME'])->toBe('/from/shell');
});

it('leaves +m off for fish', function () {
    $shell = (new FakeShell)->expect(
        ['/opt/homebrew/bin/fish', '-lic', 'printf __DOTSNITCH_ENV__; /usr/bin/env -0'],
        loginEnvOutput(['PATH' => '/usr/bin']),
    );
    $login = new LoginEnvironment($shell, ['SHELL' => '/opt/homebrew/bin/fish', 'HOME' => '/h']);

    expect($login->variables()['PATH'])->toBe('/usr/bin')
        ->and($login->warnings())->toBe([]);
});

it('falls back to the inherited environment when the shell fails, and says so', function () {
    $shell = (new FakeShell)->expect(LOGIN_ENV_COMMAND, exitCode: 1);
    $login = new LoginEnvironment($shell, ['PATH' => '/usr/bin', 'PWD' => '/x', 'SHLVL' => '3', '_' => '/usr/bin/php']);

    expect($login->variables())->toBe(['PATH' => '/usr/bin'])
        ->and($login->warnings())->toBe(["Couldn't read the environment from /bin/zsh; using the inherited PATH."]);
});

it('falls back when the shell prints no marker', function () {
    $shell = (new FakeShell)->expect(LOGIN_ENV_COMMAND, "no marker here\n");
    $login = new LoginEnvironment($shell, ['PATH' => '/usr/bin']);

    expect($login->variables())->toBe(['PATH' => '/usr/bin'])
        ->and($login->warnings())->toHaveCount(1);
});

it('falls back when the shell hangs, and says so', function () {
    $shell = (new FakeShell)->expectTimeout(LOGIN_ENV_COMMAND);
    $login = new LoginEnvironment($shell, ['PATH' => '/usr/bin']);

    expect($login->variables())->toBe(['PATH' => '/usr/bin'])
        ->and($login->warnings())->toBe(['/bin/zsh took over 5s to start; using the inherited PATH.']);
});

it('runs the login shell once', function () {
    $shell = (new FakeShell)->expect(LOGIN_ENV_COMMAND, loginEnvOutput(['PATH' => '/usr/bin']));
    $login = new LoginEnvironment($shell, ['HOME' => '/h']);

    $login->variables();
    $login->variables();

    expect($shell->ran())->toHaveCount(1);
});
