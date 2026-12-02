<?php
declare(strict_types=1);

namespace Osoni\Mail;

use InvalidArgumentException;
use Osoni\Application;
use RuntimeException;

/** @internal */
final class MailCaptureConsole
{
    public function __construct(private readonly Application $app)
    {
    }

    /** @param list<string> $arguments */
    public function run(array $arguments): never
    {
        if (($this->app->config['environment'] ?? 'production') !== 'local') {
            throw new RuntimeException('mail:serve is available only when APP_ENV=local.');
        }
        $capture = $this->app->config['mail']['capture'] ?? [];
        if (!is_array($capture)) {
            throw new RuntimeException('OsoniMail capture configuration must be an array.');
        }
        $ports = [
            'smtp-port' => self::configuredPort($capture['smtp_port'] ?? '1025', 'OSONIMAIL_SMTP_PORT'),
            'web-port' => self::configuredPort($capture['web_port'] ?? '8025', 'OSONIMAIL_WEB_PORT'),
        ];
        $seen = [];
        foreach ($arguments as $argument) {
            if (!preg_match('/^--(smtp-port|web-port)=([0-9]{1,5})$/D', $argument, $match)) {
                throw new InvalidArgumentException('Usage: php osoni mail:serve [--smtp-port=1025] [--web-port=8025].');
            }
            $port = (int) $match[2];
            if ($port < 1024 || $port > 65535) {
                throw new InvalidArgumentException('Use ports between 1024 and 65535.');
            }
            if (isset($seen[$match[1]])) {
                throw new InvalidArgumentException('Do not repeat mail:serve port options.');
            }
            $seen[$match[1]] = true;
            $ports[$match[1]] = $port;
        }
        if ($ports['smtp-port'] === $ports['web-port']) {
            throw new InvalidArgumentException('SMTP and inbox ports must be different.');
        }
        $store = new MailCaptureStore($this->app->root, $this->app->storagePath);
        (new MailCaptureServer($store))->run($ports['smtp-port'], $ports['web-port']);
    }

    private static function configuredPort(mixed $value, string $setting): int
    {
        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1024 || (int) $value > 65535) {
            throw new RuntimeException("$setting must be an integer between 1024 and 65535.");
        }
        return (int) $value;
    }
}
