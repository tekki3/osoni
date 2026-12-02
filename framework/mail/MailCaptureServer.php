<?php
declare(strict_types=1);

namespace Osoni\Mail;

use RuntimeException;

/** @internal */
final class MailCaptureServer
{
    private const MAX_MESSAGE_BYTES = 10 * 1024 * 1024;
    private const MAX_HTTP_BODY_BYTES = 16384;
    private const MAX_CLIENTS = 32;
    private const CLIENT_IDLE_SECONDS = 120;
    /** @var array<int, array<string, mixed>> */
    private array $clients = [];
    private int $smtpPort = 1025;
    private int $webPort = 8025;
    private readonly string $formToken;

    public function __construct(private readonly MailCaptureStore $store)
    {
        $this->formToken = bin2hex(random_bytes(32));
    }

    public function run(int $smtpPort = 1025, int $webPort = 8025): never
    {
        self::validatePort($smtpPort);
        self::validatePort($webPort);
        if ($smtpPort === $webPort) {
            throw new \InvalidArgumentException('SMTP and inbox ports must be different.');
        }
        $this->smtpPort = $smtpPort;
        $this->webPort = $webPort;

        $smtp = $this->listen($smtpPort);
        try {
            $web = $this->listen($webPort);
        } catch (\Throwable $error) {
            fclose($smtp);
            throw $error;
        }
        stream_set_blocking($smtp, false);
        stream_set_blocking($web, false);
        fwrite(STDOUT, "osoniMail SMTP capture: 127.0.0.1:$smtpPort\nInbox: http://127.0.0.1:$webPort\nPress Ctrl+C to stop.\n");
        fflush(STDOUT);

        try {
            while (true) {
                $read = [$smtp, $web];
                $write = [];
                foreach ($this->clients as $client) {
                    $read[] = $client['stream'];
                    if ($client['output'] !== '') {
                        $write[] = $client['stream'];
                    }
                }
                $except = [];
                $ready = stream_select($read, $write, $except, 1);
                if ($ready === false) {
                    throw new RuntimeException('The local mail listener failed.');
                }
                foreach ($read as $stream) {
                    if ($stream === $smtp || $stream === $web) {
                        $this->accept($stream, $stream === $smtp ? 'smtp' : 'http');
                        continue;
                    }
                    $id = (int) $stream;
                    if (!isset($this->clients[$id])) {
                        continue;
                    }
                    $chunk = fread($stream, 8192);
                    if ($chunk === false) {
                        $this->closeClient($id);
                        continue;
                    }
                    if ($chunk === '' && feof($stream)) {
                        $this->closeClient($id);
                        continue;
                    }
                    if ($chunk !== '') {
                        $this->clients[$id]['last_activity'] = time();
                        $this->clients[$id]['input'] .= $chunk;
                        if ($this->clients[$id]['type'] === 'smtp') {
                            $this->processSmtp($id);
                        } else {
                            $this->processHttp($id);
                        }
                    }
                }
                foreach ($write as $stream) {
                    $id = (int) $stream;
                    if (!isset($this->clients[$id])) {
                        continue;
                    }
                    $written = fwrite($stream, $this->clients[$id]['output']);
                    if ($written === false) {
                        $this->closeClient($id);
                        continue;
                    }
                    $this->clients[$id]['output'] = substr($this->clients[$id]['output'], $written);
                    if ($this->clients[$id]['output'] === '' && $this->clients[$id]['close_after_write']) {
                        $this->closeClient($id);
                    }
                }
                foreach ($this->clients as $id => $client) {
                    if (time() - $client['last_activity'] > self::CLIENT_IDLE_SECONDS) {
                        $this->closeClient($id);
                    }
                }
            }
        } finally {
            foreach (array_keys($this->clients) as $id) {
                $this->closeClient($id);
            }
            fclose($smtp);
            fclose($web);
        }
    }

    /** @return resource */
    private function listen(int $port)
    {
        $server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN);
        if ($server === false) {
            throw new RuntimeException("Cannot listen on 127.0.0.1:$port: $error ($errno).");
        }
        return $server;
    }

    private function accept($server, string $type): void
    {
        $stream = stream_socket_accept($server, 0);
        if ($stream === false) {
            return;
        }
        if (count($this->clients) >= self::MAX_CLIENTS) {
            fclose($stream);
            return;
        }
        stream_set_blocking($stream, false);
        $this->clients[(int) $stream] = [
            'stream' => $stream,
            'type' => $type,
            'input' => '',
            'output' => $type === 'smtp' ? "220 osoniMail SMTP capture ready\r\n" : '',
            'close_after_write' => false,
            'state' => 'command',
            'mail_from' => '',
            'mail_started' => false,
            'recipients' => [],
            'data' => '',
            'last_activity' => time(),
        ];
    }

    private function processSmtp(int $id): void
    {
        while (isset($this->clients[$id])) {
            $client =& $this->clients[$id];
            if ($client['state'] === 'data' || $client['state'] === 'discard') {
                $end = strpos($client['input'], "\r\n");
                if ($end === false) {
                    if (strlen($client['input']) > 65536) {
                        $this->closeClient($id);
                    }
                    return;
                }
                $line = substr($client['input'], 0, $end);
                $client['input'] = substr($client['input'], $end + 2);
                if ($line === '.') {
                    if ($client['state'] === 'discard') {
                        $client['output'] .= "552 5.3.4 Message exceeds 10 MiB\r\n";
                    } else {
                        try {
                            $message = $this->store->capture($client['data'], $client['mail_from'], $client['recipients']);
                            $client['output'] .= '250 2.0.0 Captured ' . $message['id'] . "\r\n";
                        } catch (RuntimeException $error) {
                            fwrite(STDERR, 'osoniMail capture failed: ' . $error->getMessage() . PHP_EOL);
                            $client['output'] .= "451 4.3.0 Message could not be stored\r\n";
                        }
                    }
                    $client['state'] = 'command';
                    $client['data'] = '';
                    $client['mail_from'] = '';
                    $client['mail_started'] = false;
                    $client['recipients'] = [];
                    continue;
                }
                if ($client['state'] === 'discard') {
                    continue;
                }
                if (str_starts_with($line, '..')) {
                    $line = substr($line, 1);
                }
                if (strlen($client['data']) + strlen($line) + 2 > self::MAX_MESSAGE_BYTES) {
                    $client['data'] = '';
                    $client['state'] = 'discard';
                } else {
                    $client['data'] .= $line . "\r\n";
                }
                continue;
            }

            $end = strpos($client['input'], "\r\n");
            if ($end === false) {
                if (strlen($client['input']) > 2048) {
                    $client['output'] .= "500 5.5.2 Line too long\r\n";
                    $client['close_after_write'] = true;
                }
                return;
            }
            $line = substr($client['input'], 0, $end);
            $client['input'] = substr($client['input'], $end + 2);
            if (strlen($line) > 2048 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $line)) {
                $client['output'] .= "500 5.5.2 Invalid command\r\n";
                continue;
            }
            $this->smtpCommand($client, $line);
            if ($client['close_after_write']) {
                return;
            }
        }
    }

    /** @param array<string, mixed> $client */
    private function smtpCommand(array &$client, string $line): void
    {
        if (preg_match('/^(EHLO|HELO)\s+[^ ]+$/iD', $line)) {
            $client['output'] .= "250-osoniMail\r\n250-SIZE 10485760\r\n250 HELP\r\n";
        } elseif (preg_match('/^MAIL FROM:\s*<([^<>]{0,254})>(?:\s+.*)?$/iD', $line, $match)) {
            $client['mail_from'] = $match[1];
            $client['mail_started'] = true;
            $client['recipients'] = [];
            $client['output'] .= "250 2.1.0 Sender accepted\r\n";
        } elseif (preg_match('/^RCPT TO:\s*<([^<>]{1,254})>(?:\s+.*)?$/iD', $line, $match)
            && $client['mail_started'] && count($client['recipients']) < 100) {
            $client['recipients'][] = $match[1];
            $client['output'] .= "250 2.1.5 Recipient accepted\r\n";
        } elseif (strcasecmp($line, 'DATA') === 0 && $client['mail_started'] && $client['recipients'] !== []) {
            $client['state'] = 'data';
            $client['data'] = '';
            $client['output'] .= "354 End data with <CRLF>.<CRLF>\r\n";
        } elseif (strcasecmp($line, 'RSET') === 0) {
            $client['mail_from'] = '';
            $client['mail_started'] = false;
            $client['recipients'] = [];
            $client['state'] = 'command';
            $client['output'] .= "250 2.0.0 Reset\r\n";
        } elseif (strcasecmp($line, 'NOOP') === 0) {
            $client['output'] .= "250 2.0.0 OK\r\n";
        } elseif (preg_match('/^VRFY\b/i', $line)) {
            $client['output'] .= "252 2.5.2 Cannot verify user\r\n";
        } elseif (strcasecmp($line, 'QUIT') === 0) {
            $client['output'] .= "221 2.0.0 Bye\r\n";
            $client['close_after_write'] = true;
        } elseif (preg_match('/^(AUTH|STARTTLS)\b/i', $line)) {
            $client['output'] .= "502 5.5.1 Authentication and TLS are not available in local capture mode\r\n";
        } else {
            $client['output'] .= "503 5.5.1 Bad sequence or unsupported command\r\n";
        }
    }

    private function processHttp(int $id): void
    {
        $client =& $this->clients[$id];
        $separator = strpos($client['input'], "\r\n\r\n");
        if ($separator === false) {
            if (strlen($client['input']) > 16384) {
                $this->httpReply($client, 400, 'Bad Request', 'Request headers are too large.');
            }
            return;
        }
        if ($separator > 16384) {
            $this->httpReply($client, 400, 'Bad Request', 'Request headers are too large.');
            return;
        }
        $headerBlock = substr($client['input'], 0, $separator);
        $lines = explode("\r\n", $headerBlock);
        if (!preg_match('/^(GET|HEAD|POST) (\/[^ ]*) HTTP\/1\.[01]$/D', array_shift($lines) ?? '', $request)) {
            $this->httpReply($client, 400, 'Bad Request', 'Invalid HTTP request.');
            return;
        }
        $headers = [];
        foreach ($lines as $line) {
            if (!preg_match('/^([A-Za-z0-9-]+):[ \t]*([^\r\n]*)$/D', $line, $match)) {
                $this->httpReply($client, 400, 'Bad Request', 'Invalid HTTP header.');
                return;
            }
            $name = strtolower($match[1]);
            if (isset($headers[$name])) {
                $this->httpReply($client, 400, 'Bad Request', 'Duplicate HTTP header.');
                return;
            }
            $headers[$name] = trim($match[2]);
        }
        $host = strtolower($headers['host'] ?? '');
        if (!in_array($host, ['127.0.0.1:' . $this->webPort(), 'localhost:' . $this->webPort()], true)) {
            $this->httpReply($client, 400, 'Bad Request', 'Invalid Host header.');
            return;
        }
        if (isset($headers['transfer-encoding'])) {
            $this->httpReply($client, 400, 'Bad Request', 'Transfer-Encoding is not supported.');
            return;
        }
        $length = $headers['content-length'] ?? '0';
        if (!ctype_digit($length) || (int) $length > self::MAX_HTTP_BODY_BYTES) {
            $this->httpReply($client, 413, 'Payload Too Large', 'Request body is too large.');
            return;
        }
        $bodyOffset = $separator + 4;
        if (strlen($client['input']) - $bodyOffset < (int) $length) {
            return;
        }
        $body = substr($client['input'], $bodyOffset, (int) $length);
        $client['input'] = '';
        $this->httpRoute($client, $request[1], $request[2], $headers, $body);
    }

    /** @param array<string, string> $headers */
    private function httpRoute(array &$client, string $method, string $target, array $headers, string $body): void
    {
        $path = parse_url($target, PHP_URL_PATH);
        if (!is_string($path) || str_contains($target, '#')) {
            $this->httpReply($client, 400, 'Bad Request', 'Invalid request path.');
            return;
        }
        if ($method === 'POST') {
            if (strtolower(trim(explode(';', $headers['content-type'] ?? '')[0])) !== 'application/x-www-form-urlencoded') {
                $this->httpReply($client, 415, 'Unsupported Media Type', 'Use a form submission.');
                return;
            }
            parse_str($body, $form);
            if (!is_string($form['token'] ?? null) || !hash_equals($this->formToken, $form['token'])) {
                $this->httpReply($client, 403, 'Forbidden', 'The form token is invalid or expired.');
                return;
            }
            if ($path === '/clear') {
                $this->store->clear();
                $this->httpReply($client, 303, 'See Other', '', ['Location' => '/']);
                return;
            }
            if (preg_match('~^/messages/([a-f0-9]{32})/delete$~D', $path, $match)) {
                try {
                    $this->store->delete($match[1]);
                    $this->httpReply($client, 303, 'See Other', '', ['Location' => '/']);
                } catch (MailCaptureNotFound) {
                    $this->httpReply($client, 404, 'Not Found', 'Captured email not found.');
                }
                return;
            }
            $this->httpReply($client, 404, 'Not Found', 'Page not found.');
            return;
        }
        if ($method !== 'GET' && $method !== 'HEAD') {
            $this->httpReply($client, 405, 'Method Not Allowed', 'Use GET, HEAD, or POST.', ['Allow' => 'GET, HEAD, POST']);
            return;
        }
        if ($path === '/') {
            $this->httpReply($client, 200, 'OK', $this->inbox(), [], $method === 'HEAD');
            return;
        }
        if (preg_match('~^/messages/([a-f0-9]{32})$~D', $path, $match)) {
            try {
                $this->httpReply($client, 200, 'OK', $this->detail($match[1]), [], $method === 'HEAD');
            } catch (MailCaptureNotFound) {
                $this->httpReply($client, 404, 'Not Found', 'Captured email not found.', [], $method === 'HEAD');
            }
            return;
        }
        if (preg_match('~^/messages/([a-f0-9]{32})/raw$~D', $path, $match)) {
            try {
                $raw = $this->store->raw($match[1]);
                $this->httpReply($client, 200, 'OK', $raw, [
                    'Content-Type' => 'message/rfc822',
                    'Content-Disposition' => 'attachment; filename="osonimail-' . $match[1] . '.eml"',
                ], $method === 'HEAD', false);
            } catch (MailCaptureNotFound) {
                $this->httpReply($client, 404, 'Not Found', 'Captured email not found.', [], $method === 'HEAD');
            }
            return;
        }
        $this->httpReply($client, 404, 'Not Found', 'Page not found.', [], $method === 'HEAD');
    }

    private function inbox(): string
    {
        $rows = '';
        foreach ($this->store->listing() as $message) {
            $id = self::escape($message['id']);
            $rows .= '<tr><td>' . self::escape($message['received_at']) . '</td><td>'
                . self::escape($message['from']) . '</td><td>' . self::escape($message['to']) . '</td><td><a href="/messages/'
                . $id . '">' . self::escape($message['subject'] !== '' ? $message['subject'] : '(no subject)')
                . '</a></td><td>' . number_format($message['raw_size']) . ' bytes</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="5" class="empty">No captured email yet. Send mail to 127.0.0.1:' . $this->smtpPort()
                . ' and it will appear here.</td></tr>';
        }
        return $this->page('Inbox', '<header><div><h1>osoniMail</h1><p>Local development email capture</p></div>'
            . '<form method="post" action="/clear"><input type="hidden" name="token" value="' . $this->formToken
            . '"><button class="danger" type="submit">Clear inbox</button></form></header>'
            . '<p class="notice">SMTP capture on <code>127.0.0.1:' . $this->smtpPort()
            . '</code>. Messages are stored privately and are never delivered.</p><div class="table-wrap"><table><thead><tr>'
            . '<th>Received (UTC)</th><th>From</th><th>To</th><th>Subject</th><th>Size</th></tr></thead><tbody>'
            . $rows . '</tbody></table></div>');
    }

    private function detail(string $id): string
    {
        $message = $this->store->message($id);
        $headers = '';
        foreach ($message['headers'] as $name => $value) {
            $headers .= '<tr><th>' . self::escape((string) $name) . '</th><td>' . self::escape((string) $value) . '</td></tr>';
        }
        $html = $message['html'] === ''
            ? '<p class="empty">No HTML body.</p>'
            : '<iframe title="Captured HTML email" sandbox referrerpolicy="no-referrer" srcdoc="'
                . self::escape('<!doctype html><meta http-equiv="Content-Security-Policy" content="default-src \'none\'; img-src data:; style-src \'unsafe-inline\' data:; font-src data:"><body>'
                    . $message['html'] . '</body>') . '"></iframe>';
        $text = $message['text'] === '' ? '<p class="empty">No plain-text body.</p>'
            : '<pre>' . self::escape($message['text']) . '</pre>';
        $warning = $message['parse_error']
            ? '<p class="notice">This email could not be decoded as MIME. The raw source is still available.</p>' : '';
        return $this->page($message['subject'] !== '' ? $message['subject'] : '(no subject)',
            '<p><a href="/">&larr; Inbox</a></p><header><div><h1>' . self::escape($message['subject'] !== '' ? $message['subject'] : '(no subject)')
            . '</h1><p>Received ' . self::escape($message['received_at']) . ' UTC</p></div><form method="post" action="/messages/'
            . self::escape($id) . '/delete"><input type="hidden" name="token" value="' . $this->formToken
            . '"><button class="danger" type="submit">Delete</button></form></header>' . $warning
            . '<p><a class="button" href="/messages/' . self::escape($id) . '/raw">Download raw email</a></p>'
            . '<section><h2>Envelope</h2><dl><dt>From</dt><dd>' . self::escape($message['from'])
            . '</dd><dt>To</dt><dd>' . self::escape($message['to']) . '</dd><dt>Message-ID</dt><dd>'
            . self::escape($message['message_id']) . '</dd></dl></section><section><h2>Headers</h2><table><tbody>'
            . $headers . '</tbody></table></section><section><h2>HTML</h2>' . $html
            . '</section><section><h2>Plain text</h2>' . $text . '</section>');
    }

    private function page(string $title, string $content): string
    {
        return '<!doctype html><html lang="en-US"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::escape($title) . ' - osoniMail</title><style>'
            . 'body{font:16px system-ui,sans-serif;line-height:1.5;margin:0 auto;padding:1.25rem;max-width:1100px;color:#18212b;background:#f5f7fa}'
            . 'header{display:flex;align-items:center;justify-content:space-between;gap:1rem}h1{font-size:1.65rem;margin:.5rem 0}h2{font-size:1.2rem}'
            . 'p{margin:.5rem 0 1rem}section,.table-wrap,.notice{background:#fff;border:1px solid #d5dce5;border-radius:.5rem;padding:1rem;margin:1rem 0}'
            . '.notice{background:#eef6ff}.table-wrap{overflow:auto}table{border-collapse:collapse;width:100%}td,th{text-align:left;vertical-align:top;padding:.65rem;border-bottom:1px solid #e4e8ee}'
            . 'th{font-weight:650}td{overflow-wrap:anywhere}a{color:#075db5}a.button,button{display:inline-block;padding:.55rem .85rem;border:1px solid #9ba8b7;border-radius:.35rem;background:#fff;color:#18212b;text-decoration:none;font:inherit;cursor:pointer}'
            . 'button.danger{color:#9e1d1d}code,pre{font-family:ui-monospace,monospace}pre{white-space:pre-wrap;overflow-wrap:anywhere;background:#fff;padding:1rem;border:1px solid #d5dce5;border-radius:.35rem}'
            . 'iframe{display:block;width:100%;height:34rem;border:1px solid #d5dce5;background:#fff}.empty{color:#657384;padding:.75rem}dl{display:grid;grid-template-columns:8rem 1fr;gap:.45rem;margin:0}dt{font-weight:650}dd{margin:0;overflow-wrap:anywhere}'
            . '@media(max-width:650px){body{padding:.75rem}header{align-items:flex-start}.table-wrap{padding:.4rem}td,th{padding:.45rem;font-size:.9rem}}'
            . '</style></head><body>' . $content . '</body></html>';
    }

    /** @param array<string, string> $extraHeaders */
    private function httpReply(array &$client, int $status, string $reason, string $body, array $extraHeaders = [], bool $head = false, bool $html = true): void
    {
        $headers = [
            'Content-Type' => $html ? 'text/html; charset=UTF-8' : 'message/rfc822',
            'Content-Length' => (string) strlen($body),
            'Connection' => 'close',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src data:; frame-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'",
            'X-Frame-Options' => 'DENY',
        ];
        foreach ($extraHeaders as $name => $value) {
            $headers[$name] = $value;
        }
        $client['output'] .= "HTTP/1.1 $status $reason\r\n";
        foreach ($headers as $name => $value) {
            $client['output'] .= $name . ': ' . $value . "\r\n";
        }
        $client['output'] .= "\r\n" . ($head ? '' : $body);
        $client['close_after_write'] = true;
    }

    private function closeClient(int $id): void
    {
        if (isset($this->clients[$id])) {
            fclose($this->clients[$id]['stream']);
            unset($this->clients[$id]);
        }
    }

    private function smtpPort(): int
    {
        return $this->smtpPort;
    }

    private function webPort(): int
    {
        return $this->webPort;
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function validatePort(int $port): void
    {
        if ($port < 1024 || $port > 65535) {
            throw new \InvalidArgumentException('Use ports between 1024 and 65535.');
        }
    }
}
