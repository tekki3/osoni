<?php
declare(strict_types=1);

namespace Osoni\Mail;

use RuntimeException;

/** @internal */
final class MailCaptureNotFound extends RuntimeException
{
}

/** @internal */
final class MailCaptureStore
{
    private const MAX_MESSAGES = 500;
    private const MAX_MESSAGE_BYTES = 10 * 1024 * 1024;
    private readonly string $directory;

    public function __construct(string $root, string $storagePath)
    {
        $this->directory = \Osoni\Filesystem::privateDirectory($root, $storagePath, 'mail-capture');
    }

    /** @param list<string> $recipients
     *  @return array{id: string, received_at: string, from: string, to: string, subject: string, message_id: string, headers: array<string, string>, raw_size: int, parse_error: bool}
     */
    public function capture(string $raw, string $envelopeFrom, array $recipients): array
    {
        if ($raw === '' || strlen($raw) > self::MAX_MESSAGE_BYTES) {
            throw new RuntimeException('The captured email is empty or exceeds 10 MiB.');
        }
        try {
            $message = Mime::parse($raw);
            $metadata = [
                'from' => $message['from'] !== '' ? $message['from'] : $envelopeFrom,
                'to' => $message['to'] !== '' ? $message['to'] : implode(', ', $recipients),
                'subject' => $message['subject'],
                'message_id' => $message['message_id'],
                'headers' => $message['headers'],
                'parse_error' => false,
            ];
        } catch (RuntimeException) {
            $metadata = [
                'from' => $envelopeFrom,
                'to' => implode(', ', $recipients),
                'subject' => '(Unparsed message)',
                'message_id' => '',
                'headers' => [],
                'parse_error' => true,
            ];
        }

        $id = bin2hex(random_bytes(16));
        $now = microtime(true);
        $metadata = [
            'id' => $id,
            'received_at' => gmdate('Y-m-d\TH:i:s', (int) $now)
                . sprintf('.%06dZ', (int) (($now - (int) $now) * 1000000)),
            ...$metadata,
            'raw_size' => strlen($raw),
        ];
        $rawPath = $this->directory . '/' . $id . '.eml';
        $metadataPath = $this->directory . '/' . $id . '.json';
        $rawTemporary = $rawPath . '.tmp';
        $metadataTemporary = $metadataPath . '.tmp';
        try {
            $this->write($rawTemporary, $raw);
            $this->write($metadataTemporary, json_encode(
                $metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
            ));
            if (!rename($rawTemporary, $rawPath)) {
                throw new RuntimeException('Cannot save the captured email.');
            }
            if (!rename($metadataTemporary, $metadataPath)) {
                if (is_file($rawPath) && !unlink($rawPath)) {
                    throw new RuntimeException('Cannot remove an incomplete captured email.');
                }
                throw new RuntimeException('Cannot save the captured email metadata.');
            }
        } finally {
            if (is_file($rawTemporary)) {
                unlink($rawTemporary);
            }
            if (is_file($metadataTemporary)) {
                unlink($metadataTemporary);
            }
        }
        $this->prune();
        return $metadata;
    }

    /** @return list<array{id: string, received_at: string, from: string, to: string, subject: string, message_id: string, headers: array<string, string>, raw_size: int, parse_error: bool}> */
    public function listing(): array
    {
        $messages = [];
        foreach (glob($this->directory . '/*.json') ?: [] as $path) {
            if (is_link($path) || !preg_match('/^([a-f0-9]{32})\.json$/D', basename($path), $match)) {
                continue;
            }
            $messages[] = $this->readMetadata($match[1]);
        }
        usort($messages, static fn (array $a, array $b): int =>
            [$b['received_at'], $b['id']] <=> [$a['received_at'], $a['id']]);
        return $messages;
    }

    /** @return array{id: string, received_at: string, from: string, to: string, subject: string, message_id: string, headers: array<string, string>, raw_size: int, parse_error: bool} */
    public function find(string $id): array
    {
        self::validateId($id);
        return $this->readMetadata($id);
    }

    public function raw(string $id): string
    {
        $this->find($id);
        $path = $this->directory . '/' . $id . '.eml';
        if (is_link($path)) {
            throw new RuntimeException('The captured email file is missing or unsafe.');
        }
        if (!is_file($path)) {
            throw new MailCaptureNotFound('Captured email does not exist.');
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Cannot read the captured email.');
        }
        return $raw;
    }

    /** @return array{id: string, received_at: string, from: string, to: string, subject: string, message_id: string, headers: array<string, string>, raw_size: int, parse_error: bool, text: string, html: string} */
    public function message(string $id): array
    {
        $metadata = $this->find($id);
        if ($metadata['parse_error']) {
            return [...$metadata, 'text' => '', 'html' => ''];
        }
        $raw = $this->raw($id);
        try {
            $message = Mime::parse($raw);
            return [...$metadata, 'text' => $message['text'], 'html' => $message['html']];
        } catch (RuntimeException) {
            return [...$metadata, 'text' => '', 'html' => ''];
        }
    }

    public function delete(string $id): void
    {
        $this->find($id);
        $paths = [$this->directory . '/' . $id . '.json', $this->directory . '/' . $id . '.eml'];
        foreach ($paths as $path) {
            if (is_link($path)) {
                throw new RuntimeException('The captured email files are missing or unsafe.');
            }
            if (!is_file($path)) {
                throw new MailCaptureNotFound('Captured email does not exist.');
            }
        }
        foreach ($paths as $path) {
            if (!unlink($path)) {
                throw new RuntimeException('Cannot delete the captured email.');
            }
        }
    }

    public function clear(): void
    {
        foreach ($this->listing() as $message) {
            $this->delete($message['id']);
        }
    }

    /** @return array{id: string, received_at: string, from: string, to: string, subject: string, message_id: string, headers: array<string, string>, raw_size: int, parse_error: bool} */
    private function readMetadata(string $id): array
    {
        $path = $this->directory . '/' . $id . '.json';
        if (is_link($path)) {
            throw new RuntimeException('Captured email metadata is unsafe.');
        }
        if (!is_file($path)) {
            throw new MailCaptureNotFound('Captured email does not exist.');
        }
        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Cannot read captured email metadata.');
        }
        $metadata = json_decode($contents, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($metadata) || ($metadata['id'] ?? null) !== $id
            || !is_string($metadata['received_at'] ?? null) || !is_string($metadata['from'] ?? null)
            || !is_string($metadata['to'] ?? null) || !is_string($metadata['subject'] ?? null)
            || !is_string($metadata['message_id'] ?? null) || !is_array($metadata['headers'] ?? null)
            || !is_int($metadata['raw_size'] ?? null) || !is_bool($metadata['parse_error'] ?? null)) {
            throw new RuntimeException('Captured email metadata is invalid.');
        }
        return $metadata;
    }

    private function prune(): void
    {
        $messages = $this->listing();
        foreach (array_slice($messages, self::MAX_MESSAGES) as $message) {
            $this->delete($message['id']);
        }
    }

    private function write(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents)) {
            throw new RuntimeException('Cannot write captured email data.');
        }
        \Osoni\Filesystem::permissions($path, 0600);
    }

    private static function validateId(string $id): void
    {
        if (!preg_match('/^[a-f0-9]{32}$/D', $id)) {
            throw new MailCaptureNotFound('Captured email does not exist.');
        }
    }
}
