<?php

declare(strict_types=1);

namespace AppTasks;

use Castor\Attribute\AsArgsAfterOptionEnd;
use Castor\Attribute\AsTask;
use Symfony\AI\Platform\Bridge\OpenAIChatGPT\Auth\OAuthConfig;
use Symfony\Component\Process\Process;

const RESTART_NEVER = 'no';
const RESTART_DEPLOYED = 'unless-stopped';

/**
 * Asserts the merged restart policy of every service, never printing the configuration (it contains secrets).
 *
 * @param list<string>          $command
 * @param array<string, string> $environment
 */
function assertRestartPolicy(string $label, array $command, array $environment, string $expected): void
{
    $process = new Process([...$command, 'config', '--format', 'json'], \dirname(__DIR__), $environment, timeout: 60);
    runTaskProcess($process);
    $config = json_decode($process->getOutput(), true, flags: \JSON_THROW_ON_ERROR);
    if (!\is_array($config) || !\is_array($config['services'] ?? null) || [] === $config['services']) {
        throw new \RuntimeException('No effective Compose services for '.$label.'.');
    }
    foreach ($config['services'] as $service => $definition) {
        $policy = $definition['restart'] ?? RESTART_NEVER;
        if ($expected !== $policy) {
            throw new \RuntimeException(\sprintf('%s service "%s" has restart policy "%s"; expected "%s".', $label, $service, $policy, $expected));
        }
    }
    if (RESTART_DEPLOYED === $expected) {
        $php = $config['services']['php'];
        $ports = array_column($php['ports'], null, 'target');
        $mounts = array_column($php['volumes'], null, 'target');
        $url = 'http://'.$environment['FINANCE_MCP_HOST'].':'.$environment['HTTP_PORT'];
        if ($url !== $php['environment']['CHATGPT_FINANCE_URL'] || $url.'/.well-known/mercure' !== $php['environment']['MERCURE_PUBLIC_URL']
            || $environment['FINANCE_HTTP_BIND'] !== $ports[8080]['host_ip'] || $environment['HTTP_PORT'] !== $ports[8080]['published']
            || '127.0.0.1' !== $ports[8081]['host_ip'] || $environment['CHATGPT_CALLBACK_PORT'] !== $ports[8081]['published']
            || true !== $mounts['/statement-inbox']['read_only'] || $environment['FINANCE_PROD_INBOX'] !== $mounts['/statement-inbox']['source']) {
            throw new \RuntimeException('Unexpected deployment URL, port binding or statement inbox.');
        }
    }
    echo $label.': '.implode(', ', array_keys($config['services'])).' = '.$expected."\n";
}

#[AsTask(namespace: 'compose', name: 'check', description: 'Verify effective restart policies: temporary stacks never restart themselves, explicit deployments do.')]
function composeCheck(): int
{
    return report('compose:check', ['docker', 'compose', 'config'], runtime: false, operation: static function (): int {
        foreach (['dev', 'browser'] as $mode) {
            assertRestartPolicy($mode, stackCommand($mode), stackEnvironment($mode), RESTART_NEVER);
        }
        $production = ['docker', 'compose', '--env-file', '/dev/null', '--project-name', 'pfa-'.checkoutId().'-config', '-f', 'compose.yaml', '-f', 'compose.prod.yaml'];
        $environment = ['DEMO_ENV_FILE' => '/dev/null', 'COMPOSE_PROFILES' => ''];
        assertRestartPolicy('demo', $production, [...$environment, 'FINANCE_RESTART_POLICY' => ''], RESTART_NEVER);
        assertRestartPolicy('deployment', $production, [
            ...$environment,
            'FINANCE_RESTART_POLICY' => RESTART_DEPLOYED,
            'FINANCE_HTTP_BIND' => '192.0.2.1',
            'FINANCE_MCP_HOST' => 'finance.example.org',
            'FINANCE_PROD_INBOX' => \dirname(__DIR__).'/resources/demo-statements/chequing',
            'HTTP_PORT' => '8094',
            'CHATGPT_CALLBACK_PORT' => '1456',
        ], RESTART_DEPLOYED);

        return 0;
    });
}

#[AsTask(namespace: 'prod', name: 'smoke', description: 'Smoke-check the compiled production PHP/charts images on checkout-owned storage; does not initialize the full demo.')]
function productionSmoke(): void
{
    exit(report('prod:smoke', [], runtime: false, operation: static function (): int {
        $root = \dirname(__DIR__);
        $directory = $root.'/var/qa/prod-smoke';
        $secret = $directory.'/runtime.env';
        if (is_link($directory) || is_link($secret)) {
            throw new \RuntimeException('Refusing symlinked production smoke paths.');
        }
        if (!is_file($secret)) {
            $handle = fopen($secret, 'xb');
            if (false === $handle) {
                throw new \RuntimeException('Cannot create private smoke environment.');
            }
            chmod($secret, 0600);
            fwrite($handle, 'APP_SECRET='.bin2hex(random_bytes(32))."\nIMPORT_UPDATES_ENABLED=0\n");
            fclose($handle);
        }
        $override = $directory.'/compose.yaml';
        // Host port zero requests an ephemeral binding, not a valid OAuth redirect port.
        file_put_contents($override, "services:\n  php:\n    environment:\n      IMPORT_UPDATES_ENABLED: '0'\n      CHATGPT_CALLBACK_PORT: '".OAuthConfig::DEFAULT_PORT."'\n");
        $command = ['docker', 'compose', '--env-file', $secret, '--project-name', 'pfa-'.checkoutId().'-prod-smoke', '-f', 'compose.yaml', '-f', 'compose.prod.yaml', '-f', $override];
        $environment = ['HTTP_PORT' => '0', 'CHATGPT_CALLBACK_PORT' => '0', 'DEMO_ENV_FILE' => $secret, 'COMPOSE_PROFILES' => '', 'FINANCE_RESTART_POLICY' => RESTART_NEVER];
        /** @param list<string> $arguments */
        $run = static function (array $arguments) use ($command, $root, $environment): string {
            $process = new Process([...$command, ...$arguments], $root, $environment, timeout: 600);
            runTaskProcess($process);

            return $process->getOutput();
        };
        try {
            $run(['up', '-d', '--build', '--no-deps', '--wait', 'php', 'charts']);
            $run(['exec', '-T', 'php', 'php', 'bin/console', 'about']);
            echo "Production PHP/charts image smoke healthy. Full demo initialization, workers and live updates are not exercised here.\n";
        } finally {
            // Exact checkout-owned project only. Preserve its application volume.
            // Bypass the task runner, which refuses new commands after an interruption.
            (new Process([...$command, 'down', '--remove-orphans'], $root, $environment, timeout: 60))->mustRun();
        }

        return 0;
    }));
}

const PRODUCTION_PROJECT = 'personal-finance-prod';
const PRODUCTION_FILE = '.env.lan.local';

/** @param list<string> $arguments */
function productionRun(array $arguments, bool $tty = false, bool $quiet = false): int
{
    $root = \dirname(__DIR__);
    $file = $root.'/'.PRODUCTION_FILE;
    if (is_link($file) || !is_file($file) || !filesize($file)) {
        throw new \RuntimeException('Expected a private regular file: '.PRODUCTION_FILE.'. Run prod:up first.');
    }
    if (!chmod($file, 0600)) {
        throw new \RuntimeException('Cannot secure private production settings.');
    }
    // Compose otherwise gives the calling shell precedence over the private file.
    $environment = [
        'DEMO_ENV_FILE' => $file,
        'COMPOSE_PROFILES' => '',
        'FINANCE_RESTART_POLICY' => RESTART_DEPLOYED,
        'HTTP_PORT' => false,
        'CHATGPT_CALLBACK_PORT' => false,
        'FINANCE_HTTP_BIND' => false,
        'FINANCE_MCP_HOST' => false,
        'FINANCE_PROD_INBOX' => false,
        'MERCURE_JWT_SECRET' => false,
    ];
    $process = new Process(['docker', 'compose', '--project-name', PRODUCTION_PROJECT, '--env-file', $file, '-f', 'compose.yaml', '-f', 'compose.prod.yaml', ...$arguments], $root, $environment, timeout: $tty ? null : 1200);
    if ($tty) {
        $process->setTty(true);
    }

    $exit = runTaskProcess($process, false, $quiet ? null : static function (string $type, string $data): void {
        fwrite(Process::ERR === $type ? \STDERR : \STDOUT, $data);
    });
    if ($quiet && 0 !== $exit) {
        // Only prod:up suppresses output. Never capture an interactive console session.
        $directory = $root.'/var/qa/prod-up';
        if (!is_dir($directory)) {
            mkdir($directory, 0700, true);
        }
        $path = $directory.'/failure-'.bin2hex(random_bytes(6)).'.log';
        $handle = fopen($path, 'xb');
        if (false !== $handle && chmod($path, 0600)) {
            $output = $process->getOutput()."\n".$process->getErrorOutput();
            if (\strlen($output) === fwrite($handle, $output) && fclose($handle)) {
                fwrite(\STDERR, 'Private failure diagnostics: '.$path."\n");
            }
        }
    }

    return $exit;
}

#[AsTask(namespace: 'prod', name: 'up', description: 'Build, migrate and start the permanent installation without demo fixtures.')]
function productionUp(): int
{
    $file = \dirname(__DIR__).'/'.PRODUCTION_FILE;
    if (!file_exists($file) && !is_link($file)) {
        $handle = fopen($file, 'xb');
        if (false === $handle || !chmod($file, 0600)) {
            throw new \RuntimeException('Cannot create private production settings.');
        }
        $settings = implode("\n", [
            'APP_SECRET='.bin2hex(random_bytes(32)),
            'MERCURE_JWT_SECRET='.bin2hex(random_bytes(32)),
            'FINANCE_MCP_TOKEN='.bin2hex(random_bytes(32)),
            'FINANCE_MCP_EMAIL=', 'JEV_API_KEY=',
            'LOCAL_MODEL_URL=', 'LOCAL_MODEL_NAME=',
            'HTTP_PORT=8094', 'CHATGPT_CALLBACK_PORT=1456',
            'FINANCE_HTTP_BIND=127.0.0.1', 'FINANCE_MCP_HOST=127.0.0.1', 'FINANCE_PROD_INBOX=', '',
        ]);
        if (\strlen($settings) !== fwrite($handle, $settings) || !fclose($handle)) {
            throw new \RuntimeException('Incomplete production settings; inspect the private file before retrying.');
        }
        echo 'Created '.PRODUCTION_FILE." with loopback defaults. Edit it and rerun prod:up to apply changes.\n";
    }
    $console = ['run', '--rm', '--no-deps', '-T', 'php', 'php', 'bin/console'];
    foreach ([
        'Build' => ['build', 'php', 'charts', 'hatfield'],
        'Stop writers' => ['stop', '--timeout', '60', 'php', 'worker', 'chat-worker', 'hatfield'],
        'Central migration' => [...$console, 'doctrine:migrations:migrate', '--no-interaction', '--allow-no-migration'],
        'Tenant migration' => [...$console, 'app:tenant:migrate', '--no-interaction'],
        'Start' => ['up', '-d', '--no-build', '--wait'],
    ] as $step => $command) {
        echo $step."...\n";
        if (0 !== productionRun($command, quiet: true)) {
            fwrite(\STDERR, $step." failed. Data volumes were kept; fix the problem before running prod:up again.\n");

            return 1;
        }
    }

    echo "Production services ready.\n";

    return 0;
}

#[AsTask(namespace: 'prod', name: 'stop', description: 'Stop permanent services and preserve containers.')]
function productionStop(): int
{
    return productionRun(['stop', '--timeout', '60']);
}

#[AsTask(namespace: 'prod', name: 'down', description: 'Remove permanent containers, keeping all volumes.')]
function productionDown(): int
{
    return productionRun(['down', '--timeout', '60']);
}

#[AsTask(namespace: 'prod', name: 'restart', description: 'Restart existing production containers.')]
function productionRestart(): int
{
    return productionRun(['restart', '--timeout', '60']);
}

#[AsTask(namespace: 'prod', name: 'ps', description: 'Show permanent service status.')]
function productionPs(): int
{
    return productionRun(['ps', '--all']);
}

#[AsTask(namespace: 'prod', name: 'logs', description: 'Show recent production service logs.')]
function productionLogs(): int
{
    return productionRun(['logs', '--tail', '100']);
}

/** @param list<string> $arguments */
#[AsTask(namespace: 'prod', name: 'console', description: 'Run the production console; pass arguments after --.')]
function productionConsole(#[AsArgsAfterOptionEnd] array $arguments = []): int
{
    $tty = stream_isatty(\STDIN) && stream_isatty(\STDOUT);

    return productionRun(['exec', ...($tty ? [] : ['-T']), 'php', 'php', 'bin/console', ...$arguments], $tty);
}
