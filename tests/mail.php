<?php
declare(strict_types=1);

use Osoni\Application;
use Osoni\Database;
use Osoni\Mail\DeliveryException;
use Osoni\Mail\Imap;
use Osoni\Mail\Mailer;
use Osoni\Mail\MailSocket;
use Osoni\Mail\Message;
use Osoni\Mail\Mime;
use Osoni\Mail\Smtp;

/** @param array<string, mixed> $options */
function mailFixture(array $options, callable $work): array
{
    global $temp, $root;
    $name = $temp . '/mail-fixture-' . bin2hex(random_bytes(5));
    $options['transcript'] = $name . '.transcript';
    file_put_contents($name . '.json', json_encode($options, JSON_THROW_ON_ERROR));
    $process = proc_open([PHP_BINARY, $root . '/tests/fixtures/mail-server.php', $name . '.json'], [
        0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['file', $name . '.log', 'a'],
    ], $pipes, null, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the mail fixture.');
    }
    if (PHP_OS_FAMILY !== 'Windows') {
        stream_set_timeout($pipes[1], 10);
    }
    try {
        $address = fgets($pipes[1]);
        if ($address === false) {
            throw new RuntimeException('Mail fixture did not start: ' . file_get_contents($name . '.log'));
        }
        $port = explode(':', trim($address))[1];
        $work([
            'host' => '127.0.0.1', 'port' => $port, 'timeout' => '3',
            'encryption' => $options['encryption'] ?? 'none',
            'username' => '', 'password' => '',
            'ca_file' => $options['certificate'] ?? '',
        ]);
        fclose($pipes[1]);
        $exit = proc_close($process);
        $process = null;
        $log = file_get_contents($name . '.log');
        check($exit === 0, "Mail fixture exited with $exit: $log");
        same('', $log);
        return json_decode((string) file_get_contents($options['transcript']), true, 32, JSON_THROW_ON_ERROR);
    } finally {
        if (is_resource($process)) {
            if (is_resource($pipes[1])) {
                fclose($pipes[1]);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }
}

function mailCertificate(): string
{
    global $temp;
    $pem = $temp . '/mail-certificate.pem';
    if (is_file($pem)) {
        return $pem;
    }
    $config = $temp . '/openssl.cnf';
    file_put_contents($config, <<<'CONFIG'
[req]
distinguished_name = dn
[dn]
[server]
subjectAltName = IP:127.0.0.1
basicConstraints = critical,CA:TRUE
keyUsage = critical,digitalSignature,keyEncipherment,keyCertSign
extendedKeyUsage = serverAuth
CONFIG);
    $options = ['config' => $config, 'private_key_bits' => 2048, 'digest_alg' => 'sha256', 'x509_extensions' => 'server'];
    $key = openssl_pkey_new($options);
    if ($key === false) {
        throw new RuntimeException('Cannot create the test key.');
    }
    $csr = openssl_csr_new(['commonName' => '127.0.0.1'], $key, $options);
    if ($csr === false) {
        throw new RuntimeException('Cannot create the test certificate request.');
    }
    $certificate = openssl_csr_sign($csr, null, $key, 1, $options);
    if ($certificate === false || !openssl_x509_export($certificate, $cert) || !openssl_pkey_export($key, $private, null, $options)) {
        throw new RuntimeException('Cannot create the test certificate.');
    }
    file_put_contents($pem, $cert . $private);
    \Osoni\Filesystem::permissions($pem, 0600);
    return $pem;
}

function mailApp(array $mail = []): Application
{
    global $temp, $config;
    $settings = $config;
    $settings['mail'] = $mail + ['from' => 'sender@example.test'];
    $app = new Application($temp, $settings);
    $app->db->pdo();
    global $root;
    foreach ([
        '20261113150000_create_emails.php',
        '20261113160000_create_auth.php',
        '20261207200000_link_emails_to_users.php',
    ] as $file) {
        (require $root . '/database/migrations/' . $file)->up($app->db->pdo());
    }
    return $app;
}

function mailCaptureFreePort(): int
{
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    if ($server === false) {
        throw new RuntimeException("Cannot allocate a local test port: $error ($errno).");
    }
    $address = stream_socket_get_name($server, false);
    fclose($server);
    if ($address === false) {
        throw new RuntimeException('Cannot read the local test port.');
    }
    return (int) substr(strrchr($address, ':'), 1);
}

test('Mail migration creates the table and index and rolls back completely', static function (): void {
    global $temp, $root;
    $db = new Database($temp, ['driver' => 'sqlite', 'database' => ':memory:']);
    $migration = require $root . '/database/migrations/20261113150000_create_emails.php';
    $migration->up($db->pdo());
    same(1, (int) $db->execute("SELECT COUNT(*) FROM sqlite_master WHERE name = 'emails_queue'")->fetchColumn());
    $migration->down($db->pdo());
    same(0, (int) $db->execute("SELECT COUNT(*) FROM sqlite_master WHERE name = 'emails'")->fetchColumn());
});

test('Mail-user migration links existing messages and preserves ambiguous messages as unlinked', static function (): void {
    global $temp, $root;
    $db = new Database($temp, ['driver' => 'sqlite', 'database' => ':memory:']);
    (require $root . '/database/migrations/20261113150000_create_emails.php')->up($db->pdo());
    (require $root . '/database/migrations/20261113160000_create_auth.php')->up($db->pdo());
    $userId = (int) $db->insert('users', [
        'name' => 'Known', 'email' => 'known@example.test', 'password_hash' => 'unused', 'created_at' => time(),
    ]);
    $secondUserId = (int) $db->insert('users', [
        'name' => 'Other', 'email' => 'other@example.test', 'password_hash' => 'unused', 'created_at' => time(),
    ]);
    $insertEmail = static fn (string $direction, string $from, string $to): int => (int) $db->insert('emails', [
        'direction' => $direction, 'status' => $direction === 'incoming' ? 'received' : 'queued',
        'from_address' => $from, 'to_addresses' => $to, 'subject' => 'Test', 'text_body' => '', 'html_body' => '',
        'message_id' => '', 'headers_json' => '{}', 'raw_message' => '', 'created_at' => 'now', 'updated_at' => 'now',
    ]);
    $incomingId = $insertEmail('incoming', 'Known User <KNOWN@example.test>', '[]');
    $outgoingId = $insertEmail('outgoing', 'sender@example.test', '["known@example.test"]');
    $ambiguousId = $insertEmail('outgoing', 'sender@example.test', '["known@example.test","other@example.test"]');

    $migration = require $root . '/database/migrations/20261207200000_link_emails_to_users.php';
    $migration->up($db->pdo());
    same($userId, (int) $db->execute('SELECT user_id FROM emails WHERE id = ?', [$incomingId])->fetchColumn());
    same($userId, (int) $db->execute('SELECT user_id FROM emails WHERE id = ?', [$outgoingId])->fetchColumn());
    same(null, $db->execute('SELECT user_id FROM emails WHERE id = ?', [$ambiguousId])->fetchColumn());
    same($secondUserId, (int) $db->execute('SELECT id FROM users WHERE email = ?', ['other@example.test'])->fetchColumn());
    $migration->down($db->pdo());
    $columns = $db->execute('PRAGMA table_info(emails)')->fetchAll();
    check(!in_array('user_id', array_column($columns, 'name'), true));
});

test('Stored mail is linked to a known sender or sole known recipient', static function (): void {
    $app = mailApp();
    $userId = (int) $app->db->insert('users', [
        'name' => 'Known', 'email' => 'known@example.test', 'password_hash' => 'unused', 'created_at' => time(),
    ]);
    $outgoingId = $app->mail->queue($app->mail->compose([
        'to' => ['KNOWN@example.test'], 'text' => 'Outgoing',
    ]));
    same($userId, (int) $app->mail->store->find($outgoingId)['user_id']);
    $incomingId = $app->mail->store->receive([
        'source_key' => str_repeat('a', 64), 'uid' => '1', 'uidvalidity' => '1', 'mailbox' => 'INBOX', 'raw' => 'raw',
        'message' => [
            'from' => 'Known User <known@example.test>', 'to' => 'inbox@example.test', 'subject' => 'Incoming',
            'text' => 'Incoming body', 'html' => '', 'message_id' => '', 'headers' => [],
        ],
    ]);
    same($userId, (int) $app->mail->store->find($incomingId)['user_id']);
    $app->db->execute('DELETE FROM users WHERE id = ?', [$userId]);
    same(null, $app->mail->store->find($outgoingId)['user_id']);
    same(null, $app->mail->store->find($incomingId)['user_id']);
});

test('Message validates addresses, header injection, empty bodies, and recipients', static function (): void {
    foreach ([
        ['from' => "sender@example.test\r\nBcc: other@example.test", 'to' => ['a@example.test'], 'subject' => 'ok', 'text' => 'ok'],
        ['from' => 'sender@example.test', 'to' => [], 'subject' => 'ok', 'text' => 'ok'],
        ['from' => 'sender@example.test', 'to' => ['a@example.test'], 'subject' => "bad\r\nX: bad", 'text' => 'ok'],
        ['from' => 'sender@example.test', 'to' => ['bad address'], 'subject' => 'ok', 'text' => 'ok'],
        ['from' => 'sender@example.test', 'to' => ['a@example.test'], 'subject' => 'ok'],
    ] as $arguments) {
        raises(static fn () => new Message(...$arguments), InvalidArgumentException::class);
    }
});

test('MIME round trip preserves Unicode, long subjects, and text/HTML', static function (): void {
    $subject = str_repeat('Hello Zoë ', 20);
    $message = new Message('sender@example.test', ['a@example.test', 'b@example.test'], $subject, ".test\nHello Zoë", '<p>Hello Zoë</p>');
    $wire = $message->wire();
    foreach (explode("\r\n", $wire) as $line) {
        check(strlen($line) < 998, 'MIME-regel te lang.');
    }
    $parsed = Mime::parse($wire);
    same($subject, $parsed['subject']);
    same(".test\nHello Zoë", $parsed['text']);
    same('<p>Hello Zoë</p>', $parsed['html']);
    same($message->messageId, $parsed['message_id']);
});

test('Message builds CC, Reply-To, and multipart attachments', static function (): void {
    $message = new Message(
        'sender@example.test',
        ['a@example.test'],
        'Attachment',
        'Body',
        '',
        cc: ['cc@example.test'],
        replyTo: 'reply@example.test',
        attachments: [[
            'filename' => 'résumé.txt',
            'content' => "private\x00content",
            'mime_type' => 'text/plain',
        ]],
    );
    $wire = $message->wire();
    check(str_contains($wire, 'Cc: cc@example.test'));
    check(str_contains($wire, 'Reply-To: reply@example.test'));
    check(str_contains($wire, 'Content-Type: multipart/mixed;'));
    check(str_contains($wire, "filename*=UTF-8''r%C3%A9sum%C3%A9.txt"));
    check(str_contains($wire, base64_encode("private\x00content")));
    $parsed = Mime::parse($wire);
    same('Body', $parsed['text']);
    same('', $parsed['html']);
});

test('Mailer composes inline and file attachments and rejects invalid attachment input', static function (): void {
    global $temp;
    $mailer = new Mailer(new Database($temp, ['driver' => 'sqlite', 'database' => ':memory:']), [
        'from' => 'sender@example.test',
    ]);
    $path = $temp . '/mail-attachment.txt';
    file_put_contents($path, 'from file');
    try {
        $message = $mailer->compose([
            'to' => ['a@example.test'],
            'cc' => ['cc@example.test'],
            'reply_to' => 'reply@example.test',
            'text' => 'Body',
            'attachments' => [
                ['filename' => 'inline.bin', 'content' => 'inline', 'mime_type' => 'application/octet-stream'],
                ['path' => $path, 'filename' => 'renamed.txt', 'mime_type' => 'text/plain'],
            ],
        ]);
        same('from file', $message->attachments[1]['content']);
        same(['cc@example.test'], $message->cc);
        same('reply@example.test', $message->replyTo);
        raises(static fn () => $mailer->compose([
            'to' => ['a@example.test'], 'text' => 'x', 'cc' => 'cc@example.test',
        ]), InvalidArgumentException::class);
        raises(static fn () => $mailer->compose([
            'to' => ['a@example.test'], 'text' => 'x',
            'attachments' => [['filename' => '../unsafe.txt', 'content' => 'x']],
        ]), InvalidArgumentException::class);
    } finally {
        @unlink($path);
    }
});

test('Queued messages preserve CC, Reply-To, and attachment content', static function (): void {
    $app = mailApp();
    $id = $app->mail->queue($app->mail->compose([
        'to' => ['a@example.test'],
        'cc' => ['cc@example.test'],
        'reply_to' => 'reply@example.test',
        'text' => 'Body',
        'attachments' => [['filename' => 'binary.dat', 'content' => "\0\1\2", 'mime_type' => 'application/octet-stream']],
    ]));
    $message = $app->mail->store->claim($id);
    same(['cc@example.test'], $message->cc);
    same('reply@example.test', $message->replyTo);
    same("\0\1\2", $message->attachments[0]['content']);
});

test('MIME decodes quoted-printable and ignores attachments', static function (): void {
    $raw = "From: Sender <sender@example.test>\r\nSubject: =?ISO-8859-1?Q?Caf=E9?=\r\n"
        . "Content-Type: multipart/mixed; boundary=x\r\n\r\n"
        . "--x\r\nContent-Type: text/plain; charset=ISO-8859-1\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nCaf=E9\r\n"
        . "--x\r\nContent-Type: text/plain\r\nContent-Disposition: attachment; filename=test.txt\r\n\r\nDo not import\r\n--x--\r\n";
    $parsed = Mime::parse($raw);
    same('Café', $parsed['subject']);
    same('Café', $parsed['text']);
    raises(static fn () => Mime::parse("Subject: bad\r\n\r\n\xff"), RuntimeException::class);
    raises(static fn () => Mime::parse("Content-Transfer-Encoding: base64\r\n\r\n***"), RuntimeException::class);
    raises(static fn () => Mime::parse("Content-Type: multipart/mixed; boundary=x\r\n\r\n--x\r\nContent-Type: text/plain\r\n\r\none\r\n--x\r\nContent-Type: text/plain\r\n\r\ntwo"), RuntimeException::class);
});

test('MailSocket rejects unsafe authentication and invalid configuration', static function (): void {
    foreach ([
        ['host' => 'external.example', 'port' => '25', 'encryption' => 'none'],
        ['host' => '127.0.0.1', 'port' => '25', 'encryption' => 'none', 'username' => 'user'],
        ['host' => 'host;evil', 'port' => '25'],
        ['host' => 'localhost', 'port' => '65536'],
        ['host' => 'localhost', 'port' => '25', 'timeout' => '0'],
    ] as $settings) {
        raises(static fn () => new MailSocket($settings), InvalidArgumentException::class);
    }
});

test('SMTP sends all recipients and MIME through a real local socket', static function (): void {
    $message = new Message(
        'sender@example.test', ['a@example.test', 'b@example.test'], 'Subject', 'Hello',
        cc: ['c@example.test', 'a@example.test'],
        attachments: [['filename' => 'note.txt', 'content' => 'attachment', 'mime_type' => 'text/plain']],
    );
    $transcript = mailFixture(['protocol' => 'smtp'], static function (array $settings) use ($message): void {
        (new Smtp($settings))->send($message);
    });
    check(in_array('RCPT TO:<a@example.test>', $transcript['commands'], true));
    check(in_array('RCPT TO:<b@example.test>', $transcript['commands'], true));
    check(in_array('RCPT TO:<c@example.test>', $transcript['commands'], true));
    same(1, count(array_filter(
        $transcript['commands'],
        static fn (string $command): bool => $command === 'RCPT TO:<a@example.test>',
    )));
    same('Hello', Mime::parse($transcript['data'])['text']);
    check(str_contains($transcript['data'], 'filename="note.txt"'));
    check(str_contains($transcript['data'], base64_encode('attachment')));
});

test('SMTP supports verified implicit TLS and AUTH PLAIN', static function (): void {
    $transcript = mailFixture(['protocol' => 'smtp', 'encryption' => 'tls', 'certificate' => mailCertificate()], static function (array $settings): void {
        $settings['username'] = 'test-user';
        $settings['password'] = 'test-password';
        (new Smtp($settings))->send(new Message('sender@example.test', ['a@example.test'], 'TLS', 'Secure'));
    });
    same("\0test-user\0test-password", $transcript['auth']);
});

test('SMTP supports STARTTLS with a new EHLO and AUTH LOGIN', static function (): void {
    $transcript = mailFixture([
        'protocol' => 'smtp', 'encryption' => 'starttls', 'certificate' => mailCertificate(), 'auth' => 'LOGIN',
    ], static function (array $settings): void {
        $settings['username'] = 'test-user';
        $settings['password'] = 'test-password';
        (new Smtp($settings))->send(new Message('sender@example.test', ['a@example.test'], 'TLS', 'Secure'));
    });
    same(2, count(array_filter($transcript['commands'], static fn (string $command): bool => $command === 'EHLO localhost')));
    same('test-user:test-password', $transcript['auth']);
});

test('SMTP rejects untrusted TLS certificates', static function (): void {
    $transcript = mailFixture(['protocol' => 'smtp', 'encryption' => 'tls', 'certificate' => mailCertificate()], static function (array $settings): void {
        $settings['ca_file'] = '';
        raises(static fn () => (new Smtp($settings))->send(new Message('sender@example.test', ['a@example.test'], 'TLS', 'Secure')), DeliveryException::class);
    });
    same(true, $transcript['tls_rejected']);
    same([], $transcript['commands']);
});

test('SMTP also checks the hostname with a trusted certificate', static function (): void {
    $transcript = mailFixture([
        'protocol' => 'smtp', 'encryption' => 'tls', 'certificate' => mailCertificate(), 'expect_tls_rejection' => true,
    ], static function (array $settings): void {
        $settings['host'] = 'localhost';
        try {
            (new Smtp($settings))->send(new Message('sender@example.test', ['a@example.test'], 'TLS', 'Secure'));
            throw new RuntimeException('Hostname mismatch was not rejected.');
        } catch (DeliveryException $error) {
            check(str_contains($error->getMessage(), 'TLS certificate'));
            same(false, $error->uncertain);
        }
    });
    // The server may complete the handshake before the client rejects the hostname.
    same([], $transcript['commands']);
    same('', $transcript['data']);
});

test('SMTP does not fall back or send credentials when STARTTLS is not offered', static function (): void {
    $transcript = mailFixture(['protocol' => 'smtp'], static function (array $settings): void {
        $settings['encryption'] = 'starttls';
        $settings['username'] = 'test-user';
        $settings['password'] = 'test-password';
        raises(static fn () => (new Smtp($settings))->send(new Message('sender@example.test', ['a@example.test'], 'TLS', 'Secure')), DeliveryException::class);
    });
    same(['EHLO localhost'], $transcript['commands']);
});

test('SMTP does not send DATA when a recipient is rejected', static function (): void {
    $transcript = mailFixture(['protocol' => 'smtp', 'reject_recipient' => true], static function (array $settings): void {
        try {
            (new Smtp($settings))->send(new Message('sender@example.test', ['a@example.test', 'b@example.test'], 'x', 'x'));
            throw new RuntimeException('Expected rejection was not received.');
        } catch (DeliveryException $error) {
            same(false, $error->uncertain);
        }
    });
    check(!in_array('DATA', $transcript['commands'], true));
});

test('Database queue and CLI send stored emails and block repeats', static function (): void {
    global $temp;
    $transcript = mailFixture(['protocol' => 'smtp'], static function (array $settings) use ($temp): void {
        $app = mailApp(['smtp' => $settings, 'log' => false]);
        $file = $temp . '/outgoing.json';
        file_put_contents($file, json_encode(['to' => ['a@example.test'], 'subject' => 'Queue', 'text' => 'Message'], JSON_THROW_ON_ERROR));
        check(str_contains(console($app, ['mail:queue', $file]), 'Queued: 1'));
        same('queued', $app->mail->store->find(1)['status']);
        same(1, count(json_decode(console($app, ['mail:list']), true, 32, JSON_THROW_ON_ERROR)));
        check(str_contains(console($app, ['mail:show', '1']), 'Queue'));
        console($app, ['mail:send', '1']);
        $row = $app->mail->store->find(1);
        same('sent', $row['status']);
        same(1, (int) $row['attempts']);
        check($row['sent_at'] !== null);
        raises(static fn () => console($app, ['mail:send', '1']), RuntimeException::class);
        raises(static fn () => console($app, ['mail:retry', '1']), RuntimeException::class);
        raises(static fn () => $app->mail->store->retry(1, true), RuntimeException::class);
    });
    same('Message', Mime::parse($transcript['data'])['text']);
});

test('CLI mail:work processes the queue and reports an empty queue', static function (): void {
    mailFixture(['protocol' => 'smtp'], static function (array $settings): void {
        $app = mailApp(['smtp' => $settings]);
        $id = $app->mail->queue($app->mail->compose(['to' => ['a@example.test'], 'text' => 'Worker']));
        console($app, ['mail:work', '1']);
        same('sent', $app->mail->store->find($id)['status']);
        check(str_contains(console($app, ['mail:work']), 'Processed: 0'));
    });
});

test('SMTP rejection becomes failed without server text or credentials in the log', static function (): void {
    mailFixture(['protocol' => 'smtp', 'reject_data' => true], static function (array $settings): void {
        $app = mailApp(['smtp' => $settings]);
        $id = $app->mail->queue($app->mail->compose(['to' => ['a@example.test'], 'text' => 'x']));
        raises(static fn () => $app->mail->sendQueued($id), DeliveryException::class);
        $row = $app->mail->store->find($id);
        same('failed', $row['status']);
        check(str_contains($row['last_error'], '554'));
        check(!str_contains($row['last_error'], 'SECRET_FROM_SERVER'));
        same([], $app->mail->store->pending(50));
        console($app, ['mail:retry', (string) $id]);
        same('queued', $app->mail->store->find($id)['status']);
    });
});

test('SMTP login failure stores no credentials and the worker stops before the next message', static function (): void {
    mailFixture([
        'protocol' => 'smtp', 'encryption' => 'tls', 'certificate' => mailCertificate(), 'auth_fail' => true,
    ], static function (array $settings): void {
        $settings['username'] = 'test-user';
        $settings['password'] = 'test-password';
        $app = mailApp(['smtp' => $settings]);
        $app->mail->queue($app->mail->compose(['to' => ['a@example.test'], 'text' => 'First']));
        $app->mail->queue($app->mail->compose(['to' => ['a@example.test'], 'text' => 'Second']));
        raises(static fn () => console($app, ['mail:work']), DeliveryException::class);
        $failed = $app->mail->store->find(1);
        same('failed', $failed['status']);
        same('queued', $app->mail->store->find(2)['status']);
        check(!str_contains(json_encode($failed, JSON_THROW_ON_ERROR), 'test-password'));
        check(!str_contains($failed['last_error'], 'SECRET_FROM_SERVER'));
    });
});

test('Database failure after SMTP acceptance leaves sending status and does not trigger a retry', static function (): void {
    mailFixture(['protocol' => 'smtp'], static function (array $settings): void {
        $app = mailApp(['smtp' => $settings]);
        $id = $app->mail->queue($app->mail->compose(['to' => ['a@example.test'], 'text' => 'x']));
        $app->db->execute("CREATE TRIGGER fail_completion BEFORE UPDATE ON emails
            WHEN NEW.status = 'sent' BEGIN SELECT RAISE(FAIL, 'test completion failure'); END");
        raises(static fn () => $app->mail->sendQueued($id), PDOException::class);
        same('sending', $app->mail->store->find($id)['status']);
        same([], $app->mail->store->pending(50));
        raises(static fn () => $app->mail->sendQueued($id), RuntimeException::class);
    });
});

test('Lost SMTP DATA acknowledgment becomes uncertain and is not retried automatically', static function (): void {
    mailFixture(['protocol' => 'smtp', 'drop_after_data' => true], static function (array $settings): void {
        $app = mailApp(['smtp' => $settings]);
        $id = $app->mail->queue($app->mail->compose(['to' => ['a@example.test'], 'text' => 'x']));
        raises(static fn () => $app->mail->sendQueued($id), DeliveryException::class);
        same('uncertain', $app->mail->store->find($id)['status']);
        same([], $app->mail->store->pending(50));
        raises(static fn () => $app->mail->store->retry($id), RuntimeException::class);
        $app->mail->store->retry($id, true);
        same('queued', $app->mail->store->find($id)['status']);
    });
});

test('A claimed message cannot be sent by a second worker', static function (): void {
    $app = mailApp();
    $id = $app->mail->queue($app->mail->compose(['to' => ['a@example.test'], 'text' => 'x']));
    $message = $app->mail->store->claim($id);
    same($app->mail->store->find($id)['message_id'], $message->messageId);
    raises(static fn () => $app->mail->store->claim($id), RuntimeException::class);
    raises(static fn () => $app->mail->store->retry($id), RuntimeException::class);
    $app->mail->store->retry($id, true);
    same('queued', $app->mail->store->find($id)['status']);
});

test('MAIL_LOG=false sends without an email table and logging true fails before sending without a table', static function (): void {
    global $temp;
    mailFixture(['protocol' => 'smtp'], static function (array $settings) use ($temp): void {
        $db = new Database($temp, ['driver' => 'sqlite', 'database' => ':memory:']);
        $mail = new Mailer($db, ['smtp' => $settings, 'log' => false]);
        same(null, $mail->send(new Message('sender@example.test', ['a@example.test'], 'No log', 'x')));
        $logged = new Mailer($db, ['smtp' => $settings, 'log' => true]);
        raises(static fn () => $logged->send(new Message('sender@example.test', ['a@example.test'], 'Log', 'x')), PDOException::class);
    });
});

test('MAIL_LOG=true stores a directly sent message with sent status', static function (): void {
    mailFixture(['protocol' => 'smtp'], static function (array $settings): void {
        $app = mailApp(['smtp' => $settings, 'log' => true]);
        $id = $app->mail->send($app->mail->compose(['to' => ['a@example.test'], 'html' => '<p>Hello</p>']));
        same(1, $id);
        same('sent', $app->mail->store->find($id)['status']);
    });
});

test('IMAP imports exact raw mail, Unicode, and UID identity without modifying messages', static function (): void {
    $raw = (new Message('sender@example.test', ['a@example.test'], 'Hello Zoë', 'Text', '<p>HTML</p>'))->wire();
    $transcript = mailFixture(['protocol' => 'imap', 'messages' => ['1' => base64_encode($raw)]], static function (array $settings) use ($raw): void {
        $app = mailApp(['imap' => $settings]);
        $rows = $app->mail->fetch(10);
        same(1, count($rows));
        $row = $app->mail->store->find($rows[0]['id']);
        same('incoming', $row['direction']);
        same('received', $row['status']);
        same('Hello Zoë', $row['subject']);
        same($raw, base64_decode($row['raw_message'], true));
        same('1', $row['imap_uid']);
        same('777', $row['imap_uidvalidity']);
        same($row['id'], $app->mail->store->receive($rows[0]));
        same(1, (int) $app->db->execute('SELECT COUNT(*) FROM emails')->fetchColumn());
        raises(static fn () => $app->mail->sendQueued((int) $row['id']), RuntimeException::class);
        raises(static fn () => $app->mail->store->retry((int) $row['id'], true), RuntimeException::class);
    });
    check(in_array('P1 EXAMINE "INBOX"', $transcript['commands'], true));
    check(in_array('P3 UID FETCH 1 (UID BODY.PEEK[])', $transcript['commands'], true));
});

test('IMAP skips known UIDs so a limit does not block imports', static function (): void {
    $raw = (new Message('sender@example.test', ['a@example.test'], 'UID', 'x'))->wire();
    $transcript = mailFixture(['protocol' => 'imap', 'messages' => ['1' => base64_encode($raw), '2' => base64_encode($raw)]], static function (array $settings): void {
        $calls = 0;
        $rows = (new Imap($settings))->fetch(1, static function (string $key) use (&$calls): bool {
            same(64, strlen($key));
            return ++$calls === 1;
        });
        same(2, $calls);
        same('2', $rows[0]['uid']);
    });
    check(!in_array('P3 UID FETCH 1 (UID BODY.PEEK[])', $transcript['commands'], true));
    check(in_array('P3 UID FETCH 2 (UID BODY.PEEK[])', $transcript['commands'], true));
});

test('IMAP supports TLS login and needs no table when logging is disabled', static function (): void {
    global $temp;
    $raw = (new Message('sender@example.test', ['a@example.test'], 'TLS IMAP', 'x'))->wire();
    $transcript = mailFixture([
        'protocol' => 'imap', 'encryption' => 'tls', 'certificate' => mailCertificate(), 'messages' => ['1' => base64_encode($raw)],
    ], static function (array $settings) use ($temp): void {
        $settings['username'] = 'test"user';
        $settings['password'] = 'test\\password';
        $mail = new Mailer(new Database($temp, ['driver' => 'sqlite', 'database' => ':memory:']), ['log' => false, 'imap' => $settings]);
        $rows = $mail->fetch(10);
        same(1, count($rows));
        same(null, $rows[0]['id']);
    });
    same('P1 LOGIN "test\\"user" "test\\\\password"', $transcript['commands'][0]);
});

test('IMAP supports STARTTLS and mailbox names cannot inject commands', static function (): void {
    $transcript = mailFixture([
        'protocol' => 'imap', 'encryption' => 'starttls', 'certificate' => mailCertificate(), 'messages' => [],
    ], static function (array $settings): void {
        $settings['username'] = 'user';
        $settings['password'] = 'password';
        same([], (new Imap($settings))->fetch());
    });
    same('P1 STARTTLS', $transcript['commands'][0]);
    raises(static fn () => (new Imap(['mailbox' => "INBOX\r\nDELETE X"]))->fetch(), InvalidArgumentException::class);
});

test('IMAP login failures do not leak credentials through exception traces', static function (): void {
    mailFixture([
        'protocol' => 'imap', 'encryption' => 'tls', 'certificate' => mailCertificate(), 'auth_fail' => true,
    ], static function (array $settings): void {
        $settings['username'] = 'test-user';
        $settings['password'] = 'PRIVATE_TEST_PASSWORD';
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            try {
                (new Imap($settings))->fetch();
                throw new LogicException('Expected login error was not received.');
            } catch (RuntimeException $error) {
                same('The IMAP server rejected the command.', $error->getMessage());
                check(!str_contains((string) $error, 'PRIVATE_TEST_PASSWORD'));
                check(!str_contains((string) $error, 'SECRET_FROM_SERVER'));
            }
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    });
});

test('IMAP rejects untrusted TLS and empty mailboxes return an empty list', static function (): void {
    $transcript = mailFixture(['protocol' => 'imap', 'encryption' => 'tls', 'certificate' => mailCertificate()], static function (array $settings): void {
        $settings['ca_file'] = '';
        raises(static fn () => (new Imap($settings))->fetch(), RuntimeException::class);
    });
    same(true, $transcript['tls_rejected']);
    mailFixture(['protocol' => 'imap', 'messages' => []], static function (array $settings): void {
        same([], (new Imap($settings))->fetch());
    });
});

test('IMAP rejects oversized literals before reading the message body', static function (): void {
    mailFixture(['protocol' => 'imap', 'oversize' => true, 'messages' => ['1' => base64_encode('x')]], static function (array $settings): void {
        raises(static fn () => (new Imap($settings))->fetch(), RuntimeException::class);
    });
});

test('Example environment routes local SMTP to OsoniMail and configures its listener ports', static function (): void {
    global $root;
    $keys = ['OSONIMAIL_SMTP_PORT', 'OSONIMAIL_WEB_PORT', 'SMTP_HOST', 'SMTP_PORT', 'SMTP_ENCRYPTION'];
    $original = [];
    foreach ($keys as $key) {
        $original[$key] = getenv($key);
        putenv($key);
    }
    try {
        \Osoni\Env::load($root . '/.env.example');
        $mail = require $root . '/config/mail.php';
        same('127.0.0.1', $mail['smtp']['host']);
        same('1025', $mail['smtp']['port']);
        same('none', $mail['smtp']['encryption']);
        same('1025', $mail['capture']['smtp_port']);
        same('8025', $mail['capture']['web_port']);
    } finally {
        foreach ($original as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        \Osoni\Env::load($root . '/.env');
    }
});

test('CLI mail:fetch stores incoming mail and mail commands validate input', static function (): void {
    $raw = (new Message('sender@example.test', ['a@example.test'], 'CLI IMAP', 'x'))->wire();
    mailFixture(['protocol' => 'imap', 'messages' => ['1' => base64_encode($raw)]], static function (array $settings): void {
        $app = mailApp(['imap' => $settings]);
        $rows = json_decode(console($app, ['mail:fetch', '1']), true, 32, JSON_THROW_ON_ERROR);
        same(true, $rows[0]['stored']);
        same(1, $rows[0]['id']);
        foreach ([['mail:send'], ['mail:send', '0'], ['mail:list', '1001'], ['mail:fetch', '-1'], ['mail:queue', '/not/a/file']] as $arguments) {
            raises(static fn () => console($app, $arguments), InvalidArgumentException::class);
        }
        raises(static fn () => $app->mail->compose(['to' => ['a@example.test'], 'text' => 'x', 'bcc' => 'b@example.test']), InvalidArgumentException::class);
        raises(static fn () => $app->mail->compose(['to' => [123], 'text' => 'x']), InvalidArgumentException::class);
    });
});

test('CLI mail:serve captures local SMTP and provides a protected browser inbox', static function (): void {
    global $root, $temp;
    $smtpPort = mailCaptureFreePort();
    do {
        $webPort = mailCaptureFreePort();
    } while ($webPort === $smtpPort);
    $process = proc_open([
        PHP_BINARY, $root . '/tests/fixtures/mail-capture-server.php', $temp, (string) $smtpPort, (string) $webPort,
    ], [
        0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, $root, null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start the mail capture CLI fixture.');
    }
    try {
        same("osoniMail SMTP capture: 127.0.0.1:$smtpPort\n", fgets($pipes[1]));
        same("Inbox: http://127.0.0.1:$webPort\n", fgets($pipes[1]));
        same("Press Ctrl+C to stop.\n", fgets($pipes[1]));

        $message = new Message(
            'sender@example.test', ['recipient@example.test'], 'Captured <email>',
            'Plain text body', '<p>HTML body</p>',
        );
        (new Smtp([
            'host' => '127.0.0.1', 'port' => (string) $smtpPort, 'timeout' => '5',
            'encryption' => 'none', 'username' => '', 'password' => '',
        ]))->send($message);

        $base = 'http://127.0.0.1:' . $webPort;
        $inbox = http($base, '/');
        same(200, $inbox['status']);
        check(str_contains($inbox['body'], 'Captured &lt;email&gt;'), 'Inbox omits the captured subject.');
        check(str_contains($inbox['body'], 'sender@example.test'), 'Inbox omits the captured sender.');
        check(preg_match('~href="/messages/([a-f0-9]{32})"~', $inbox['body'], $match) === 1, 'Inbox has no message link.');
        $id = $match[1];

        $detail = http($base, '/messages/' . $id);
        same(200, $detail['status']);
        check(str_contains($detail['body'], 'sandbox'), 'HTML preview is not sandboxed.');
        check(str_contains($detail['body'], '&lt;p&gt;HTML body&lt;/p&gt;'), 'HTML body is absent from the preview.');
        check(!str_contains($detail['body'], '<p>HTML body</p>'), 'Captured HTML escaped into the inbox document.');
        $raw = http($base, '/messages/' . $id . '/raw');
        same(200, $raw['status']);
        same('Plain text body', Mime::parse($raw['body'])['text']);

        $invalidForm = http($base, '/clear', 'POST', '', ['Content-Type: application/x-www-form-urlencoded']);
        same(403, $invalidForm['status']);
        check(preg_match('/name="token" value="([a-f0-9]{64})"/', $inbox['body'], $tokenMatch) === 1, 'Inbox has no form token.');
        $deleted = http($base, '/messages/' . $id . '/delete', 'POST',
            http_build_query(['token' => $tokenMatch[1]]), ['Content-Type: application/x-www-form-urlencoded']);
        same(303, $deleted['status']);
        same(200, http($base, '/')['status']);
        same([], glob($temp . '/storage/mail-capture/' . $id . '.*') ?: []);
    } finally {
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_terminate($process);
        proc_close($process);
    }
});

test('mail:serve validates development mode and port options', static function (): void {
    global $config, $temp;
    foreach ([
        ['mail:serve', '--unknown'],
        ['mail:serve', '--smtp-port=80'],
        ['mail:serve', '--smtp-port=1025', '--smtp-port=1026'],
        ['mail:serve', '--smtp-port=8025'],
    ] as $arguments) {
        raises(static fn () => console($GLOBALS['app'], $arguments), InvalidArgumentException::class);
    }
    $production = $config;
    $production['environment'] = 'production';
    raises(static fn () => (new Osoni\Console(new Application($temp, $production)))->run(['mail:serve']), RuntimeException::class);
    $invalidConfig = $config;
    $invalidConfig['mail'] = ['capture' => ['smtp_port' => '25', 'web_port' => '8025']];
    raises(static fn () => (new Osoni\Console(new Application($temp, $invalidConfig)))->run(['mail:serve']), RuntimeException::class);
});
