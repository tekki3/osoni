<?php
declare(strict_types=1);

namespace Osoni\Mail;

use InvalidArgumentException;
use Osoni\Database;

final class Mailer
{
    public readonly MailStore $store;

    /** @param array{log?: bool, from?: string, smtp?: array<string, string>, imap?: array<string, string>} $config */
    public function __construct(Database $db, #[\SensitiveParameter] private readonly array $config)
    {
        $this->store = new MailStore($db);
    }

    /** @param array<string, mixed> $data */
    public function compose(array $data): Message
    {
        $allowed = ['from', 'to', 'cc', 'reply_to', 'subject', 'text', 'html', 'attachments'];
        if (array_diff(array_keys($data), $allowed) !== []) {
            throw new InvalidArgumentException('Unknown email field; allowed: ' . implode(', ', $allowed) . '.');
        }
        foreach (['from', 'subject', 'text', 'html'] as $field) {
            if (array_key_exists($field, $data) && !is_string($data[$field])) {
                throw new InvalidArgumentException("Email field $field must be a string.");
            }
        }
        foreach (['to', 'cc'] as $field) {
            if ($field === 'cc' && !array_key_exists($field, $data)) {
                continue;
            }
            if (!isset($data[$field]) || !is_array($data[$field]) || !array_is_list($data[$field])) {
                throw new InvalidArgumentException("Email field $field must be a list of email addresses.");
            }
            foreach ($data[$field] as $recipient) {
                if (!is_string($recipient)) {
                    throw new InvalidArgumentException('Each recipient must be an email address string.');
                }
            }
        }
        if (array_key_exists('reply_to', $data) && (!is_string($data['reply_to']) || $data['reply_to'] === '')) {
            throw new InvalidArgumentException('Email field reply_to must be an email address string.');
        }
        $attachments = self::attachments($data['attachments'] ?? []);
        return new Message(
            $data['from'] ?? $this->config['from'] ?? '',
            $data['to'], $data['subject'] ?? '', $data['text'] ?? '', $data['html'] ?? '',
            cc: $data['cc'] ?? [], replyTo: $data['reply_to'] ?? null, attachments: $attachments,
        );
    }

    public function queue(Message $message): int
    {
        return $this->store->queue($message);
    }

    /** Returns the stored email ID when logging is enabled. */
    public function send(Message $message): ?int
    {
        if ($this->config['log'] ?? true) {
            $id = $this->queue($message);
            $this->sendQueued($id);
            return $id;
        }
        (new Smtp($this->config['smtp'] ?? []))->send($message);
        return null;
    }

    public function sendQueued(int $id): void
    {
        $message = $this->store->claim($id);
        try {
            (new Smtp($this->config['smtp'] ?? []))->send($message);
        } catch (DeliveryException $error) {
            $this->store->fail($id, $error);
            throw $error;
        }
        // Outside the catch: a database error after SMTP acceptance must not suggest a safe retry.
        $this->store->complete($id);
    }

    /** @return list<array<string, mixed>> */
    public function fetch(int $limit = 50): array
    {
        $log = $this->config['log'] ?? true;
        $messages = (new Imap($this->config['imap'] ?? []))->fetch($limit, $log ? $this->store->known(...) : null);
        foreach ($messages as &$message) {
            $message['id'] = $log ? $this->store->receive($message) : null;
        }
        unset($message);
        return $messages;
    }

    /**
     * @return list<array{filename: string, content: string, mime_type: string}>
     */
    private static function attachments(mixed $value): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw new InvalidArgumentException('Email field attachments must be a list.');
        }
        $attachments = [];
        $attachmentBytes = 0;
        foreach ($value as $attachment) {
            if (!is_array($attachment) || array_is_list($attachment)
                || array_diff(array_keys($attachment), ['filename', 'content', 'path', 'mime_type']) !== []) {
                throw new InvalidArgumentException('Each attachment must be an object with filename, content or path, and optional mime_type.');
            }
            $filename = $attachment['filename'] ?? null;
            $mimeType = $attachment['mime_type'] ?? null;
            if (isset($attachment['path'])) {
                if (!is_string($attachment['path']) || array_key_exists('content', $attachment)
                    || !is_file($attachment['path']) || !is_readable($attachment['path'])
                    || is_link($attachment['path'])) {
                    throw new InvalidArgumentException('Attachment path must be a readable regular file without content or symlinks.');
                }
                $size = filesize($attachment['path']);
                if ($size === false || $size > 10 * 1024 * 1024) {
                    throw new InvalidArgumentException('Attachment files are limited to 10 MiB individually.');
                }
                $content = file_get_contents($attachment['path']);
                if ($content === false) {
                    throw new \RuntimeException('Cannot read attachment file.');
                }
                $filename ??= basename($attachment['path']);
                if ($mimeType === null && function_exists('mime_content_type')) {
                    $detected = mime_content_type($attachment['path']);
                    if ($detected !== false) {
                        $mimeType = $detected;
                    }
                }
            } else {
                if (!isset($attachment['content']) || !is_string($attachment['content'])) {
                    throw new InvalidArgumentException('Each attachment must provide string content or a readable path.');
                }
                $content = $attachment['content'];
            }
            if (!is_string($filename) || ($mimeType !== null && !is_string($mimeType))) {
                throw new InvalidArgumentException('Attachment filename and mime_type must be strings.');
            }
            $attachmentBytes += strlen($content);
            if ($attachmentBytes > 10 * 1024 * 1024) {
                throw new InvalidArgumentException('Attachments are limited to 10 MiB combined.');
            }
            $attachments[] = [
                'filename' => $filename,
                'content' => $content,
                'mime_type' => $mimeType ?? 'application/octet-stream',
            ];
        }
        return $attachments;
    }
}
