<?php declare(strict_types=1);

namespace Conciar\Shopware\Connection;

use Doctrine\DBAL\Connection;

/** Small values of this plugin, and locks between processes. Read straight from the database, never cached. */
class State
{
    public function __construct(private readonly Connection $db)
    {
    }

    public function get(string $name): mixed
    {
        $value = $this->db->fetchOne('SELECT `value` FROM conciar_state WHERE `name` = ?', [$name]);

        return $value === false ? null : json_decode((string) $value, true);
    }

    public function set(string $name, mixed $value): void
    {
        $this->db->executeStatement(
            'INSERT INTO conciar_state (`name`, `value`) VALUES (:name, :value) ON DUPLICATE KEY UPDATE `value` = :value',
            ['name' => $name, 'value' => json_encode($value, \JSON_THROW_ON_ERROR)],
        );
    }

    public function forget(string ...$names): void
    {
        foreach ($names as $name) {
            $this->db->executeStatement('DELETE FROM conciar_state WHERE `name` = ?', [$name]);
        }
    }

    /** A lock no process holds longer than $seconds; null when someone else has it. */
    public function lock(string $name, int $seconds): ?string
    {
        $owner = bin2hex(random_bytes(8));
        $this->db->executeStatement(
            "DELETE FROM conciar_state WHERE `name` = ? AND CAST(SUBSTRING_INDEX(JSON_UNQUOTE(`value`), ' ', 1) AS UNSIGNED) < ?",
            ['lock.' . $name, time()],
        );
        $taken = $this->db->executeStatement(
            'INSERT IGNORE INTO conciar_state (`name`, `value`) VALUES (?, ?)',
            ['lock.' . $name, json_encode((time() + $seconds) . ' ' . $owner)],
        );

        return $taken === 1 ? $owner : null;
    }

    public function unlock(string $name, string $owner): void
    {
        $this->db->executeStatement("DELETE FROM conciar_state WHERE `name` = ? AND JSON_UNQUOTE(`value`) LIKE CONCAT('% ', ?)", ['lock.' . $name, $owner]);
    }
}
