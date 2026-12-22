<?php

declare(strict_types=1);

namespace AppTasks;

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
        assertRestartPolicy('deployment', $production, [...$environment, 'FINANCE_RESTART_POLICY' => RESTART_DEPLOYED], RESTART_DEPLOYED);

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
