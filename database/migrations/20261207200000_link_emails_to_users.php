<?php
declare(strict_types=1);

use Osoni\Migration;

return new class extends Migration {
    public function up(PDO $db): void
    {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($driver === 'mysql') {
            $db->exec('ALTER TABLE emails ADD COLUMN user_id BIGINT UNSIGNED NULL');
            $db->exec('ALTER TABLE emails ADD CONSTRAINT emails_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL');
        } elseif ($driver === 'sqlite') {
            $db->exec('ALTER TABLE emails ADD COLUMN user_id INTEGER NULL REFERENCES users(id) ON DELETE SET NULL');
        } elseif ($driver === 'pgsql') {
            $db->exec('ALTER TABLE emails ADD COLUMN user_id BIGINT NULL');
            $db->exec('ALTER TABLE emails ADD CONSTRAINT emails_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL');
        } elseif ($driver === 'sqlsrv') {
            $db->exec('ALTER TABLE emails ADD user_id BIGINT NULL');
            $db->exec('ALTER TABLE emails ADD CONSTRAINT emails_user_fk FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL');
        } else {
            throw new RuntimeException("Unsupported database driver: $driver");
        }
        $db->exec('CREATE INDEX emails_user ON emails (user_id, id)');

        $users = [];
        foreach ($db->query('SELECT id, email FROM users')->fetchAll(PDO::FETCH_ASSOC) as $user) {
            $users[strtolower($user['email'])][] = (int) $user['id'];
        }
        $read = $db->query('SELECT id, direction, from_address, to_addresses FROM emails');
        $update = $db->prepare('UPDATE emails SET user_id = ? WHERE id = ?');
        foreach ($read->fetchAll(PDO::FETCH_ASSOC) as $email) {
            if ($email['direction'] === 'incoming') {
                $addresses = [$email['from_address']];
            } elseif ($email['direction'] === 'outgoing') {
                $addresses = json_decode($email['to_addresses'], true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($addresses) || !array_is_list($addresses)) {
                    throw new RuntimeException('Stored email recipients are invalid.');
                }
            } else {
                continue;
            }

            $userIds = [];
            foreach ($addresses as $address) {
                if (!is_string($address)) {
                    continue;
                }
                if (preg_match_all('/<([^<>]+)>/', $address, $matches)) {
                    if (count($matches[1]) !== 1) {
                        continue;
                    }
                    $address = $matches[1][0];
                }
                $address = strtolower(trim($address));
                if (filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
                    continue;
                }
                foreach ($users[$address] ?? [] as $userId) {
                    $userIds[$userId] = true;
                }
            }
            if (count($userIds) === 1) {
                $update->execute([(int) array_key_first($userIds), (int) $email['id']]);
            }
        }
    }

    public function down(PDO $db): void
    {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
        if (in_array($driver, ['mysql', 'sqlsrv'], true)) {
            $db->exec('DROP INDEX emails_user ON emails');
        } else {
            $db->exec('DROP INDEX emails_user');
        }
        if ($driver === 'mysql') {
            $db->exec('ALTER TABLE emails DROP FOREIGN KEY emails_user_fk');
        } elseif ($driver === 'sqlsrv' || $driver === 'pgsql') {
            $db->exec('ALTER TABLE emails DROP CONSTRAINT emails_user_fk');
        }
        $db->exec('ALTER TABLE emails DROP COLUMN user_id');
    }
};
